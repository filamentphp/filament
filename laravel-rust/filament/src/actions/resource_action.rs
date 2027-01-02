use std::any::{Any, TypeId};
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::db::Builder;
use laravel::model::Model;
use serde::Serialize;

use super::handle::RecordBinding;
use super::receipts::BoundReceipts;
use super::relationship_action::{RelationshipAction, RelationshipPlacement};
use super::save_record::ActionForm;
use super::view_action::ViewForm;
use super::{
    Action, ActionFailed, ActionGroupItem, CreateAction, DeleteAction, EditAction, ReplicateAction,
    ResourceAbility, ViewAction,
};
use crate::context::ActionStop;
use crate::forms::{BoxFuture, Form};
use crate::props::Prop;
use crate::resources::{Record, Resource, ResourceRecord};
use crate::schemas::{Component, CustomComponent, Method, Modal};
use crate::subject::Instance;
use crate::{Context, Subject};

type Policy<M, A> = for<'a> fn(&'a Resource<M, A>, &'a A, Option<&'a M>) -> BoxFuture<'a, Access>;
type FilePlacement = Box<dyn Fn(Action, Option<&dyn Any>) -> laravel::Result<Action> + Send + Sync>;

/// A saved model or a request-time resolver for one.
pub struct ActionRecord<M: Model, Kind>(pub(super) Prop<M>, PhantomData<fn() -> Kind>);

impl<M: Model, Kind> fmt::Debug for ActionRecord<M, Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("ActionRecord(..)")
    }
}

impl<M: Model> From<M> for ActionRecord<M, ()> {
    fn from(record: M) -> Self {
        Self(Prop::fixed(record), PhantomData)
    }
}

impl<M: Model, F, Fut> From<F> for ActionRecord<M, (F, Fut)>
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<M>> + Send + 'static,
{
    fn from(resolve: F) -> Self {
        Self(Prop::from(resolve), PhantomData)
    }
}

#[derive(Clone, Debug, Default)]
pub(super) enum Source {
    #[default]
    Registered,
    Resource,
    Standalone(Option<Instance>),
}

#[derive(Clone, Copy, Debug)]
pub(super) struct Standalone {
    model: TypeId,
    pub(super) place: fn(Action, Option<Instance>) -> laravel::Result<Action>,
}

impl Standalone {
    pub(super) fn form<M: Model + Serialize>() -> Self {
        Self {
            model: TypeId::of::<M>(),
            place: Action::standalone::<M>,
        }
    }

    pub(super) fn matches<M: Model>(self) -> bool {
        self.model == TypeId::of::<M>()
    }
}

#[derive(Clone, Debug)]
pub(super) struct Inline {
    pub(super) definition: Instance,
    pub(super) standalone: Option<Standalone>,
}

macro_rules! inline_action {
    ([$($generic:tt)*] $ty:ty, $standalone:expr) => {
        impl<$($generic)*> From<$ty> for Action {
            fn from(definition: $ty) -> Self {
                let mut action = (*definition.action).clone();
                action.inline = Some(Inline {
                    standalone: ($standalone)(&definition),
                    definition: Arc::new(definition),
                });
                action
            }
        }

        inline_action!(@components [$($generic)*] $ty);
    };
    (@components [$($generic:tt)*] $ty:ty) => {
        impl<$($generic)*> From<$ty> for ActionGroupItem {
            fn from(definition: $ty) -> Self {
                Action::from(definition).into()
            }
        }

        impl<$($generic)*> From<$ty> for Component {
            fn from(definition: $ty) -> Self {
                Action::from(definition).into()
            }
        }
    };
}

inline_action!([M: Model + Serialize] CreateAction<M>, |_| Some(Standalone::form::<M>()));
inline_action!([M: Model + Serialize] EditAction<M>, |_| Some(Standalone::form::<M>()));
inline_action!([M: Model + Serialize] ReplicateAction<M>, |_| Some(Standalone::form::<M>()));
inline_action!([] ViewAction, |view: &ViewAction| view.standalone);
inline_action!([M: Model, A: Authenticatable] DeleteAction<M, A>, |_| Some(Standalone {
    model: TypeId::of::<M>(),
    place: Action::standalone_delete::<M, A>,
}));
inline_action!([] CreateAction<Record<String>>, |_| None);
inline_action!([] EditAction<Record<String>>, |_| None);
inline_action!([] DeleteAction<Record<String>, Context>, |_| None);
inline_action!(@components [M: Model + Serialize, N: Model, const LINK: bool, const PIVOT: bool] RelationshipAction<M, N, LINK, PIVOT>);

impl<M: Model + Serialize, N: Model, const LINK: bool, const PIVOT: bool>
    From<RelationshipAction<M, N, LINK, PIVOT>> for Action
{
    fn from(definition: RelationshipAction<M, N, LINK, PIVOT>) -> Self {
        let (mut action, placement) = definition.into_inline();
        action.inline = Some(Inline {
            standalone: Some(Standalone::form::<M>()),
            definition: Arc::new(placement),
        });
        action
    }
}

impl Action {
    pub(super) fn inline_file<M: Model + Serialize, User: Authenticatable>(
        mut self,
        place: impl Fn(Action, Option<&Resource<M, User>>) -> laravel::Result<Action>
        + Send
        + Sync
        + 'static,
    ) -> Self {
        let bind: FilePlacement = Box::new(move |action, resource| {
            let resource = resource
                .map(|owner| owner.downcast_ref::<Resource<M, User>>().or_abort(404))
                .transpose()?;
            if resource.is_some_and(|owner| owner.actions.definition(action.name()).is_some()) {
                return Err(laravel::Error::msg(
                    "an inline file action cannot replace a registered action",
                ));
            }
            place(action, resource)
        });
        self.inline = Some(Inline {
            standalone: Some(Standalone::form::<M>()),
            definition: Arc::new(bind),
        });
        self
    }

    pub(super) fn standalone<M: Model + Serialize>(
        mut self,
        query: Option<Instance>,
    ) -> laravel::Result<Self> {
        self.source = Source::Standalone(query);
        self.place_form::<M, Context>(None)
    }

    fn standalone_delete<M: Model, A: Authenticatable>(
        mut self,
        query: Option<Instance>,
    ) -> laravel::Result<Self> {
        self.source = Source::Standalone(query);
        self.place_delete::<M, A>(None)
    }

    pub(super) fn on_resource<M: Model + Serialize, A: Authenticatable>(
        mut self,
        resource: &Resource<M, A>,
    ) -> laravel::Result<Self> {
        self.source = Source::Resource;
        match self.resource_ability() {
            Some(ResourceAbility::Delete) => self.place_delete(Some(resource)),
            _ => self.place_form(Some(resource)),
        }
    }

    fn place_delete<M: Model, A: Authenticatable>(
        mut self,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Self> {
        let inline = self.inline.take().expect("inline action");
        let mut delete = inline
            .definition
            .downcast_ref::<DeleteAction<M, A>>()
            .or_abort(404)?
            .clone();
        delete.action = Arc::new(self);
        delete.place(resource)
    }

    fn place_form<M: Model + Serialize, A: ActionAccess>(
        mut self,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Self> {
        let inline = self.inline.take().expect("inline action");
        if let Some(create) = inline.definition.downcast_ref::<CreateAction<M>>() {
            let mut create = create.clone();
            create.action = Arc::new(self);
            return create.place(resource);
        }
        if let Some(edit) = inline.definition.downcast_ref::<EditAction<M>>() {
            let mut edit = edit.clone();
            edit.action = Arc::new(self);
            return edit.place(resource);
        }
        if let Some(replicate) = inline.definition.downcast_ref::<ReplicateAction<M>>() {
            let mut replicate = replicate.clone();
            replicate.action = Arc::new(self);
            return replicate.place(resource);
        }
        if let Some(relationship) = inline.definition.downcast_ref::<RelationshipPlacement<M>>() {
            return relationship.place(&Arc::new(self), resource);
        }
        if let Some(file) = inline.definition.downcast_ref::<FilePlacement>() {
            return file(self, resource.map(|resource| resource as &dyn Any));
        }
        let mut view = inline
            .definition
            .downcast_ref::<ViewAction>()
            .or_abort(404)?
            .clone();
        view.action = Arc::new(self);
        view.place(resource)
    }

    pub(super) fn check_registration<M: ResourceRecord, A>(
        self: &Arc<Self>,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<()> {
        if matches!(self.source, Source::Registered)
            || self.approval.is_some()
            || self.retryable
            || self.result_guard.is_some()
            || self.api.is_some()
        {
            resource
                .ok_or_else(|| laravel::Error::msg("this action requires registration"))?
                .actions
                .require(self)?;
        }
        Ok(())
    }

    pub(super) fn with_record<M: Model, Kind>(
        self,
        record: impl Into<ActionRecord<M, Kind>>,
    ) -> Self {
        let record = record.into().0;
        self.subject(Subject::of::<M>().resolve_using(move |context| {
            let record = record.clone();
            async move { record.resolve(&context).await }
        }))
    }

    pub(super) async fn record_key<M: Model>(&self, context: &Context) -> laravel::Result<M::Key> {
        let subject = self.record_subject().or_abort(404)?;
        let bound = subject.context(context, self.name()).await?;
        let record = bound.subject::<M>()?.or_abort(404)?;
        if !crate::persistence::model::uses_model_connection(record.as_ref()) {
            return Err(laravel::abort(404));
        }
        Ok(M::META.key.get(&record).clone())
    }

    pub(super) async fn scoped<M: Model, A: 'static>(
        &self,
        context: &Context,
        owner: Option<&Resource<M, A>>,
        user: &A,
        key: &M::Key,
    ) -> laravel::Result<Builder<M>> {
        if let Source::Standalone(Some(query)) = &self.source {
            let query = query.downcast_ref::<Prop<Builder<M>>>().or_abort(404)?;
            return context.scope_query(query.resolve(context).await?);
        }
        super::ActionRecords {
            resource: owner,
            context,
            access: user,
        }
        .scoped(key)
    }
}

// A query table has no resource user type. Check the request's actual guard, and
// leave the typed user available to application policies through the context.
pub(crate) trait ActionAccess: Clone + Send + Sync + 'static {
    fn caller(context: &Context) -> BoxFuture<'_, Option<Self>>;

    /// Makes a registered create dialog and its form claim and read receipts.
    fn retryable_create<M: Model + Serialize>(
        action: Action,
        form: &mut Form,
        identity: Arc<()>,
        definition: &Arc<Action>,
    ) -> laravel::Result<Action>;
}

impl<A: Authenticatable> ActionAccess for A {
    fn caller(context: &Context) -> BoxFuture<'_, Option<Self>> {
        Box::pin(context.request().user::<A>())
    }

    fn retryable_create<M: Model + Serialize>(
        mut action: Action,
        form: &mut Form,
        identity: Arc<()>,
        definition: &Arc<Action>,
    ) -> laravel::Result<Action> {
        ActionForm::claim_create::<M, A>(form, Arc::clone(&identity), Arc::clone(definition));
        action.retryable = true;
        Ok(action.with_receipts(BoundReceipts::for_create::<A, M>(
            identity,
            Arc::clone(definition),
        )))
    }
}

impl ActionAccess for Context {
    fn caller(context: &Context) -> BoxFuture<'_, Option<Self>> {
        Box::pin(async move {
            Ok(context
                .request()
                .authenticated()
                .await?
                .then(|| context.clone()))
        })
    }

    fn retryable_create<M: Model + Serialize>(
        _: Action,
        _: &mut Form,
        _: Arc<()>,
        _: &Arc<Action>,
    ) -> laravel::Result<Action> {
        Err(laravel::Error::msg(
            "retryable create actions require a registered resource",
        ))
    }
}

#[derive(Clone, Debug)]
pub(super) struct Prebuilt {
    pub(super) resource: Arc<()>,
    authorized: Prop<(Access, Option<Instance>)>,
    model: TypeId,
    subject: Option<Subject>,
    refresh_subject: bool,
    pub(super) view: Option<ViewForm>,
    pub(super) form_subject: Option<Subject>,
    pub(super) modal: Option<Modal>,
    pub(super) heading: Option<Prop<String>>,
    pub(super) primary_submit_for_gray_trigger: bool,
    pub(super) redirect: Option<Prop<Option<String>>>,
    failure: &'static str,
}

impl Prebuilt {
    pub(super) fn form_resolver<M: Model, A: 'static>(
        definition: &Arc<Action>,
        resource: Option<&Resource<M, A>>,
    ) -> impl Fn(&Context) -> laravel::Result<Option<Arc<Resource<M, A>>>> + Clone + use<M, A> {
        let resolve = resource.map(|resource| Self::resolver(definition, resource));
        move |context| resolve.as_ref().map(|resolve| resolve(context)).transpose()
    }

    // The resource is still being built when a placement goes into one of its pages.
    // Resolve the exact registered instance, not another resource for the same model.
    pub(super) fn resolver<M: Model, A: 'static>(
        definition: &Arc<Action>,
        resource: &Resource<M, A>,
    ) -> impl Fn(&Context) -> laravel::Result<Arc<Resource<M, A>>> + Clone + use<M, A> {
        let identity = Arc::clone(&resource.identity);
        let related = definition.registered_parent(resource).is_some();
        let registered = Arc::clone(definition);
        move |context: &Context| {
            let owner = context.resource_by_identity::<M, A>(&identity)?;
            // A form built before the parent was added has no relationship persistence mapping.
            if related != registered.registered_parent(&owner).is_some()
                || (matches!(registered.source, Source::Registered)
                    && !owner.actions.contains(&registered))
            {
                return Err(laravel::abort(404));
            }
            Ok(owner)
        }
    }

    async fn resolve_subject<M: Model, A: ActionAccess>(
        definition: &Action,
        owner: Option<&Resource<M, A>>,
        context: &Context,
        refresh_subject: bool,
        related: bool,
    ) -> laravel::Result<Option<M>> {
        if related
            && !context.entry_scope.record_actions
            && let (Some(page), Some(subject)) = (&context.page_record, context.subject_instance())
            && Arc::ptr_eq(page, &subject)
        {
            return Ok(None);
        }
        let key = if refresh_subject && context.subject_type().is_some() {
            if context.subject_type() != Some(TypeId::of::<M>()) {
                return Ok(None);
            }
            context
                .subject::<M>()?
                .map(|model| M::META.key.get(&model).clone())
        } else if related {
            None
        } else {
            owner.and_then(|owner| page_key(owner, context))
        };
        let Some(key) = key else {
            return Ok(None);
        };
        let Some(user) = A::caller(context).await? else {
            return Ok(None);
        };
        if let Some(owner) = owner
            && !owner.can_view_any(&user).await?
        {
            return Ok(None);
        }
        let fresh = definition
            .scoped(context, owner, &user, &key)
            .await?
            .find(key)
            .await?;
        if (related || context.entry_scope.record_actions)
            && let Some(previous) = context.subject::<M>()?
            && let Some(record) = &fresh
            && previous.__connection().name() != record.__connection().name()
        {
            return Ok(None);
        }
        Ok(fresh)
    }

    pub(super) fn bind_locked<M: Model, A: ActionAccess>(
        definition: &Arc<Action>,
        resource: Option<&Resource<M, A>>,
        method: Method,
        policy: Policy<M, A>,
        failure: &'static str,
    ) -> laravel::Result<(Action, Self)> {
        let (mut action, defaults) =
            Self::bind_form(definition, resource, method, policy, failure)?;
        action.record = Some(RecordBinding::new(
            Arc::clone(definition),
            Self::form_resolver(definition, resource),
            Some(defaults.authorized.clone()),
        ));
        Ok((action, defaults))
    }

    pub(super) fn bind_form<M: Model, A: ActionAccess>(
        definition: &Arc<Action>,
        resource: Option<&Resource<M, A>>,
        method: impl Into<Option<Method>>,
        policy: Policy<M, A>,
        failure: &'static str,
    ) -> laravel::Result<(Action, Self)> {
        definition.check_registration(resource)?;
        let identity =
            resource.map_or_else(Arc::default, |resource| Arc::clone(&resource.identity));
        let resolve = Self::form_resolver(definition, resource);
        let method = method.into();
        let locked = definition.requires_record_lock;
        let existing = locked || method.is_none();
        let related = definition.parent_relationship.is_some()
            || resource.is_some_and(|owner| definition.registered_parent(owner).is_some());
        let refresh_subject = related
            || matches!(definition.source, Source::Standalone(_))
            || definition.record_subject().is_some()
            || method.is_none()
            || matches!(
                definition.resource_ability(),
                Some(
                    ResourceAbility::Edit
                        | ResourceAbility::Relationship { .. }
                        | ResourceAbility::Replicate
                )
            );
        let mut action = match method {
            Some(method) => definition.bind(method, |_| true),
            None => definition.registered_placement(),
        };
        // API receipts don't change how a page or modal submits its form. Only a retryable
        // create opts its dialog and create page form in.
        action.retryable = false;
        let subject = existing.then(|| {
            let source = resolve.clone();
            let definition = Arc::clone(definition);
            Subject::of::<M>()
                .for_resource(&identity)
                .optional_resolve_using(move |context| {
                    let owner = source(&context);
                    let definition = Arc::clone(&definition);
                    async move {
                        Self::resolve_subject(
                            &definition,
                            owner?.as_deref(),
                            &context,
                            refresh_subject,
                            related,
                        )
                        .await
                    }
                })
        });
        let source = resolve.clone();
        let registered = Arc::clone(definition);
        let authorized = Prop::from(move |context: Context| {
            let owner = source(&context);
            let registered = Arc::clone(&registered);
            async move {
                let owner = owner?;
                Self::form_authorization(
                    &registered,
                    owner.as_deref(),
                    &context,
                    policy,
                    existing,
                    refresh_subject,
                )
                .await
            }
        });
        let defaults = Self {
            resource: identity,
            authorized,
            model: TypeId::of::<M>(),
            subject,
            refresh_subject,
            view: None,
            form_subject: None,
            modal: None,
            heading: None,
            primary_submit_for_gray_trigger: false,
            redirect: None,
            failure,
        };
        Ok((action, defaults))
    }

    async fn form_authorization<M: Model, A: ActionAccess>(
        definition: &Action,
        owner: Option<&Resource<M, A>>,
        context: &Context,
        policy: Policy<M, A>,
        existing: bool,
        refresh_subject: bool,
    ) -> laravel::Result<(Access, Option<Instance>)> {
        let Some(user) = A::caller(context).await? else {
            return Ok((Access::deny_with_status(401), None));
        };
        if let Some(owner) = owner {
            let access = owner.view_any_authorization_response(&user).await?;
            if !access.allowed() {
                return Ok((access, None));
            }
        }
        let record = if existing {
            if context.subject_type() != Some(TypeId::of::<M>()) {
                return Ok((Access::deny_with_status(404), None));
            }
            let Some(record) = context.subject::<M>()? else {
                // Let a repeated submit reach the missing-record outcome, never the handler.
                let missing = !refresh_subject
                    && context.request().method() == "POST"
                    && owner.and_then(|owner| page_key(owner, context)).is_some();
                return Ok((Access::from(missing), None));
            };
            Some(record)
        } else {
            None
        };
        let parent = match definition
            .page_parent(owner, context, &user, record.as_deref())
            .await
        {
            Ok(parent) => parent,
            Err(error) if error.status().is_client_error() => {
                return Ok((Access::deny_as_not_found(), None));
            }
            Err(error) => return Err(error),
        };
        let access = match owner {
            Some(owner) => policy(owner, &user, record.as_deref()).await?,
            None => Access::from(true),
        };
        Ok((access, parent))
    }

    pub(super) fn configure(
        &self,
        component: &mut CustomComponent,
        confirmation: Option<&Prop<bool>>,
    ) {
        let authorized = self.authorized.clone();
        let additional = component.authorized.take();
        let model = self.model;
        let existing = self.subject.is_some();
        component.authorized = Some(Arc::new(Prop::from(move |context: Context| {
            let authorized = authorized.clone();
            let additional = additional.clone();
            async move {
                let (access, parent) = authorized.resolve(&context).await?;
                if !access.allowed() {
                    return Ok(false);
                }
                let Some(condition) = additional else {
                    return Ok(true);
                };
                let context = if let Some(parent) = parent {
                    let record = if existing {
                        context.subject_instance()
                    } else {
                        None
                    };
                    context
                        .for_action_parent(parent)
                        .for_instance(model, record)
                } else {
                    context
                };
                condition.resolve(&context).await
            }
        })));
        let node = component.action_node();
        if self.refresh_subject {
            node.scoped_subject.clone_from(&self.subject);
        } else {
            node.default_subject.clone_from(&self.subject);
        }
        if !component.surfaces.has_modal()
            && confirmation.is_some_and(|required| required.value() != Some(&false))
            && let Some(modal) = &self.modal
        {
            component.surfaces.set("modal".into(), Some(modal.clone()));
        }
    }

    // Recheck the mandatory policy on the locked subject before any placement hooks.
    pub(super) fn guard(&self, method: &mut Method) {
        let authorized = self.authorized.clone();
        let execute = Arc::clone(&method.function);
        method.function = Arc::new(move |context, arguments| {
            let authorized = authorized.clone();
            let execute = Arc::clone(&execute);
            Box::pin(async move {
                authorized.resolve(&context).await?.0.authorize()?;
                execute(context, arguments).await
            })
        });
    }

    // Translate errors only after the transaction has rolled back. UI feedback is a normal return.
    pub(super) fn report_failure(&self, method: &mut Method) {
        let execute = Arc::clone(&method.function);
        let failure = self.failure;
        method.function = Arc::new(move |context, arguments| {
            let result = execute(context, arguments);
            Box::pin(async move {
                match result.await {
                    Err(error)
                        if !error.status().is_client_error() && !error.is::<ActionStop>() =>
                    {
                        Err(ActionFailed::fail_write(error, failure))
                    }
                    result => result,
                }
            })
        });
    }
}

pub(super) fn page_key<M: Model, A>(
    resource: &Resource<M, A>,
    context: &Context,
) -> Option<M::Key> {
    if context.resource_slug()? != resource.slug {
        return None;
    }
    context.page_record_key::<M>().ok()
}
