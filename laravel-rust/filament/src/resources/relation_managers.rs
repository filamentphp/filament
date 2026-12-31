//! Tables of related records on resource pages.

use std::collections::BTreeSet;
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::model::{Model, Relation};
use laravel::str::Str;
use serde::Serialize;

use super::{IntoItems, Resource, Rule};
use crate::actions::{ActionHost, ParentRelationship};
use crate::forms::BoxFuture;
use crate::props::Prop;
use crate::schemas::{Component, Group, Tab};
use crate::tables::Table;
use crate::{Context, HtmlString, Schema};

type Authorize =
    Arc<dyn for<'a> Fn(&'a Context, Option<&Arc<()>>) -> BoxFuture<'a, Access> + Send + Sync>;
type Build<A> = Arc<
    dyn for<'a> Fn(&'a Context, &RelationshipTable<A>, String, bool) -> BoxFuture<'a, Component>
        + Send
        + Sync,
>;
type ConfigureTable<A> = Arc<dyn Fn(&Context, Table<A>) -> laravel::Result<Table<A>> + Send + Sync>;

pub(super) struct Relationship<A> {
    label: String,
    pub(super) authorize: Authorize,
    pub(super) build: Build<A>,
}

impl<A: Authenticatable> Relationship<A> {
    pub(super) fn new<M: Model, N: Model + Serialize>(
        relation: impl Relation<M, Related = N>,
    ) -> Self {
        let native = relation.__relation();
        assert!(
            !native.holds_one() && M::META.connection == N::META.connection,
            "a relation manager needs a to-many relationship on the parent's connection"
        );
        let name = native.name().rsplit("::").next().unwrap_or_default();
        Self {
            label: name.headline(),
            authorize: Arc::new(|context, identity| {
                let identity = identity.cloned();
                Box::pin(async move {
                    let Some(identity) = identity else {
                        return Ok(Access::allow());
                    };
                    let resource = context.resource_by_identity::<N, A>(&identity)?;
                    let owner = context.resource::<M, A>(context.resource_slug().or_abort(404)?)?;
                    let access = owner.table_access.or_abort(404)?(context).await?;
                    resource.view_any_authorization_response(&access).await
                })
            }),
            build: Arc::new(move |context, settings, title, read_only| {
                let identity = settings.identity().cloned();
                let configure = settings.configure.clone();
                Box::pin(async move {
                    let record = context.owner_record::<M>()?;
                    let owner = context.resource::<M, A>(context.resource_slug().or_abort(404)?)?;
                    let access = owner.table_access.or_abort(404)?;
                    let related = identity
                        .as_ref()
                        .map(|identity| context.resource_by_identity::<N, A>(identity))
                        .transpose()?;
                    let mut table = related
                        .as_ref()
                        .map_or_else(Table::default, |resource| resource.table_for(None, access));
                    if let Some(configure) = configure {
                        table = configure(context, table)?;
                    }
                    table.access = Some(access);
                    let mut host = if let Some(resource) = &related {
                        table = table.read_resource::<N>(resource.slug.clone(), None);
                        ActionHost::resource(resource, None, None)
                    } else {
                        let query = context.new_query::<N>()?;
                        table = table.query(query.clone());
                        ActionHost::for_query(Prop::fixed(query), None)
                    };
                    if owner.pages.uses_extension {
                        host = ActionHost::from_extension::<N>();
                    } else if related
                        .as_ref()
                        .is_none_or(|resource| resource.action_parent().is_none())
                    {
                        host = host
                            .with_parent(Arc::new(ParentRelationship::for_resource(native, owner)));
                    }
                    Ok(table
                        .for_relationship(context, record.as_ref(), native, title, read_only, host)
                        .await?
                        .into())
                })
            }),
        }
    }
}

impl<A> fmt::Debug for Relationship<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Relationship")
            .field("label", &self.label)
            .finish_non_exhaustive()
    }
}

pub(super) struct RelationshipTable<A> {
    pub(super) resource: Option<(Arc<()>, String, Option<String>)>,
    pub(super) configure: Option<ConfigureTable<A>>,
}

impl<A> RelationshipTable<A> {
    pub(super) fn identity(&self) -> Option<&Arc<()>> {
        self.resource.as_ref().map(|(identity, ..)| identity)
    }

    pub(super) fn label(&self, relationship: &Relationship<A>) -> String {
        self.resource
            .as_ref()
            .map_or_else(|| relationship.label.clone(), |(_, label, _)| label.clone())
    }
}

impl<A> Default for RelationshipTable<A> {
    fn default() -> Self {
        Self {
            resource: None,
            configure: None,
        }
    }
}

impl<A> fmt::Debug for RelationshipTable<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RelationshipTable")
            .field("resource", &self.resource)
            .finish_non_exhaustive()
    }
}

macro_rules! relationship_table_builders {
    () => {
        /// Reuses the registered resource's table, labels, list scope and access policies.
        #[must_use]
        pub fn related_resource<N: Model>(mut self, resource: &Resource<N, A>) -> Self {
            self.table.resource = Some((
                Arc::clone(&resource.identity),
                resource.title_case_plural_label(),
                resource.default_navigation_icon(),
            ));
            self
        }

        /// Restores a standalone table without changing its customization.
        #[must_use]
        pub fn without_related_resource(mut self) -> Self {
            self.table.resource = None;
            self
        }

        /// Configures the table after applying the related resource's defaults.
        #[must_use]
        pub fn table(self, configure: impl Fn(Table<A>) -> Table<A> + Send + Sync + 'static) -> Self {
            self.table_using(move |_, table| Ok(configure(table)))
        }

        /// Configures the table with access to the verified owner record.
        #[must_use]
        pub fn table_using(
            mut self,
            configure: impl Fn(&Context, Table<A>) -> laravel::Result<Table<A>> + Send + Sync + 'static,
        ) -> Self {
            self.table.configure = Some(Arc::new(configure));
            self
        }
    };
}

pub(super) use relationship_table_builders;

/// A table restricted to one native to-many relationship of the current record.
pub struct RelationManager<A> {
    relationship: Relationship<A>,
    table: RelationshipTable<A>,
    title: Option<Prop<String>>,
    visible: Prop<bool>,
    lazy: Prop<bool>,
    loading_placeholder: Option<Prop<Option<HtmlString>>>,
    read_only: Option<Prop<bool>>,
    tab: Option<Arc<dyn Fn(Tab) -> Tab + Send + Sync>>,
}

impl<A: Authenticatable> RelationManager<A> {
    /// Creates a manager for a generated relationship such as `Project::tasks`.
    ///
    /// # Panics
    /// Panics for a singular relationship or different model connections.
    #[must_use]
    pub fn new<M: Model, N: Model + Serialize>(relation: impl Relation<M, Related = N>) -> Self {
        Self {
            relationship: Relationship::new(relation),
            table: RelationshipTable::default(),
            title: None,
            visible: true.into(),
            lazy: true.into(),
            loading_placeholder: None,
            read_only: None,
            tab: None,
        }
    }

    relationship_table_builders!();

    /// Shows the manager only when this condition and the child policy allow it.
    #[must_use]
    pub fn visible(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.visible = condition.into();
        self
    }

    /// Overrides the tab label and default table heading.
    #[must_use]
    pub fn title(mut self, title: impl Into<Prop<String>>) -> Self {
        self.title = Some(title.into());
        self
    }

    /// Customizes the manager's tab, including its badge and icon.
    #[must_use]
    pub fn tab(mut self, configure: impl Fn(Tab) -> Tab + Send + Sync + 'static) -> Self {
        self.tab = Some(Arc::new(configure));
        self
    }

    /// Whether to wait to read records until the manager becomes visible.
    #[must_use]
    pub fn lazy_loaded(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.lazy = condition.into();
        self
    }

    /// Shows decorative HTML while loading. A callback may return `None` for the default indicator.
    #[must_use]
    pub fn loading_placeholder(mut self, placeholder: impl Into<Prop<Option<HtmlString>>>) -> Self {
        self.loading_placeholder = Some(placeholder.into());
        self
    }

    /// Restores the default loading indicator.
    #[must_use]
    pub fn without_loading_placeholder(mut self) -> Self {
        self.loading_placeholder = None;
        self
    }

    /// Overrides the page's default write restrictions.
    #[must_use]
    pub fn read_only(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.read_only = Some(condition.into());
        self
    }

    /// Restores the page's default write restrictions.
    #[must_use]
    pub fn without_read_only(mut self) -> Self {
        self.read_only = None;
        self
    }
}

impl<A> fmt::Debug for RelationManager<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RelationManager")
            .field("relationship", &self.relationship)
            .field("table", &self.table)
            .finish_non_exhaustive()
    }
}

impl Context {
    /// The route's verified owner, even while a row action has its own subject.
    ///
    /// # Errors
    /// Returns a not-found error outside a matching record page.
    pub fn owner_record<M: Model>(&self) -> laravel::Result<Arc<M>> {
        self.page_record
            .clone()
            .and_then(|record| record.downcast::<M>().ok())
            .or_abort(404)
    }
}

/// Multiple relation managers sharing one tab.
pub struct RelationGroup<A> {
    label: Option<Prop<String>>,
    tab: Option<Arc<dyn Fn(Tab) -> Tab + Send + Sync>>,
    members: Rule<Context, laravel::Result<Arc<[RelationManager<A>]>>>,
}

impl<A> fmt::Debug for RelationGroup<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RelationGroup")
            .field("label", &self.label)
            .finish_non_exhaustive()
    }
}

impl<A: Send + Sync + 'static> RelationGroup<A> {
    /// Groups a list of managers, or a callback returning them for the current record.
    #[must_use]
    pub fn new<I: IntoIterator<Item = RelationManager<A>>, Kind>(
        label: impl Into<Prop<String>>,
        managers: impl IntoItems<Context, I, Kind>,
    ) -> Self {
        Self {
            label: Some(label.into()),
            tab: None,
            members: managers.collect_using(|members| Ok(members.into_iter().collect())),
        }
    }

    /// Customizes the shared tab.
    #[must_use]
    pub fn tab(mut self, configure: impl Fn(Tab) -> Tab + Send + Sync + 'static) -> Self {
        self.tab = Some(Arc::new(configure));
        self
    }

    async fn resolve(
        &self,
        context: &Context,
        key: &str,
        view: bool,
    ) -> laravel::Result<Option<(Tab, Vec<Component>)>> {
        let mut components = Vec::new();
        let mut label = self.label.clone();
        for (index, manager) in (self.members.0)(context)?.iter().enumerate() {
            if !(manager.relationship.authorize)(context, manager.table.identity())
                .await?
                .allowed()
                || !manager.visible.resolve(context).await?
            {
                continue;
            }
            let title = match &manager.title {
                Some(title) => title.resolve(context).await?,
                None => manager.table.label(&manager.relationship),
            };
            let name = if self.label.is_some() {
                format!("relation-{key}-{index}")
            } else {
                label = Some(title.clone().into());
                format!("relation-{key}")
            };
            let read_only = match &manager.read_only {
                Some(condition) => condition.resolve(context).await?,
                None if view => {
                    context
                        .panel
                        .read_only_relation_managers
                        .resolve(context)
                        .await?
                }
                None => false,
            };
            let table =
                (manager.relationship.build)(context, &manager.table, title, read_only).await?;
            let mut schema = Schema::new([table]).lazy_loaded(manager.lazy.clone());
            if let Some(placeholder) = &manager.loading_placeholder {
                schema = schema.loading_placeholder(placeholder.clone());
            }
            components.push(Group::new(schema).key(name).into());
        }
        let Some(label) = label.filter(|_| !components.is_empty()) else {
            return Ok(None);
        };
        let mut tab = Tab::new(label);
        if let Some(configure) = &self.tab {
            tab = configure(tab);
        }
        Ok(Some((tab, components)))
    }
}

impl<A: Send + Sync + 'static> From<RelationManager<A>> for RelationGroup<A> {
    fn from(mut manager: RelationManager<A>) -> Self {
        let tab = manager.tab.take();
        let members = Arc::from([manager]);
        Self {
            label: None,
            tab,
            members: Rule(Box::new(move |_| Ok(Arc::clone(&members))), None),
        }
    }
}

pub(super) type Tabs = Vec<(String, Tab, Vec<Component>)>;
pub(super) type Relations = Arc<dyn Fn(&Context, bool) -> BoxFuture<'_, Tabs> + Send + Sync>;

pub(super) fn relations<A: Send + Sync + 'static>(
    items: impl IntoIterator<Item = (impl ToString, impl Into<RelationGroup<A>>)>,
) -> Relations {
    let mut keys = BTreeSet::new();
    let groups: Arc<[_]> = items
        .into_iter()
        .map(|(key, item)| {
            let key = key.to_string();
            assert!(
                !key.is_empty()
                    && key != "_content"
                    && !key.contains('.')
                    && keys.insert(key.clone()),
                "invalid or duplicate relation key [{key}]"
            );
            (key, item.into())
        })
        .collect();
    Arc::new(move |context, view| {
        let groups = Arc::clone(&groups);
        Box::pin(async move {
            let mut tabs = Vec::new();
            for (key, group) in groups.iter() {
                if let Some((tab, components)) = group.resolve(context, key, view).await? {
                    tabs.push((key.clone(), tab, components));
                }
            }
            Ok(tabs)
        })
    })
}

impl<M: Model, A: Send + Sync + 'static> Resource<M, A> {
    /// Replaces the relation managers shown on Edit and View pages.
    ///
    /// # Panics
    /// Panics for duplicate, empty, dotted or reserved keys.
    #[must_use]
    pub fn relations(
        mut self,
        items: impl IntoIterator<Item = (impl ToString, impl Into<RelationGroup<A>>)>,
    ) -> Self {
        self.pages.relations = Some(relations(items));
        self
    }
}
