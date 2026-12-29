use std::collections::BTreeMap;
use std::sync::Arc;

use serde_json::{Map, Value, json};

use super::item_actions::{
    ADD, ButtonLabel, DELETE, HasItemActions, ItemActions, ItemPermissions, REORDER,
    RepeaterAction, action_builder,
};
use super::{BoxFuture, Field, FieldBase, ResolvedField, RuleShortcut, TextInput};
use crate::props::{Prop, Props, browser_number, non_empty};
use crate::schemas::{Component, Method};
use crate::{Attributes, Context, Schema};

const KEY_LABEL: &str = "filament-forms::components.key_value.fields.key.label";
const VALUE_LABEL: &str = "filament-forms::components.key_value.fields.value.label";
const ADD_LABEL: &str = "filament-forms::components.key_value.actions.add.label";
const DELETE_LABEL: &str = "filament-forms::components.key_value.actions.delete.label";
const REORDER_LABEL: &str = "filament-forms::components.key_value.actions.reorder.label";

/// Named values, such as metadata, edited as rows of a key and its value.
///
/// It fills from a JSON object of keys to values or a list of `{"key": …, "value": …}` rows, in
/// their order, so serialize a type with a stable order rather than a `HashMap`. The submit
/// handler receives an object of keys to values, without the blank rows, or a list of rows with
/// [`KeyValue::submit_as_list`]. A number, `bool` or `null` the user leaves alone keeps its type,
/// an edited value is text, and an emptied one is `null`. Every row with a value needs a key, and
/// no two rows can have the same key.
///
/// ```no_run
/// use filament::forms::KeyValue;
///
/// KeyValue::new("meta")
///     .key_label("Property")
///     .reorderable(true);
/// ```
#[derive(Clone, Debug)]
pub struct KeyValue {
    field: FieldBase,
    /// The inputs of each row, built from the settings once they're complete.
    rows: Prop<Schema>,
    default_rows: Prop<usize>,
    item_actions: ItemActions,
    reorderable: Prop<bool>,
    submits_as_list: bool,
    add_action_label: Prop<String>,
    delete_action_label: Prop<String>,
    reorder_action_label: Prop<String>,
    key_label: Prop<String>,
    value_label: Prop<String>,
    key_placeholder: Prop<String>,
    value_placeholder: Prop<String>,
    editable_keys: Prop<bool>,
    editable_values: Prop<bool>,
}

field_builders!(KeyValue, own_default);

impl KeyValue {
    /// Creates a key-value field for the form value `name`, which starts with one blank row.
    /// Until [`KeyValue::label`] sets one, its label comes from the name.
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("key-value", name),
            rows: Prop::fixed(Schema::default()),
            default_rows: Prop::fixed(1),
            item_actions: ItemActions::default(),
            reorderable: Prop::fixed(false),
            submits_as_list: false,
            add_action_label: Prop::translated(ADD_LABEL),
            delete_action_label: Prop::translated(DELETE_LABEL),
            reorder_action_label: Prop::translated(REORDER_LABEL),
            key_label: Prop::translated(KEY_LABEL),
            value_label: Prop::translated(VALUE_LABEL),
            key_placeholder: Prop::fixed(String::new()),
            value_placeholder: Prop::fixed(String::new()),
            editable_keys: Prop::fixed(true),
            editable_values: Prop::fixed(true),
        }
    }

    /// Creates a key-value field for the form value that `case` describes, with the attribute's
    /// label and rules. Settings you call afterwards replace the attribute's, and `rules()` adds to
    /// its rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    action_builder!(add_action, Add, "add");
    action_builder!(delete_action, Delete, "delete");
    action_builder!(reorder_action, Reorder, "drag to reorder");

    /// Sets the values the field starts with when the form has none, such as
    /// `json!({ "color": "red" })` or a list of rows, or a closure that works them out from the
    /// [`Context`].
    #[must_use]
    pub fn default(mut self, values: impl Into<Prop<Value>>) -> Self {
        self.field.default = Some(Box::new(values.into()));
        self
    }

    /// Sets the heading of the keys, which also labels each key input: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. It's "Key" until
    /// it's set, or while it's blank.
    #[must_use]
    pub fn key_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.key_label = label.into().or_translated_if_blank(KEY_LABEL);
        self
    }

    /// Sets the heading of the values, which also labels each value input, as
    /// [`Self::key_label`] takes it. It's "Value" until it's set, or while it's blank.
    #[must_use]
    pub fn value_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.value_label = label.into().or_translated_if_blank(VALUE_LABEL);
        self
    }

    /// Sets the text shown in an empty key input: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. An empty text
    /// shows none.
    #[must_use]
    pub fn key_placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.key_placeholder = placeholder.into();
        self
    }

    /// Sets the text shown in an empty value input, as [`Self::key_placeholder`] takes it.
    #[must_use]
    pub fn value_placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.value_placeholder = placeholder.into();
        self
    }

    /// Sets whether the user can edit the keys, `true` until it's set: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. It only makes the
    /// inputs read-only: the server accepts any key a request sends, so check the submitted
    /// values when a user must not change them.
    #[must_use]
    pub fn editable_keys(mut self, editable: impl Into<Prop<bool>>) -> Self {
        self.editable_keys = editable.into();
        self
    }

    /// Sets whether the user can edit the values, as [`Self::editable_keys`] does for the keys.
    #[must_use]
    pub fn editable_values(mut self, editable: impl Into<Prop<bool>>) -> Self {
        self.editable_values = editable.into();
        self
    }

    /// Sets whether the user can add rows, `true` until it's set: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. The server checks
    /// it again for an `add` request, not when submitting the rows.
    #[must_use]
    pub fn addable(mut self, addable: impl Into<Prop<bool>>) -> Self {
        self.item_actions.addable = addable.into();
        self
    }

    /// Sets whether the user can delete a row, `true` until it's set: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. It's worked out
    /// for each row, inside it, so `context.get("key")` reads the row's key. The server checks
    /// it again for a `delete` request, not when submitting the rows.
    #[must_use]
    pub fn deletable(mut self, deletable: impl Into<Prop<bool>>) -> Self {
        self.item_actions.deletable = deletable.into();
        self
    }

    /// Sets whether the user can reorder the rows, `false` until it's set: a `bool`, a closure,
    /// or an [`Expression`](crate::expression::Expression) that the browser follows. The server
    /// checks it again for a `reorder` request, not when submitting the rows.
    #[must_use]
    pub fn reorderable(mut self, reorderable: impl Into<Prop<bool>>) -> Self {
        self.reorderable = reorderable.into();
        self
    }

    /// Submits a list of `{"key": …, "value": …}` rows in their order, instead of an object of
    /// keys to values, whose order a database column can change.
    #[must_use]
    pub fn submit_as_list(mut self, condition: bool) -> Self {
        self.submits_as_list = condition;
        self
    }

    /// Sets the label of the add button: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. It's "Add row"
    /// until it's set, or while it's blank. A customizer from [`Self::add_action`] can replace it.
    #[must_use]
    pub fn add_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.add_action_label = label.into().or_translated_if_blank(ADD_LABEL);
        self
    }

    /// Sets the label of each row's delete button, as [`Self::add_action_label`] takes it. It's
    /// "Delete row" until it's set, or while it's blank.
    #[must_use]
    pub fn delete_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.delete_action_label = label.into().or_translated_if_blank(DELETE_LABEL);
        self
    }

    /// Sets the label of each row's reorder button, as [`Self::add_action_label`] takes it. It's
    /// "Reorder row" until it's set, or while it's blank.
    #[must_use]
    pub fn reorder_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.reorder_action_label = label.into().or_translated_if_blank(REORDER_LABEL);
        self
    }
}

impl Field for KeyValue {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn configure(&mut self) {
        let mut key = TextInput::new("key")
            .label(self.key_label.clone().beside_items())
            .placeholder(self.key_placeholder.clone().beside_items())
            .read_only((!self.editable_keys.clone()).beside_items());
        key.field
            .add_rule_shortcut(RuleShortcut::required_when(Prop::from(
                |context: Context| async move { Ok(!is_blank_value(&context.get("value"))) },
            )));
        key.field.add_rule_shortcut(RuleShortcut::distinct_exact());

        let mut value = KeyValueInput {
            field: FieldBase::new("key-value-input", "value"),
            placeholder: self.value_placeholder.clone().beside_items(),
            read_only: (!self.editable_values.clone()).beside_items(),
        };
        value.field.label = self.value_label.clone().beside_items();

        self.rows = Prop::fixed(Schema::new((key, value)));
    }

    fn supports_local_items(&self) -> bool {
        self.field.default.is_none()
            && [
                &self.add_action_label,
                &self.delete_action_label,
                &self.reorder_action_label,
                &self.key_label,
                &self.value_label,
            ]
            .iter()
            .all(|label| label.is_local())
    }

    fn supports_local_item_controls(&self) -> bool {
        !self.item_actions.has_customized()
            && self.item_actions.addable.is_local()
            && self.item_actions.deletable.is_local()
            && self.reorderable.is_local()
    }

    fn default_item_count(&self) -> Option<&Prop<usize>> {
        Some(&self.default_rows)
    }

    fn filled_items(&self, value: Value) -> laravel::Result<Value> {
        let rows: Vec<Value> = match value {
            Value::Null => Vec::new(),
            Value::Object(values) => values
                .into_iter()
                .map(|(key, value)| json!({ "key": key, "value": value }))
                .collect(),
            Value::Array(rows) if rows.iter().all(Value::is_object) => rows
                .into_iter()
                .map(|mut row| {
                    // A missing key or value starts with its input's default.
                    if let Some(row) = row.as_object_mut() {
                        row.retain(|name, _| name == "key" || name == "value");
                    }
                    row
                })
                .collect(),
            // As Laravel PHP reads a list of values, which is a map with numeric keys there.
            Value::Array(values) => values
                .into_iter()
                .enumerate()
                .map(|(index, value)| json!({ "key": index.to_string(), "value": value }))
                .collect(),
            _ => {
                return Err(laravel::Error::msg(format!(
                    "the key-value field `{}` needs an object of keys to values or a list of rows",
                    self.field.name
                )));
            }
        };

        Ok(Value::Array(if rows.is_empty() {
            vec![Value::Object(Map::new())]
        } else {
            rows
        }))
    }

    /// An object of keys to values, without rows that have a blank key. The last row with a key
    /// wins. A value that isn't an object or a list stays as it is.
    fn callback_state(&self, value: Value) -> Value {
        let rows: Vec<Value> = match value {
            Value::Object(rows) if rows.values().all(Value::is_object) => {
                rows.into_iter().map(|(_, row)| row).collect()
            }
            Value::Array(rows) if rows.iter().all(Value::is_object) => rows,
            // A callback just set these values by their keys, or these item keys.
            Value::Object(_) => return value,
            Value::Array(ref keys) if keys.iter().all(Value::is_string) => return value,
            Value::Array(values) => {
                return values
                    .into_iter()
                    .enumerate()
                    .map(|(index, value)| (index.to_string(), value))
                    .collect();
            }
            Value::Null => Vec::new(),
            value => return value,
        };

        rows.into_iter()
            .filter(has_key)
            .filter_map(|mut row| {
                // An unvalidated key can hold anything.
                let key = match &row["key"] {
                    Value::String(key) => key.clone(),
                    Value::Number(key) => key.to_string(),
                    _ => return None,
                };
                Some((key, row["value"].take()))
            })
            .collect()
    }

    fn map_item(&self) -> Option<(&str, &str)> {
        (!self.submits_as_list).then_some(("key", "value"))
    }

    /// Leaves out fully blank rows, such as the one a new field starts with.
    fn should_submit_item(&self, item: &Value) -> bool {
        has_key(item) || !is_blank_value(&item["value"])
    }

    fn validate_state<'a>(
        &'a self,
        _: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let filled = value
                .as_object()
                .is_some_and(|rows| rows.values().any(has_key));
            Ok(if filled {
                None
            } else {
                field.required_error(&Value::Null)
            })
        })
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let mut props = Props::new();
            for (name, label) in [
                ("keyLabel", &self.key_label),
                ("valueLabel", &self.value_label),
                ("addActionLabel", &self.add_action_label),
                ("deleteActionLabel", &self.delete_action_label),
                ("reorderActionLabel", &self.reorder_action_label),
            ] {
                props = props.prop(name, label, context).await?;
            }
            props
                .prop("addable", &self.item_actions.addable, context)
                .await?
                .prop("reorderable", &self.reorderable, context)
                .await
        })
    }

    /// Whether the row can be deleted, unless it always can.
    fn item_props<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let deletable = &self.item_actions.deletable;
            if deletable.value() == Some(&true) {
                return Ok(Props::new());
            }
            Props::new().prop("deletable", deletable, context).await
        })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        BTreeMap::from([
            (ADD.to_owned(), self.add()),
            (DELETE.to_owned(), self.delete()),
            (REORDER.to_owned(), self.reorder()),
        ])
    }

    fn slots(&self, context: &Context, item: Option<(&str, usize, usize)>) -> Vec<Component> {
        self.action_slots(context, item)
    }

    fn item_schema(&self) -> Option<&Prop<Schema>> {
        Some(&self.rows)
    }

    fn item_kind(&self) -> &'static str {
        "repeater-item"
    }

    /// The headings and the rows' inputs share the same labels.
    fn should_render_with_item(&self) -> bool {
        true
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems = self.item_actions.problems();
        if self.field.has_relationship() {
            problems.push(
                "it has relationship(), which it doesn't support; use a Repeater to edit related records"
                    .to_owned(),
            );
        }

        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }
}

impl HasItemActions for KeyValue {
    fn item_actions(&self) -> &ItemActions {
        &self.item_actions
    }

    fn item_permissions(&self) -> ItemPermissions {
        ItemPermissions {
            deletable: self.item_actions.deletable.clone(),
            reorderable: self.reorderable.clone(),
        }
    }

    fn keeps_item(&self) -> bool {
        true
    }

    fn button_label(&self, operation: RepeaterAction) -> ButtonLabel {
        let label = match operation {
            RepeaterAction::Add => &self.add_action_label,
            RepeaterAction::Delete => &self.delete_action_label,
            _ => &self.reorder_action_label,
        }
        .clone();
        Arc::new(move |field: Context| {
            let label = label.clone();
            Box::pin(async move { label.scoped(&field).await })
        })
    }
}

/// Whether a row has a key that isn't blank.
fn has_key(row: &Value) -> bool {
    !crate::expression::blank(&row["key"])
}

/// Whether a row's value is empty. `0`, `false` and spaces are values.
fn is_blank_value(value: &Value) -> bool {
    value.is_null() || value == ""
}

/// The value of a row, which keeps the type of a value the user leaves alone.
#[derive(Clone, Debug)]
struct KeyValueInput {
    field: FieldBase,
    placeholder: Prop<String>,
    read_only: Prop<bool>,
}

impl Field for KeyValueInput {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn shows_conflict_values<'a>(&'a self, _: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async { Ok(true) })
    }

    fn supports_local_items(&self) -> bool {
        self.placeholder.is_local() && self.read_only.is_local()
    }

    fn has_fixed_default(&self) -> bool {
        true
    }

    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async { Ok(browser_number(value)) })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async { Ok(if value == "" { Value::Null } else { value }) })
    }

    fn validate_state<'a>(
        &'a self,
        _: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            Ok((value.is_array() || value.is_object()).then(|| {
                field.validation_message("scalar", "filament-forms::validation.key_value.value")
            }))
        })
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            Props::new()
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .prop("readOnly", &self.read_only, context)
                .await
        })
    }
}
