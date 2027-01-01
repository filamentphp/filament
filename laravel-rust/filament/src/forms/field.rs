use std::borrow::Cow;
use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;
use std::time::Duration;

use laravel::validation::Rule;
use laravel_core::lang;
use serde_json::{Map, Value, json};

use super::file_upload::Storage;
use super::form::InitialValues;
use super::rule_shortcut::SiblingValues;
#[cfg(feature = "database")]
use super::select::MAX_LABELS;
use super::{
    AfterStateUpdated, BoxFuture, CallbackFuture, ContentSlot, FieldName, FormState, Limit,
    RuleShortcut, item_keys, set_path, skeleton,
};
use crate::props::{Prop, Props, attributes, default_label, non_empty};
use crate::schemas::Modal;
use crate::schemas::{
    Component, CustomComponent, GridPlacement, Hint, Inner, Layout, Method, Node, Schema, Surfaces,
    TableColumn,
};
use crate::tree::{Inherited, OwnFlags, Resolution};
use crate::{Attribute, Attributes, Context, Subject, Upload};

pub(crate) type TransformFn = Arc<dyn Fn(Context, Value) -> CallbackFuture<Value> + Send + Sync>;

/// A field's `fill_using()` or `submit_using()` callback.
#[doc(hidden)]
#[derive(Clone)]
pub struct FieldTransform(pub(crate) TransformFn);

impl FieldTransform {
    #[doc(hidden)]
    pub fn new<F, Fut>(transform: F) -> Self
    where
        F: Fn(Context, Value) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        Self(Arc::new(move |context, value| {
            Box::pin(transform(context, value))
        }))
    }
}

impl fmt::Debug for FieldTransform {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("FieldTransform")
            .finish_non_exhaustive()
    }
}

/// The most items a field with items holds from a request, unless its `max_items_for_processing()` sets another.
pub const DEFAULT_MAX_ITEMS_FOR_PROCESSING: usize = 100;

/// A field: a component whose value its form holds, validates and submits. Filament's own
/// fields implement it, and so does a custom field:
///
/// ```no_run
/// use filament::forms::{BoxFuture, Field, FieldBase, FieldName, ResolvedField};
/// use filament::props::{Prop, Props};
/// use filament::{Context, field_builders};
///
/// #[derive(Clone, Debug)]
/// pub struct Rating {
///     field: FieldBase,
///     stars: Prop<u8>,
/// }
///
/// impl Rating {
///     pub fn new(name: impl Into<FieldName>) -> Self {
///         Self {
///             field: FieldBase::new("rating", name),
///             stars: Prop::fixed(5),
///         }
///     }
///
///     /// Sets how many stars the user chooses from: a number, a closure, or an
///     /// [`Expression`](filament::expression::Expression) that the browser follows.
///     pub fn stars(mut self, stars: impl Into<Prop<u8>>) -> Self {
///         self.stars = stars.into();
///         self
///     }
/// }
///
/// impl Field for Rating {
///     fn base(&self) -> &FieldBase {
///         &self.field
///     }
///
///     fn base_mut(&mut self) -> &mut FieldBase {
///         &mut self.field
///     }
///
///     fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
///         Box::pin(
///             Props::new()
///                 .prop("stars", &self.stars, context),
///         )
///     }
/// }
///
/// field_builders!(Rating);
/// ```
///
/// [`field_builders!`](crate::field_builders) gives it the builders every field has, such as
/// `label()`, `required()`, `live()` and `after_state_updated()`, and the form handles what
/// they set: hiding, disabling, hooks, live updates and partial renders. Its React component,
/// registered under the type given to [`FieldBase::new`], receives the props that every field
/// has (`name`, `label`, `helperText`, `required`, `disabled` and `live`)
/// and those [`Field::props`] returns. The other methods have defaults that suit a field
/// holding one value, which a field overrides to hold, convert, validate or call something
/// else.
///
/// Each method that takes a [`Context`] gets the request and a copy of the form's state, at
/// the component around the field, so [`Context::get`] reads its siblings. They only read: what
/// they set is dropped.
pub trait Field: fmt::Debug + Send + Sync + 'static {
    /// What the field has in common with every other field.
    fn base(&self) -> &FieldBase;

    /// What the field has in common with every other field, for its builders to change.
    fn base_mut(&mut self) -> &mut FieldBase;

    /// Configures shared settings that depend on the completed field declaration, once
    /// when it becomes a component. Do not evaluate callbacks here.
    fn configure(&mut self)
    where
        Self: Sized,
    {
    }

    /// The props of the field's React component, besides those every field has, for the form's
    /// state in `context` and the field's shared settings `field`, built with [`Props`] so the
    /// browser follows its settings' [`Expression`](crate::expression::Expression)s. It isn't called while the
    /// field is hidden, unless an `Expression` hides it.
    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props>;

    /// Whether an edit conflict may show the two browser values. Opaque by default.
    #[doc(hidden)]
    fn shows_conflict_values<'a>(&'a self, _: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async { Ok(false) })
    }

    /// Whether a create action may send the submitted value back for the next draft.
    #[doc(hidden)]
    fn can_preserve_value<'a>(&'a self, _: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async { Ok(true) })
    }

    /// Whether the draft accepts text suggestions, or `None` if it cannot be shared.
    #[cfg(feature = "agents")]
    #[doc(hidden)]
    fn agent_draft<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Option<bool>> {
        Box::pin(async move { Ok(self.can_preserve_value(context).await?.then_some(false)) })
    }

    /// Whether the browser can reuse this field's rendering across collection items.
    /// Opt in only when rendering (including slots and item settings) needs no application
    /// callbacks or server data, and all changing settings use browser expressions.
    /// Filament checks the shared [`FieldBase`] settings separately.
    fn supports_local_items(&self) -> bool {
        false
    }

    /// Whether all collection controls stay current after any local edit, including
    /// when removing or moving existing keyed rows without a reusable example.
    fn supports_local_item_controls(&self) -> bool {
        self.supports_local_items()
    }

    /// Whether adding, cloning or removing a sibling item requires rendering this field again.
    fn depends_on_sibling_items(&self) -> bool {
        false
    }

    /// Whether [`Self::default_state`] always returns the same browser value without
    /// running application code, so it can be sent as a default for new items.
    fn has_fixed_default(&self) -> bool {
        false
    }

    /// How many empty items to start with instead of calling [`Self::default_state`] for a
    /// collection. The form checks this count against its limits before building the items.
    fn default_item_count(&self) -> Option<&Prop<usize>> {
        None
    }

    /// How many empty items a new surrounding item starts this field's items with in the
    /// browser, or `None` when only the server can build them. A simple item starts
    /// with `null`, not the child field's default, so the server must build it.
    fn local_default_item_count(&self) -> Option<usize> {
        let count = self
            .default_item_count()
            .map_or(Some(0), |count| count.value().copied())?;
        (self.base().default.is_none()
            && self.base().fill_using.is_none()
            && (self.simple_item().is_none() || count == 0))
            .then_some(count)
    }

    /// The value the field starts with when the form fills none, in its browser representation.
    /// `null` by default. An app's `fill_using()` may transform it, after which
    /// [`Field::filled_state`] normalizes the result. A field with [`Field::item_schema`]
    /// returns its starting items instead, as a list or keyed like a filled value.
    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        let _ = context;
        Box::pin(async { Ok(Value::Null) })
    }

    /// A loaded value or default, after `fill_using()`. Override this when the stored value
    /// needs a conversion that must not run on edits, even if they have the same shape.
    fn filled_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        self.browser_state(context, value)
    }

    /// Fields sharing a state path must use the same browser format, even when hidden.
    /// `None` is the ordinary format.
    fn browser_state_format(&self) -> Option<&'static str> {
        None
    }

    /// Rejects malformed browser input, including a hook's `old` value, before conversion.
    /// Filled values and writes from application code need not use the browser format.
    ///
    /// # Errors
    ///
    /// Returns a validation error at `path` if the value does not match the browser format.
    fn validate_browser_state(&self, path: &str, value: &Value) -> laravel::Result<()> {
        let _ = (path, value);
        Ok(())
    }

    /// A value written by a hook or method, or a hook's `old` value, converted to the type the field's
    /// React component sends back, such as a number to the text a text input holds. Unchanged
    /// by default.
    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        let _ = context;
        Box::pin(async { Ok(value) })
    }

    /// The cleaned value converted to the one additional rules receive,
    /// such as empty text to `null`. Unchanged by default. When validating one repeater item,
    /// `distinct()` also converts sibling values without validating them or running `submit_using()`.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        let _ = context;
        Box::pin(async { Ok(value) })
    }

    /// Converts a validated scalar field's value before `submit_using()`. Unchanged by
    /// default. Use this when validation needs the option value rather than its stored type.
    fn submit_value<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        let _ = context;
        Box::pin(async { Ok(value) })
    }

    /// Replaces temporary references with permanent IDs after `submit_value()` and before
    /// `submit_using()`. Only called for scalar fields with an upload policy when the page
    /// form submits to a handler or saves through persistence, never for validation alone.
    fn save_file_attachments<'a>(
        &'a self,
        context: &'a Context,
        value: Value,
    ) -> BoxFuture<'a, Value> {
        let _ = context;
        Box::pin(async { Ok(value) })
    }

    /// The validation message for `value`, after `strip_characters()` and `trim()`, or `None` when it's
    /// valid. By default, a required field needs a value that isn't blank, as
    /// [`ResolvedField::required_error`] says.
    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        let _ = context;
        Box::pin(async move { Ok(field.required_error(value)) })
    }

    /// The JSON Schema of the value an API or agent sends for this field, without its presence
    /// or `null`, for a field that is `required` or not. Uses only fixed settings, so a setting
    /// from a callback or expression leaves the value unrestricted. Describes nothing by
    /// default. It never validates the value.
    #[doc(hidden)]
    fn json_schema(&self, required: bool) -> Value {
        let _ = required;
        json!({})
    }

    /// The rules each item of the field's list must pass, such as each tag of a
    /// [`TagsInput`](super::TagsInput), resolved with the field's [`Context`] when the form
    /// validates. They run with the field's `rules()`, after `submitted_state()`, and their
    /// messages name the field and show on it. None by default.
    fn nested_recursive_validation_rules(&self) -> &[Prop<Vec<Rule>>] {
        &[]
    }

    /// Whether a fixed setting other than `required()` rejects a missing value. None by default.
    #[doc(hidden)]
    fn requires_value(&self) -> bool {
        false
    }

    /// The on/off settings that panel inspection describes when a callback or expression
    /// decides them, by name.
    #[doc(hidden)]
    fn inspected_settings(&self) -> Vec<(&'static str, &Prop<bool>)> {
        let base = self.base();
        vec![
            ("required", &base.required),
            ("hidden", &base.hidden),
            ("disabled", &base.disabled),
        ]
    }

    /// Whether the field's default fills a missing value: a fixed default that isn't `null`,
    /// empty text or an empty list, or a callback.
    #[doc(hidden)]
    fn has_default(&self) -> bool {
        self.base()
            .default
            .as_deref()
            .is_some_and(|default| default.value().is_none_or(fills))
    }

    /// Whether to validate even a hidden or disabled field's protected server value when
    /// submitting it. Override this for values whose authorization can change after filling.
    fn validates_protected_state(&self) -> bool {
        false
    }

    /// The methods the field's React component calls, by name, made with [`Method::new`] or
    /// [`Method::write`], such as a select's `search`. None by default.
    fn methods(&self) -> BTreeMap<String, Method> {
        BTreeMap::new()
    }

    /// Extra schema nodes in the field's scope or, with an item key, that item's scope.
    fn slots(&self, _context: &Context, _item: Option<(&str, usize, usize)>) -> Vec<Component> {
        Vec::new()
    }

    /// Checks the field's setup, as Laravel PHP's `validate()` does, and returns each problem as
    /// a sentence about the field. The panel reports problems at startup, and a request fails
    /// when a field that a `schema()` callback returns has one. No problems by default.
    ///
    /// # Errors
    ///
    /// Returns each problem with the field's setup.
    fn validate(&self) -> Result<(), Vec<String>> {
        Ok(())
    }

    /// The policy authorizing uploads and metadata on this field. No uploads by default.
    fn upload_policy(&self) -> Option<&Upload> {
        None
    }

    /// Whether the field accepts new files, independently of reads of existing files.
    /// The upload policy and the field's visibility and disabled checks still apply.
    fn can_upload<'a>(&'a self, _context: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async { Ok(true) })
    }

    /// The components inside each of the field's items, for a field whose value is a list of
    /// items, such as a [`Repeater`](super::Repeater), or `None` for a field with one value, as
    /// by default. The form then holds the value as items keyed in order, fills them from a
    /// list or an object, sends the browser the item keys in order at the field's state path
    /// and each item's values under `<state path>.<item key>`, renders a [`Field::item_kind`] node
    /// for each item, and submits them as a list, or as an object with [`Field::map_item`].
    /// [`Field::browser_state`] and
    /// [`Field::submitted_state`] aren't called, and [`Field::default_state`] returns the items
    /// the field starts with, none by default.
    /// Return `Some` even for an empty schema to keep collection semantics. Its columns and gap
    /// configure each item's children, not the list of items. A callback resolves inside each
    /// item, with its subject and current values, and is skipped during startup checks.
    fn item_schema(&self) -> Option<&Prop<Schema>> {
        None
    }

    /// Fixed alternatives of a dynamic item schema to check at startup without running callbacks.
    fn fixed_item_schemas(&self) -> Vec<&Schema> {
        Vec::new()
    }

    /// Where each item's schema holds its values. Its selector, props and slots stay at the
    /// item root. An empty path puts the fields at that root too.
    #[expect(
        clippy::unnecessary_literal_bound,
        reason = "implementations can return a path they own"
    )]
    fn item_data_path(&self) -> &str {
        ""
    }

    /// The frontend type of each item wrapper, which receives its `item` key and
    /// [`Field::item_props`].
    fn item_kind(&self) -> &'static str {
        "collection-item"
    }

    /// Whether a partial render targeting a whole item should refresh the field
    /// instead, so its props and item schemas are resolved and checked together.
    fn should_render_with_item(&self) -> bool {
        false
    }

    /// Checks the immediate child count, including hidden children. Fixed schemas are
    /// checked without props at startup. Rendering supplies the field's resolved
    /// props, once for a fixed schema or for each dynamically resolved schema.
    ///
    /// # Errors
    /// Return a configuration error if the schema doesn't fit the field.
    fn validate_item_schema(
        &self,
        component_count: usize,
        props: Option<&Map<String, Value>>,
    ) -> laravel::Result<()> {
        let _ = (component_count, props);
        Ok(())
    }

    /// The name of the one field each item holds, for a field with [`Field::item_schema`] whose
    /// value is a flat list of that field's values, such as a simple [`Repeater`](super::Repeater),
    /// or `None` for a list of objects, as by default. The form fills each item from one value,
    /// holding it under this name, and submits each item as its value.
    fn simple_item(&self) -> Option<&str> {
        None
    }

    /// The items for a value the form filled, after `fill_using()`, or for an object or a list a
    /// callback set with an entry that isn't an object, for a field with [`Field::item_schema`]:
    /// a list or an object of items. Unchanged by default. Override it when the field's stored
    /// value has another shape.
    ///
    /// # Errors
    ///
    /// Return an error when the value doesn't fit the field.
    fn filled_items(&self, value: Value) -> laravel::Result<Value> {
        Ok(value)
    }

    /// The value [`Context::get`] returns and the field's `rules()` check, for a field with
    /// [`Field::item_schema`], from an object of its items by their keys, or from what a callback
    /// just set. Unchanged by default.
    fn callback_state(&self, value: Value) -> Value {
        value
    }

    /// The names of the two fields each item holds, its key and its value, for a field with
    /// [`Field::item_schema`] that submits an object, such as a [`KeyValue`](super::KeyValue), or
    /// `None` for a list, as by default. The form leaves out items without a key, the last item
    /// with a key wins, and a handler's error for a key belongs to that item's value.
    fn map_item(&self) -> Option<(&str, &str)> {
        None
    }

    /// Whether one item belongs in the submitted value, for a field with [`Field::item_schema`].
    /// `item` holds the values its fields submit. The form leaves out the others and still maps
    /// a handler's errors to the right items. `true` by default.
    fn should_submit_item(&self, item: &Value) -> bool {
        let _ = item;
        true
    }

    /// The props of one item's node besides its `item` key, for a field with
    /// [`Field::item_schema`], built with [`Props`] so the browser follows their
    /// [`Expression`](crate::expression::Expression)s. `context` is inside the item, so
    /// [`Context::get`] reads its fields, such as `context.get("status")`. None by default.
    fn item_props<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Props> {
        let _ = context;
        Box::pin(async { Ok(Props::new()) })
    }

    /// An untrusted identity selector carried with each item, separate from its browser key.
    /// `type` selects a schema and may repeat. Other selectors identify records and must
    /// be resolved and authorized by the persistence mapping.
    fn item_identity(&self) -> Option<&str> {
        self.base().has_relationship().then_some("_record")
    }
}

impl<F: Field> From<F> for Component {
    fn from(mut field: F) -> Self {
        field.configure();
        field.base_mut().surfaces.apply_fixed_defaults();
        Component(Arc::new(Inner::Field(Arc::new(field))))
    }
}

/// How the API describes a field's input, from its fixed settings.
pub(crate) struct InputDescription {
    pub(crate) schema: Value,
    pub(crate) required: bool,
    pub(crate) nullable: bool,
}

/// Describes the field's input from its fixed settings, or returns `None` when the API ignores
/// its value. A field that rejects a missing value is required unless a default fills it, and
/// never accepts `null`.
pub(crate) fn describe_input(field: &dyn Field) -> Option<InputDescription> {
    let base = field.base();
    let submitted = base.submitted.value().copied();
    let hidden = base.hidden.value().copied();
    let disabled = base.disabled.value().copied();
    if submitted == Some(false)
        || (hidden == Some(true) && base.submitted_when_hidden.value() == Some(&false))
        || (disabled == Some(true) && base.submitted_when_disabled.value() == Some(&false))
    {
        return None;
    }

    let rejects_missing = submitted == Some(true)
        && hidden == Some(false)
        && disabled == Some(false)
        && (base.required.value() == Some(&true) || field.requires_value());
    let has_default = base.fill_using.is_some() || field.has_default();
    Some(InputDescription {
        schema: field.json_schema(rejects_missing),
        required: rejects_missing && !has_default,
        nullable: !rejects_missing,
    })
}

/// Whether a fixed default fills a missing value, unlike `null`, empty text or an empty list.
pub(crate) fn fills(default: &Value) -> bool {
    !(default.is_null() || default == "" || default.as_array().is_some_and(Vec::is_empty))
}

/// Checks a field's setup: its [`Field::validate`] and the relationship settings every field
/// with items shares.
pub(crate) fn validate_field(field: &dyn Field) -> Result<(), Vec<String>> {
    let mut problems = field.validate().err().unwrap_or_default();
    let base = field.base();
    problems.extend(base.relationship_problems());
    if base.derive_using.is_some() && field.item_schema().is_some() {
        problems
            .push("use derive_using() on fields inside an item, not on the collection".to_owned());
    }
    #[cfg(feature = "database")]
    if let Some(attribute) = &base.attribute
        && let Some(problem) = attribute.problem()
    {
        problems.push(problem.to_owned());
    }
    #[cfg(feature = "database")]
    if let Some(association) = &base.association {
        problems.extend(association.problems());
    }
    for (name, is_expression) in [
        ("trim", base.trim.is_expression()),
        (
            "strip_characters",
            base.strip_characters
                .as_deref()
                .is_some_and(Prop::is_expression),
        ),
    ] {
        if is_expression {
            problems.push(format!(
                "{name}() takes a fixed value or a closure, not an expression"
            ));
        }
    }

    if problems.is_empty() {
        Ok(())
    } else {
        Err(problems)
    }
}

/// What every field has, whatever its type, which [`field_builders!`](crate::field_builders)
/// sets: its type, name, key, label and the rest. A field keeps one and returns it from
/// [`Field::base`].
#[derive(Clone, Debug)]
#[non_exhaustive]
pub struct FieldBase {
    pub(crate) surfaces: Surfaces,
    #[cfg(feature = "database")]
    pub(crate) attribute: Option<crate::persistence::model::ColumnBinding>,
    /// A relationship that links existing records instead of owning them.
    #[cfg(feature = "database")]
    pub association: Option<super::Association>,
    #[cfg(feature = "database")]
    pub(crate) relationship: Option<Arc<crate::persistence::model::RelationshipSubject>>,
    #[cfg(feature = "database")]
    relationship_binding: crate::persistence::model::RelationshipBinding,
    #[cfg(feature = "database")]
    order_column: Option<crate::persistence::OrderColumn>,
    /// What a repeater's settings allow, which saving its relationship checks.
    #[cfg(feature = "database")]
    pub(crate) item_permissions: Option<super::ItemPermissions>,
    #[doc(hidden)]
    pub subject: Option<Subject>,
    /// The `type` of the field's React component.
    #[doc(hidden)]
    pub kind: String,
    /// The state path given to `new()`, relative to the components around the field.
    #[doc(hidden)]
    pub name: String,
    /// The key given to `key()`, or `None` to use the name.
    #[doc(hidden)]
    pub key: Option<String>,
    #[doc(hidden)]
    pub placement: GridPlacement,
    pub(crate) item_layout: Layout,
    #[doc(hidden)]
    pub label: Prop<String>,
    pub(super) has_explicit_label: bool,
    #[doc(hidden)]
    pub helper_text: Prop<String>,
    #[doc(hidden)]
    pub required: Prop<bool>,
    #[doc(hidden)]
    pub disabled: Prop<bool>,
    #[doc(hidden)]
    pub hidden: Prop<bool>,
    #[doc(hidden)]
    pub grow: Option<Prop<bool>>,
    #[doc(hidden)]
    pub submitted: Prop<bool>,
    #[doc(hidden)]
    pub submitted_when_hidden: Prop<bool>,
    #[doc(hidden)]
    pub submitted_when_disabled: Prop<bool>,
    /// The value given to `default()`, or `None` for the field's own default. Boxed, since
    /// few fields set one.
    #[doc(hidden)]
    pub default: Option<Box<Prop<Value>>>,
    #[doc(hidden)]
    pub strip_characters: Option<Box<Prop<Vec<String>>>>,
    #[doc(hidden)]
    pub trim: Prop<bool>,
    #[doc(hidden)]
    pub fill_using: Option<FieldTransform>,
    #[doc(hidden)]
    pub derive_using: Option<Box<Prop<Value>>>,
    #[doc(hidden)]
    pub submit_using: Option<FieldTransform>,
    pub(super) store_uploads: Option<Arc<Storage>>,
    /// Whether the field submits file IDs from `save_uploaded_file_using()`, rather than paths.
    pub(crate) saves_file_ids: bool,
    #[doc(hidden)]
    pub after_state_updated: Option<AfterStateUpdated>,
    #[doc(hidden)]
    pub live: Prop<bool>,
    /// The value given to `live_on_blur()`, or `None` for `false`. Boxed, as the debounce is,
    /// since few fields set one.
    #[doc(hidden)]
    pub live_on_blur: Option<Box<Prop<bool>>>,
    /// The delay given to `live_debounce()`, or `None` for the field's own.
    #[doc(hidden)]
    pub live_debounce: Option<Box<Prop<Duration>>>,
    #[doc(hidden)]
    pub partially_render_after_state_updated: Prop<bool>,
    #[doc(hidden)]
    pub partially_render_components_after_state_updated: Prop<Vec<String>>,
    #[doc(hidden)]
    pub extra_input_attributes: Vec<Prop<BTreeMap<String, Value>>>,
    /// The label, hint, attribute and content slot settings of the field's wrapper, boxed
    /// since most fields set few of them.
    #[doc(hidden)]
    pub wrapper: Box<FieldWrapper>,
    /// The most items given to `max_items_for_processing()`, or `None` for [`DEFAULT_MAX_ITEMS_FOR_PROCESSING`].
    #[doc(hidden)]
    pub max_items_for_processing: Option<Limit>,
    /// The rules in the order they run: `one_of()`'s, then `regex()`'s, then the others in the
    /// order the field added them.
    pub(crate) rules: Vec<FieldRules>,
    /// What the setters prefixed `unique_` and `exists_` set, or `None` until one does. Boxed,
    /// since few fields set one.
    #[cfg(feature = "database")]
    #[doc(hidden)]
    pub database_rules: Option<Box<crate::forms::DatabaseRuleSettings>>,
    #[doc(hidden)]
    pub validation_attribute: Prop<String>,
    #[doc(hidden)]
    pub validation_messages: Prop<BTreeMap<String, String>>,
    #[doc(hidden)]
    pub show_all_validation_messages: Prop<bool>,
    #[doc(hidden)]
    pub allow_html_validation_messages: Prop<bool>,
    #[doc(hidden)]
    pub validated: Prop<bool>,
    attribute_case: Option<Arc<Attribute>>,
}

/// The problem with an [`Expression`](crate::expression::Expression) given to `live()`,
/// `live_on_blur()` or `live_debounce()`, which only the server resolves.
pub(crate) const LIVE_EXPRESSION_PROBLEM: &str =
    "live(), live_on_blur() and live_debounce() take fixed values or closures, not expressions";

/// The settings of a field's wrapper, which [`FieldBase`] holds.
#[doc(hidden)]
#[derive(Clone, Debug)]
#[non_exhaustive]
pub struct FieldWrapper {
    #[doc(hidden)]
    pub id: Option<Prop<String>>,
    #[doc(hidden)]
    pub extra_attributes: Vec<Prop<BTreeMap<String, Value>>>,
    #[doc(hidden)]
    pub extra_field_wrapper_attributes: Vec<Prop<BTreeMap<String, Value>>>,
    #[doc(hidden)]
    pub hint: Hint,
    #[doc(hidden)]
    pub hidden_label: Prop<bool>,
    /// The value given to `inline_label()`, or `None` to follow the schema's.
    #[doc(hidden)]
    pub inline_label: Option<Prop<bool>>,
    #[doc(hidden)]
    pub autofocus: Prop<bool>,
    /// The value given to `mark_as_required()`, or `None` to follow `required()`.
    #[doc(hidden)]
    pub marked_as_required: Option<Prop<bool>>,
    /// The `slot` components of the content slots, such as `above_label()`, in the order they
    /// were first set.
    pub(crate) content_slots: Vec<(&'static str, Component)>,
    pub(crate) affix_actions: Vec<(&'static str, Vec<Prop<Schema>>)>,
    /// Fixed forms on dynamically resolved actions, for startup validation only.
    pub(crate) action_forms: Option<Surfaces>,
}

impl Default for FieldWrapper {
    fn default() -> Self {
        Self {
            id: None,
            extra_attributes: Vec::new(),
            extra_field_wrapper_attributes: Vec::new(),
            hint: Hint::default(),
            hidden_label: Prop::fixed(false),
            inline_label: None,
            autofocus: Prop::fixed(false),
            marked_as_required: None,
            content_slots: Vec::new(),
            affix_actions: Vec::new(),
            action_forms: None,
        }
    }
}

impl FieldBase {
    /// The column [`Repeater::table_from_schema`](super::Repeater::table_from_schema) builds from
    /// the field's label and required indicator, or `None` when a closure or expression sets
    /// either.
    pub(crate) fn table_column(&self) -> Option<TableColumn> {
        let label = self
            .label
            .value()
            .filter(|label| !label.trim().is_empty())?;
        let required = self
            .wrapper
            .marked_as_required
            .as_ref()
            .unwrap_or(&self.required)
            .value()?;
        Some(TableColumn::new(label.clone()).mark_as_required(*required))
    }

    /// Makes a field that isn't live live, keeping a closure that [`live()`] set.
    ///
    /// [`live()`]: super::TextInput::live
    #[doc(hidden)]
    pub fn make_live(&mut self) {
        if self.live.value() == Some(&false) {
            self.live = Prop::fixed(true);
        }
    }

    /// Whether `live()`, `live_on_blur()` or `live_debounce()` holds an expression.
    pub(crate) fn has_live_expression(&self) -> bool {
        self.live.is_expression()
            || self
                .live_on_blur
                .as_ref()
                .is_some_and(|on_blur| on_blur.is_expression())
            || self
                .live_debounce
                .as_ref()
                .is_some_and(|debounce| debounce.is_expression())
    }

    /// Whether `live()`, `live_on_blur()` and `live_debounce()` all hold fixed values.
    pub(crate) fn has_fixed_live(&self) -> bool {
        self.live.value().is_some()
            && self
                .live_on_blur
                .as_ref()
                .is_none_or(|on_blur| on_blur.value().is_some())
            && self
                .live_debounce
                .as_ref()
                .is_none_or(|debounce| debounce.value().is_some())
    }

    #[doc(hidden)]
    pub fn surface(&mut self, name: String, modal: Option<Modal>) {
        self.surfaces.set(name, modal);
    }

    /// Replaces the field's default modals. Explicit `surface()` declarations take precedence.
    /// A callback receives the field's context at render time and on each surface request.
    pub fn default_actions(&mut self, defaults: impl Into<Prop<BTreeMap<String, Modal>>>) {
        self.surfaces.defaults(defaults.into());
    }

    /// Replaces the content slot `name`, such as `aboveLabel`, keeping its place among the
    /// others.
    #[doc(hidden)]
    pub fn content_slot<Kind>(&mut self, name: &'static str, content: ContentSlot<Kind>) {
        let mut slot = CustomComponent::new("slot", json!({ "slot": name }))
            .key(format!("@{name}"))
            .small_action_triggers(name);
        slot.schema = content.0;
        let component = slot.into();

        match self
            .wrapper
            .content_slots
            .iter_mut()
            .find(|(slot, _)| *slot == name)
        {
            Some((_, existing)) => *existing = component,
            None => self.wrapper.content_slots.push((name, component)),
        }
    }

    #[doc(hidden)]
    pub fn add_affix_actions(&mut self, name: &'static str, actions: Prop<Schema>) {
        match self
            .wrapper
            .affix_actions
            .iter_mut()
            .find(|(slot, _)| *slot == name)
        {
            Some((_, registrations)) => registrations.push(actions),
            None => self.wrapper.affix_actions.push((name, vec![actions])),
        }
    }

    #[doc(hidden)]
    pub fn add_affix_schema<Kind>(
        &mut self,
        name: &'static str,
        actions: crate::schemas::ComponentSchema<Kind>,
    ) {
        self.add_affix_actions(name, actions.0);
    }

    /// Removes the content slot `name`, such as `aboveLabel`.
    #[doc(hidden)]
    pub fn without_content_slot(&mut self, name: &str) {
        self.wrapper.content_slots.retain(|(slot, _)| *slot != name);
    }

    /// `props` with the field's wrapper settings, each only when it's set: its attributes,
    /// required mark, label settings, autofocus and hint.
    async fn wrapper_props(
        &self,
        mut shared: Props,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Props> {
        for (name, registrations, id) in [
            (
                "extraInputAttributes",
                &self.extra_input_attributes,
                self.wrapper.id.as_ref(),
            ),
            ("extraAttributes", &self.wrapper.extra_attributes, None),
            (
                "extraFieldWrapperAttributes",
                &self.wrapper.extra_field_wrapper_attributes,
                None,
            ),
        ] {
            let attributes = attributes(registrations, id, context, state).await?;
            if !attributes.is_empty() {
                shared = shared.insert(name, attributes);
            }
        }

        let at = context.with_state(state.snapshot());
        if let Some(marked) = &self.wrapper.marked_as_required {
            shared = shared.prop("markedAsRequired", marked, &at).await?;
        }
        if self.wrapper.hidden_label.value() != Some(&false) {
            shared = shared
                .prop("hiddenLabel", &self.wrapper.hidden_label, &at)
                .await?;
        }
        // A schema's `inline_label()` applies to the fields inside it that don't set their own.
        match &self.wrapper.inline_label {
            Some(inline) if inline.value() != Some(&false) => {
                shared = shared.prop("inlineLabel", inline, &at).await?;
            }
            None if context.entry_scope.inline_label => {
                shared = shared.insert("inlineLabel", true);
            }
            _ => {}
        }
        if self.wrapper.autofocus.is_expression() {
            return Err(laravel::Error::msg(
                "autofocus() doesn't take an expression",
            ));
        }
        if self.wrapper.autofocus.resolve_in(context, state).await? {
            shared = shared.insert("autofocus", true);
        }
        shared = self.wrapper.hint.props(shared, &at).await?;

        Ok(shared)
    }

    /// The `slot` components the field shows around its label and content, in the field's
    /// container: its content slots, then its hint actions.
    pub(crate) fn wrapper_slots(&self, static_only: bool) -> Vec<Component> {
        let mut slots: Vec<Component> = self
            .wrapper
            .content_slots
            .iter()
            .map(|(_, slot)| slot.clone())
            .collect();

        for (name, actions) in self
            .wrapper
            .affix_actions
            .iter()
            .map(|(name, actions)| (*name, actions))
            .chain([("hintActions", &self.wrapper.hint.actions)])
        {
            slots.extend(crate::schemas::actions_slot(
                name,
                format!("@{name}"),
                actions,
                static_only,
            ));
        }

        slots
    }

    #[doc(hidden)]
    pub fn set_label(&mut self, label: Prop<String>) {
        self.label = label;
        self.has_explicit_label = true;
    }

    /// The base of a field of the React component type `kind`, such as `rating`, for the form
    /// value `name`, labelled from its name until it gets a label: `owner_id` is labelled
    /// "Owner id".
    pub fn new(kind: impl Into<String>, name: impl Into<FieldName>) -> Self {
        let name = name.into();

        Self {
            #[cfg(feature = "database")]
            attribute: name.attribute,
            #[cfg(feature = "database")]
            association: None,
            #[cfg(feature = "database")]
            relationship: None,
            #[cfg(feature = "database")]
            relationship_binding: crate::persistence::model::RelationshipBinding::default(),
            #[cfg(feature = "database")]
            order_column: None,
            #[cfg(feature = "database")]
            item_permissions: None,
            subject: None,
            surfaces: Surfaces::default(),
            kind: kind.into(),
            label: Prop::fixed(default_label(&name.name)),
            has_explicit_label: false,
            key: None,
            placement: GridPlacement::default(),
            item_layout: Layout::default(),
            name: name.name,
            helper_text: Prop::fixed(String::new()),
            required: Prop::fixed(false),
            disabled: Prop::fixed(false),
            hidden: Prop::fixed(false),
            grow: None,
            submitted: Prop::fixed(true),
            submitted_when_hidden: Prop::fixed(false),
            submitted_when_disabled: Prop::fixed(false),
            default: None,
            strip_characters: None,
            trim: Prop::fixed(false),
            fill_using: None,
            derive_using: None,
            submit_using: None,
            store_uploads: None,
            saves_file_ids: false,
            after_state_updated: None,
            live: Prop::fixed(false),
            live_on_blur: None,
            live_debounce: None,
            partially_render_after_state_updated: Prop::fixed(false),
            partially_render_components_after_state_updated: Prop::fixed(Vec::new()),
            extra_input_attributes: Vec::new(),
            wrapper: Box::default(),
            max_items_for_processing: None,
            rules: Vec::new(),
            #[cfg(feature = "database")]
            database_rules: None,
            validation_attribute: Prop::fixed(String::new()),
            validation_messages: Prop::fixed(BTreeMap::new()),
            show_all_validation_messages: Prop::fixed(false),
            allow_html_validation_messages: Prop::fixed(false),
            validated: Prop::fixed(true),
            attribute_case: None,
        }
    }

    /// The attribute definition `from_attribute()` built the field from, or `None` for a field
    /// built with `new()`.
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.attribute_case.as_deref()
    }

    /// Whether `strip_characters()` or `trim()` is configured, including a callback that
    /// may return an empty list or `false`. This doesn't evaluate either setting.
    #[must_use]
    pub fn has_state_cleanup(&self) -> bool {
        self.strip_characters.is_some() || self.trim.value() != Some(&false)
    }

    /// Strips characters, then trims whitespace, in `text`, as `strip_characters()` and `trim()`
    /// configure. The form does this to string values itself, so call it for the strings inside a
    /// list in [`Field::submitted_state`].
    ///
    /// # Errors
    ///
    /// Returns an error when the `strip_characters()` or `trim()` callback fails.
    pub async fn clean_state(&self, context: &Context, text: &mut String) -> laravel::Result<()> {
        if let Some(characters) = &self.strip_characters {
            for literal in characters.resolve(context).await? {
                if !literal.is_empty() {
                    *text = text.replace(&literal, "");
                }
            }
        }

        if self.trim.resolve(context).await? {
            text.truncate(text.trim_end().len());
            text.drain(..text.len() - text.trim_start().len());
        }

        Ok(())
    }

    /// Overrides the native attribute of this field without changing its state path.
    #[cfg(feature = "database")]
    pub fn attribute<M, T>(&mut self, column: laravel::model::Column<M, T>)
    where
        FieldName: From<laravel::model::Column<M, T>>,
    {
        self.attribute = FieldName::from(column).attribute;
    }

    /// Connects the field's items to an owned collection relationship.
    #[cfg(feature = "database")]
    pub fn relationship<M, N, R>(&mut self, relation: R)
    where
        M: laravel::model::Model,
        N: laravel::model::Model,
        R: laravel::model::Relation<M, Related = N> + Fn(&M) -> laravel::db::Builder<N>,
    {
        self.relationship_binding.relation(relation, true);
        self.bind();
    }

    /// Adds child checks, server values, hooks or a custom save to the field's relationship.
    /// It may come before or after [`FieldBase::relationship`].
    #[cfg(feature = "database")]
    pub fn relationship_persistence<N: laravel::model::Model>(
        &mut self,
        persistence: crate::persistence::ModelPersistence<N>,
    ) {
        self.relationship_binding.persistence(persistence);
        self.bind();
    }

    /// Problems with the relationship's persistence, which startup reports.
    pub(crate) fn relationship_problems(&self) -> Vec<String> {
        #[cfg(feature = "database")]
        return self
            .relationship_binding
            .problems(self.order_column.as_ref());
        #[cfg(not(feature = "database"))]
        Vec::new()
    }

    /// Stores each item's position in `column` of the related model when the relationship
    /// saves.
    #[cfg(feature = "database")]
    pub fn order_column(&mut self, column: impl Into<crate::persistence::OrderColumn>) {
        self.order_column = Some(column.into());
        self.bind();
    }

    #[cfg(feature = "database")]
    fn bind(&mut self) {
        self.relationship = self
            .relationship_binding
            .subject(self.order_column.as_ref());
    }

    /// Adds rules from `rules()`.
    #[doc(hidden)]
    pub fn add_rules(&mut self, rules: Prop<Vec<Rule>>) {
        self.rules.push(FieldRules::Rules(rules));
    }

    /// Adds the rules of a shortcut such as `same()`.
    #[doc(hidden)]
    pub fn add_rule_shortcut(&mut self, shortcut: RuleShortcut) {
        self.rules.push(FieldRules::Shortcut(shortcut));
    }

    /// Replaces the rules of the shortcut for the same Laravel rule, such as `unique()`'s, in
    /// their place, or adds them.
    #[doc(hidden)]
    pub fn set_rule_shortcut(&mut self, shortcut: RuleShortcut) {
        match shortcut
            .rule
            .and_then(|rule| self.rules.iter().position(|rules| rules.is_shortcut(rule)))
        {
            Some(position) => self.rules[position] = FieldRules::Shortcut(shortcut),
            None => self.rules.push(FieldRules::Shortcut(shortcut)),
        }
    }

    /// Replaces the rule `one_of()` sets, which runs first.
    #[doc(hidden)]
    pub fn set_one_of(&mut self, shortcut: RuleShortcut) {
        self.rules.retain(|rules| !rules.is_shortcut("in"));
        self.rules.insert(0, FieldRules::Shortcut(shortcut));
    }

    /// Replaces the rule `regex()` sets, which runs after `one_of()`'s.
    #[doc(hidden)]
    pub fn set_regex(&mut self, shortcut: RuleShortcut) {
        self.rules.retain(|rules| !rules.is_shortcut("regex"));
        let position = usize::from(
            self.rules
                .first()
                .is_some_and(|rules| rules.is_shortcut("in")),
        );
        self.rules.insert(position, FieldRules::Shortcut(shortcut));
    }

    /// Whether the field may have rules, which only fixed empty lists from `rules()` rule out.
    pub(crate) fn has_rules(&self) -> bool {
        self.rules.iter().any(|rules| match rules {
            FieldRules::Rules(rules) => rules.value().is_none_or(|rules| !rules.is_empty()),
            FieldRules::Shortcut(_) => true,
        })
    }

    pub(crate) fn has_order_column(&self) -> bool {
        #[cfg(feature = "database")]
        return self.order_column.is_some();
        #[cfg(not(feature = "database"))]
        false
    }

    #[cfg(feature = "database")]
    pub(crate) async fn read_attribute(&self, context: &Context) -> laravel::Result<Option<Value>> {
        if let Some(attribute) = &self.attribute
            && !context.allows_form_column(attribute.name())
        {
            return Ok(None);
        }
        if let Some(association) = &self.association {
            return Ok(association
                .read(context)
                .await?
                .map(|value| association.fill_value(value)));
        }
        self.attribute
            .as_ref()
            .map(|attribute| attribute.read(context))
            .transpose()
            .map(Option::flatten)
    }

    pub(crate) fn has_attribute(&self) -> bool {
        #[cfg(feature = "database")]
        return self.attribute.is_some() || self.association.is_some();
        #[cfg(not(feature = "database"))]
        false
    }

    pub(crate) fn has_relationship(&self) -> bool {
        #[cfg(feature = "database")]
        return self.relationship.is_some();
        #[cfg(not(feature = "database"))]
        false
    }
}

/// Builds a field with its ordinary constructor `new`, given the field name of the attribute
/// that `case` describes, then adds the attribute's label and rules as `label()` and `rules()`
/// do and keeps the attribute for [`FieldBase::attribute_case`]. A custom field's
/// `from_attribute()` calls it with its own `new()`, as Filament's own fields do.
pub fn from_attribute<F: Field>(case: impl Attributes, new: impl FnOnce(FieldName) -> F) -> F {
    let attribute = case.attribute();
    let field = new(attribute.field_name());
    configure_from_attribute(field, attribute)
}

/// Builds a field for a value stored on the link to the owner of a related record action, such as
/// a member's role on a team, as [`from_attribute`] does. The field's state path is `pivot.` and
/// the attribute's name. Its view and update decisions read the owner as their subject, and the
/// field stays hidden without one. The action must allow the attribute with
/// `allow_pivot_attributes()`.
#[cfg(feature = "database")]
pub fn from_pivot_attribute<F: Field>(
    case: impl Attributes,
    new: impl FnOnce(FieldName) -> F,
) -> F {
    let mut attribute = case.attribute();
    attribute.pivot = true;
    let field = new(FieldName::from(format!("pivot.{}", attribute.name())));
    configure_from_attribute(field, attribute)
}

fn configure_from_attribute<F: Field>(mut field: F, attribute: Attribute) -> F {
    let base = field.base_mut();

    if let Some(label) = &attribute.label {
        base.set_label(label.clone());
    }
    for (rules, condition) in &attribute.rules {
        base.add_rules(rules_when(rules.clone(), condition.clone()));
    }
    base.attribute_case = Some(Arc::new(attribute));

    field
}

/// `rules`, active only while `condition` holds.
fn rules_when(rules: Prop<Vec<Rule>>, condition: Prop<bool>) -> Prop<Vec<Rule>> {
    match condition.value() {
        Some(true) => return rules,
        Some(false) => return Prop::fixed(Vec::new()),
        None => {}
    }
    Prop::from(move |context: Context| {
        let (rules, condition) = (rules.clone(), condition.clone());
        async move {
            if condition.resolve(&context).await? {
                rules.resolve(&context).await
            } else {
                Ok(Vec::new())
            }
        }
    })
}

/// Rules a field adds, in the order it adds them.
#[derive(Clone, Debug)]
pub(crate) enum FieldRules {
    Rules(Prop<Vec<Rule>>),
    Shortcut(RuleShortcut),
}

impl FieldRules {
    /// Whether these are a shortcut's for the Laravel rule `rule`. Only `one_of()` adds `in`,
    /// and only `regex()` adds `regex`.
    fn is_shortcut(&self, rule: &str) -> bool {
        matches!(self, Self::Shortcut(shortcut) if shortcut.rule == Some(rule))
    }
}

/// A field's shared settings, worked out for one request and the form's state. A field inside
/// a hidden or disabled component is hidden or disabled too.
#[derive(Clone, Debug)]
pub struct ResolvedField {
    pub(crate) path: String,
    pub(crate) label: String,
    pub(crate) helper_text: String,
    /// The wrapper's inline label setting, absent until rendered or when the browser controls it.
    pub(crate) fixed_inline_label: Option<bool>,
    pub(crate) required: bool,
    pub(crate) disabled: bool,
    /// The browser can unlock a disabled field only if this expression is present.
    pub(crate) disabled_when: Option<Value>,
    pub(crate) hidden: bool,
    pub(crate) persisted_selection: Option<Arc<Value>>,
    pub(super) initial: Option<(Arc<InitialValues>, usize)>,
    /// The field's `validation_attribute()`, worked out only while the form validates.
    pub(crate) validation_attribute: Option<String>,
    /// The field's `validation_messages()`, worked out only while the form validates.
    pub(crate) validation_messages: BTreeMap<String, String>,
}

impl ResolvedField {
    pub(crate) fn relationship_over_limit(&self) -> bool {
        self.persisted_selection
            .as_deref()
            .is_some_and(Value::is_null)
    }

    /// The field's state path in its form, such as `address.city`, which the browser holds its
    /// value at.
    #[must_use]
    pub fn state_path(&self) -> &str {
        &self.path
    }

    /// Loads this field's server fill or default, never opening arguments or earlier edits.
    /// Available during `validate_state()` except when editing a parent form's draft.
    /// A field without a filled value or default resolves to `null`.
    #[must_use]
    pub fn initial_value(&self) -> Option<BoxFuture<'_, Value>> {
        let (initial, index) = self.initial.as_ref()?;
        Some(Box::pin(initial.value(*index, &self.path)))
    }

    /// The field's label.
    #[must_use]
    pub fn label(&self) -> &str {
        &self.label
    }

    /// Whether the field needs a value.
    #[must_use]
    pub fn is_required(&self) -> bool {
        self.required
    }

    /// Whether the user can't change the field.
    #[must_use]
    pub fn is_disabled(&self) -> bool {
        self.disabled
    }

    /// How validation messages name the field. While the form validates, it's the field's
    /// `validation_attribute()` when that isn't blank. Otherwise it's the label with the first
    /// letter lowercased, as in "The site name field is required.", unless the second is
    /// uppercase too, so an acronym such as "URL" or "VAT number" keeps its case.
    #[must_use]
    pub fn validation_label(&self) -> String {
        if let Some(attribute) = &self.validation_attribute {
            return attribute.clone();
        }

        Self::lcfirst_preserving_acronyms(&self.label)
    }

    pub(super) fn lcfirst_preserving_acronyms(value: &str) -> String {
        let mut characters = value.chars();

        match (characters.next(), characters.next()) {
            (Some(first), second) if !second.is_some_and(char::is_uppercase) => first
                .to_lowercase()
                .chain(value[first.len_utf8()..].chars())
                .collect(),
            _ => value.to_owned(),
        }
    }

    /// "The … field is required." when the field is required and `value` is blank: `null`, a
    /// text of only whitespace, or an empty list or object, as Laravel's `required` rule says.
    /// Unless the field's `validation_messages()` override it, under the `required` key.
    #[must_use]
    pub fn required_error(&self, value: &Value) -> Option<String> {
        (self.required && crate::expression::blank(value))
            .then(|| self.validation_message("required", "The :attribute field is required."))
    }

    /// The message for the failed constraint `rule`, such as `required` or `max`: the
    /// field's `validation_messages()` override for it, or `default` without one or when it's
    /// blank. `:attribute` in the message becomes [`ResolvedField::validation_label`].
    #[must_use]
    pub fn validation_message(&self, rule: &str, default: &str) -> String {
        self.validation_message_with(rule, default, Vec::new())
    }

    pub(super) fn validation_message_with(
        &self,
        rule: &str,
        default: &str,
        mut replacements: Vec<(&str, String)>,
    ) -> String {
        let label = self.validation_label();
        replacements.push(("attribute", lang::translate(&label).into_owned()));
        self.validation_messages
            .get(rule)
            .map(|message| lang::replace(message, &replacements))
            .filter(|message| !message.trim().is_empty())
            .unwrap_or_else(|| crate::localization::replace(default, &replacements))
    }
}

/// How the form uses a field, through its [`Field`] methods and the [`FieldBase`] they share.
impl dyn Field {
    /// The state path given to `new()`, relative to the components around the field.
    pub(crate) fn name(&self) -> &str {
        &self.base().name
    }

    /// The field's own key: the one `key()` set, or its name.
    pub(crate) fn key(&self) -> &str {
        self.base()
            .key
            .as_deref()
            .filter(|key| !key.is_empty())
            .unwrap_or(&self.base().name)
    }

    pub(crate) fn after_state_updated(&self) -> Option<&AfterStateUpdated> {
        self.base().after_state_updated.as_ref()
    }

    /// The most items the field holds, as `max_items_for_processing()` sets it, for the request in `context`,
    /// without the form's state.
    pub(crate) async fn max_items_for_processing(
        &self,
        context: &Context,
    ) -> laravel::Result<usize> {
        match &self.base().max_items_for_processing {
            Some(max) => max.resolve(context).await,
            None => Ok(DEFAULT_MAX_ITEMS_FOR_PROCESSING),
        }
    }

    pub(crate) fn partially_rendered_components(&self) -> &Prop<Vec<String>> {
        &self.base().partially_render_components_after_state_updated
    }

    /// The keys to render again after the field's change, as the field names them, for the
    /// keys `keys` and itself when `itself`, or `None` for the whole form.
    pub(crate) fn partially_rendered_keys(
        &self,
        mut keys: Vec<String>,
        itself: bool,
    ) -> Option<Vec<String>> {
        if itself && !keys.iter().any(|wanted| wanted == self.key()) {
            keys.insert(0, self.key().to_owned());
        }

        (!keys.is_empty()).then_some(keys)
    }

    /// The field's settings for `state`, at the state path `path`, hidden and disabled as its
    /// own settings `own` and the components around it, `inherited`, say.
    pub(crate) async fn resolve(
        &self,
        context: &Context,
        state: &FormState,
        path: &str,
        inherited: &Inherited,
        own: &OwnFlags,
    ) -> laravel::Result<ResolvedField> {
        let base = self.base();

        Ok(ResolvedField {
            path: path.to_owned(),
            label: base.label.resolve_in(context, state).await?,
            helper_text: base.helper_text.resolve_in(context, state).await?,
            fixed_inline_label: None,
            required: base.required.resolve_in(context, state).await?,
            disabled: inherited.disabled || own.disabled,
            disabled_when: None,
            hidden: inherited.hidden || own.hidden,
            persisted_selection: own.persisted_selection.clone(),
            initial: None,
            validation_attribute: None,
            validation_messages: BTreeMap::new(),
        })
    }

    /// `resolved` with the field's `validation_attribute()` and `validation_messages()` worked
    /// out, for validating its value.
    pub(crate) async fn for_validation(
        &self,
        context: &Context,
        state: &FormState,
        resolved: &ResolvedField,
    ) -> laravel::Result<ResolvedField> {
        let base = self.base();
        let attribute = base.validation_attribute.resolve_in(context, state).await?;

        Ok(ResolvedField {
            validation_attribute: Some(attribute).filter(|attribute| !attribute.trim().is_empty()),
            validation_messages: base.validation_messages.resolve_in(context, state).await?,
            ..resolved.clone()
        })
    }

    /// Whether the field validates while it's left out of the submission.
    pub(crate) async fn is_validated(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<bool> {
        self.base().validated.resolve_in(context, state).await
    }

    /// Whether the field may have rules from `rules()`, its shortcuts or its items' rules.
    pub(crate) fn has_rules(&self) -> bool {
        self.base().has_rules() || !self.nested_recursive_validation_rules().is_empty()
    }

    /// The field's rules from `rules()` and its shortcuts, `one_of()`'s and `regex()`'s first,
    /// then the others in the order it added them, for its
    /// place in `context`. `name` gives the name the rules read another field by,
    /// for its path as a shortcut names it. A shortcut's rules use the message in the field's
    /// `validation_messages()` for its rule name, in `resolved`.
    pub(super) async fn rules(
        &self,
        context: &Context,
        siblings: &SiblingValues,
        resolved: &ResolvedField,
        mut name: impl FnMut(&str) -> String,
    ) -> laravel::Result<Vec<Rule>> {
        let base = self.base();
        let mut rules = Vec::new();

        for added in &base.rules {
            match added {
                FieldRules::Rules(added) => rules.extend(added.resolve(context).await?),
                FieldRules::Shortcut(shortcut) => {
                    let fields = shortcut.fields.iter().map(|path| name(path)).collect();
                    rules.extend(
                        shortcut
                            .resolve(
                                context.with_state(context.state().snapshot()),
                                siblings,
                                fields,
                                base,
                                resolved,
                            )
                            .await?,
                    );
                }
            }
        }

        Ok(rules)
    }

    /// The rules of each of the field's items, from its
    /// [`nested_recursive_validation_rules()`](Field::nested_recursive_validation_rules), for
    /// its place in `context`.
    pub(super) async fn item_rules(&self, context: &Context) -> laravel::Result<Vec<Rule>> {
        let mut rules = Vec::new();
        for added in self.nested_recursive_validation_rules() {
            rules.extend(added.resolve(context).await?);
        }
        Ok(rules)
    }

    pub(crate) async fn is_submitted(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<bool> {
        self.base().submitted.resolve_in(context, state).await
    }

    /// A filled value in the type the frontend sends back, for the field's place in `context`
    /// and `state`. A field with items gets the skeleton of its items, which the walk reads
    /// their keys from.
    pub(crate) async fn to_browser(
        &self,
        context: &Context,
        state: &FormState,
        value: Value,
    ) -> laravel::Result<Value> {
        if self.item_schema().is_some() {
            return Ok(self.item_skeleton(&value));
        }

        self.browser_state(&context.with_state(state.snapshot()), value)
            .await
    }

    pub(crate) fn item_skeleton(&self, value: &Value) -> Value {
        let mut items = skeleton(item_keys(value).filter(|key| valid_item_key(key)));
        if !self.item_data_path().is_empty()
            && let Value::Object(items) = &mut items
        {
            for item in items.values_mut() {
                set_path(
                    item.as_object_mut().expect("item"),
                    self.item_data_path(),
                    json!({}),
                );
            }
        }
        if let (Some(identity), Value::Object(items), Value::Object(source)) =
            (self.item_identity(), &mut items, value)
        {
            for (key, item) in items {
                item[identity] = source[key].get(identity).cloned().unwrap_or(Value::Null);
            }
        }
        items
    }

    /// The loaded or default value after the field's `fill_using()` callback, in isolation.
    pub(crate) async fn apply_fill(
        &self,
        context: &Context,
        state: &FormState,
        value: Value,
    ) -> laravel::Result<Value> {
        match &self.base().fill_using {
            Some(fill) => (fill.0)(context.with_state(state.snapshot()), value).await,
            None => Ok(value),
        }
    }

    /// The submitted value after the field's `submit_using()` callback, in isolation.
    pub(crate) async fn apply_submit(
        &self,
        context: &Context,
        state: &FormState,
        value: Value,
    ) -> laravel::Result<Value> {
        match &self.base().submit_using {
            Some(submit) => (submit.0)(context.with_state(state.snapshot()), value).await,
            None => Ok(value),
        }
    }

    /// The value the field starts with, for its place in `context` and `state`: the value given
    /// to `default()` converted for the browser, or the field's own default. A field with items
    /// starts with none.
    pub(crate) async fn default(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Value> {
        if self.item_schema().is_some() {
            return Ok(Value::Object(Map::new()));
        }

        let context = context.with_state(state.snapshot());
        match &self.base().default {
            Some(default) => {
                let value = default.resolve(&context).await?;
                // `fill_using()` transforms the raw value, and the form normalizes its result.
                if self.base().fill_using.is_some() {
                    return Ok(value);
                }
                self.filled_state(&context, value).await
            }
            None => self.default_state(&context).await,
        }
    }

    pub(crate) fn supplied_item_count(&self, value: &Value) -> usize {
        match (self.item_schema(), value) {
            (Some(_), Value::Array(items)) => items.len(),
            (Some(_), Value::Object(items)) => items.len(),
            _ => 0,
        }
    }

    /// Check the size before allocating empty items or copying fixed defaults, and before
    /// giving any default items to `fill_using()`.
    pub(crate) async fn default_items(
        &self,
        context: &Context,
        state: &FormState,
        check: impl Fn(usize) -> laravel::Result<()>,
    ) -> laravel::Result<Value> {
        let context = context.with_state(state.snapshot());
        let items = if let Some(default) = &self.base().default {
            if let Some(value) = default.value() {
                Cow::Borrowed(value)
            } else {
                Cow::Owned(default.resolve(&context).await?)
            }
        } else if let Some(count) = self.default_item_count() {
            let count = count.resolve(&context).await?;
            check(count)?;
            let item = if self.simple_item().is_some() {
                Value::Null
            } else {
                Value::Object(Map::new())
            };
            return Ok(Value::Array(vec![item; count]));
        } else {
            Cow::Owned(self.default_state(&context).await?)
        };
        check(self.supplied_item_count(&items))?;
        Ok(items.into_owned())
    }

    /// The value the browser holds for the field: a field with items holds its item keys in
    /// order.
    pub(crate) fn flat(&self, value: Value) -> Value {
        if self.item_schema().is_some() {
            return Value::Array(item_keys(&value).map(Value::String).collect());
        }

        value
    }

    /// The validation message for `value`, or `None` when it's valid. A field with items needs
    /// them keyed, which the form does with whatever the browser sends.
    pub(crate) async fn validate_value(
        &self,
        context: &Context,
        value: &Value,
        state: &FormState,
        resolved: &ResolvedField,
    ) -> laravel::Result<Option<String>> {
        if self.item_schema().is_some() && !value.is_object() {
            return Ok(Some(resolved.validation_message(
                "list",
                "The :attribute field must be a list.",
            )));
        }

        let mut context = context.with_state(state.snapshot());
        if self.upload_policy().is_some() && (resolved.hidden || resolved.disabled) {
            context = context.disabled_around(true);
        }
        self.validate_state(&context, value, resolved).await
    }

    /// The field as the frontend receives it, with the settings in `resolution`, without the
    /// components inside it. While a setting the browser can't follow hides it, the node is
    /// hidden, without props.
    pub(crate) async fn render(
        &self,
        context: &Context,
        state: &FormState,
        key: Option<String>,
        resolution: Resolution,
    ) -> laravel::Result<Node> {
        let base = self.base();
        let Resolution {
            field: mut resolved,
            inherited,
            own,
        } = resolution;
        let mut node = Node {
            kind: base.kind.clone(),
            key,
            hidden: true,
            ..Node::default()
        };

        if inherited.renders_hidden || own.hidden && own.hidden_when.is_none() {
            return Ok(node);
        }

        // Whether the user can't change the field whatever they do in the form, which the
        // browser can't follow.
        let locked = inherited.locked || own.disabled && own.disabled_when.is_none();
        if base.has_live_expression() {
            return Err(laravel::Error::msg(LIVE_EXPRESSION_PROBLEM));
        }
        let live = if locked || !base.live.resolve_in(context, state).await? {
            None
        } else {
            let on_blur = match &base.live_on_blur {
                Some(on_blur) => on_blur.resolve_in(context, state).await?,
                None => false,
            };
            let debounce = match &base.live_debounce {
                Some(debounce) => debounce.resolve_in(context, state).await?,
                None => Duration::ZERO,
            };
            if !debounce.is_zero() && debounce < Duration::from_millis(1) {
                return Err(laravel::Error::msg(
                    "live debounce must be zero or at least one millisecond",
                ));
            }
            Some((on_blur, debounce))
        };
        let mut shared = Props::new()
            .insert("name", &resolved.path)
            .resolved("label", &resolved.label, &base.label, context)
            .resolved(
                "helperText",
                non_empty(resolved.helper_text.clone()),
                &base.helper_text,
                context,
            )
            .resolved("required", resolved.required, &base.required, context)
            .insert("disabled", resolved.disabled)
            .insert(
                "live",
                live.map(|(on_blur, debounce)| {
                    json!({
                        "onBlur": on_blur,
                        "debounce": (!debounce.is_zero()).then_some(debounce.as_millis()),
                    })
                }),
            );

        #[cfg(feature = "database")]
        if resolved.relationship_over_limit()
            && let Some(association) = &base.association
        {
            shared = shared.insert(
                "helperText",
                crate::localization::replace(
                    association.limit_message(),
                    &[("limit", MAX_LABELS.to_string())],
                ),
            );
        }

        if let Some(identity) = self.item_identity() {
            shared = shared.insert("itemIdentity", identity);
        }

        shared = base.wrapper_props(shared, context, state).await?;
        if !shared.expressions.contains_key("inlineLabel") {
            resolved.fixed_inline_label = shared.values.get("inlineLabel").and_then(Value::as_bool);
        }
        resolved.disabled_when = inherited.disabled_expression(&own);
        let mut props = self
            .props(&context.with_state(state.snapshot()), &resolved)
            .await?;

        let allow_html = &base.allow_html_validation_messages;
        if allow_html.resolve_in(context, state).await? {
            shared = shared.insert("allowHtmlValidationMessages", true);
        }

        // A field is disabled while any component around it is, so its expression is any of
        // theirs.
        if let Some(expression) = resolved.disabled_when {
            shared.expressions.insert("disabled".to_owned(), expression);
        }

        props.extend(shared);
        node.hidden = false;
        node.hidden_when.clone_from(&own.hidden_when);
        node.grid = base.placement.resolve(context, state).await?;
        node.props = props.values;
        node.expressions = props.expressions;

        node.with_growth(base.grow.as_ref(), context, state).await
    }
}

/// Whether `key` can key an item: it can't hold a `.`, which would nest the item's state path,
/// and the browser can't send one that would.
pub(crate) fn valid_item_key(key: &str) -> bool {
    !key.is_empty()
        && key.len() <= 64
        && key
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || byte == b'-' || byte == b'_')
}
