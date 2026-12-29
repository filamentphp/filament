use std::any::TypeId;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::model::Model;

use super::approval::ApprovalBinding;
use super::handle::RecordBinding;
use super::view_action::ViewForm;
use super::{Action, HandlerKind, ResourceAbility};
use crate::context::ActionStop;
use crate::forms::BoxFuture;
use crate::props::Prop;
use crate::resources::Resource;
use crate::schemas::{CustomComponent, Method, Modal};
use crate::{Context, Subject};

type Policy<M, A> = for<'a> fn(&'a Resource<M, A>, &'a A, Option<&'a M>) -> BoxFuture<'a, Access>;

#[derive(Clone, Debug)]
pub(super) struct Prebuilt {
    pub(super) resource: Arc<()>,
    authorized: Prop<Access>,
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
    // The resource is still being built when a placement goes into one of its pages.
    // Resolve the exact registered instance, not another resource for the same model.
    pub(super) fn resolver<M: Model, A: Authenticatable>(
        definition: &Arc<Action>,
        resource: &Resource<M, A>,
    ) -> impl Fn(&Context) -> laravel::Result<Arc<Resource<M, A>>> + Clone + use<M, A> {
        let identity = Arc::clone(&resource.identity);
        let registered = Arc::clone(definition);
        move |context: &Context| {
            let owner = context.resource_by_identity::<M, A>(&identity)?;
            owner
                .actions
                .contains(&registered)
                .then_some(owner)
                .or_abort(404)
        }
    }

    async fn resolve_subject<M: Model, A: Authenticatable>(
        owner: &Resource<M, A>,
        context: &Context,
        refresh_subject: bool,
    ) -> laravel::Result<Option<M>> {
        let key = if refresh_subject && context.subject_type().is_some() {
            if context.subject_type() != Some(TypeId::of::<M>()) {
                return Ok(None);
            }
            context
                .subject::<M>()?
                .map(|model| M::META.key.get(&model).clone())
        } else {
            page_key(owner, context)
        };
        let Some(key) = key else {
            return Ok(None);
        };
        let Some(user) = context.request().user::<A>().await? else {
            return Ok(None);
        };
        if !owner.can_view_any(&user).await? {
            return Ok(None);
        }
        let fresh = owner.scoped(&user, Some(&key))?.find(key).await?;
        if context.entry_scope.record_actions
            && let Some(previous) = context.subject::<M>()?
            && let Some(record) = &fresh
            && previous.__connection().name() != record.__connection().name()
        {
            return Ok(None);
        }
        Ok(fresh)
    }

    pub(super) fn bind<M: Model, A: Authenticatable>(
        definition: &Arc<Action>,
        resource: &Resource<M, A>,
        method: impl Into<Option<Method>>,
        policy: Policy<M, A>,
        failure: &'static str,
    ) -> laravel::Result<(Action, Self)> {
        resource.actions.require(definition)?;
        let resolve = Self::resolver(definition, resource);
        let method = method.into();
        let locked = definition.requires_record_lock;
        let existing = locked || method.is_none();
        let refresh_subject = method.is_none()
            || definition.is_edit()
            || matches!(
                definition.handler_kind,
                Some(
                    HandlerKind::BuiltIn(_, ResourceAbility::Relationship)
                        | HandlerKind::Using(ResourceAbility::Relationship)
                )
            );
        let mut action = match method {
            Some(method) => definition.bind(method, |_| true),
            None => definition.registered_placement(),
        };
        // Prebuilt API receipts don't change how a page or modal submits its form.
        action.retryable = false;
        // The lock binding runs the approved write, so only a locked action can require approval.
        if let Some(required) = definition.approval::<A, M>()? {
            if !locked {
                return Err(laravel::Error::msg(
                    "approvals require a resource action with a record lock",
                ));
            }
            let binding = ApprovalBinding::new(Arc::clone(definition), resolve.clone(), required);
            action = action.with_approvals(binding);
        }
        let subject = existing.then(|| {
            let source = resolve.clone();
            Subject::of::<M>()
                .for_resource(&resource.identity)
                .optional_resolve_using(move |context| {
                    let owner = source(&context);
                    async move {
                        Self::resolve_subject(owner?.as_ref(), &context, refresh_subject).await
                    }
                })
        });
        let source = resolve.clone();
        let authorized = Prop::from(move |context: Context| {
            let owner = source(&context);
            async move {
                let owner = owner?;
                let Some(user) = context.request().user::<A>().await? else {
                    return Ok(Access::deny_with_status(401));
                };
                let access = owner.view_any_authorization_response(&user).await?;
                if !access.allowed() {
                    return Ok(access);
                }
                let record = if existing {
                    if context.subject_type() != Some(TypeId::of::<M>()) {
                        return Ok(Access::deny_with_status(404));
                    }
                    let Some(record) = context.subject::<M>()? else {
                        // Let a repeated submit reach the missing-record outcome, never the handler.
                        return Ok(Access::from(
                            !refresh_subject
                                && context.request().method() == "POST"
                                && page_key(&owner, &context).is_some(),
                        ));
                    };
                    Some(record)
                } else {
                    None
                };
                policy(&owner, &user, record.as_deref()).await
            }
        });
        if locked {
            // An approved run checks the policy before it counts as started.
            let binding =
                RecordBinding::new(Arc::clone(definition), resolve, Some(authorized.clone()));
            action.record = Some(binding);
        }
        let defaults = Self {
            resource: Arc::clone(&resource.identity),
            authorized,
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

    pub(super) fn configure(
        &self,
        component: &mut CustomComponent,
        confirmation: Option<&Prop<bool>>,
    ) {
        let authorized = self.authorized.clone();
        let additional = component.authorized.take();
        component.authorized = Some(Arc::new(Prop::from(move |context: Context| {
            let authorized = authorized.clone();
            let additional = additional.clone();
            async move {
                if !authorized.resolve(&context).await?.allowed() {
                    return Ok(false);
                }
                match additional {
                    Some(condition) => condition.resolve(&context).await,
                    None => Ok(true),
                }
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
                authorized.resolve(&context).await?.authorize()?;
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
                        laravel::report(error);
                        Err(ActionStop::Failure(crate::localization::get(failure)).into())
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
