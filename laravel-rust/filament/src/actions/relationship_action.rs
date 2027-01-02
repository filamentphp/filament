use std::fmt;
use std::future::Future;
use std::sync::{Arc, OnceLock};

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::db::Builder;
use laravel::model::{Model, Relation};
use laravel::str::Str;
use serde::Serialize;
use serde_json::Value;

use super::PivotAttributes;
use super::api::Configuration;
use super::pivot_attributes::link_values;
use super::resource_action::{ActionAccess, ActionRecord, Prebuilt, Source};
use super::save_record::Data;
use super::{
    Action, ActionApi, ActionFailed, Exposed, HandlerKind, Placement, RegisteredAction,
    ResourceAbility,
};
use crate::context::ActionStop;
use crate::forms::{CallbackFuture, Form, RecordSelect, Select, SelectOptionLabel};
use crate::models::TenantOwnership;
use crate::notifications::Notification;
use crate::props::Prop;
use crate::resources::{AttributeName, Resource};
use crate::schemas::{Method, Modal, ModalConfiguration};
use crate::tree::lock;
use crate::{Attributes, Color, Context, Heroicon, Schema, Subject, Width};

/// Adds existing records to a belongs-to-many relationship.
pub type AttachAction<M, N> = RelationshipAction<M, N, true, true>;
/// Removes one link without deleting the related record.
pub type DetachAction<M, N> = RelationshipAction<M, N, false, true>;
/// Assigns existing records to the parent of a has-many relationship.
pub type AssociateAction<M, N> = RelationshipAction<M, N, true, false>;
/// Clears the nullable foreign key of a related record.
pub type DissociateAction<M, N> = RelationshipAction<M, N, false, false>;

type Hook = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;
type Write<N> = Arc<dyn Fn(Context, N) -> CallbackFuture<()> + Send + Sync>;
type Configure = Arc<dyn Fn(Select) -> Select + Send + Sync>;
type Columns = Prop<Vec<AttributeName<String>>>;
type Run<M> =
    Arc<dyn Fn(Context, Data, Option<TenantOwnership<M>>) -> CallbackFuture<()> + Send + Sync>;
type Bind<M, N> = Arc<
    dyn Fn(Select, Prop<AttributeName<String>>, Prop<bool>, Option<Columns>) -> RecordSelect<M, N>
        + Send
        + Sync,
>;

/// A list of searchable model fields, fixed or resolved at search time.
#[derive(Debug)]
pub struct RecordSelectSearchColumns(Columns);

impl<T: Into<AttributeName<String>>, const N: usize> From<[T; N]> for RecordSelectSearchColumns {
    fn from(columns: [T; N]) -> Self {
        Vec::from(columns).into()
    }
}

impl<T: Into<AttributeName<String>>> From<Vec<T>> for RecordSelectSearchColumns {
    fn from(columns: Vec<T>) -> Self {
        Self(Prop::fixed(columns.into_iter().map(Into::into).collect()))
    }
}

impl<F, Fut, C, T> From<F> for RecordSelectSearchColumns
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<C>> + Send + 'static,
    C: IntoIterator<Item = T>,
    T: Into<AttributeName<String>>,
{
    fn from(columns: F) -> Self {
        Self(Prop::from(move |context| {
            let result = columns(context);
            async move { Ok(result.await?.into_iter().map(Into::into).collect()) }
        }))
    }
}

/// A fixed title or a callback that labels a related record.
pub struct RecordTitle<N>(
    Arc<dyn Fn(Context, N) -> CallbackFuture<SelectOptionLabel> + Send + Sync>,
);

impl<N> fmt::Debug for RecordTitle<N> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("RecordTitle(..)")
    }
}

impl<N> From<&str> for RecordTitle<N> {
    fn from(title: &str) -> Self {
        Self::from(title.to_owned())
    }
}

impl<N> From<String> for RecordTitle<N> {
    fn from(title: String) -> Self {
        Self(Arc::new(move |_, _| {
            let title = title.clone();
            Box::pin(async move { Ok(title.into()) })
        }))
    }
}

impl<N, F, Fut, L> From<F> for RecordTitle<N>
where
    F: Fn(Context, N) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<L>> + Send + 'static,
    L: Into<SelectOptionLabel>,
{
    fn from(label: F) -> Self {
        Self(Arc::new(move |context, record| {
            let result = label(context, record);
            Box::pin(async move { result.await.map(Into::into) })
        }))
    }
}

/// A custom relationship write can succeed with `()` or veto the batch with `false`.
pub trait WriteResult {
    #[doc(hidden)]
    fn accepted(self) -> bool;
}

impl WriteResult for () {
    fn accepted(self) -> bool {
        true
    }
}

impl WriteResult for bool {
    fn accepted(self) -> bool {
        self
    }
}

#[derive(Clone)]
struct Process<M: Model, N: Model> {
    select: RecordSelect<M, N>,
    pivot_attributes: PivotAttributes,
    another: Prop<bool>,
    before: Option<Hook>,
    using: Option<Write<N>>,
    after: Option<Hook>,
}

impl<M: Model, N: Model> Process<M, N> {
    // A modal already has an action lifecycle. Direct and API calls need their own state.
    async fn run_shared(
        &self,
        mut context: Context,
        data: Data,
        ownership: Option<TenantOwnership<M>>,
    ) -> laravel::Result<Option<ActionStop>> {
        let state = Arc::default();
        context.action = Some(Arc::clone(&state));
        self.run(context, data, ownership).await?;
        Ok(lock(&state).feedback.take())
    }

    async fn run(
        &self,
        context: Context,
        data: Data,
        ownership: Option<TenantOwnership<M>>,
    ) -> laravel::Result<()> {
        let context = context.with_state(data.clone());
        if context.arguments().get("another") == Some(&Value::Bool(true))
            && !self.another.resolve(&context).await?
        {
            return Err(laravel::abort(403));
        }
        if let Some(before) = &self.before {
            before(context.clone()).await?;
        }
        let selected = self
            .select
            .selected(&context, data.get("recordId").unwrap_or(&Value::Null))
            .await?;
        let values = link_values(
            &self
                .pivot_attributes
                .validated(&context, &data, "", false)
                .await?,
        )?;
        for (record, pivot) in &selected {
            if let Some(write) = &self.using {
                // Hooks and earlier writes may have changed the shared form state.
                for attribute in self.pivot_attributes.iter() {
                    let name = attribute.name();
                    context.set(name, data.get(name).cloned().unwrap_or_default());
                }
                write(context.clone(), record.clone()).await?;
            } else {
                self.select
                    .write(&context, record.clone(), *pivot, &values)
                    .await?;
            }
        }
        if let Some(after) = &self.after {
            after(context.clone()).await?;
        }
        // A relationship's foreign key can also determine tenant ownership.
        if let Some(ownership) = ownership {
            let parent = context.subject::<M>()?.or_abort(404)?;
            ownership.check(&parent, true).await?;
        }
        if let Some(ownership) = TenantOwnership::<N>::for_model(&context)? {
            for (record, _) in selected {
                ownership.check(&record, true).await?;
            }
        }
        Ok(())
    }
}

struct Prepared<M: Model, N: Model> {
    action: Arc<Action>,
    process: Arc<Process<M, N>>,
    schema: Schema,
}

/// An action that changes links on a saved record.
#[derive(Clone)]
pub struct RelationshipAction<M: Model, N: Model, const LINK: bool, const PIVOT: bool> {
    action: Action,
    bind: Option<Bind<M, N>>,
    title: Option<Prop<AttributeName<String>>>,
    field: Select,
    authorize: Option<Configure>,
    modify: Option<Configure>,
    insensitive: Option<Prop<bool>>,
    customize: Option<Configure>,
    columns: Option<Columns>,
    duplicates: Prop<bool>,
    pivot_attributes: PivotAttributes,
    another: Prop<bool>,
    before: Option<Hook>,
    using: Option<Write<N>>,
    after: Option<Hook>,
    schema: Option<Schema>,
    api: Option<ActionApi<Data, bool>>,
    registered: Arc<OnceLock<Prepared<M, N>>>,
}

impl<M: Model, N: Model, const LINK: bool, const PIVOT: bool>
    RelationshipAction<M, N, LINK, PIVOT>
{
    const VERB: &'static str = match (LINK, PIVOT) {
        (true, true) => "attach",
        (false, true) => "detach",
        (true, false) => "associate",
        (false, false) => "dissociate",
    };

    /// Creates the default record picker and modal.
    #[must_use]
    pub fn new() -> Self {
        let (name, success) = match (LINK, PIVOT) {
            (true, true) => ("filament::actions::AttachAction", "attached"),
            (false, true) => ("filament::actions::DetachAction", "detached"),
            (true, false) => ("filament::actions::AssociateAction", "associated"),
            (false, false) => ("filament::actions::DissociateAction", "dissociated"),
        };
        let verb = Self::VERB;
        let mut action = Action::new(verb)
            .label(Prop::translated(format!(
                "filament-actions::{verb}.single.label"
            )))
            .color(if LINK { Color::Gray } else { Color::Danger })
            .modal(Modal::new().width(Width::Large))
            .success_notification_title(Prop::translated(format!(
                "filament-actions::{verb}.single.notifications.{success}.title"
            )))
            .resource_action(true)
            .with_handler_kind(HandlerKind::BuiltIn(
                name,
                ResourceAbility::Relationship { restricted: false },
            ));
        if !LINK {
            action = action.icon(Heroicon::XMark);
        }
        Self {
            action,
            bind: None,
            title: None,
            field: Select::new("recordId")
                .label(Prop::translated(format!(
                    "filament-actions::{verb}.single.modal.fields.record_id.label"
                )))
                .hidden_label(true)
                .required(true)
                .multiple(false)
                .searchable(true),
            authorize: None,
            customize: None,
            modify: None,
            insensitive: None,
            columns: None,
            duplicates: false.into(),
            pivot_attributes: PivotAttributes::default(),
            another: LINK.into(),
            before: None,
            using: None,
            after: None,
            schema: None,
            api: None,
            registered: Arc::default(),
        }
    }

    fn changed(mut self) -> Self {
        self.registered = Arc::default();
        self
    }

    /// Sets the owner of the relationship instead of inheriting the page record.
    #[must_use]
    pub fn record<Kind>(mut self, owner: impl Into<ActionRecord<M, Kind>>) -> Self {
        self.action = self.action.with_record(owner);
        self.changed()
    }

    /// Checks the owner before offering or changing links.
    #[must_use]
    pub fn authorize(mut self, authorized: impl Into<Prop<bool>>) -> Self {
        self.action = self.action.authorize(authorized);
        self.changed()
    }

    /// Sets the registered name instead of the default verb.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.action = self.action.key(key);
        self.changed()
    }

    /// Changes the trigger label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.action = self.action.label(label);
        self.changed()
    }

    /// Customizes the dialog or slide-over.
    #[must_use]
    pub fn modal(mut self, modal: impl ModalConfiguration) -> Self {
        self.action = self.action.modal(modal);
        self.changed()
    }

    /// Sets the relationship on the parent and the related model's title column.
    #[must_use]
    pub fn relationship(
        mut self,
        relation: impl Relation<M, Related = N>,
        title: impl Into<Prop<AttributeName<String>>>,
    ) -> Self {
        self.bind = Some(Arc::new(move |field, title, duplicates, columns| {
            RecordSelect::new(field, relation, title, LINK, PIVOT, duplicates, columns)
        }));
        self.record_title_attribute(title)
    }

    /// Changes the column used to label, sort and search related records.
    #[must_use]
    pub fn record_title_attribute(mut self, title: impl Into<Prop<AttributeName<String>>>) -> Self {
        self.title = Some(title.into());
        self.changed()
    }

    /// Replaces the option label, keeping the title column for ordering and search.
    #[must_use]
    pub fn record_title(mut self, title: impl Into<RecordTitle<N>>) -> Self {
        let title = title.into();
        self.field = self
            .field
            .get_option_label_from_record_using(move |context, record| (title.0)(context, record));
        self.changed()
    }

    /// Uses the title column for labels again.
    #[must_use]
    pub fn without_record_title(mut self) -> Self {
        self.field = self.field.without_get_option_label_from_record_using();
        self.changed()
    }

    /// Checks each proposed link or unlink before disclosure and again under lock.
    #[must_use]
    pub fn authorize_option_using<F, Fut, D>(mut self, authorize: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<D>> + Send + 'static,
        D: Into<Access>,
    {
        let authorize = Arc::new(authorize);
        self.authorize = Some(Arc::new(move |field| {
            let authorize = Arc::clone(&authorize);
            field.authorize_option_using(move |context, record| authorize(context, record))
        }));
        self.changed()
    }

    /// Removes the `authorize_option_using()` restriction.
    #[must_use]
    pub fn without_authorize_option_using(mut self) -> Self {
        self.authorize = None;
        self.changed()
    }

    /// Supplies the complete form, including `get_record_select()`.
    #[must_use]
    pub fn schema(mut self, schema: impl Into<Schema>) -> Self {
        self.schema = Some(schema.into());
        self.changed()
    }

    /// Restores the default single-field form.
    #[must_use]
    pub fn without_schema(mut self) -> Self {
        self.schema = None;
        self.changed()
    }

    fn picker(&self) -> RecordSelect<M, N> {
        let bind = self
            .bind
            .as_ref()
            .expect("a relationship action requires relationship()");
        let mut field = self.field.clone();
        if let Some(insensitive) = &self.insensitive {
            field = field.force_search_case_insensitive(insensitive.clone());
        }
        if let Some(customize) = &self.customize {
            field = customize(field);
        }
        if let Some(modify) = &self.modify {
            field = modify(field);
        }
        if let Some(authorize) = &self.authorize {
            field = authorize(field);
        }
        bind(
            field,
            self.title.clone().expect("title column"),
            self.duplicates.clone(),
            self.columns.clone(),
        )
    }

    /// Builds the picker for a custom schema.
    ///
    /// # Panics
    /// Panics unless the relationship is configured.
    #[must_use]
    pub fn get_record_select(&self) -> Select {
        self.picker().field
    }

    /// Publishes this action on the resource API when that API is enabled.
    #[must_use]
    pub fn api(mut self, configuration: impl Configuration<Data, bool>) -> Self {
        self.api = configuration.configure();
        self.changed()
    }

    /// Requires the caller's read identifier in addition to the mandatory lock.
    #[must_use]
    pub fn requires_read_identifier(mut self, required: bool) -> Self {
        self.action.requires_read_identifier = required;
        self.changed()
    }

    /// Runs once before the locked selection is checked.
    #[must_use]
    pub fn before<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.before = Some(Arc::new(move |context| Box::pin(callback(context))));
        self.changed()
    }

    /// Runs once after all writes, before commit.
    #[must_use]
    pub fn after<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after = Some(Arc::new(move |context| Box::pin(callback(context))));
        self.changed()
    }

    /// Replaces each write. Return `Ok(false)` or an error to roll back the batch.
    #[must_use]
    pub fn using<F, Fut, R: WriteResult>(mut self, callback: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.using = Some(Arc::new(move |context, record| {
            let result = callback(context, record);
            Box::pin(async move {
                if result.await?.accepted() {
                    Ok(())
                } else {
                    Err(ActionFailed.into())
                }
            })
        }));
        self.changed()
    }

    /// Restores the native relationship write.
    #[must_use]
    pub fn without_using(mut self) -> Self {
        self.using = None;
        self.changed()
    }

    /// Sets the success notification title.
    #[must_use]
    pub fn success_notification_title(mut self, title: impl Into<Prop<String>>) -> Self {
        self.action = self.action.success_notification_title(title);
        self.changed()
    }

    /// Changes the success notification.
    #[must_use]
    pub fn success_notification(mut self, notification: impl Into<Prop<Notification>>) -> Self {
        self.action = self.action.success_notification(notification);
        self.changed()
    }

    /// Suppresses the default success notification.
    #[must_use]
    pub fn without_success_notification_title(mut self) -> Self {
        self.action = self.action.without_success_notification_title();
        self.changed()
    }

    fn prepare(&self) -> Prepared<M, N> {
        let select = self.picker();
        select.check_pivot_attributes(&self.pivot_attributes);
        // A restriction set through `record_select()` applies unless the action sets its own.
        let ability = ResourceAbility::Relationship {
            restricted: select.field.restricts_options(),
        };
        let schema = self
            .schema
            .clone()
            .unwrap_or_else(|| Schema::new([select.field.clone()]));
        let process = Arc::new(Process {
            select,
            pivot_attributes: self.pivot_attributes.clone(),
            another: self.another.clone(),
            before: self.before.clone(),
            using: self.using.clone(),
            after: self.after.clone(),
        });
        let mut action = self.action.clone().schema(schema.clone());
        if self.using.is_some() {
            action.handler_kind = Some(HandlerKind::Using(ability));
        } else if let Some(HandlerKind::BuiltIn(_, built_in)) = &mut action.handler_kind {
            *built_in = ability;
        }
        Prepared {
            action: Arc::new(action),
            process,
            schema,
        }
    }

    fn registration(&self) -> laravel::Result<&Prepared<M, N>> {
        self.registered
            .get()
            .ok_or_else(|| laravel::Error::msg("relationship action is not registered here"))
    }

    /// Changes links on the explicit owner without publishing a shared action.
    ///
    /// # Errors
    /// Returns lookup, authorization, validation or write errors.
    pub async fn run_standalone<A: Authenticatable>(
        mut self,
        context: &Context,
        data: Data,
    ) -> laravel::Result<bool> {
        if self.api.is_some() {
            return Err(laravel::Error::msg(
                "register the relationship action to expose it through the API",
            ));
        }
        let user = context.request().user::<A>().await?.or_abort(401)?;
        let key = self.action.record_key::<M>(context).await?;
        self.action.source = Source::Standalone(None);
        let records = super::ActionRecords {
            resource: None,
            access: &user,
            context,
        };
        Box::pin(Self::execute(&self.prepare(), records, key, data, None)).await
    }

    /// Runs the registered action against a freshly locked parent. Returns `false` for a
    /// reported failure, partial success or unknown outcome, without rolling back the write.
    ///
    /// # Errors
    /// Returns registration, authorization, lookup, validation and write errors.
    pub async fn run<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        data: Data,
    ) -> laravel::Result<bool> {
        let context = Context::for_caller(access).await?;
        let records = super::ActionRecords {
            resource: Some(resource),
            access,
            context: &context,
        };
        Box::pin(Self::execute(
            self.registration()?,
            records,
            key,
            data,
            None,
        ))
        .await
    }

    /// Runs only if the read identifier still matches the parent.
    ///
    /// # Errors
    /// Returns the errors of `run()` and rejects stale identifiers.
    pub async fn run_with_read_identifier<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        data: Data,
        identifier: &str,
    ) -> laravel::Result<bool> {
        let context = Context::for_caller(access).await?;
        let records = super::ActionRecords {
            resource: Some(resource),
            access,
            context: &context,
        };
        Box::pin(Self::execute(
            self.registration()?,
            records,
            key,
            data,
            Some(identifier),
        ))
        .await
    }

    async fn execute<A: Authenticatable>(
        prepared: &Prepared<M, N>,
        records: super::ActionRecords<'_, M, A>,
        key: M::Key,
        data: Data,
        identifier: Option<&str>,
    ) -> laravel::Result<bool> {
        prepared.action.check_registration(records.resource)?;
        if let Some(resource) = records.resource {
            resource.authorize_view_any(records.access).await?;
        }
        let feedback = records
            .with_record(
                key,
                &prepared.action,
                None,
                identifier,
                async |parent, _| {
                    if let Some(resource) = records.resource {
                        resource.authorize_view(records.access, &parent).await?;
                        resource.authorize_edit(records.access, &parent).await?;
                    }
                    let context = records.context.for_record(Some(parent));
                    if !prepared.action.is_authorized(&context).await? {
                        return Err(laravel::abort(403));
                    }
                    let pivot_attributes = &prepared.process.pivot_attributes;
                    if !pivot_attributes.is_empty() {
                        pivot_attributes.writable(&context, &data, "").await?;
                    }
                    let (input, tree) = Form::new("input")
                        .schema(prepared.schema.clone())
                        .action_input(&context, &data)
                        .await?;
                    let mut input: Data = serde_json::from_value(input)?;
                    // A direct call can supply a pivot attribute without a form field.
                    // Never restore a value excluded by a field's submission rules.
                    for attribute in pivot_attributes.iter() {
                        let name = attribute.name();
                        if let Some(value) = data.get(name)
                            && tree.fields_at(name).next().is_none()
                        {
                            input.insert(name.to_owned(), value.clone());
                        }
                    }
                    prepared
                        .process
                        .run_shared(context, input, records.ownership()?)
                        .await
                },
            )
            .await?;
        Ok(feedback.is_none())
    }

    /// Binds a button to the saved subject or current resource page record.
    ///
    /// # Errors
    /// Returns an error unless the definition is registered on this resource.
    pub fn for_subject<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
    ) -> laravel::Result<Action> {
        let registered = self.registration()?;
        self.modal_placement(Arc::clone(&registered.process))
            .place(&registered.action, Some(resource))
    }

    pub(super) fn into_inline(self) -> (Action, RelationshipPlacement<M>) {
        assert!(
            self.api.is_none(),
            "register the relationship action to expose it through the API"
        );
        let prepared = self.prepare();
        (
            Arc::unwrap_or_clone(prepared.action),
            self.modal_placement(prepared.process),
        )
    }

    fn modal_placement(&self, process: Arc<Process<M, N>>) -> RelationshipPlacement<M> {
        let (heading, failure) = match (LINK, PIVOT) {
            (true, true) => (
                "filament-actions::attach.single.modal.heading",
                "filament-actions::attach.single.notifications.failed.title",
            ),
            (false, true) => (
                "filament-actions::detach.single.modal.heading",
                "filament-actions::detach.single.notifications.failed.title",
            ),
            (true, false) => (
                "filament-actions::associate.single.modal.heading",
                "filament-actions::associate.single.notifications.failed.title",
            ),
            (false, false) => (
                "filament-actions::dissociate.single.modal.heading",
                "filament-actions::dissociate.single.notifications.failed.title",
            ),
        };
        RelationshipPlacement {
            verb: Self::VERB,
            link: LINK,
            failure,
            heading: Prop::translated_with(
                heading,
                vec![("label", process.select.name().singular().headline())],
            ),
            another: self.another.clone(),
            run: Arc::new(move |context, data, ownership| {
                let process = Arc::clone(&process);
                Box::pin(async move { process.run(context, data, ownership).await })
            }),
        }
    }
}

// The host knows the owner model and caller, but not the picker's related model.
pub(super) struct RelationshipPlacement<M: Model> {
    verb: &'static str,
    link: bool,
    failure: &'static str,
    heading: Prop<String>,
    another: Prop<bool>,
    run: Run<M>,
}

impl<M: Model> RelationshipPlacement<M> {
    pub(super) fn place<A: ActionAccess>(
        &self,
        definition: &Arc<Action>,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Action> {
        let run = Arc::clone(&self.run);
        let resolve = Prebuilt::form_resolver(definition, resource);
        let method = Method::write(move |context, input: Data| {
            let run = Arc::clone(&run);
            let owner = resolve(&context);
            async move {
                let ownership = match owner? {
                    Some(owner) => owner.tenant_ownership()?,
                    None => TenantOwnership::for_model(&context)?,
                };
                run(context, input, ownership).await
            }
        });
        let (action, mut defaults) = Prebuilt::bind_locked(
            definition,
            resource,
            method,
            // Changing a relationship edits the parent record.
            |owner, user, parent| {
                Box::pin(async move {
                    let parent = parent.or_abort(404)?;
                    let view = owner.view_authorization_response(user, parent).await?;
                    if !view.allowed() {
                        return Ok(view);
                    }
                    owner.edit_authorization_response(user, parent).await
                })
            },
            self.failure,
        )?;
        defaults.form_subject = Some(Subject::of::<M>().resolve_using(|context| async move {
            Ok((*context.mount_owner().subject::<M>()?.or_abort(404)?).clone())
        }));
        defaults.primary_submit_for_gray_trigger = self.link;
        defaults.heading = Some(self.heading.clone());
        let verb = self.verb;
        let label = Prop::translated(format!(
            "filament-actions::{verb}.single.modal.actions.{verb}.label"
        ));
        let another = (self.another.value() != Some(&false)).then(|| {
            Action::new(format!("{verb}Another"))
                .label(Prop::translated(format!(
                    "filament-actions::{verb}.single.modal.actions.{verb}_another.label"
                )))
                .color(Color::Gray)
                .submit()
                .arguments([("another", true)])
                .reset_form_after_submit([])
                .visible(self.another.clone())
        });
        let mut action = action.modal(move |mut modal: Modal| {
            modal.with_submit_defaults(label, another);
            modal.surface.submit_another = true;
            modal
        });
        action.prebuilt = Some(Box::new(defaults));
        Ok(action)
    }
}

impl<M: Model, N: Model, const PIVOT: bool> RelationshipAction<M, N, true, PIVOT> {
    /// Accepts a list of existing records instead of one key.
    #[must_use]
    pub fn multiple(mut self, multiple: impl Into<Prop<bool>>) -> Self {
        self.field = self.field.multiple(multiple);
        self.changed()
    }

    /// Loads a first page before the user searches.
    #[must_use]
    pub fn preload_record_select(mut self, preload: impl Into<Prop<bool>>) -> Self {
        self.field = self.field.preload(preload);
        self.changed()
    }

    /// Customizes the record picker.
    #[must_use]
    pub fn record_select(
        mut self,
        callback: impl Fn(Select) -> Select + Send + Sync + 'static,
    ) -> Self {
        self.customize = Some(Arc::new(callback));
        self.changed()
    }

    /// Removes the picker customization.
    #[must_use]
    pub fn without_record_select(mut self) -> Self {
        self.customize = None;
        self.changed()
    }

    /// Restricts options, label lookups and writes. Only searches pass a search term.
    #[must_use]
    pub fn record_select_options_query<F, Fut>(mut self, modify: F) -> Self
    where
        F: Fn(Context, Builder<N>, Option<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Builder<N>>> + Send + 'static,
    {
        let modify = Arc::new(modify);
        self.modify = Some(Arc::new(move |field| {
            let modify = Arc::clone(&modify);
            field.relationship_modify_query_using(move |context, query, search| {
                modify(context, query, search)
            })
        }));
        self.changed()
    }

    /// Uses the unmodified relationship options query.
    #[must_use]
    pub fn without_record_select_options_query(mut self) -> Self {
        self.modify = None;
        self.changed()
    }

    /// Searches these related model columns instead of just the title attribute.
    #[must_use]
    pub fn record_select_search_columns(
        mut self,
        columns: impl Into<RecordSelectSearchColumns>,
    ) -> Self {
        self.columns = Some(columns.into().0);
        self.changed()
    }

    /// Searches the title column again.
    #[must_use]
    pub fn without_record_select_search_columns(mut self) -> Self {
        self.columns = None;
        self.changed()
    }

    /// Overrides the select's search case sensitivity.
    #[must_use]
    pub fn force_search_case_insensitive(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.insensitive = Some(condition.into());
        self.changed()
    }

    /// Uses the select's default search case sensitivity again.
    #[must_use]
    pub fn without_force_search_case_insensitive(mut self) -> Self {
        self.insensitive = None;
        self.changed()
    }
}

impl<M: Model, N: Model, const LINK: bool> RelationshipAction<M, N, LINK, true> {
    /// Allows repeated attachments and targets detachments by unique numeric pivot ID.
    #[must_use]
    pub fn allow_duplicates(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.duplicates = condition.into();
        self.changed()
    }
}

impl<M: Model, N: Model> AttachAction<M, N> {
    /// Replaces the attributes that may be written to each new join row.
    /// Their rules, options and access decisions apply even with a custom schema or write.
    #[must_use]
    pub fn allow_pivot_attributes(
        mut self,
        attributes: impl IntoIterator<Item = impl Attributes>,
    ) -> Self {
        self.pivot_attributes = PivotAttributes::new(attributes);
        self.changed()
    }

    /// Enables the additional submit button that resets the form.
    #[must_use]
    pub fn attach_another(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.another = condition.into();
        self.changed()
    }
}

impl<M: Model, N: Model> AssociateAction<M, N> {
    /// Enables the additional submit button that resets the form.
    #[must_use]
    pub fn associate_another(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.another = condition.into();
        self.changed()
    }
}

impl<M: Model, N: Model, const LINK: bool, const PIVOT: bool> Default
    for RelationshipAction<M, N, LINK, PIVOT>
{
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model, N: Model, const LINK: bool, const PIVOT: bool> fmt::Debug
    for RelationshipAction<M, N, LINK, PIVOT>
{
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RelationshipAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}

impl<M: Model + Serialize, N: Model, A: Authenticatable, const LINK: bool, const PIVOT: bool>
    RegisteredAction<Resource<M, A>> for RelationshipAction<M, N, LINK, PIVOT>
{
    fn definition(&self) -> Arc<Action> {
        let registered = self.registered.get_or_init(|| {
            let mut prepared = self.prepare();
            if let Some(api) = &self.api {
                let process = Arc::clone(&prepared.process);
                let action = Arc::make_mut(&mut prepared.action);
                let mut api = api.clone();
                api.pivot_attributes = self.pivot_attributes.clone();
                action.api = Some(Arc::new(Exposed::<M, A>::relationship(
                    action,
                    api,
                    move |context, data, ownership| {
                        let process = Arc::clone(&process);
                        Box::pin(async move { process.run_shared(context, data, ownership).await })
                    },
                )));
            }
            prepared
        });
        Arc::clone(&registered.action)
    }

    fn placement(&self) -> Option<Placement<Resource<M, A>>> {
        let action = self.clone();
        Some(Arc::new(move |resource| action.for_subject(resource)))
    }
}
