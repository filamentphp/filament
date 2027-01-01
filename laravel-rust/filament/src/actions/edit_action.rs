use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::model::Model;
use laravel::str::Str;
use serde::Serialize;
use serde::de::IgnoredAny;

use super::action::{Feedback, HandlerKind, ResourceAbility};
use super::parent_relationship::parent_methods;
use super::pivot_attributes::with_direct_input;
use super::resource_action::{ActionAccess, ActionRecord, Prebuilt, Source, page_key};
use super::save_record::{ActionForm, Data, hook, save_action_methods};
use super::{Action, EditData, FormFill, Placement, RegisteredAction};
use crate::context::ActionStop;
use crate::forms::Form;
use crate::notifications::Notification;
use crate::persistence::Operation;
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
    parent_key: Option<String>,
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
            .open_from_url(true)
            .resource_action(true);
        Self {
            action: Arc::new(action.with_handler_kind(BUILT_IN)),
            parent_key: None,
            label: None,
            form: ActionForm::new(
                "filament-actions::edit.single.notifications.saved.title",
                "filament-actions::edit.single.notifications.failed.title",
                false,
            ),
            mapping: M::Mapping::default(),
        }
    }

    /// Requires a current read identifier when the API updates the record.
    #[must_use]
    pub fn requires_read_identifier(mut self, required: bool) -> Self {
        Arc::make_mut(&mut self.action).requires_read_identifier = required;
        self
    }
}

impl<M: Model + Serialize> EditAction<M> {
    parent_methods!();
    save_action_methods!(EditData);

    pub(crate) fn inline(mut self) -> Self {
        Arc::make_mut(&mut self.action).source = Source::Resource;
        self
    }

    /// Edits this saved record instead of inheriting one from the host.
    #[must_use]
    pub fn record<Kind>(mut self, record: impl Into<ActionRecord<M, Kind>>) -> Self {
        self.action = Arc::new((*self.action).clone().with_record(record));
        self
    }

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
        self.page_form(Some(resource))
    }

    /// Returns a conflict-protected edit form for the record supplied with `record()`.
    ///
    /// # Errors
    /// Returns an error if the record is missing or the action requires registration.
    pub fn get_standalone_form(mut self) -> laravel::Result<Form> {
        if self.action.record_subject().is_none() {
            return Err(laravel::Error::msg(
                "set record() on a standalone edit form",
            ));
        }
        Arc::make_mut(&mut self.action).source = Source::Standalone(None);
        let form = self.page_form::<Context>(None)?;
        let action = self.action;
        Ok(
            form.subject(Subject::of::<M>().resolve_using(move |context| {
                let action = Arc::clone(&action);
                async move {
                    let key = action.record_key::<M>(&context).await?;
                    context.new_query::<M>()?.find(key).await?.or_abort(404)
                }
            })),
        )
    }

    fn page_form<A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Form> {
        let mut form = self
            .make_form(resource, self.action.name())?
            .submit_action_label(Prop::translated(
                "filament-actions::edit.single.modal.actions.save.label",
            ));
        self.action.fill_action_form(&mut form);
        Ok(form)
    }

    /// Updates the explicit record without publishing a shared action.
    ///
    /// # Errors
    /// Returns lookup, authorization, validation, hook or persistence errors.
    pub async fn run_standalone(mut self, context: &Context, input: Data) -> laravel::Result<M> {
        Arc::make_mut(&mut self.action).source = Source::Standalone(None);
        let key = self.action.record_key::<M>(context).await?;
        self.execute::<Context>(None, context, key, None, input)
            .await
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
        resource
            .with_explicit_parent(
                self.parent_key.is_some(),
                self.execute(Some(resource), context, key, None, input),
            )
            .await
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
        resource
            .with_explicit_parent(
                self.parent_key.is_some(),
                self.execute(Some(resource), context, key, Some(identifier), input),
            )
            .await
    }

    async fn execute<A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
        context: &Context,
        key: M::Key,
        identifier: Option<&str>,
        input: Data,
    ) -> laravel::Result<M> {
        let form = self.page_form(resource)?;
        let user = A::caller(context).await?.or_abort(401)?;
        if let Some(resource) = resource {
            resource.authorize_view_any(&user).await?;
        }
        let records = super::ActionRecords {
            resource,
            context,
            access: &user,
        };
        let parent = records.parent(&self.action, self.parent_key.as_deref())?;
        Box::pin(records.with_record(
            key,
            &self.action,
            parent,
            identifier,
            async |record, owner| {
                if let Some(resource) = resource {
                    if !resource.can_view(&user, &record).await? {
                        return Err(laravel::abort(404));
                    }
                    resource.authorize_edit(&user, &record).await?;
                }
                if !self
                    .action
                    .is_authorized(&context.for_action_record(owner, record.clone()))
                    .await?
                {
                    return Err(laravel::abort(403));
                }
                let form = form.subject(Subject::of::<M>().resolve_using(move |_| {
                    let record = record.clone();
                    async move { Ok(record) }
                }));
                let context = &with_direct_input(context, &input);
                let saved = form.submit_once(context, &form.key, &input).await?;
                Ok((*saved.subject::<M>()?.or_abort(500)?).clone())
            },
        ))
        .await
    }

    #[expect(
        clippy::too_many_lines,
        reason = "the form keeps its subject resolution and fill together"
    )]
    fn make_form<A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
        key: &str,
    ) -> laravel::Result<Form> {
        self.action.check_registration(resource)?;
        let resolve = Prebuilt::form_resolver(&self.action, resource);
        let source = resolve.clone();
        let inline = self.action.parent_relationship.is_some();
        let registered = resource.and_then(Resource::action_parent).is_some();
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
                if inline {
                    return Err(unavailable());
                }
                let owner = owner.or_abort(404)?;
                // A nested resource's own record page names the child. Elsewhere, a related
                // child needs an explicit subject.
                let Some(key) = page_key(&owner, &context) else {
                    return Err(if registered {
                        unavailable()
                    } else {
                        laravel::abort(404)
                    });
                };
                let user = A::caller(&context).await?.or_abort(404)?;
                owner
                    .find_viewable(&user, key, false)
                    .await?
                    .ok_or_else(unavailable)
            }
        });
        let source = resolve.clone();
        let definition = Arc::clone(&self.action);
        let key_for_run = self.parent_key.clone();
        let mut mapping = self
            .mapping
            .clone()
            .authorize_using(move |context, operation| {
                let owner = source(&context);
                let definition = Arc::clone(&definition);
                let key = key_for_run.clone();
                async move {
                    let owner = owner?;
                    let user = A::caller(&context).await?.or_abort(404)?;
                    let record = context.subject::<M>()?.or_abort(404)?;
                    let records = super::ActionRecords {
                        resource: owner.as_deref(),
                        context: &context,
                        access: &user,
                    };
                    let context =
                        if let Some(parent) = records.parent(&definition, key.as_deref())? {
                            let membership =
                                (parent.resolve)(&user, operation == Operation::Update).await?;
                            membership.check(&record).await?;
                            context
                                .for_action_parent(membership.owner)
                                .for_record(Some((*record).clone()))
                        } else {
                            context
                        };
                    if let Some(owner) = owner
                        && (!owner.can_view_any(&user).await?
                            || !owner.can_view(&user, &record).await?
                            || !owner.can_edit(&user, &record).await?)
                    {
                        return Err(laravel::abort(404));
                    }
                    if !matches!(operation, Operation::Read | Operation::Update)
                        || !definition.is_authorized(&context).await?
                    {
                        return Err(laravel::abort(404));
                    }
                    Ok(())
                }
            });
        let source = resolve.clone();
        let definition = Arc::clone(&self.action);
        mapping.lock_query = Some(Arc::new(move |context| {
            let owner = source(&context);
            let definition = Arc::clone(&definition);
            Box::pin(async move {
                let user = A::caller(&context).await?.or_abort(404)?;
                let record = context.subject::<M>()?.or_abort(404)?;
                definition
                    .scoped(&context, owner?.as_deref(), &user, M::META.key.get(&record))
                    .await
            })
        }));
        let mut form = self
            .form(key, resource, mapping)
            .subject(subject)
            .protect_against_conflicts(true);
        let action = Arc::make_mut(form.action.as_mut().expect("bound action form"));
        action.columns = Some(Arc::new(move |context| {
            let owner = resolve(&context);
            Box::pin(async move {
                let user = A::caller(&context).await?.or_abort(404)?;
                let record = context.subject::<M>()?.or_abort(404)?;
                Resource::action_form_columns(owner?.as_deref(), &user, &record).await
            })
        }));
        Ok(form)
    }

    pub(crate) fn place<A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Action> {
        let (mut action, mut defaults) = Prebuilt::bind_form(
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
        let resolve = Prebuilt::form_resolver(&self.action, resource);
        defaults.heading = Some(Prop::from(move |context: Context| {
            let owner = resolve(&context);
            async move {
                let user = A::caller(&context).await?.or_abort(404)?;
                let record = context.subject::<M>()?.or_abort(404)?;
                let label = match owner? {
                    Some(owner) => owner.get_record_title(&user, &record).await?,
                    None => M::META.name.headline(),
                };
                Ok(crate::localization::replace(
                    "filament-actions::edit.single.modal.heading",
                    &[("label", label)],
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
        assert!(
            self.parent_key.is_none(),
            "register the definition, not a bound parent"
        );
        Arc::clone(&self.action)
    }

    fn register_write(&self, resource: &mut Resource<M, A>) {
        if self.action.name() == "edit" {
            resource.edit_write = Some(self.mapping.for_api(self.form.failure));
        }
    }

    fn placement(&self) -> Option<Placement<Resource<M, A>>> {
        let edit = self.clone();
        Some(Arc::new(move |resource| edit.place(Some(resource))))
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
