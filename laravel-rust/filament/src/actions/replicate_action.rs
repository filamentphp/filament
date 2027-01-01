use std::collections::BTreeMap;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::db::col;
use laravel::model::{CreateBuilder, Fill, Model};
use laravel::str::Str;
use laravel_database::db::BuilderInternals;
use laravel_database::model::Assignments;
use serde::Serialize;
use serde::de::IgnoredAny;
use serde_json::{Map, Value};

use super::action::{Feedback, HandlerKind, ResourceAbility};
use super::parent_relationship::parent_methods;
use super::pivot_attributes::with_direct_input;
use super::resource_action::{ActionAccess, ActionRecord, Prebuilt, Source, page_key};
use super::save_record::{ActionForm, Data, hook, save_action_methods};
use super::{Action, CreateData, FormFill, Placement, RegisteredAction};
use crate::context::ActionStop;
use crate::forms::FormState;
use crate::forms::{CallbackFuture, Form};
use crate::notifications::Notification;
use crate::persistence::model::Prepare;
use crate::persistence::{ModelPersistence, Operation};
use crate::props::Prop;
use crate::resources::{
    AttributeName, IntoRequirements, Resource, ResourceRecord, attribute_value,
};
use crate::schemas::{Inner, Method, ModalConfiguration, Wizard, WizardSteps};
use crate::tree::{self, Mode, lock};
use crate::{Context, Heroicon, Schema};

const BUILT_IN: HandlerKind = HandlerKind::BuiltIn(
    "filament::actions::ReplicateAction",
    ResourceAbility::Replicate,
);

type Transform = Arc<dyn Fn(Context, Data) -> CallbackFuture<Data> + Send + Sync>;

/// Copies one scoped record, with the values of an optional form, through the create path.
/// Callbacks see the original record before saving and the copy afterwards as
/// `context.subject()`. `context.replica_source()` always supplies the original.
#[derive(Clone)]
pub struct ReplicateAction<M: Model> {
    pub(super) action: Arc<Action>,
    parent_key: Option<String>,
    pub(super) label: Option<Prop<String>>,
    pub(super) form: ActionForm,
    pub(super) mapping: ModelPersistence<M>,
    excluded: Option<Prop<Vec<AttributeName>>>,
    mutate_record: Option<Transform>,
}

impl<M: Model + Serialize> ReplicateAction<M> {
    parent_methods!();
    save_action_methods!(CreateData);
    save_action_methods!(@settings);
    save_action_methods!(@after after_write);

    /// Creates the `replicate` action. It has no form until `schema()` adds one.
    #[must_use]
    pub fn new() -> Self {
        let action = Action::new("replicate")
            .label(Prop::translated("filament-actions::replicate.single.label"))
            .icon(|context: Context| async move {
                Ok(if context.in_menu {
                    Heroicon::Square2Stack.as_str().to_owned()
                } else {
                    String::new()
                })
            })
            .resource_action(true)
            .form_schema(Prop::fixed(Schema::default()));
        Self {
            action: Arc::new(action.with_handler_kind(BUILT_IN)),
            parent_key: None,
            label: None,
            form: ActionForm::new(
                "filament-actions::replicate.single.notifications.replicated.title",
                "filament-actions::create.single.failure",
                false,
            ),
            mapping: ModelPersistence::new(),
            excluded: None,
            mutate_record: None,
        }
    }

    /// Sets the form that fills from the original record. Its values replace the copied ones.
    #[must_use]
    pub fn schema(mut self, schema: impl Into<Schema>) -> Self {
        self.action = Arc::new(
            (*self.action)
                .clone()
                .form_schema(Prop::fixed(schema.into())),
        );
        self
    }

    /// Removes the form, so the dialog only confirms the copy.
    #[must_use]
    pub fn without_schema(mut self) -> Self {
        self.action = Arc::new(
            (*self.action)
                .clone()
                .form_schema(Prop::fixed(Schema::default())),
        );
        self
    }

    /// Asks before copying the record, adding a confirmation to the dialog's description.
    #[must_use]
    pub fn requires_confirmation(mut self, required: impl Into<Prop<bool>>) -> Self {
        self.action = Arc::new((*self.action).clone().requires_confirmation(required));
        self
    }

    /// Leaves these field names or typed columns out of the copy and its form, so the new row
    /// gets their database defaults.
    #[must_use]
    pub fn exclude_attributes<Kind>(mut self, attributes: impl IntoRequirements<Kind>) -> Self {
        Arc::make_mut(&mut self.action);
        self.excluded = Some(attributes.requirements());
        self
    }

    /// Copies every attribute again.
    #[must_use]
    pub fn without_exclude_attributes(mut self) -> Self {
        Arc::make_mut(&mut self.action);
        self.excluded = None;
        self
    }

    /// Changes the data that fills the form. Without a form, it receives the record's
    /// attributes, and only the values it changes are applied to the copy.
    #[must_use]
    pub fn mutate_record_data_using<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, Data) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Data>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        self.mutate_record = Some(Arc::new(move |context, data| {
            Box::pin(mutate(context, data))
        }));
        self
    }

    /// Removes the change to the record's data.
    #[must_use]
    pub fn without_mutate_record_data_using(mut self) -> Self {
        Arc::make_mut(&mut self.action);
        self.mutate_record = None;
        self
    }

    /// Receives the unsaved copy, after the form's values, and returns it to be inserted.
    /// It doesn't run when `using()` replaces the insert.
    #[must_use]
    pub fn before_replica_saved<F, Fut>(mut self, prepare: F) -> Self
    where
        F: Fn(Context, CreateBuilder<M>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<CreateBuilder<M>>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        let prepare = Arc::new(prepare);
        self.mapping.before_insert = Some(Arc::new(move |context, replica| {
            let prepare = Arc::clone(&prepare);
            Box::pin(async move { prepare(with_source::<M>(&context)?, replica).await })
        }));
        self
    }

    /// Removes the change to the unsaved copy.
    #[must_use]
    pub fn without_before_replica_saved(mut self) -> Self {
        Arc::make_mut(&mut self.action);
        self.mapping.before_insert = None;
        self
    }

    /// Changes submitted data before the write.
    #[must_use]
    pub fn mutate_data_using<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, CreateData<M>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<CreateData<M>>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        let mutate = Arc::new(mutate);
        self.mapping.hooks.mutate_action = Some(Arc::new(move |context, data| {
            let mutate = Arc::clone(&mutate);
            Box::pin(async move { mutate(with_source::<M>(&context)?, data).await })
        }));
        self
    }

    /// Restores the validated data without a custom mutation.
    #[must_use]
    pub fn without_mutate_data_using(mut self) -> Self {
        Arc::make_mut(&mut self.action);
        self.mapping.hooks.mutate_action = None;
        self
    }

    /// Runs after data mutation, before the write.
    #[must_use]
    pub fn before<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        let callback = Arc::new(callback);
        self.mapping.hooks.before_write = Some(Arc::new(move |context| {
            let callback = Arc::clone(&callback);
            Box::pin(async move { callback(with_source::<M>(&context)?).await })
        }));
        self
    }

    /// Runs with the saved copy as `context.subject()`. The original record is
    /// `context.replica_source()`. Returning an error or reporting feedback rolls back the copy.
    #[must_use]
    pub fn after<F, Fut>(self, callback: F) -> Self
    where
        F: Fn(Context, M) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_write(callback)
    }

    /// Replaces the insert with a callback receiving the prepared copy: the original record's
    /// values without the excluded attributes, with the form's values applied.
    #[must_use]
    pub fn using<F, Fut>(mut self, create: F) -> Self
    where
        F: Fn(Context, CreateBuilder<M>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action).handler_kind =
            Some(HandlerKind::Using(ResourceAbility::Replicate));
        let create = Arc::new(create);
        self.mapping = self.mapping.create_using(move |context, replica| {
            let create = Arc::clone(&create);
            async move { create(with_source::<M>(&context)?, replica).await }
        });
        self
    }

    /// Restores the default insert.
    #[must_use]
    pub fn without_using(mut self) -> Self {
        Arc::make_mut(&mut self.action).handler_kind = Some(BUILT_IN);
        self.mapping.create = None;
        self
    }

    /// Copies this saved record instead of inheriting one from the host.
    #[must_use]
    pub fn record<Kind>(mut self, record: impl Into<ActionRecord<M, Kind>>) -> Self {
        self.action = Arc::new((*self.action).clone().with_record(record));
        self
    }

    /// Copies the explicit record without publishing a shared action, and returns the copy.
    ///
    /// # Errors
    /// Returns lookup, authorization, validation, hook or persistence errors.
    pub async fn run_standalone(mut self, context: &Context, input: Data) -> laravel::Result<M> {
        Arc::make_mut(&mut self.action).source = Source::Standalone(None);
        let key = self.action.record_key::<M>(context).await?;
        self.execute::<Context>(None, context, key, input).await
    }

    /// Validates the form's data and copies the record in the current request without
    /// rendering a form, and returns the copy.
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
        self.execute(Some(resource), context, key, input).await
    }

    async fn execute<A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
        context: &Context,
        key: M::Key,
        input: Data,
    ) -> laravel::Result<M> {
        let mut form = self.make_form(resource, self.action.name())?;
        self.action.fill_action_form(&mut form);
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
        Box::pin(
            records.with_record(key, &self.action, parent, None, async |record, owner| {
                if let Some(resource) = resource {
                    if !resource.can_view(&user, &record).await? {
                        return Err(laravel::abort(404));
                    }
                    resource.authorize_create(&user).await?;
                    resource.authorize_replicate(&user, &record).await?;
                }
                let source = context.for_action_record(owner, record);
                if !self.action.is_authorized(&source).await? {
                    return Err(laravel::abort(403));
                }
                // The form reads the record being copied from its owner, as in the dialog.
                let context = &with_direct_input(context, &input).owned_by(&source);
                let saved = form.submit_once(context, &form.key, &input).await?;
                Ok((*saved.subject::<M>()?.or_abort(500)?).clone())
            }),
        )
        .await
    }

    fn make_form<A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
        key: &str,
    ) -> laravel::Result<Form> {
        self.action.check_registration(resource)?;
        let resolve = Prebuilt::form_resolver(&self.action, resource);
        let schema = self
            .action
            .action_schema()
            .and_then(|schema| schema.value().cloned())
            .unwrap_or_default();
        // The schema is fixed, so a linked layout fails where the action is placed.
        if let Some(problem) = linked_problem(&schema.components) {
            return Err(laravel::Error::msg(problem));
        }
        let definition = Arc::clone(&self.action);
        let parent_key = self.parent_key.clone();
        let source = resolve.clone();
        let authorize = move |context: Context| {
            let owner = source(&context);
            let definition = Arc::clone(&definition);
            let key = parent_key.clone();
            async move {
                let owner = owner?;
                let record = source_record::<M>(&context)?;
                let user = A::caller(&context).await?.or_abort(404)?;
                let records = super::ActionRecords {
                    resource: owner.as_deref(),
                    context: &context,
                    access: &user,
                };
                let bound = if let Some(parent) = records.parent(&definition, key.as_deref())? {
                    let membership = (parent.resolve)(&user, false).await?;
                    membership.check(&record).await?;
                    context
                        .for_action_parent(membership.owner)
                        .for_record(Some((*record).clone()))
                } else {
                    context.for_record(Some((*record).clone()))
                };
                if let Some(owner) = &owner
                    && (!owner.can_view_any(&user).await?
                        || !owner.can_view(&user, &record).await?
                        || !owner.can_create(&user).await?
                        || !owner.can_replicate(&user, &record).await?)
                {
                    return Err(laravel::abort(404));
                }
                if !definition.is_authorized(&bound).await? {
                    return Err(laravel::abort(404));
                }
                records.ownership()?;
                Ok(())
            }
        };
        let check = authorize.clone();
        let mut mapping = self
            .mapping
            .clone()
            .authorize_using(move |context, operation| {
                // The form reads the original record and creates the copy, never updating either.
                let reads_source = match operation {
                    Operation::Create => Ok(()),
                    Operation::Read => match (context.subject::<M>(), source_record::<M>(&context))
                    {
                        (Ok(Some(read)), Ok(record))
                            if M::META.key.get(&read) == M::META.key.get(&record) =>
                        {
                            Ok(())
                        }
                        _ => Err(laravel::abort(404)),
                    },
                    Operation::Update | Operation::Delete => Err(laravel::abort(403)),
                };
                let authorized = authorize(context);
                async move {
                    reads_source?;
                    authorized.await
                }
            });
        // Without a form, `mutate_record_data_using()` supplies the values to change on the copy.
        mapping.seed = Some(self.copy_source(schema.components.is_empty()));
        let mut form = self.form(key, resource, mapping).hidden(move |context| {
            let authorized = check(context);
            async move {
                match authorized.await {
                    Ok(()) => Ok(false),
                    Err(error) if error.status().is_client_error() => Ok(true),
                    Err(error) => Err(error),
                }
            }
        });
        let action = Arc::make_mut(form.action.as_mut().expect("replicate form"));
        let parent = action.parent.clone();
        action.parent = Some(Arc::new(move |context| {
            let parent = parent.clone();
            Box::pin(async move {
                let record = context.mount_owner().subject::<M>()?.or_abort(404)?;
                let mut context = match parent {
                    Some(parent) => parent(context).await?,
                    None => context,
                };
                context.replica_source = Some(record);
                Ok(context)
            })
        }));
        for hook in [
            &mut action.before_fill,
            &mut action.after_fill,
            &mut action.before_validate,
            &mut action.after_validate,
        ] {
            if let Some(callback) = hook.take() {
                *hook = Some(Arc::new(move |context| {
                    let callback = Arc::clone(&callback);
                    Box::pin(async move { callback(with_source::<M>(&context)?).await })
                }));
            }
        }
        self.fill_from_source(&mut form, resolve, schema.components.is_empty());
        Ok(form)
    }

    /// Fills a new record's builder with the record being copied, before the form's values.
    fn copy_source(&self, form_less: bool) -> Prepare<M> {
        let excluded = self.excluded.clone();
        let changes = form_less.then(|| self.mutate_record.clone()).flatten();
        Arc::new(move |context, create| {
            let excluded = excluded.clone();
            let changes = changes.clone();
            Box::pin(async move {
                let bound = with_source::<M>(&context)?;
                let record = source_record::<M>(&context)?;
                let except = excluded_columns::<M>(excluded.as_ref(), &bound)
                    .await?
                    .into_iter()
                    .map(|(_, column)| column)
                    .collect::<Vec<_>>();
                let replacements = match changes {
                    Some(mutate) => changed(&bound, &*record, &except, &mutate).await?,
                    None => None,
                };
                Ok(create.fill(Replica {
                    record: (*record).clone(),
                    except,
                    replacements,
                }))
            })
        })
    }

    /// Fills the form like an edit form for the record being copied, with only what the user
    /// may read, then clears the identities of owned related records.
    fn fill_from_source<A: ActionAccess>(
        &self,
        form: &mut Form,
        resolve: impl Fn(&Context) -> laravel::Result<Option<Arc<Resource<M, A>>>>
        + Send
        + Sync
        + 'static,
        form_less: bool,
    ) {
        let persistence = form.persistence.as_mut().expect("replicate mapping");
        let save = Arc::clone(&persistence.save);
        persistence.save = Arc::new(move |context, tree, submitted, conditions| {
            let save = Arc::clone(&save);
            Box::pin(async move {
                check_linked_layouts(&tree)?;
                save(context, tree, submitted, conditions).await
            })
        });
        let load = Arc::clone(&persistence.load);
        let excluded = self.excluded.clone();
        // Without a form, the callback changes the copy when it is saved.
        let mutate = (!form_less).then(|| self.mutate_record.clone()).flatten();
        persistence.load = Arc::new(move |context, schema| {
            let load = Arc::clone(&load);
            let excluded = excluded.clone();
            let mutate = mutate.clone();
            let owner = resolve(&context);
            Box::pin(async move {
                let owner = owner?;
                let record = source_record::<M>(&context)?;
                let user = A::caller(&context).await?.or_abort(404)?;
                let mut bound = context.form_parent().for_record(Some((*record).clone()));
                bound.form_columns = Some(Arc::new(
                    Resource::action_form_columns(owner.as_deref(), &user, &record).await?,
                ));
                let Value::Object(mut data) = load(bound.clone(), schema.clone()).await? else {
                    return Err(laravel::Error::msg("a replicate form loads an object"));
                };
                let excluded = excluded_columns::<M>(excluded.as_ref(), &bound).await?;
                prepare_copy::<M>(&bound, &schema, &mut data, &excluded).await?;
                if let Some(mutate) = mutate {
                    data = mutate(bound.clone(), data).await?;
                }
                // Exclusions and the fill callback can select a different dynamic layout.
                check_linked_layouts(&copy_tree(&bound, &schema, &data).await?)?;
                Ok(Value::Object(data))
            })
        });
    }

    pub(crate) fn place<A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Action> {
        // The form owns the write. Its handoff must not write the submitted values again.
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
                    let create = owner.create_authorization_response(user).await?;
                    if !create.allowed() {
                        return Ok(create);
                    }
                    owner.replicate_authorization_response(user, record).await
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
                    "filament-actions::replicate.single.modal.heading",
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

impl<M: Model + Serialize> Default for ReplicateAction<M> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model + Serialize, A: Authenticatable> RegisteredAction<Resource<M, A>>
    for ReplicateAction<M>
{
    fn definition(&self) -> Arc<Action> {
        assert!(
            self.parent_key.is_none(),
            "register the definition, not a bound parent"
        );
        Arc::clone(&self.action)
    }

    fn placement(&self) -> Option<Placement<Resource<M, A>>> {
        let replicate = self.clone();
        Some(Arc::new(move |resource| replicate.place(Some(resource))))
    }
}

impl<M: Model> fmt::Debug for ReplicateAction<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ReplicateAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}

/// Opens the copy's edit page from a record page's header, when the user may edit it.
/// Staying on the original would invite editing it by mistake.
pub(super) fn header_redirect<M: Model + Serialize, A: Authenticatable>(
    resource: &Resource<M, A>,
) -> Prop<String> {
    let identity = Arc::clone(&resource.identity);
    let edit = resource.action_url("edit");
    Prop::from(move |context: Context| {
        let owner = context.resource_by_identity::<M, A>(&identity);
        let edit = edit.clone();
        async move {
            let owner = owner?;
            let Some(edit) = edit.filter(|_| page_key(&owner, &context).is_some()) else {
                return Ok(String::new());
            };
            if !owner.can_access_action_page(&context, "edit").await? {
                return Ok(String::new());
            }
            edit.resolve(&context).await
        }
    })
}

/// The record being copied, which the action's own context holds.
fn source_record<M: Model>(context: &Context) -> laravel::Result<Arc<M>> {
    if let Some(record) = context.replica_source::<M>()? {
        return Ok(record);
    }
    if !context.has_mount_owner() {
        return Err(laravel::abort(404));
    }
    context.mount_owner().subject::<M>()?.or_abort(404)
}

/// `context` with the record being copied as its subject.
fn with_source<M: Model>(context: &Context) -> laravel::Result<Context> {
    let record = source_record::<M>(context)?;
    Ok(context.form_parent().for_record(Some((*record).clone())))
}

/// The field and column names of the excluded attributes.
async fn excluded_columns<M: Model>(
    excluded: Option<&Prop<Vec<AttributeName>>>,
    context: &Context,
) -> laravel::Result<Vec<(&'static str, &'static str)>> {
    let Some(excluded) = excluded else {
        return Ok(Vec::new());
    };
    excluded
        .resolve(context)
        .await?
        .iter()
        .map(|attribute| {
            let field = attribute.resolve::<M>()?;
            M::META
                .columns
                .iter()
                .find(|column| column.field == field)
                .map(|column| (column.field, column.name))
                .ok_or_else(|| laravel::Error::msg(format!("the model has no attribute [{field}]")))
        })
        .collect()
}

/// Decodes callback replacements as an import does, retaining the columns to omit when applying
/// them after replication. An excluded attribute is replaced only if the callback supplies it.
async fn changed<M: Model>(
    context: &Context,
    record: &M,
    except: &[&'static str],
    mutate: &Transform,
) -> laravel::Result<Option<(M, Vec<&'static str>)>> {
    let mut data = Map::new();
    for column in M::META.columns {
        if !except.contains(&column.name) {
            data.insert(
                column.name.to_owned(),
                attribute_value((column.value)(record))?,
            );
        }
    }
    let mutated = mutate(context.clone(), data.clone()).await?;
    if let Some(name) = mutated
        .keys()
        .find(|name| !M::META.columns.iter().any(|column| column.name == *name))
    {
        return Err(laravel::Error::msg(format!(
            "the model has no attribute [{name}]"
        )));
    }
    // Apply only what the callback changed, so the copy never takes the original's key.
    let changes = mutated
        .into_iter()
        .filter(|(name, value)| *name != M::META.key.name() && data.get(name) != Some(value))
        .collect::<BTreeMap<_, _>>();
    if changes.is_empty() {
        return Ok(None);
    }
    let columns = M::META
        .columns
        .iter()
        .map(|field| {
            changes
                .get(field.name)
                .map_or_else(|| col(field.name), super::imports::expression)
                .alias(field.name)
        })
        .collect::<Vec<_>>();
    let decoded = context
        .new_query::<M>()?
        .filter(M::META.key.expr().eq(M::META.key.get(record).clone()))
        .untyped()
        .select(columns)
        .first::<M>()
        .await?
        .or_abort(404)?;
    let except = M::META
        .columns
        .iter()
        .filter(|column| !changes.contains_key(column.name))
        .map(|column| column.name)
        .collect();
    Ok(Some((decoded, except)))
}

/// Fills a new record with a model's columns except its key, its timestamps and `except`.
struct Replica<M> {
    record: M,
    except: Vec<&'static str>,
    replacements: Option<(M, Vec<&'static str>)>,
}

impl<M: Model> Fill<M> for Replica<M> {
    fn __fill(self, values: &mut Assignments<M>) {
        self.record.__replicate(values, &self.except);
        if let Some((record, except)) = self.replacements {
            // Native replication still drops the key and timestamps from replacements.
            record.__replicate(values, &except);
        }
    }
}

/// Checks the loaded schema, omits excluded root attributes at their mapped state paths and
/// clears collection identities, so saving creates new owned records.
async fn prepare_copy<M: Model>(
    context: &Context,
    schema: &Schema,
    data: &mut Map<String, Value>,
    excluded: &[(&str, &str)],
) -> laravel::Result<()> {
    let tree = copy_tree(context, schema, data).await?;
    check_linked_layouts(&tree)?;
    for (index, field, path) in tree.fields().rev() {
        if field.base().attribute.as_ref().is_some_and(|attribute| {
            attribute.belongs_to::<M>()
                && excluded.iter().any(|(_, column)| *column == attribute.name())
        }) && !tree.ancestors(index).iter().any(|ancestor| {
            let entry = &tree.entries[*ancestor];
            entry.item.is_some()
                || matches!(entry.component.as_ref().map(|component| &*component.0), Some(Inner::Node(node)) if node.relationship.is_some())
        }) {
            if let Some((parent, name)) = path.rsplit_once('.') {
                if let Some(Value::Object(parent)) = value_at(data, parent) {
                    parent.remove(name);
                }
            } else {
                data.remove(path);
            }
        }
        // `type` selects an item's schema. Other selectors identify records.
        let Some(identity) = field
            .item_identity()
            .filter(|identity| field.item_schema().is_some() && *identity != "type")
        else {
            continue;
        };
        if let Some(Value::Array(items)) = value_at(data, path) {
            for item in items.iter_mut().filter_map(Value::as_object_mut) {
                item.insert(identity.to_owned(), Value::Null);
            }
        }
    }
    Ok(())
}

async fn copy_tree(
    context: &Context,
    schema: &Schema,
    data: &Map<String, Value>,
) -> laravel::Result<tree::Tree> {
    // A loaded collection lists its items. The tree reads them by key, here their index.
    let state = FormState::new(keyed_items(data.clone()));
    let mut context = context.clone();
    context.converts_for = None;
    tree::resolve(
        schema,
        &[],
        &[],
        Mode::Live {
            context: &context,
            state: &state,
            discover_hidden_schemas: true,
            schemas_hidden: false,
        },
    )
    .await
}

/// Checks the actual request tree, including dynamic schemas and each collection item.
fn check_linked_layouts(tree: &tree::Tree) -> laravel::Result<()> {
    for entry in &tree.entries {
        if let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            && let Some(relationship) = node
                .relationship
                .as_ref()
                .filter(|relationship| relationship.linked)
        {
            return Err(laravel::Error::msg(format!(
                "A replicate form cannot edit the linked [{}] record. The copy keeps the same link.",
                relationship.name
            )));
        }
    }
    Ok(())
}

/// `data` with each list of items as an object keyed by the item's index.
fn keyed_items(mut data: Map<String, Value>) -> Map<String, Value> {
    for value in data.values_mut() {
        *value = match value.take() {
            Value::Array(items) if !items.is_empty() && items.iter().all(Value::is_object) => {
                Value::Object(
                    items
                        .into_iter()
                        .enumerate()
                        .map(|(index, item)| {
                            let Value::Object(item) = item else {
                                unreachable!("an item is an object")
                            };
                            (index.to_string(), Value::Object(keyed_items(item)))
                        })
                        .collect(),
                )
            }
            Value::Object(nested) => Value::Object(keyed_items(nested)),
            other => other,
        };
    }
    data
}

/// The value at a state path of `keyed_items()` in the loaded data, reading item indexes in lists.
fn value_at<'a>(data: &'a mut Map<String, Value>, path: &str) -> Option<&'a mut Value> {
    let mut segments = path.split('.');
    let mut value = data.get_mut(segments.next()?)?;
    for segment in segments {
        value = match value {
            Value::Object(nested) => nested.get_mut(segment)?,
            Value::Array(items) => items.get_mut(segment.parse::<usize>().ok()?)?,
            _ => return None,
        };
    }
    Some(value)
}

/// A linked record, such as an order's customer, is independent of the copy, which keeps the
/// same link.
fn linked_problem(components: &[crate::schemas::Component]) -> Option<String> {
    components.iter().find_map(|component| match &*component.0 {
        Inner::Node(node) => {
            if let Some(relationship) = node.relationship.as_ref().filter(|relationship| relationship.linked)
            {
                return Some(format!(
                    "A replicate form cannot edit the linked [{}] record. The copy keeps the same link.",
                    relationship.name
                ));
            }
            linked_problem(&node.schema.value()?.components)
        }
        Inner::Field(field) => linked_problem(&field.item_schema()?.value()?.components),
        Inner::Form(_) => None,
    })
}
