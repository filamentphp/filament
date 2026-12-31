//! Values stored on the link between a related record and its owner, such as a member's role.

use std::collections::{HashMap, HashSet};
use std::sync::Arc;

use laravel::db::{Builder, FromRow, Row, Values, col, exists};
use laravel::model::{AnyRelation, JoinTable, Model};
use laravel::validation::InvalidInput;
use laravel_core::error::ErrorInternals;
use serde_json::{Map, Value};

use crate::{Attribute, Attributes, Context, attribute, localization};

/// The attributes an action may write to a join row. Fields never grant writes by themselves.
#[derive(Clone, Default)]
pub(crate) struct PivotAttributes(Arc<[Attribute]>);

impl PivotAttributes {
    pub(crate) fn new(attributes: impl IntoIterator<Item = impl Attributes>) -> Self {
        Self(attributes.into_iter().map(Attributes::attribute).collect())
    }

    pub(crate) fn is_empty(&self) -> bool {
        self.0.is_empty()
    }

    pub(crate) fn iter(&self) -> impl Iterator<Item = &Attribute> {
        self.0.iter()
    }

    /// Checks that each attribute names a distinct, non-key column of `table`'s join row.
    pub(crate) fn check(&self, table: &JoinTable) -> laravel::Result<()> {
        let mut names = HashSet::new();
        for attribute in self.iter() {
            let name = attribute.name();
            if !valid_pivot_column(table, name)
                || name.eq_ignore_ascii_case("id")
                || name.eq_ignore_ascii_case("recordId")
                || !names.insert(name.to_ascii_lowercase())
            {
                return Err(laravel::Error::msg(format!(
                    "invalid or duplicate pivot attribute [{name}]"
                )));
            }
            if !declares_pivot_column(table, name) {
                return Err(laravel::Error::msg(format!(
                    "declare pivot column [{name}] on the relationship's join row"
                )));
            }
        }
        Ok(())
    }

    /// The attributes the caller may write, given `context` with the owner as its subject.
    /// Values at `prefix` followed by the name are rejected when the caller may not write them.
    pub(crate) async fn writable(
        &self,
        context: &Context,
        input: &Map<String, Value>,
        prefix: &str,
    ) -> laravel::Result<Vec<&Attribute>> {
        let mut writable = Vec::new();
        for attribute in self.iter() {
            let name = attribute.name();
            let path = format!("{prefix}{name}");
            let mut access = attribute.view_access(context).await?;
            if access.allowed() {
                access = attribute.update_access(context).await?;
            } else if context
                .submitted_fields
                .as_ref()
                .is_some_and(|fields| fields.contains(&path))
            {
                // Disabled fields can echo their filled value, but hidden attributes must not be sent.
                return Err(InvalidInput::new()
                    .with(
                        path,
                        localization::get("filament-forms::validation.form.unauthorized"),
                    )
                    .into());
            }
            if access.allowed() {
                writable.push(attribute);
            } else if input.contains_key(name)
                && let Some(message) = attribute::denial_message(access)
            {
                return Err(InvalidInput::new().with(path, message).into());
            }
        }
        Ok(writable)
    }

    /// Validates the values the caller may write. With `partial`, omitted values stay unchanged.
    pub(crate) async fn validated(
        &self,
        context: &Context,
        input: &Map<String, Value>,
        prefix: &str,
        partial: bool,
    ) -> laravel::Result<Map<String, Value>> {
        if self.is_empty() {
            return Ok(Map::new());
        }
        let mut writable = self.writable(context, input, prefix).await?;
        let mut values = Map::new();
        for attribute in &writable {
            let name = attribute.name();
            if let Some(value) = input.get(name) {
                values.insert(name.to_owned(), value.clone());
            }
        }
        if partial {
            writable.retain(|attribute| values.contains_key(attribute.name()));
        }
        attribute::validate_input(context, &writable, &values)
            .await
            .map_err(|error| prefixed(error, prefix))?;
        // A `Json<Vec<String>>` column stores its list as JSON text, which `pivot_fill()` decodes.
        for attribute in &writable {
            if attribute.holds_list()
                && let Some(value) = values.get_mut(attribute.name())
                && value
                    .as_array()
                    .is_some_and(|items| items.iter().all(Value::is_string))
            {
                *value = Value::String(value.to_string());
            }
        }
        if let Err(name) = pivot_values(&values) {
            return Err(InvalidInput::new()
                .with(
                    format!("{prefix}{name}"),
                    localization::get("filament-forms::validation.invalid_type"),
                )
                .into());
        }
        Ok(values)
    }

    /// Validates the `pivot` values of a related record's save. `fields` are the attribute
    /// names of the submitted pivot fields, and `table` is `None` outside a many-to-many
    /// relationship.
    pub(crate) async fn for_save(
        &self,
        owner: &Context,
        table: Option<&JoinTable>,
        fields: &[String],
        input: Option<Value>,
        partial: bool,
    ) -> laravel::Result<Map<String, Value>> {
        if let Some(name) = fields.iter().find(|name| {
            !self
                .iter()
                .any(|attribute| attribute.name() == name.as_str())
        }) {
            return Err(laravel::Error::msg(format!(
                "allow pivot attribute [pivot.{name}] on the action using `allow_pivot_attributes()`"
            )));
        }
        if !self.is_empty() && table.is_none() {
            return Err(laravel::Error::msg(
                "pivot attributes require a many-to-many relationship",
            ));
        }
        let unexpected =
            || localization::get("filament-actions::action.validation.unexpected_input");
        let input = match input {
            None | Some(Value::Null) => Map::new(),
            Some(Value::Object(input)) => input,
            Some(_) => return Err(InvalidInput::new().with("pivot", unexpected()).into()),
        };
        let mut invalid = InvalidInput::new();
        for name in input.keys().filter(|name| {
            !self
                .iter()
                .any(|attribute| attribute.name() == name.as_str())
        }) {
            invalid.add(format!("pivot.{name}"), unexpected());
        }
        if !invalid.errors().is_empty() {
            return Err(invalid.into());
        }
        let Some(table) = table else {
            return Ok(Map::new());
        };
        self.check(table)?;
        self.validated(owner, &input, "pivot.", partial).await
    }
}

fn prefixed(error: laravel::Error, prefix: &str) -> laravel::Error {
    let Some(invalid) = error.downcast_ref::<InvalidInput>() else {
        return error;
    };
    let mut prefixed = InvalidInput::new();
    for (name, messages) in invalid.errors() {
        for message in messages {
            prefixed.add(format!("{prefix}{name}"), message.clone());
        }
    }
    prefixed.into()
}

pub(crate) fn valid_pivot_column(table: &JoinTable, name: &str) -> bool {
    name.starts_with(|first: char| first == '_' || first.is_ascii_alphabetic())
        && name
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || byte == b'_')
        && !name.eq_ignore_ascii_case(table.parent_column)
        && !name.eq_ignore_ascii_case(table.related_column)
        && table
            .morph
            .as_ref()
            .is_none_or(|morph| !name.eq_ignore_ascii_case(morph.column))
}

/// Whether the relationship's `#[join_row]` declares the column `name`. A relationship without a
/// join row declares none.
pub(crate) fn declares_pivot_column(table: &JoinTable, name: &str) -> bool {
    table.columns.iter().any(|column| column.name == name)
}

pub(crate) fn pivot_values(data: &Map<String, Value>) -> Result<Values, &str> {
    let mut values = Values::new();
    for (name, value) in data {
        values = match value {
            Value::String(text) => values.set(name, text.clone()),
            Value::Bool(value) => values.set(name, *value),
            Value::Number(value) if value.is_i64() => values.set(name, value.as_i64()),
            Value::Number(value) if value.is_u64() => values.set(name, value.as_u64()),
            Value::Number(value) => values.set(name, value.as_f64()),
            Value::Null => values.set(name, None::<String>),
            _ => return Err(name),
        };
    }
    Ok(values)
}

/// Validated values for a join row.
pub(crate) fn link_values(values: &Map<String, Value>) -> laravel::Result<Values> {
    pivot_values(values)
        .map_err(|name| laravel::Error::msg(format!("unsupported pivot value [{name}]")))
}

/// The owner's join rows that the relationship's own constraints keep.
pub(crate) fn links<P: Model, N: Model>(
    native: &'static dyn AnyRelation<P, N>,
    owner: &P,
) -> Builder {
    let table = native.join_table().expect("a many-to-many relationship");
    #[expect(
        clippy::disallowed_methods,
        reason = "the relationship query only supplies the owner's connection"
    )]
    let on = native.query(owner).on;
    #[expect(
        clippy::disallowed_methods,
        reason = "join rows of a verified owner; callers scope the related records separately"
    )]
    let mut links: Builder = Builder::new(on.clone(), table.table.into()).filter(
        col(format!("{}.{}", table.table, table.parent_column)).eq(P::META.key.get(owner).clone()),
    );
    // A polymorphic join table also holds the links of other owner types with the same key.
    if let Some(morph) = &table.morph {
        links = links.filter(col(format!("{}.{}", table.table, morph.column)).eq(morph.name));
    }
    if let Some(condition) = native.condition() {
        #[expect(
            clippy::disallowed_methods,
            reason = "checks only the relationship's own constraint on each join row"
        )]
        let related: Builder = Builder::new(on, N::META.table.into())
            .filter(
                N::META
                    .key
                    .expr()
                    .eq(col(format!("{}.{}", table.table, table.related_column))),
            )
            .filter(condition);
        links = links.filter(exists(related));
    }
    links
}

/// The values of `names` on the owner's link to each record in `keys`, in the order of `keys`,
/// read in one query. A record with several links shows the first by key when the join row
/// declares `id`.
pub(crate) async fn first_link_values<P: Model, N: Model>(
    native: &'static dyn AnyRelation<P, N>,
    owner: &P,
    keys: &[N::Key],
    names: &[&str],
    write: bool,
) -> laravel::Result<Vec<Map<String, Value>>> {
    let table = native.join_table().expect("a many-to-many relationship");
    let related = format!("{}.{}", table.table, table.related_column);
    let mut selected = vec![col(related.clone()).alias("filament_related_key")];
    selected.extend(names.iter().map(|name| {
        col(format!("{}.{name}", table.table)).alias(format!("filament_pivot_{name}"))
    }));
    let mut query = links(native, owner)
        .select(selected)
        .filter(col(related).is_in(keys.to_vec()));
    if declares_pivot_column(table, "id") {
        query = query.order_by(col(format!("{}.id", table.table)));
    }
    if write {
        query = query.use_write_connection();
    }
    let mut by_record = HashMap::new();
    for row in query.get::<PivotRow<N>>().await? {
        by_record.entry(row.related).or_insert(row.values);
    }
    Ok(keys
        .iter()
        .map(|key| {
            let mut values = by_record.remove(key).unwrap_or_default();
            names
                .iter()
                .filter_map(|name| {
                    let value = values.remove(&format!("filament_pivot_{name}"))?;
                    Some(((*name).to_owned(), value))
                })
                .collect()
        })
        .collect())
}

/// A join row's related key, its `id` when selected, and its values selected with the
/// `filament_pivot_` prefix.
pub(crate) struct PivotRow<N: Model> {
    pub(crate) related: N::Key,
    pub(crate) link: Option<u64>,
    pub(crate) values: Map<String, Value>,
}

impl<N: Model> FromRow for PivotRow<N> {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        Ok(Self {
            related: row.try_get("filament_related_key")?,
            link: row
                .try_get::<Option<u64>>("filament_link_key")
                .ok()
                .flatten(),
            values: row
                .column_names()
                .into_iter()
                .filter(|name| name.starts_with("filament_pivot_"))
                .map(|name| (name.to_owned(), column_value(row, name)))
                .collect(),
        })
    }

    fn __read_from(&mut self, _: &Arc<str>) {}
}

/// The link between an owner and one related record that a related record action changes.
pub(crate) struct PivotLink<M: Model> {
    pub(crate) table: &'static JoinTable,
    links: Arc<dyn Fn(M::Key, Option<u64>) -> Builder + Send + Sync>,
}

impl<M: Model> Clone for PivotLink<M> {
    fn clone(&self) -> Self {
        Self {
            table: self.table,
            links: Arc::clone(&self.links),
        }
    }
}

impl<M: Model> PivotLink<M> {
    pub(crate) fn new<P: Model>(native: &'static dyn AnyRelation<P, M>, owner: &P) -> Self {
        let table = native.join_table().expect("a many-to-many relationship");
        let owner_links = links(native, owner);
        Self {
            table,
            links: Arc::new(move |key, link| {
                let links = owner_links
                    .clone()
                    .filter(col(format!("{}.{}", table.table, table.related_column)).eq(key));
                match link {
                    Some(link) => links.filter(col(format!("{}.id", table.table)).eq(link)),
                    None => links,
                }
            }),
        }
    }

    /// The one link a row identified by `link`, or the record's only link. `None` means the
    /// record has several links and none was identified.
    pub(crate) async fn row(
        &self,
        key: M::Key,
        link: Option<u64>,
        lock: bool,
    ) -> laravel::Result<Option<Map<String, Value>>> {
        let query = (self.links)(key, link).limit(2);
        let query = if lock { query.lock_for_update() } else { query };
        let mut rows = query.get::<JoinValues>().await?;
        match rows.len() {
            0 => Err(laravel::abort(404)),
            1 => Ok(rows.pop().map(|row| row.0)),
            _ => Ok(None),
        }
    }

    pub(crate) async fn exists(&self, key: M::Key) -> laravel::Result<bool> {
        (self.links)(key, None).exists().await
    }

    /// Updates only the identified link. Several links and none identified fail the edit.
    pub(crate) async fn update(
        &self,
        key: M::Key,
        link: Option<u64>,
        values: &Map<String, Value>,
    ) -> laravel::Result<()> {
        let values = link_values(values)?;
        let row = self.row(key.clone(), link, true).await?.ok_or_else(|| {
            laravel::Error::wrap(
                super::ActionFailed,
                localization::get("filament-actions::edit.single.notifications.failed.title"),
            )
        })?;
        let link = link.or_else(|| row.get("id").and_then(Value::as_u64));
        (self.links)(key, link).update(values).await?;
        Ok(())
    }
}

/// The columns of a join row, without a typed join row.
struct JoinValues(Map<String, Value>);

impl FromRow for JoinValues {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        Ok(Self(
            row.column_names()
                .into_iter()
                .map(|name| (name.to_owned(), column_value(row, name)))
                .collect(),
        ))
    }

    fn __read_from(&mut self, _: &Arc<str>) {}
}

pub(crate) fn column_value(row: &Row, name: &str) -> Value {
    if let Ok(value) = row.try_get::<Option<String>>(name) {
        return value.map_or(Value::Null, Value::String);
    }
    if let Ok(value) = row.try_get::<Option<i64>>(name) {
        return value.map_or(Value::Null, Value::from);
    }
    if let Ok(value) = row.try_get::<Option<f64>>(name) {
        return value.map_or(Value::Null, Value::from);
    }
    if let Ok(value) = row.try_get::<Option<bool>>(name) {
        return value.map_or(Value::Null, Value::Bool);
    }
    Value::Null
}

/// Keeps the pivot values a direct call passes, as `pivot.role` or under `pivot`, for its save.
/// A form drops a value whose field is missing, hidden or disabled, so the save restores only
/// values without a field. Like a modal, the call still can't send a value the caller may not view.
pub(crate) fn with_direct_input(context: &Context, input: &Map<String, Value>) -> Context {
    let mut pivot = match input.get("pivot") {
        Some(Value::Object(values)) => values.clone(),
        Some(value) => {
            let mut context = context.clone();
            context.direct_pivot = Some(Arc::new(value.clone()));
            return context;
        }
        None => Map::new(),
    };
    for (path, value) in input {
        if let Some(name) = path.strip_prefix("pivot.") {
            pivot.insert(name.to_owned(), value.clone());
        }
    }
    let mut context = context.clone();
    if !pivot.is_empty() {
        let mut sent = context
            .submitted_fields
            .as_deref()
            .cloned()
            .unwrap_or_default();
        sent.extend(pivot.keys().map(|name| format!("pivot.{name}")));
        context.submitted_fields = Some(Arc::new(sent));
        context.direct_pivot = Some(Arc::new(Value::Object(pivot)));
    }
    context
}
