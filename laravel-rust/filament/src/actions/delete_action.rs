use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Ability, Authenticatable};
use laravel::model::{self, Model};
use laravel::str::Str;
use serde::de::IgnoredAny;
use serde_json::Map;

use super::action::{HandlerKind, ResourceAbility};
use super::approval::{
    ApprovalBinding, ApprovalRequest, RequestApproval, Runner, approved, ensure_approved,
    erase_runner, find_on_record, parse_key, replace_runner, request_on_record, run_on_record,
    set_approval,
};
use super::handle::UiHandler;
use super::parent_relationship::{Parent, parent_methods};
use super::receipts::{Pending, ResultContext, ResultGuard};
use super::resource_action::{self, ActionRecord, Prebuilt, Source};
use super::{Action, ActionFailed, Approval, RegisteredAction};
use crate::forms::BoxFuture;
use crate::props::Prop;
use crate::resources::{Resource, ResourceRecord};
use crate::schemas::{Method, Modal};
use crate::{Color, Context, Heroicon};

pub(super) type Callback<M, A> = Arc<dyn Fn(&A, M) -> BoxFuture<'_, ()> + Send + Sync>;

const BUILT_IN: HandlerKind =
    HandlerKind::BuiltIn("filament::actions::DeleteAction", ResourceAbility::Delete);
const FAILURE: &str = "filament-actions::delete.single.failure";

/// Deletes a scoped record after checking the applicable policies.
pub struct DeleteAction<M: ResourceRecord, A> {
    pub(super) action: Arc<Action>,
    parent_key: Option<String>,
    pub(super) source: Option<Arc<crate::resources::DataSource>>,
    pub(super) before: Option<Callback<M, A>>,
    using: Option<Callback<M, A>>,
    pub(super) after: Option<Callback<M, A>>,
    // Rebuilds the approval's timeline runner when a hook changes.
    refresh_approval: Option<fn(&mut Self)>,
}

impl<M: ResourceRecord, A: 'static> DeleteAction<M, A> {
    /// Creates the `delete` action with a confirmation dialog.
    #[must_use]
    pub fn new() -> Self {
        let action = Action::new("delete")
            .label(Prop::translated("filament-actions::delete.single.label"))
            .color(Color::Danger)
            .icon(|context: Context| async move {
                Ok(if context.in_menu {
                    Heroicon::Trash.as_str().to_owned()
                } else {
                    String::new()
                })
            })
            .key_bindings(["mod+d"])
            .requires_confirmation(true)
            .success_notification_title(Prop::translated(
                "filament-actions::delete.single.notifications.deleted.title",
            ))
            .resource_action(true);
        let action = action.with_handler_kind(BUILT_IN);
        Self {
            action: Arc::new(action),
            source: None,
            parent_key: None,
            before: None,
            using: None,
            after: None,
            refresh_approval: None,
        }
    }

    /// Restricts deletion in addition to the resource policy.
    #[must_use]
    pub fn authorize(mut self, authorized: impl Into<Prop<bool>>) -> Self {
        self.action = Arc::new((*self.action).clone().authorize(authorized));
        self
    }
}

impl<M: Model, A: 'static> DeleteAction<M, A> {
    parent_methods!();

    /// Deletes this saved record instead of inheriting one from the host.
    #[must_use]
    pub fn record<Kind>(mut self, record: impl Into<ActionRecord<M, Kind>>) -> Self {
        self.action = Arc::new((*self.action).clone().with_record(record));
        self
    }

    /// Replaces the default redirect after deleting the page record.
    #[must_use]
    pub fn success_redirect_url(mut self, url: impl Into<Prop<String>>) -> Self {
        self.action = Arc::new((*self.action).clone().success_redirect_url(url));
        self
    }

    /// Deletes the explicit record without publishing a shared action.
    ///
    /// # Errors
    /// Returns lookup, authorization, hook or database errors.
    pub async fn run_standalone(mut self, context: &Context) -> laravel::Result<()>
    where
        A: Authenticatable,
    {
        Arc::make_mut(&mut self.action).source = Source::Standalone(None);
        self.action.check_registration::<M, A>(None)?;
        let user = context.request().user::<A>().await?.or_abort(401)?;
        let key = self.action.record_key::<M>(context).await?;
        let records = super::ActionRecords::<M, A> {
            resource: None,
            context,
            access: &user,
        };
        let parent = records.parent(&self.action, self.parent_key.as_deref())?;
        Box::pin(records.with_record(
            key,
            &self.action,
            parent.clone(),
            None,
            async |record, owner| {
                if !self
                    .action
                    .is_authorized(&context.for_action_record(owner, record.clone()))
                    .await?
                {
                    return Err(laravel::abort(403));
                }
                self.process_record(&records, record, parent, false).await
            },
        ))
        .await
    }
}

impl<M: ResourceRecord, A: 'static> DeleteAction<M, A> {
    /// Changes the registered action name.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.action = Arc::new((*self.action).clone().key(key));
        self.refresh_approval_runner()
    }

    /// Runs after authorization, before deletion.
    #[must_use]
    pub fn before(
        mut self,
        hook: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action);
        self.before = Some(callback(hook));
        self.refresh_approval_runner()
    }
}

impl<M: Model, A: 'static> DeleteAction<M, A> {
    /// Replaces the model's normal delete operation.
    #[must_use]
    pub fn using(
        mut self,
        handler: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action).handler_kind =
            Some(HandlerKind::Using(ResourceAbility::Delete));
        self.using = Some(callback(handler));
        self.refresh_approval_runner()
    }

    /// Restores the normal model delete operation, keeping the hooks.
    #[must_use]
    pub fn without_using(mut self) -> Self {
        Arc::make_mut(&mut self.action).handler_kind = Some(BUILT_IN);
        self.using = None;
        self.refresh_approval_runner()
    }
}

impl<M: ResourceRecord, A: 'static> DeleteAction<M, A> {
    /// Runs after successful deletion, before commit.
    #[must_use]
    pub fn after(
        mut self,
        hook: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action);
        self.after = Some(callback(hook));
        self.refresh_approval_runner()
    }

    fn refresh_approval_runner(mut self) -> Self {
        if let Some(refresh) = self.refresh_approval {
            refresh(&mut self);
        }
        self
    }

    /// Requires a current read identifier in addition to the mandatory record lock.
    #[must_use]
    pub fn requires_read_identifier(mut self, required: bool) -> Self {
        Arc::make_mut(&mut self.action).requires_read_identifier = required;
        self
    }
}

impl<M: Model, A: 'static> DeleteAction<M, A> {
    /// Deletes each record of a bulk action with its own hooks.
    pub(super) fn for_bulk(
        before: Option<Callback<M, A>>,
        using: Option<Callback<M, A>>,
        after: Option<Callback<M, A>>,
    ) -> Self {
        Self {
            action: Arc::new(Action::new("delete")),
            parent_key: None,
            source: None,
            before,
            using,
            after,
            refresh_approval: None,
        }
    }

    /// Deletes the record by key, with the same hooks and policies as the page action.
    ///
    /// # Errors
    /// Returns registration, lookup, authorization, hook and database errors.
    pub async fn run(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
    ) -> laravel::Result<()> {
        resource
            .with_explicit_parent(
                self.parent_key.is_some(),
                self.execute(resource, access, key, None),
            )
            .await
    }

    /// Deletes only if the locked model still matches this read.
    ///
    /// # Errors
    /// Returns the same errors as `run()` and rejects stale identifiers.
    pub async fn run_with_read_identifier(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        identifier: &str,
    ) -> laravel::Result<()> {
        resource
            .with_explicit_parent(
                self.parent_key.is_some(),
                self.execute(resource, access, key, Some(identifier)),
            )
            .await
    }

    async fn execute(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        identifier: Option<&str>,
    ) -> laravel::Result<()> {
        resource.actions.require(&self.action)?;
        let parent = self
            .action
            .direct_parent(resource, self.parent_key.as_deref())?;
        Box::pin(resource.with_bound_record(
            access,
            key,
            &self.action,
            parent.clone(),
            identifier,
            async |model, owner| {
                if !self
                    .action
                    .is_authorized(&Context::current().for_action_record(owner, model.clone()))
                    .await?
                {
                    return Err(laravel::abort(403));
                }
                self.execute_locked(resource, access, model, parent, false, |_| Ok(()))
                    .await
            },
        ))
        .await
    }

    pub(super) async fn execute_locked(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        model: M,
        parent: Option<Parent<M>>,
        api: bool,
        check_read: impl FnOnce(&M) -> laravel::Result<()>,
    ) -> laravel::Result<()> {
        let delete = async |model| {
            Self::authorize_model(resource, access, &model).await?;
            check_read(&model)?;
            self.process(resource, access, model, parent, api).await
        };
        if let Some(required) = self.action.approval::<A, M>()? {
            required
                .direct_record(&self.action, resource, access, &model, Some(&Map::new()))
                .await?;
            return approved(&self.action, delete(model)).await;
        }
        delete(model).await
    }

    pub(super) async fn authorize_model(
        resource: &Resource<M, A>,
        access: &A,
        model: &M,
    ) -> laravel::Result<()> {
        resource.authorize_view_any(access).await?;
        resource.authorize_delete(access, model).await
    }

    pub(super) async fn process(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        model: M,
        parent: Option<Parent<M>>,
        api: bool,
    ) -> laravel::Result<()> {
        let records = super::ActionRecords {
            resource: Some(resource),
            context: &Context::current(),
            access,
        };
        self.process_record(&records, model, parent, api).await
    }

    pub(super) async fn process_record(
        &self,
        records: &super::ActionRecords<'_, M, A>,
        model: M,
        parent: Option<Parent<M>>,
        api: bool,
    ) -> laravel::Result<()> {
        let access = records.access;
        ensure_approved(&self.action)?;
        if let Some(before) = &self.before {
            before(access, model.clone()).await?;
        }
        if let Some(parent) = &parent {
            let key = M::META.key.get(&model);
            let fresh = records
                .scoped(key)?
                .lock_for_update()
                .find(key.clone())
                .await?
                .or_abort(404)?;
            (parent.resolve)(access, true).await?.check(&fresh).await?;
            if let Some(resource) = records.resource {
                Self::authorize_model(resource, access, &fresh).await?;
            }
        }
        let snapshot = self.after.as_ref().map(|_| model.clone());
        Pending::start_write();
        match &self.using {
            Some(handler) => handler(access, model).await?,
            #[expect(
                clippy::disallowed_methods,
                reason = "the resource query scoped and locked this model for the verified tenant before delete authorization"
            )]
            None => model::__delete(model).await.map_err(|error| {
                if !api && ActionFailed::surfaces(&error) {
                    return error;
                }
                let failure = (api || self.action.approval.is_some()).then_some(FAILURE);
                ActionFailed::database_refusal(error, failure)
            })?,
        }
        if let Some((after, snapshot)) = self.after.as_ref().zip(snapshot) {
            after(access, snapshot).await?;
        }
        if let Some(parent) = parent {
            (parent.resolve)(access, true).await?;
        }
        Ok(())
    }

    /// Binds a placement to a saved subject or the current resource page's `{record}`.
    ///
    /// # Errors
    /// Returns an error if the action isn't registered here.
    pub fn for_subject(&self, resource: &Resource<M, A>) -> laravel::Result<Action>
    where
        A: Authenticatable,
    {
        self.place(Some(resource))
    }

    pub(super) fn place(&self, resource: Option<&Resource<M, A>>) -> laravel::Result<Action>
    where
        A: Authenticatable,
    {
        let handler = Arc::new(self.clone());
        let resolve = Prebuilt::form_resolver(&self.action, resource);
        let method = Method::write(move |mut context, _: IgnoredAny| {
            let handler = Arc::clone(&handler);
            let owner = resolve(&context);
            async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                context.replacement = None;
                let model = context.subject::<M>()?.or_abort(404)?;
                let owner = owner?;
                let records = super::ActionRecords {
                    resource: owner.as_deref(),
                    context: &context,
                    access: &user,
                };
                let parent = records.parent(&handler.action, None)?;
                handler
                    .process_record(&records, (*model).clone(), parent, false)
                    .await
            }
        });
        let (mut action, mut defaults) = Prebuilt::bind_locked(
            &self.action,
            resource,
            method,
            |resource, user, record| {
                Box::pin(async move {
                    resource
                        .delete_authorization_response(user, record.or_abort(404)?)
                        .await
                })
            },
            FAILURE,
        )?;
        if let Some(required) = self.action.approval::<A, M>()? {
            let resolve = Prebuilt::resolver(&self.action, resource.or_abort(404)?);
            let binding = ApprovalBinding::new(Arc::clone(&self.action), resolve, required);
            action = action.with_approvals(binding);
        }
        defaults.modal = Some(
            Modal::new()
                .icon(Heroicon::OutlinedTrash)
                .submit_action_label(action.default_submit_label(
                    "filament-actions::delete.single.modal.actions.delete.label",
                )),
        );
        defaults.heading = Some(Prop::translated_with(
            "filament-actions::delete.single.modal.heading",
            vec![(
                "label",
                resource.map_or_else(
                    || M::META.name.kebab().replace('-', " "),
                    |resource| resource.get_model_label().to_owned(),
                ),
            )],
        ));
        action.prebuilt = Some(Box::new(defaults));
        Ok(action)
    }
}

pub(super) fn header_redirect<M: Model, A: Authenticatable>(
    resource: &Resource<M, A>,
) -> Prop<Option<String>> {
    let identity = Arc::clone(&resource.identity);
    Prop::from(move |context: Context| {
        let owner = context.resource_by_identity::<M, A>(&identity);
        async move {
            let owner = owner?;
            let Some(key) = resource_action::page_key(&owner, &context) else {
                return Ok(None);
            };
            if !context
                .subject::<M>()?
                .is_some_and(|model| M::META.key.get(&model) == &key)
            {
                return Ok(None);
            }
            if owner.has_page("index") {
                return owner.url().context(&context).build().map(Some);
            }
            Ok(Some(
                context.panel.current_path(context.request()).to_owned(),
            ))
        }
    })
}

impl<M: Model, A: Authenticatable + model::Model> DeleteAction<M, A> {
    /// Requires a request ID and stores a receipt for API deletions.
    #[must_use]
    pub fn retryable(mut self, enabled: bool) -> Self {
        Arc::make_mut(&mut self.action).retryable = enabled;
        self
    }

    /// Authorizes each retryable API deletion and result lookup, even after deletion.
    #[must_use]
    pub fn authorize_result_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, ResultContext<'a, M>, Marker> + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action).result_guard =
            Some(Arc::new(ResultGuard::<A, M>::new(authorize)));
        self
    }

    /// Requires an approved request before each deletion. The reviewer's decision doesn't delete.
    ///
    /// # Panics
    /// Panics when the approval has a name from `Approval::named()`.
    #[must_use]
    pub fn requires_approval(mut self, approval: Approval<A, M>) -> Self {
        let runner = erase_runner(self.runner());
        set_approval(&mut self.action, approval, None, Some(runner));
        self.refresh_approval = Some(|delete| {
            let runner = delete.runner();
            replace_runner(&mut delete.action, runner);
        });
        self
    }

    /// Removes the approval requirement.
    #[must_use]
    pub fn without_approval(mut self) -> Self {
        Arc::make_mut(&mut self.action).approval = None;
        self.refresh_approval = None;
        self
    }

    // Deletes the approved target from a timeline with the hooks set so far.
    fn runner(&self) -> Box<Runner<A, M>> {
        let hooks = (self.before.clone(), self.using.clone(), self.after.clone());
        Box::new(move |action, resource, user, key, _, approval| {
            let (before, using, after) = hooks.clone();
            let delete = Self {
                action: Arc::clone(action),
                source: None,
                parent_key: None,
                before,
                using,
                after,
                refresh_approval: None,
            };
            Box::pin(async move {
                let key = parse_key::<M>(key)?;
                Box::pin(delete.run_with_approval(resource, user, key, approval)).await
            })
        })
    }
}

impl<M: Model, A: Authenticatable> DeleteAction<M, A> {
    /// Requests a review of deleting this record.
    pub fn request_approval<'a, 'r: 'a>(
        &'a self,
        resource: &'r Resource<M, A>,
        user: &'a A,
        key: M::Key,
    ) -> RequestApproval<'a, 'r, A, M> {
        request_on_record(
            &self.action,
            resource,
            user,
            key,
            Ok(Map::new()),
            self.parent_key.as_deref(),
        )
    }

    /// Looks up a deletion request by its ID.
    ///
    /// # Errors
    /// Returns an error when the action isn't registered here or doesn't require approval.
    pub fn find_approval<'a>(
        &self,
        resource: &'a Resource<M, A>,
        id: impl Into<String>,
    ) -> laravel::Result<ApprovalRequest<'a, A, M>> {
        find_on_record(
            &self.action,
            resource,
            id.into(),
            self.parent_key.as_deref(),
        )
    }

    /// Deletes the record once with an approved request for exactly this record.
    ///
    /// # Errors
    /// Returns `409` unless the original requester's current round is approved and unused,
    /// and the same errors as `run()`.
    pub async fn run_with_approval(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        approval: &ApprovalRequest<'_, A, M>,
    ) -> laravel::Result<()> {
        let parent = match approval.timeline {
            Some(context) => self.action.parent(resource, context, None)?,
            None => self
                .action
                .direct_parent(resource, self.parent_key.as_deref())?,
        };
        let run = run_on_record(
            &self.action,
            resource,
            access,
            key,
            Map::new(),
            approval,
            parent.clone(),
            // A policy refusal happens before the deletion starts, so the approval stays unused.
            async |model| Self::authorize_model(resource, access, model).await,
            async |model| self.process(resource, access, model, parent, false).await,
        );
        Box::pin(resource.with_explicit_parent(self.parent_key.is_some(), run)).await
    }
}

impl<M: ResourceRecord, A: 'static> Default for DeleteAction<M, A> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: ResourceRecord, A> Clone for DeleteAction<M, A> {
    fn clone(&self) -> Self {
        Self {
            action: Arc::clone(&self.action),
            source: self.source.clone(),
            parent_key: self.parent_key.clone(),
            before: self.before.clone(),
            using: self.using.clone(),
            after: self.after.clone(),
            refresh_approval: self.refresh_approval,
        }
    }
}

impl<M: Model, A> RegisteredAction<Resource<M, A>> for DeleteAction<M, A> {
    fn definition(&self) -> Arc<Action> {
        assert!(
            self.parent_key.is_none(),
            "register the definition, not a bound parent"
        );
        Arc::clone(&self.action)
    }

    fn register_write(&self, resource: &mut Resource<M, A>) {
        if self.action.name() == "delete" {
            resource.delete_write = Some(Arc::new(self.clone()));
        }
    }
}

impl<M: ResourceRecord, A> fmt::Debug for DeleteAction<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("DeleteAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}

pub(super) fn heading(model_label: &str) -> String {
    crate::localization::replace(
        "filament-actions::delete.single.modal.heading",
        &[("label", model_label.to_owned())],
    )
}

pub(super) fn callback<M: ResourceRecord, A: 'static>(
    handler: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
) -> Callback<M, A> {
    Arc::new(move |access, model| Box::pin(handler.invoke(access, (model,), IgnoredAny)))
}
