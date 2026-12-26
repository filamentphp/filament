use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::model::{self, Model};
use serde::de::IgnoredAny;

use super::action::{HandlerKind, ResourceAbility};
use super::handle::UiHandler;
use super::resource_action::{self, Prebuilt};
use super::{Action, RegisteredAction};
use crate::forms::BoxFuture;
use crate::props::Prop;
use crate::resources::Resource;
use crate::schemas::{Method, Modal};
use crate::{Color, Context, Heroicon};

type Callback<M, A> = Arc<dyn Fn(&A, M) -> BoxFuture<'_, ()> + Send + Sync>;

const BUILT_IN: HandlerKind =
    HandlerKind::BuiltIn("filament::actions::DeleteAction", ResourceAbility::Delete);

/// A registered action that deletes one scoped model after checking its resource policies.
#[derive(Clone)]
pub struct DeleteAction<M: Model, A> {
    action: Arc<Action>,
    before: Option<Callback<M, A>>,
    using: Option<Callback<M, A>>,
    after: Option<Callback<M, A>>,
}

impl<M: Model, A: 'static> DeleteAction<M, A> {
    /// Creates the `delete` action with a confirmation dialog.
    #[must_use]
    pub fn new() -> Self {
        let action = Action::new("delete")
            .label("Delete")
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
            .success_notification_title("Deleted")
            .resource_action(true);
        let action = action.with_handler_kind(BUILT_IN);
        Self {
            action: Arc::new(action),
            before: None,
            using: None,
            after: None,
        }
    }

    /// Runs after authorization, before deletion.
    #[must_use]
    pub fn before(
        mut self,
        hook: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action);
        self.before = Some(callback(hook));
        self
    }

    /// Replaces the model's normal delete operation.
    #[must_use]
    pub fn using(
        mut self,
        handler: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action).handler_kind =
            Some(HandlerKind::Using(ResourceAbility::Delete));
        self.using = Some(callback(handler));
        self
    }

    /// Restores the normal model delete operation, keeping the hooks.
    #[must_use]
    pub fn without_using(mut self) -> Self {
        Arc::make_mut(&mut self.action).handler_kind = Some(BUILT_IN);
        self.using = None;
        self
    }

    /// Runs after successful deletion, before commit.
    #[must_use]
    pub fn after(
        mut self,
        hook: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action);
        self.after = Some(callback(hook));
        self
    }

    /// Requires a current read identifier in addition to the mandatory record lock.
    #[must_use]
    pub fn requires_read_identifier(mut self, required: bool) -> Self {
        Arc::make_mut(&mut self.action).requires_read_identifier = required;
        self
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
        self.execute(resource, access, key, None).await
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
        self.execute(resource, access, key, Some(identifier)).await
    }

    async fn execute(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        identifier: Option<&str>,
    ) -> laravel::Result<()> {
        resource.actions.require(&self.action)?;
        resource
            .with_action_record(access, key, &self.action, identifier, async |model| {
                resource.authorize_view_any(access).await?;
                resource.authorize_delete(access, &model).await?;
                self.process(access, model).await
            })
            .await
    }

    async fn process(&self, access: &A, model: M) -> laravel::Result<()> {
        if let Some(before) = &self.before {
            before(access, model.clone()).await?;
        }
        let snapshot = self.after.as_ref().map(|_| model.clone());
        match &self.using {
            Some(handler) => handler(access, model).await?,
            #[expect(
                clippy::disallowed_methods,
                reason = "the resource query scoped and locked this model for the verified tenant before delete authorization"
            )]
            None => model::__delete(model).await?,
        }
        if let Some((after, snapshot)) = self.after.as_ref().zip(snapshot) {
            after(access, snapshot).await?;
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
        let handler = Arc::new(self.clone());
        let method = Method::write(move |mut context, _: IgnoredAny| {
            let handler = Arc::clone(&handler);
            async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                context.replacement = None;
                let model = context.subject::<M>()?.or_abort(404)?;
                handler.process(&user, (*model).clone()).await
            }
        });
        let (mut action, mut defaults) = Prebuilt::bind(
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
            "The record could not be deleted.",
        )?;
        defaults.modal = Some(
            Modal::new()
                .icon(Heroicon::OutlinedTrash)
                .submit_action_label("Delete"),
        );
        defaults.heading = Some(format!("Delete {}", resource.get_model_label()).into());
        let identity = Arc::clone(&resource.identity);
        defaults.redirect = Some(Prop::from(move |context: Context| {
            let identity = Arc::clone(&identity);
            async move {
                let Some(slug) = context.resource_slug() else {
                    return Ok(None);
                };
                let Ok(owner) = context.panel.resource::<M, A>(slug) else {
                    return Ok(None);
                };
                if !Arc::ptr_eq(&owner.identity, &identity) {
                    return Ok(None);
                }
                let Some(key) = resource_action::page_key(owner, &context) else {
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
        }));
        action.prebuilt = Some(Box::new(defaults));
        Ok(action)
    }
}

impl<M: Model, A: 'static> Default for DeleteAction<M, A> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model, A> RegisteredAction<Resource<M, A>> for DeleteAction<M, A> {
    fn definition(&self) -> Arc<Action> {
        Arc::clone(&self.action)
    }
}

impl<M: Model, A> fmt::Debug for DeleteAction<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("DeleteAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}

fn callback<M: Model, A: 'static>(
    handler: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
) -> Callback<M, A> {
    Arc::new(move |access, model| Box::pin(handler.invoke(access, (model,), IgnoredAny)))
}
