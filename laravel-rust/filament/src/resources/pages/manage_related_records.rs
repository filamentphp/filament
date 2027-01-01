use std::fmt;
use std::sync::Arc;

use laravel::auth::{Access, Authenticatable};
use laravel::model::{Model, Relation};
use serde::Serialize;

use super::{Kind, Page, RecordPage, Resource};
use crate::forms::BoxFuture;
use crate::props::Prop;
use crate::resources::relation_managers::{
    RelationGroup, Relations, Relationship, RelationshipTable, relations,
    relationship_table_builders,
};
use crate::schemas::{Component, Tab, Tabs};
use crate::tables::Table;
use crate::{Context, Schema, localization};

/// Where the record's content appears among combined tabs.
#[derive(Clone, Copy, Debug, Default, Eq, PartialEq)]
pub enum ContentTabPosition {
    /// Before the first manager.
    #[default]
    Before,
    /// After the last manager.
    After,
}

/// A resource page dedicated to one relationship.
#[derive(Debug)]
pub struct ManageRelatedRecords<A> {
    path: String,
    relationship: Option<Relationship<A>>,
    table: RelationshipTable<A>,
}

impl<A: Authenticatable> ManageRelatedRecords<A> {
    /// Sets a path containing `{record}` relative to the resource slug.
    #[must_use]
    pub fn route(path: impl Into<String>) -> Self {
        Self {
            path: path.into(),
            relationship: None,
            table: RelationshipTable::default(),
        }
    }

    /// Selects the owner's native to-many relationship.
    ///
    /// # Panics
    /// Panics for a singular relationship or different model connections.
    #[must_use]
    pub fn relationship<M: Model, N: Model + Serialize>(
        mut self,
        relation: impl Relation<M, Related = N>,
    ) -> Self {
        self.relationship = Some(Relationship::new(relation));
        self
    }

    relationship_table_builders!();
}

impl<A: Send + Sync + 'static> From<ManageRelatedRecords<A>> for Page {
    fn from(definition: ManageRelatedRecords<A>) -> Self {
        let relationship = definition
            .relationship
            .expect("a relationship page requires a relationship");
        let table = definition.table;
        let label = table.label(&relationship);
        let identity = table.identity().cloned();
        let mut page = RecordPage::route(definition.path);
        page.managers.related = Some(RelatedPage {
            label: label.clone(),
            icon: table.resource.as_ref().and_then(|(.., icon)| icon.clone()),
            authorize: Arc::new(move |context| {
                (relationship.authorize)(context, identity.as_ref())
            }),
            table: Arc::new(move |context| {
                (relationship.build)(context, &table, label.clone(), false)
            }),
        });
        page
    }
}

type TabComponents = Vec<(String, Tab)>;
type ConfigureTabs = Arc<dyn Fn(&Context, TabComponents) -> TabComponents + Send + Sync>;
type Authorize = Arc<dyn Fn(&Context) -> BoxFuture<'_, Access> + Send + Sync>;
type BuildTable = Arc<dyn Fn(&Context) -> BoxFuture<'_, Component> + Send + Sync>;

#[derive(Clone)]
pub(crate) struct RelatedPage {
    pub(crate) label: String,
    /// The related resource's navigation icon.
    pub(crate) icon: Option<String>,
    pub(crate) authorize: Authorize,
    table: BuildTable,
}

#[derive(Clone, Default)]
enum TabUrl {
    #[default]
    Default,
    Parameter(String, bool),
    Disabled,
}

#[derive(Clone, Default)]
pub(crate) struct Managers {
    pub(super) relations: Option<Relations>,
    combined: Option<Prop<bool>>,
    content: Option<Tab>,
    position: ContentTabPosition,
    tabs: Option<ConfigureTabs>,
    tab_url: TabUrl,
    pub(crate) related: Option<RelatedPage>,
}

impl fmt::Debug for Managers {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Managers").finish_non_exhaustive()
    }
}

impl Page {
    /// Replaces the resource's managers for this Edit or View page. An empty list hides them all.
    ///
    /// # Panics
    /// Panics for duplicate, empty, dotted or reserved keys.
    #[must_use]
    pub fn relation_managers<A: Send + Sync + 'static>(
        mut self,
        items: impl IntoIterator<Item = (impl ToString, impl Into<RelationGroup<A>>)>,
    ) -> Self {
        self.managers.relations = Some(relations(items));
        self
    }

    /// Restores the resource's managers on this page.
    #[must_use]
    pub fn without_relation_managers(mut self) -> Self {
        self.managers.relations = None;
        self
    }

    /// Stores the selected relation tab in this query parameter, optionally adding a history entry.
    #[must_use]
    pub fn relation_manager_tabs_in_query_string(
        mut self,
        key: impl Into<String>,
        history: bool,
    ) -> Self {
        self.managers.tab_url = TabUrl::Parameter(key.into(), history);
        self
    }

    /// Keeps the selected relation tab out of the URL.
    #[must_use]
    pub fn without_relation_manager_tabs_in_query_string(mut self) -> Self {
        self.managers.tab_url = TabUrl::Disabled;
        self
    }

    /// Whether the record's own content shares the manager tab bar.
    #[must_use]
    pub fn combined_relation_manager_tabs_with_content(
        mut self,
        condition: impl Into<Prop<bool>>,
    ) -> Self {
        self.managers.combined = Some(condition.into());
        self
    }

    /// Sets the tab that contains the page's content.
    #[must_use]
    pub fn content_tab(mut self, tab: Tab) -> Self {
        self.managers.content = Some(tab);
        self
    }

    /// Places the content before or after the managers.
    #[must_use]
    pub fn content_tab_position(mut self, position: ContentTabPosition) -> Self {
        self.managers.position = position;
        self
    }

    /// Reorders or augments visible combined tabs. The empty key denotes the page content.
    #[must_use]
    pub fn tab_components(
        mut self,
        configure: impl Fn(&Context, Vec<(String, Tab)>) -> Vec<(String, Tab)> + Send + Sync + 'static,
    ) -> Self {
        self.managers.tabs = Some(Arc::new(configure));
        self
    }

    pub(crate) async fn with_relation_managers(
        &self,
        context: &Context,
        schema: &Schema,
        areas: usize,
    ) -> laravel::Result<Option<Schema>> {
        let settings = &self.managers;
        if context.page_record.is_none()
            || (settings.relations.is_none()
                && settings.related.is_none()
                && settings.combined.is_none())
        {
            return Ok(None);
        }
        let mut schema = schema.clone();
        let components = Arc::make_mut(&mut schema.components);
        let areas = components.split_off(components.len() - areas);
        if let Some(related) = &settings.related {
            if !self.has_content {
                components.push((related.table)(context).await?);
            }
        } else {
            let view = matches!(self.route_kind, Some(Kind::View(_)));
            let combined = match &settings.combined {
                Some(condition) => condition.resolve(context).await?,
                None => false,
            };
            let mut visible = match &settings.relations {
                Some(relations) => relations(context, view).await?,
                None => Vec::new(),
            };
            if !combined && visible.is_empty() {
                return Ok(None);
            }
            if !combined && visible.len() == 1 {
                components.extend(visible.remove(0).2);
            } else {
                let mut tabs: TabComponents = visible
                    .into_iter()
                    .map(|(key, tab, components)| (key, tab.schema(components)))
                    .collect();
                if combined {
                    let tab = settings.content.clone().unwrap_or_else(|| {
                        Tab::new(localization::get(if view {
                            "filament-panels::resources/pages/view-record.content.tab.label"
                        } else {
                            "filament-panels::resources/pages/edit-record.content.tab.label"
                        }))
                    });
                    let position = if settings.position == ContentTabPosition::After {
                        tabs.len()
                    } else {
                        0
                    };
                    tabs.insert(position, (String::new(), tab));
                    if let Some(configure) = &settings.tabs {
                        tabs = configure(context, tabs);
                    }
                }
                let mut panels = Vec::new();
                for (key, tab) in tabs {
                    panels.push(if key.is_empty() {
                        // Wrapping the page in a tab must not change form or action targets.
                        let mut body = Schema::new(std::mem::take(components));
                        body.uses_page_keys = true;
                        tab.key("_content").schema(body)
                    } else {
                        tab.key(key)
                    });
                }
                if combined {
                    components.clear();
                }
                if !panels.is_empty() {
                    let tabs = Tabs::default().key("relationManagerTabs").contained(false);
                    let tabs = match &settings.tab_url {
                        TabUrl::Default => tabs.persist_tab_in_query_string_key("relation"),
                        TabUrl::Parameter(key, history) => tabs
                            .persist_tab_in_query_string_key(key.clone())
                            .persist_tab_in_query_string_history(*history),
                        TabUrl::Disabled => tabs,
                    };
                    components.push(tabs.tabs(panels).into());
                }
            }
        }
        components.extend(areas);
        Ok(Some(schema))
    }
}
