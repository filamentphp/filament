use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::model::Model;
use serde::Serialize;
use serde::de::IgnoredAny;

use super::action::{Feedback, HandlerKind, ResourceAbility};
use super::resource_action::{Prebuilt, page_key};
use super::save_record::{ActionForm, Data, hook, save_action_methods};
use super::{Action, EditData, FormFill, Placement, RegisteredAction};
use crate::context::ActionStop;
use crate::forms::Form;
use crate::notifications::Notification;
use crate::persistence::{ModelPersistence, Operation};
use crate::props::Prop;
use crate::resources::{Resource, ResourceRecord};
use crate::schemas::{Method, ModalConfiguration, Wizard, WizardSteps};
use crate::tree::lock;
use crate::{Context, Heroicon, Schema, Subject};

const BUILT_IN: HandlerKind =
    HandlerKind::BuiltIn("filament::actions::EditAction", ResourceAbility::Edit);

/// Edits one scoped resource record through a conflict-protected form.
#[derive(Clone)]
pub struct EditAction<M: ResourceRecord> {
    pub(super) action: Arc<Action>,
    pub(super) label: Option<Prop<String>>,
    pub(super) form: ActionForm,
    pub(super) mapping: M::Mapping,
}

impl<M: ResourceRecord> EditAction<M> {
    super::save_record::save_schema!();
    save_action_methods!(@shared EditData);

    /// Creates the `edit` action.
    #[must_use]
    pub fn new() -> Self {
        let action = Action::new("edit")
            .label(Prop::translated("filament-actions::edit.single.label"))
            .icon(|context: Context| async move {
                Ok(if context.in_menu {
                    Heroicon::PencilSquare.as_str().to_owned()
                } else {
                    String::new()
                })
            })
            .resource_action(true);
        Self {
            action: Arc::new(action.with_handler_kind(BUILT_IN)),
            label: None,
            form: ActionForm::new(
                "filament-actions::edit.single.notifications.saved.title",
                "filament-actions::edit.single.notifications.failed.title",
                false,
            ),
            mapping: M::Mapping::default(),
        }
    }

    /// Restricts this action and its edit page in addition to the resource policies.
    #[must_use]
    pub fn authorize(mut self, authorized: impl Into<Prop<bool>>) -> Self {
        self.action = Arc::new((*self.action).clone().authorize(authorized));
        self
    }

    /// Requires a current read identifier when the API updates the record.
    #[must_use]
    pub fn requires_read_identifier(mut self, required: bool) -> Self {
        Arc::make_mut(&mut self.action).requires_read_identifier = required;
        self
    }
}

impl<M: Model + Serialize> EditAction<M> {
    save_action_methods!(EditData);

    /// Transforms mapped values before filling the form and comparing a later draft.
    #[must_use]
    pub fn mutate_record_data_using<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, Data) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Data>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        self.form.mutate_record = Some(Arc::new(move |context, data| {
            Box::pin(mutate(context, data))
        }));
        self
    }

    /// Removes the transformation of the mapped record data.
    #[must_use]
    pub fn without_mutate_record_data_using(mut self) -> Self {
        Arc::make_mut(&mut self.action);
        self.form.mutate_record = None;
        self
    }

    /// Replaces the update with a callback receiving the locked model and validated data.
    /// Return the same model after saving it, before related writes run.
    #[must_use]
    pub fn using<F, Fut>(mut self, save: F) -> Self
    where
        F: Fn(Context, M, Data) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action).handler_kind =
            Some(HandlerKind::Using(ResourceAbility::Edit));
        let save = Arc::new(save);
        self.mapping = self.mapping.save_using(move |context, data| {
            let save = Arc::clone(&save);
            async move {
                let record = context.subject::<M>()?.or_abort(404)?;
                save(context, (*record).clone(), data).await
            }
        });
        self
    }

    /// Restores the default update.
    #[must_use]
    pub fn without_using(mut self) -> Self {
        Arc::make_mut(&mut self.action).handler_kind = Some(BUILT_IN);
        self.mapping.save = None;
        self
    }

    /// Returns the protected form for the current resource page's record.
    ///
    /// # Errors
    /// Returns an error if this definition isn't registered on the resource.
    pub fn get_form<A: Authenticatable>(&self, resource: &Resource<M, A>) -> laravel::Result<Form> {
        let mut form = self
            .make_form(resource, self.action.name())?
            .submit_action_label(Prop::translated(
                "filament-actions::edit.single.modal.actions.save.label",
            ));
        self.action.fill_action_form(&mut form);
        Ok(form)
    }

    /// Validates and saves data against a fresh, locked record in the current request.
    ///
    /// # Errors
    /// Returns registration, lookup, authorization, validation, hook or persistence errors.
    pub async fn run<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        context: &Context,
        key: M::Key,
        input: Data,
    ) -> laravel::Result<M> {
        self.execute(resource, context, key, None, input).await
    }

    /// Saves only if the locked record still matches this read.
    ///
    /// # Errors
    /// Returns the same errors as `run()` and rejects stale identifiers.
    pub async fn run_with_read_identifier<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        context: &Context,
        key: M::Key,
        input: Data,
        identifier: &str,
    ) -> laravel::Result<M> {
        self.execute(resource, context, key, Some(identifier), input)
            .await
    }

    async fn execute<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        context: &Context,
        key: M::Key,
        identifier: Option<&str>,
        input: Data,
    ) -> laravel::Result<M> {
        let form = self.get_form(resource)?;
        let user = context.request().user::<A>().await?.or_abort(401)?;
        resource.authorize_view_any(&user).await?;
        Box::pin(resource.with_action_record(
            &user,
            key,
            &self.action,
            identifier,
            async |record| {
                if !resource.can_view(&user, &record).await? {
                    return Err(laravel::abort(404));
                }
                resource.authorize_edit(&user, &record).await?;
                let form = form.subject(Subject::of::<M>().resolve_using(move |_| {
                    let record = record.clone();
                    async move { Ok(record) }
                }));
                let saved = form.submit_once(context, &form.key, &input).await?;
                Ok((*saved.subject::<M>()?.or_abort(500)?).clone())
            },
        ))
        .await
    }

    fn make_form<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        key: &str,
    ) -> laravel::Result<Form> {
        resource.actions.require(&self.action)?;
        let resolve = Prebuilt::resolver(&self.action, resource);
        let source = resolve.clone();
        let subject = Subject::of::<M>().resolve_using(move |context| {
            let owner = source(&context);
            async move {
                let owner = owner?;
                if context.is_mounted() {
                    let record = context
                        .mount_owner()
                        .subject::<M>()?
                        .ok_or_else(unavailable)?;
                    return Ok((*record).clone());
                }
                let key = page_key(&owner, &context).or_abort(404)?;
                let user = context.request().user::<A>().await?.or_abort(404)?;
                owner
                    .find_viewable(&user, key, false)
                    .await?
                    .ok_or_else(unavailable)
            }
        });
        let source = resolve.clone();
        let definition = Arc::clone(&self.action);
        let mut mapping = self
            .mapping
            .clone()
            .authorize_using(move |context, operation| {
                let owner = source(&context);
                let definition = Arc::clone(&definition);
                async move {
                    let owner = owner?;
                    let user = context.request().user::<A>().await?.or_abort(404)?;
                    let record = context.subject::<M>()?.or_abort(404)?;
                    if !matches!(operation, Operation::Read | Operation::Update)
                        || !owner.can_view_any(&user).await?
                        || !owner.can_view(&user, &record).await?
                        || !owner.can_edit(&user, &record).await?
                        || !definition.is_authorized(&context).await?
                    {
                        return Err(laravel::abort(404));
                    }
                    Ok(())
                }
            });
        let source = resolve.clone();
        mapping.lock_query = Some(Arc::new(move |context| {
            let owner = source(&context);
            Box::pin(async move {
                let user = context.request().user::<A>().await?.or_abort(404)?;
                let record = context.subject::<M>()?.or_abort(404)?;
                owner?.scoped(&user, Some(M::META.key.get(&record)))
            })
        }));
        let mut form = self
            .form(key, resource.get_form(), mapping)
            .subject(subject)
            .protect_against_conflicts(true);
        let action = Arc::make_mut(form.action.as_mut().expect("bound action form"));
        action.columns = Some(Arc::new(move |context| {
            let owner = resolve(&context);
            Box::pin(async move {
                let user = context.request().user::<A>().await?.or_abort(404)?;
                let record = context.subject::<M>()?.or_abort(404)?;
                owner?.form_columns(&user, &record).await
            })
        }));
        Ok(form)
    }

    fn place<A: Authenticatable>(&self, resource: &Resource<M, A>) -> laravel::Result<Action> {
        let (mut action, mut defaults) = Prebuilt::bind(
            &self.action,
            resource,
            Method::write(|_, _: IgnoredAny| async { Ok(()) }),
            |owner, user, record| {
                Box::pin(async move {
                    let record = record.or_abort(404)?;
                    if !owner.can_view(user, record).await? {
                        return Ok(Access::deny_as_not_found());
                    }
                    owner.edit_authorization_response(user, record).await
                })
            },
            self.form.failure,
        )?;
        let resolve = Prebuilt::resolver(&self.action, resource);
        defaults.heading = Some(Prop::from(move |context: Context| {
            let owner = resolve(&context);
            async move {
                let user = context.request().user::<A>().await?.or_abort(404)?;
                let record = context.subject::<M>()?.or_abort(404)?;
                Ok(crate::localization::replace(
                    "filament-actions::edit.single.modal.heading",
                    &[("label", owner?.get_record_title(&user, &record).await?)],
                ))
            }
        }));
        action.prebuilt = Some(Box::new(defaults));
        if let Some(label) = &self.label {
            action = action.label(label.clone());
        }
        Ok(action.with_submit_form(self.make_form(resource, "form")?, None))
    }
}

impl<M: ResourceRecord> Default for EditAction<M> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model + Serialize, A: Authenticatable> RegisteredAction<Resource<M, A>> for EditAction<M> {
    fn definition(&self) -> Arc<Action> {
        Arc::clone(&self.action)
    }

    fn register_write(&self, resource: &mut Resource<M, A>) {
        if self.action.name() == "edit" {
            resource.edit_write = Some(self.mapping.for_api(self.form.failure));
        }
    }

    fn placement(&self) -> Option<Placement<Resource<M, A>>> {
        let edit = self.clone();
        Some(Arc::new(move |resource| edit.place(resource)))
    }
}

impl<M: ResourceRecord> fmt::Debug for EditAction<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("EditAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}

fn unavailable() -> laravel::Error {
    laravel::abort_with(
        404,
        crate::localization::get("filament-actions::edit.single.unavailable"),
    )
}
