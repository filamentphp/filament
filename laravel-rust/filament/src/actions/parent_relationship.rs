use std::any::{Any, type_name};
use std::cell::RefCell;
use std::ptr;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::Builder;
use laravel::event::{Dispatcher, Event};
use laravel::model::{AnyRelation, Created, Inverse, ManyToMany, Model, Relation};
use serde_json::{Map, Value};

use super::approval::parse_key;
use super::pivot_attributes::{PivotLink, link_values};
use super::resource_action::{ActionRecord, page_key};
use super::{Action, ActionFailed, CreateAction, ResourceAbility};
use crate::forms::CallbackFuture;
use crate::models::{PivotKeys, foreign_key};
use crate::panel::CurrentPanel;
use crate::persistence::model::uses_model_connection;
use crate::resources::{
    PanelRegistration, RecordCheck, Resource, attribute_value, names_tool_parents, verified_parent,
};
use crate::subject::Instance;
use crate::{Context, Subject};

type Bind<M> = dyn Fn(&Context, Option<&str>) -> laravel::Result<Parent<M>> + Send + Sync;
type Resolve<M> = dyn Fn(&dyn Any, bool) -> CallbackFuture<Membership<M>> + Send + Sync;
type Attach<M> =
    Box<dyn FnOnce(<M as Model>::Key, Map<String, Value>) -> CallbackFuture<()> + Send + Sync>;

pub(crate) struct ParentRelationship<M: Model>(Box<Bind<M>>);

impl<M: Model> ParentRelationship<M> {
    pub(super) fn bind(&self, context: &Context, key: Option<&str>) -> laravel::Result<Parent<M>> {
        (self.0)(context, key)
    }

    fn validate<P: Model>(native: &'static dyn AnyRelation<P, M>) {
        assert!(
            P::META.connection == M::META.connection
                && !native.holds_one()
                && !matches!(native.inverse(), Some(Inverse::MorphTo(_)))
                && native
                    .join_table()
                    .is_none_or(|table| table.morph.is_none()),
            "the [{}] relationship on [{}] must be a has-many or many-to-many relationship to [{}]",
            native.name().rsplit("::").next().unwrap_or_default(),
            P::META.table,
            M::META.name
        );
    }

    pub(super) fn standalone<P: Model, Kind>(
        relation: impl Relation<P, Related = M>,
        owner: ActionRecord<P, Kind>,
    ) -> Self {
        let native = relation.__relation();
        Self::validate(native);
        let owner = owner.0;
        let subject = Subject::of::<P>().resolve_using(move |context| {
            let owner = owner.clone();
            async move { owner.resolve(&context).await }
        });
        Self(Box::new(move |context, key| {
            if key.is_some() {
                return Err(laravel::abort(404));
            }
            let context = context.clone();
            let subject = subject.clone();
            let resolve = Arc::new(
                move |_: &dyn Any, lock: bool| -> CallbackFuture<Membership<M>> {
                    let context = context.clone();
                    let subject = subject.clone();
                    Box::pin(async move {
                        let bound = subject.context(&context, native.name()).await?;
                        let owner = bound.subject::<P>()?.or_abort(404)?;
                        if !uses_model_connection(owner.as_ref()) {
                            return Err(laravel::abort(404));
                        }
                        let query = context.new_query::<P>()?;
                        let query = if lock { query.lock_for_update() } else { query };
                        let parent = query
                            .find(P::META.key.get(&owner).clone())
                            .await?
                            .or_abort(404)?;
                        Membership::new(&context, native, parent, lock)
                    })
                },
            );
            Ok(Parent {
                identity: String::new(),
                resolve,
            })
        }))
    }

    /// The registration resolves the parent resource the panel registered, which can receive its
    /// pages, slug and policies after the child actions are built.
    pub(crate) fn new<P: Model, A: Authenticatable>(
        relation: impl Relation<P, Related = M>,
        registration: PanelRegistration<P, A>,
    ) -> Self {
        let native = relation.__relation();
        Self::validate(native);
        Self::for_registration(native, registration)
    }

    pub(crate) fn for_resource<P: Model, A: Authenticatable>(
        native: &'static dyn AnyRelation<P, M>,
        resource: &Resource<P, A>,
    ) -> Self {
        Self::for_registration(native, Arc::clone(&resource.registration))
    }

    fn for_registration<P: Model, A: Authenticatable>(
        native: &'static dyn AnyRelation<P, M>,
        registration: PanelRegistration<P, A>,
    ) -> Self {
        Self(Box::new(move |context, key| {
            // A manager may list other to-many relations without placing write actions.
            Self::validate(native);
            let resource = registration
                .get()
                .and_then(|(owner, _)| owner.upgrade())
                .or_abort(404)?;
            registered(&resource)?;
            // The nested route, or the parent's own record page, names the verified parent. An
            // agent tool call names its own parent instead of the page it runs on.
            let key = match key {
                Some(key) => parse_key::<P>(key)?,
                None => page_key(&resource, context)
                    .filter(|_| !names_tool_parents())
                    .or_else(|| {
                        let parent = verified_parent(&resource.identity)?;
                        Some(P::META.key.get(parent.downcast_ref::<P>()?).clone())
                    })
                    .or_abort(404)?,
            };
            let identity =
                serde_json::to_string(&(&resource.slug, type_name::<P>(), native.name(), &key))?;
            let context = context.clone();
            let resolve = Arc::new(
                move |access: &dyn Any, lock: bool| -> CallbackFuture<Membership<M>> {
                    let resource = Arc::clone(&resource);
                    let key = key.clone();
                    let context = context.clone();
                    let standalone = access.is::<Context>();
                    let access = access.downcast_ref::<A>().cloned();
                    Box::pin(async move {
                        // A standalone child form authenticates through `Context`, but the
                        // page owner still needs its resource's typed caller and policies.
                        let access = if standalone {
                            context.request().user::<A>().await?.or_abort(403)?
                        } else {
                            access.or_abort(403)?
                        };
                        resource.authorize_view_any(&access).await?;
                        let query = resource.scoped(&access, Some(&key))?;
                        let query = if lock { query.lock_for_update() } else { query };
                        let parent = query.find(key).await?.or_abort(404)?;
                        if !uses_model_connection(&parent) {
                            return Err(laravel::abort(404));
                        }
                        resource.authorize_view(&access, &parent).await?;
                        Membership::new(&context, native, parent, lock)
                    })
                },
            );
            Ok(Parent { identity, resolve })
        }))
    }
}

impl Action {
    /// Whether the action runs under a parent record, from its own binding or its resource's.
    pub(crate) fn has_parent<M: Model>(&self, child: &Resource<M, impl Sized>) -> bool {
        self.parent_relationship.is_some() || self.registered_parent(child).is_some()
    }

    pub(super) fn registered_parent<'a, M: Model>(
        &self,
        child: &'a Resource<M, impl Sized>,
    ) -> Option<&'a ParentRelationship<M>> {
        match self.resource_ability()? {
            ResourceAbility::Create
            | ResourceAbility::Edit
            | ResourceAbility::Delete
            | ResourceAbility::Replicate => child.action_parent(),
            ResourceAbility::View | ResourceAbility::Relationship { .. } => None,
        }
    }

    pub(super) fn direct_parent<M: Model, A>(
        &self,
        child: &Resource<M, A>,
        key: Option<&str>,
    ) -> laravel::Result<Option<Parent<M>>> {
        if self.registered_parent(child).is_none() {
            return self.parent(child, &Context::current(), key);
        }
        registered(child)?;
        self.parent(child, &Context::current(), Some(key.or_abort(404)?))
    }

    pub(super) async fn page_parent<M: Model>(
        &self,
        resource: Option<&Resource<M, impl Sized>>,
        context: &Context,
        access: &impl Any,
        child: Option<&M>,
    ) -> laravel::Result<Option<Instance>> {
        let parent = self.resolve_parent(resource, context, None)?;
        if let Some(parent) = &parent {
            let membership = (parent.resolve)(access, false).await?;
            if let Some(child) = child {
                membership.check(child).await?;
            }
            return Ok(Some(membership.owner));
        }
        Ok(None)
    }

    pub(crate) fn parent<M: Model>(
        &self,
        child: &Resource<M, impl Sized>,
        context: &Context,
        key: Option<&str>,
    ) -> laravel::Result<Option<Parent<M>>> {
        self.resolve_parent(Some(child), context, key)
    }

    pub(super) fn resolve_parent<M: Model>(
        &self,
        child: Option<&Resource<M, impl Sized>>,
        context: &Context,
        key: Option<&str>,
    ) -> laravel::Result<Option<Parent<M>>> {
        let registered = child.and_then(|child| self.registered_parent(child));
        let relationship = if let Some(binding) = &self.parent_relationship {
            if registered.is_some() {
                return Err(laravel::abort(404));
            }
            binding
                .downcast_ref::<ParentRelationship<M>>()
                .or_abort(404)?
        } else if let Some(relationship) = registered {
            relationship
        } else if key.is_some() {
            return Err(laravel::abort(404));
        } else {
            return Ok(None);
        };
        relationship.bind(context, key).map(Some)
    }
}

fn registered<M: Model, A>(resource: &Resource<M, A>) -> laravel::Result<()> {
    if resource.registration.get().is_none()
        || CurrentPanel::settings().is_some_and(|panel| {
            !panel
                .resources
                .iter()
                .any(|entry| ptr::addr_eq(Arc::as_ptr(&entry.definition), resource))
        })
    {
        return Err(laravel::abort(404));
    }
    Ok(())
}

#[derive(Clone)]
pub(crate) struct Parent<M: Model> {
    pub(super) identity: String,
    pub(crate) resolve: Arc<Resolve<M>>,
}

impl<M: Model> Parent<M> {
    pub(crate) async fn lock_for_save<A: 'static>(
        &self,
        records: &super::ActionRecords<'_, M, A>,
        record: Option<M>,
        operation: crate::persistence::Operation,
    ) -> laravel::Result<Membership<M>> {
        let access = records.access;
        let membership = (self.resolve)(access, true).await?;
        if let Some(record) = record {
            let key = M::META.key.get(&record);
            let fresh = records
                .scoped(key)?
                .lock_for_update()
                .find(key.clone())
                .await?
                .or_abort(404)?;
            membership.check(&record).await?;
            if operation == crate::persistence::Operation::Update
                && let Some(resource) = records.resource
            {
                resource.authorize_view_any(access).await?;
                resource.authorize_view(access, &fresh).await?;
                resource.authorize_edit(access, &fresh).await?;
            }
        }
        Ok(membership)
    }
}

pub(super) struct VerifiedParent(pub(super) Instance);

impl Context {
    pub(super) fn for_action_record<M: Model>(
        &self,
        owner: Option<VerifiedParent>,
        record: M,
    ) -> Self {
        match owner {
            Some(VerifiedParent(owner)) => self.for_action_parent(owner).for_record(Some(record)),
            None => self.for_record(Some(record)),
        }
    }
}

impl<M: Model, A: 'static> Resource<M, A> {
    pub(super) async fn with_bound_record<R>(
        &self,
        access: &A,
        key: M::Key,
        action: &Action,
        parent: Option<Parent<M>>,
        identifier: Option<&str>,
        run: impl AsyncFnOnce(M, Option<VerifiedParent>) -> laravel::Result<R>,
    ) -> laravel::Result<R> {
        let Some(parent) = parent else {
            return self
                .with_action_record(access, key, action, identifier, async |model| {
                    run(model, None).await
                })
                .await;
        };
        // A stale identifier must not reveal that a child exists outside this relationship.
        self.action_transaction(access, key, RecordCheck::LOCK_ONLY, None, async |model| {
            let membership = (parent.resolve)(access, true).await?;
            membership.check(&model).await?;
            if action.requires_read_identifier || identifier.is_some() {
                self.check_read_identifier(access, &model, identifier)?;
            }
            run(model, Some(VerifiedParent(membership.owner))).await
        })
        .await
    }
}

pub(crate) struct Membership<M: Model> {
    pub(crate) owner: Instance,
    pub(crate) query: Builder<M>,
    pub(crate) foreign: Option<(String, Value)>,
    pub(crate) attach: Option<Attach<M>>,
    /// The link to the owner of a many-to-many relationship.
    pub(crate) pivot: Option<PivotLink<M>>,
    lock: bool,
}

impl<M: Model> Membership<M> {
    fn new<P: Model>(
        context: &Context,
        native: &'static dyn AnyRelation<P, M>,
        parent: P,
        lock: bool,
    ) -> laravel::Result<Self> {
        #[expect(
            clippy::disallowed_methods,
            reason = "membership of a scoped owner intersected with the scoped child key before reading"
        )]
        let query = native.query(&parent);
        let pivot = native
            .join_table()
            .is_some()
            .then(|| PivotLink::new(native, &parent));
        let owner = Arc::new(parent);
        let (foreign, attach) = if let Some(link) = pivot.clone() {
            let parent = Arc::clone(&owner);
            let attach: Attach<M> = Box::new(move |key, values| {
                Box::pin(async move {
                    let relationship = ManyToMany::<P, M>::__new(native, &parent);
                    if values.is_empty() {
                        relationship.attach_missing(PivotKeys(&[key])).await?;
                    } else if link.exists(key.clone()).await? {
                        // An inverse field or `using()` callback may already have created the link.
                        link.update(key, None, &values).await?;
                    } else {
                        relationship
                            .attach((PivotKeys(&[key]), link_values(&values)?))
                            .await?;
                    }
                    Ok(())
                })
            });
            (None, Some(attach))
        } else {
            // A through relation would constrain a column on an intermediate table.
            let (column, value) = foreign_key(&query)?;
            (
                Some((column.to_owned(), attribute_value(value.clone())?)),
                None,
            )
        };
        Ok(Self {
            owner,
            query: context.scope_query(query)?,
            foreign,
            attach,
            pivot,
            lock,
        })
    }

    pub(crate) async fn check(&self, record: &M) -> laravel::Result<()> {
        if !uses_model_connection(record) {
            return Err(laravel::abort(404));
        }
        let query = self
            .query
            .clone()
            .filter(M::META.key.expr().eq(M::META.key.get(record).clone()));
        let query = if self.lock {
            query.lock_for_update()
        } else {
            query
        };
        query.first().await?.or_abort(404)?;
        Ok(())
    }

    // A custom create can normally return an existing record. Never let that bypass attach access.
    pub(crate) async fn created(insert: CallbackFuture<M>) -> laravel::Result<M> {
        CREATED
            .scope(RefCell::default(), async move {
                let record = insert.await?;
                if !CREATED.with(|created| {
                    created.borrow().iter().any(|model| {
                        model
                            .downcast_ref::<M>()
                            .is_some_and(|new| laravel::model::__is(new, &record))
                    })
                }) {
                    return Err(ActionFailed.into());
                }
                Ok(record)
            })
            .await
    }
}

tokio::task_local! {
    static CREATED: RefCell<Vec<Box<dyn Any + Send>>>;
}

impl<M: Model> CreateAction<M> {
    /// Call once in `with_events()` when a standalone related `using()` callback inserts this model.
    /// Registered related create actions install this listener automatically.
    pub fn observe_creates(events: &mut Dispatcher) {
        events.listen_at_dispatch(|event: Event<Created<M>>| async move {
            let _ = CREATED
                .try_with(|created| created.borrow_mut().push(Box::new(event.model.clone())));
            Ok(())
        });
    }
}

macro_rules! parent_methods {
    () => {
        /// Restricts this action to children of a saved owner or request-time owner resolver.
        ///
        /// # Panics
        /// Panics for singular or polymorphic relationships or different model connections.
        #[must_use]
        pub fn relationship<P: Model, Kind>(
            mut self,
            relation: impl laravel::model::Relation<P, Related = M>,
            owner: impl Into<super::ActionRecord<P, Kind>>,
        ) -> Self {
            let relationship =
                super::parent_relationship::ParentRelationship::standalone(relation, owner.into());
            Arc::make_mut(&mut self.action).parent_relationship = Some(Arc::new(relationship));
            self.parent_key = None;
            self
        }

        /// Removes the relationship from this definition before registration.
        #[must_use]
        pub fn without_relationship(mut self) -> Self {
            Arc::make_mut(&mut self.action).parent_relationship = None;
            self.parent_key = None;
            self
        }

        /// Binds the parent key for a direct call without changing the registered definition.
        #[must_use]
        pub fn for_parent(&self, key: impl ToString) -> Self
        where
            Self: Clone,
        {
            let mut bound = self.clone();
            bound.parent_key = Some(key.to_string());
            bound
        }
    };
}

pub(super) use parent_methods;
