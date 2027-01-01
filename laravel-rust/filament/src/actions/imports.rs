//! CSV columns, importer definitions and the per-row lifecycle.

pub(super) mod csv;
mod import_column;
mod relationship;
mod save;

pub(crate) use save::expression;

use std::collections::BTreeMap;
use std::fmt;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::db::Builder;
use laravel::model::Model;
use laravel::validation::{Rules, ValidationError};
use serde::Serialize;
use serde_json::{Map, Value};

use crate::notifications::Notification;
use crate::persistence::model::ColumnBinding;
use crate::resources::Resource;
use crate::schemas::Component;
use crate::{Context, localization};
pub use import_column::ImportColumn;
pub(super) use import_column::{normalize, text};
pub use relationship::IntoRelationshipLookup;

type Data = Map<String, Value>;
type Bindings = BTreeMap<String, Option<ColumnBinding>>;
type Relationships = BTreeMap<String, relationship::Related>;

/// An intentional, user-facing error in a single row. Other errors are never exported verbatim.
#[derive(Debug)]
pub struct RowImportFailed(String);
impl RowImportFailed {
    /// The message included in the requester's failed-rows CSV.
    #[must_use]
    pub fn new(message: impl Into<String>) -> Self {
        Self(message.into())
    }
}
impl fmt::Display for RowImportFailed {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}
impl std::error::Error for RowImportFailed {}

/// The operation selected by [`Importer::resolve_record`].
#[derive(Debug)]
pub enum ImportRecord<M> {
    /// Insert a new record.
    Create,
    /// Refresh, lock and authorize this record before filling it.
    Update(M),
    /// Leave the database unchanged and count this row as skipped.
    Skip,
}

/// A single row, with original CSV headings and separately mapped import fields.
pub struct ImportRow<M: Model> {
    context: Context,
    query: Builder<M>,
    record: Option<M>,
    original: Data,
    /// Values after casting, available before validation and record resolution.
    pub data: Data,
    /// Pending assignments, populated during fill and checked before persistence.
    pub attributes: Data,
}
impl<M: Model> fmt::Debug for ImportRow<M> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ImportRow").finish_non_exhaustive()
    }
}
impl<M: Model> ImportRow<M> {
    /// The scoped model query for matching records.
    pub fn query(&self) -> Builder<M> {
        self.query.clone()
    }
    /// The current request, caller and subject.
    #[must_use]
    pub fn context(&self) -> &Context {
        &self.context
    }
    /// The stored record on update, or the saved record after persistence.
    #[must_use]
    pub fn record(&self) -> Option<&M> {
        self.record.as_ref()
    }
    /// Original, uncast cells.
    #[must_use]
    pub fn original_data(&self) -> &Data {
        &self.original
    }
    /// Submitted options with trusted action settings applied.
    #[must_use]
    pub fn options(&self) -> &Data {
        self.context.arguments()
    }
}

macro_rules! hook {
    ($method:ident, $docs:literal) => {
        #[doc = $docs]
        fn $method(
            &self,
            _row: &mut ImportRow<M>,
        ) -> impl Future<Output = laravel::Result<()>> + Send {
            async { Ok(()) }
        }
    };
}

/// A model's CSV import definition. Hooks run inside the row transaction.
pub trait Importer<M: Model>: Send + Sync + 'static {
    /// The panel's authenticated model and notification recipient.
    type User: Authenticatable + Model;
    /// The fields available for mapping, in example order.
    fn columns(&self) -> Vec<ImportColumn>;
    /// Additional validated fields in the import dialog.
    fn options_form_components(&self) -> Vec<Component> {
        Vec::new()
    }
    /// Checks whether the caller may create a record, in addition to the resource policy.
    fn authorize_create(
        &self,
        _user: &Self::User,
    ) -> impl Future<Output = laravel::Result<Access>> + Send {
        async { Ok(Access::allow()) }
    }
    /// Checks the refreshed record before any update, in addition to the resource policy.
    fn authorize_view(
        &self,
        _user: &Self::User,
        _record: &M,
    ) -> impl Future<Output = laravel::Result<Access>> + Send {
        async { Ok(Access::allow()) }
    }
    /// Checks whether the caller may edit the locked record, in addition to the resource policy.
    fn authorize_edit(
        &self,
        _user: &Self::User,
        _record: &M,
    ) -> impl Future<Output = laravel::Result<Access>> + Send {
        async { Ok(Access::allow()) }
    }
    /// Selects an operation after casts, before validation. Defaults to creating a record.
    fn resolve_record(
        &self,
        _row: &ImportRow<M>,
    ) -> impl Future<Output = laravel::Result<ImportRecord<M>>> + Send {
        async { Ok(ImportRecord::Create) }
    }
    /// Customizes the row's native validation rules, labels and messages.
    fn validation_rules(&self, _row: &ImportRow<M>, rules: Rules) -> Rules {
        rules
    }
    hook!(before_validate, "Runs before validating the mapped data.");
    hook!(after_validate, "Runs after successful validation.");
    hook!(before_fill, "Runs before filling the record's attributes.");
    hook!(after_fill, "Runs after filling the record's attributes.");
    hook!(before_save, "Runs before the create or update hook.");
    hook!(before_create, "Runs before inserting a record.");
    hook!(before_update, "Runs before updating a record.");
    hook!(
        after_save,
        "Runs after saving the record and its relationships."
    );
    hook!(after_create, "Runs after inserting and saving a record.");
    hook!(after_update, "Runs after updating and saving a record.");
    /// Title of the requester's database notification.
    fn completed_notification_title(&self) -> String {
        localization::get("filament-actions::import.notifications.completed.title")
    }
    /// Plain text displayed before any failed-rows link.
    fn completed_notification_body(&self, rows: usize, failed: usize, skipped: usize) -> String {
        let mut lines = vec![localization::replace(
            "filament-actions::import.notifications.completed.body",
            &[("count", rows.to_string())],
        )];
        if failed > 0 {
            lines.push(localization::replace(
                "filament-actions::import.notifications.completed.failed",
                &[("count", failed.to_string())],
            ));
        }
        if skipped > 0 {
            lines.push(localization::replace(
                "filament-actions::import.notifications.completed.skipped",
                &[("count", skipped.to_string())],
            ));
        }
        lines.join(" ")
    }
    /// Customizes the completed notification after the failed-rows link has been added.
    fn modify_completed_notification(
        &self,
        notification: Notification,
        _rows: usize,
        _failed: usize,
        _skipped: usize,
    ) -> Notification {
        notification
    }
}

pub(super) async fn import_row<M: Model + Serialize, I: Importer<M>>(
    context: &Context,
    resource: Option<&Resource<M, I::User>>,
    user: &I::User,
    importer: &I,
    columns: &[ImportColumn],
    original: Data,
    mapped: Data,
) -> laravel::Result<bool> {
    let query = match resource {
        Some(resource) => context.scope_query(resource.scoped(user, None)?)?,
        None => context.new_query()?,
    };
    let mut row = ImportRow {
        context: context.for_record::<M>(None).with_state(mapped.clone()),
        query,
        record: None,
        original,
        data: Data::new(),
        attributes: Data::new(),
    };
    for column in columns {
        let name = column.get_name();
        if let Some(value) = mapped.get(name) {
            row.data.insert(
                name.to_owned(),
                column
                    .convert(&row.context, value.as_str().or_abort(422)?)
                    .await?,
            );
        }
    }
    row.context = row.context.with_state(row.data.clone());
    if !resolve_record(&mut row, resource, user, importer).await? {
        return Ok(false);
    }
    let creating = row.record.is_none();
    row.context = row.context.for_record(row.record.clone());
    let mapped = columns
        .iter()
        .filter(|column| row.data.contains_key(column.get_name()))
        .collect::<Vec<_>>();
    let bindings = authorize_columns(&row, resource, user, columns, &mapped).await?;

    importer.before_validate(&mut row).await?;
    let mut related = validate(&mut row, importer, &mapped).await?;
    importer.after_validate(&mut row).await?;

    importer.before_fill(&mut row).await?;
    fill(&mut row, &mapped, &mut related).await?;
    importer.after_fill(&mut row).await?;

    importer.before_save(&mut row).await?;
    if creating {
        importer.before_create(&mut row).await?;
    } else {
        importer.before_update(&mut row).await?;
    }
    persist(&mut row, resource, user, &mapped, bindings, related).await?;
    importer.after_save(&mut row).await?;
    if creating {
        importer.after_create(&mut row).await?;
    } else {
        importer.after_update(&mut row).await?;
    }
    Ok(true)
}

fn denied() -> RowImportFailed {
    RowImportFailed::new(localization::get(
        "filament-actions::import.failure_csv.denied",
    ))
}

async fn resolve_record<M: Model + Serialize, I: Importer<M>>(
    row: &mut ImportRow<M>,
    resource: Option<&Resource<M, I::User>>,
    user: &I::User,
    importer: &I,
) -> laravel::Result<bool> {
    row.record = match importer.resolve_record(row).await? {
        ImportRecord::Skip => return Ok(false),
        ImportRecord::Create => {
            if let Some(resource) = resource
                && !resource.can_create(user).await?
            {
                return Err(denied().into());
            }
            if !importer.authorize_create(user).await?.allowed() {
                return Err(denied().into());
            }
            None
        }
        ImportRecord::Update(record) => {
            let key = M::META.key.get(&record).clone();
            let query = match resource {
                Some(resource) => row
                    .context
                    .scope_query(resource.scoped(user, Some(&key))?)?,
                None => row.context.new_query()?,
            };
            let fresh = query
                .lock_for_update()
                .find(key)
                .await?
                .ok_or_else(denied)?;
            if let Some(resource) = resource
                && (!resource.can_view(user, &fresh).await?
                    || !resource.can_edit(user, &fresh).await?)
            {
                return Err(denied().into());
            }
            if !importer.authorize_view(user, &fresh).await?.allowed()
                || !importer.authorize_edit(user, &fresh).await?.allowed()
            {
                return Err(denied().into());
            }
            Some(fresh)
        }
    };
    Ok(true)
}

async fn authorize_columns<M: Model + Serialize, A: Authenticatable>(
    row: &ImportRow<M>,
    resource: Option<&Resource<M, A>>,
    user: &A,
    columns: &[ImportColumn],
    mapped: &[&ImportColumn],
) -> laravel::Result<Bindings> {
    let mut bindings = BTreeMap::new();
    for column in mapped {
        let binding = match resource {
            Some(resource) => {
                resource
                    .import_binding(user, &row.context, column.get_name())
                    .await?
            }
            None => None,
        };
        if let Some(case) = &column.case
            && !case.update_access(&row.context).await?.allowed()
        {
            return Err(denied().into());
        }
        bindings.insert(
            column.get_name().to_owned(),
            column.field.attribute.clone().or(binding),
        );
    }
    if row.record.is_none() {
        for column in columns {
            if !row.data.contains_key(column.get_name())
                && column.on_create.resolve(&row.context).await?
            {
                return Err(RowImportFailed::new(localization::replace(
                    "filament-actions::import.failure_csv.column_mapping_required_for_new_record",
                    &[("attribute", column.validation_label(&row.context).await?)],
                ))
                .into());
            }
        }
    }
    Ok(bindings)
}

async fn validate<M: Model + Serialize>(
    row: &mut ImportRow<M>,
    importer: &impl Importer<M>,
    mapped: &[&ImportColumn],
) -> laravel::Result<Relationships> {
    row.context = row.context.with_state(row.data.clone());
    let mut rules = Rules::new();
    let mut related = BTreeMap::new();
    for column in mapped {
        let name = column.get_name();
        let value = row.data.get_mut(name).or_abort(422)?;
        column.validate_enum(&row.context, value).await?;
        let mut field = match &column.case {
            Some(case) => case.resolve_rules(&row.context).await?,
            None => Vec::new(),
        };
        field.extend(column.rules.resolve(&row.context).await?);
        let nested = column.nested.resolve(&row.context).await?;
        if !field.is_empty() || !nested.is_empty() {
            rules = rules
                .field(name, field)
                .label(name, column.validation_label(&row.context).await?)
                .nullable(name);
        }
        if !nested.is_empty() {
            rules = rules.each_value(name, nested);
        }
        if column.relationship.is_some() && !column.ignores(&row.context, value).await? {
            related.insert(
                name.to_owned(),
                column.related::<M>(&row.context, value).await?,
            );
        }
    }
    match importer
        .validation_rules(row, rules)
        .validate(&row.data)
        .await
    {
        Ok(()) => Ok(related),
        Err(ValidationError::Invalid(errors)) => Err(errors.into()),
        Err(ValidationError::Failed(error)) => Err(error),
    }
}

async fn fill<M: Model>(
    row: &mut ImportRow<M>,
    mapped: &[&ImportColumn],
    related: &mut Relationships,
) -> laravel::Result<()> {
    row.context = row.context.with_state(row.data.clone());
    for column in mapped {
        let name = column.get_name();
        let value = row.data.get(name).or_abort(422)?;
        if column.ignores(&row.context, value).await? {
            continue;
        }
        if column.relationship.is_some()
            && related
                .get(name)
                .is_none_or(|previous| previous.state != *value)
        {
            related.insert(
                name.to_owned(),
                column.related::<M>(&row.context, value).await?,
            );
        }
        if let Some(fill) = &column.fill {
            row.attributes
                .extend(fill(row.context.clone(), value.clone()).await?);
        } else if column.relationship.is_none() {
            row.attributes.insert(name.to_owned(), value.clone());
        }
    }
    Ok(())
}

async fn persist<M: Model + Serialize, A: Authenticatable>(
    row: &mut ImportRow<M>,
    resource: Option<&Resource<M, A>>,
    user: &A,
    mapped: &[&ImportColumn],
    mut bindings: Bindings,
    mut related: Relationships,
) -> laravel::Result<()> {
    row.context = row.context.with_state(row.data.clone());
    let mut saves = Vec::new();
    let mut associations = BTreeMap::new();
    for column in mapped {
        let name = column.get_name();
        let value = row.data.get(name).or_abort(422)?;
        if column.ignores(&row.context, value).await? {
            continue;
        }
        if let Some(save) = &column.save {
            saves.push((save, value.clone()));
        }
        let Some(relationship) = &column.relationship else {
            continue;
        };
        let records = match related.remove(name) {
            Some(records) if records.state == *value => records,
            _ => column.related::<M>(&row.context, value).await?,
        };
        if let Some(foreign) = relationship.foreign
            && column.fill.is_none()
        {
            if let Some(associate) = records.associate {
                associations.insert(
                    foreign,
                    *associate
                        .downcast::<relationship::Associate<M>>()
                        .map_err(|_| laravel::abort(422))?,
                );
            } else {
                row.attributes.insert(foreign.to_owned(), Value::Null);
            }
        }
        if column.save.is_none()
            && let Some(attach) = &relationship.attach
        {
            saves.push((attach, records.keys));
        }
    }
    for name in row
        .attributes
        .keys()
        .map(String::as_str)
        .chain(associations.keys().copied())
    {
        if let Some(resource) = resource
            && !bindings.contains_key(name)
        {
            bindings.insert(
                name.to_owned(),
                resource.import_binding(user, &row.context, name).await?,
            );
        }
    }
    let (record, membership) = save::save(row, resource, user, &bindings, associations).await?;
    row.record = Some(record);
    row.context = row.context.for_record(row.record.clone());
    for (save, value) in saves {
        save(row.context.clone(), value).await?;
    }
    // A row that moved out of a nested resource's parent is refused and rolled back.
    if let (Some(membership), Some(record)) = (membership, &row.record) {
        membership
            .check(record)
            .await
            .map_err(|error| match error.status().as_u16() {
                404 => denied().into(),
                _ => error,
            })?;
    }
    Ok(())
}
