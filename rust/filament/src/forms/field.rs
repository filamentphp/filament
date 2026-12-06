use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;
use std::time::Duration;

use serde_json::{Map, Value, json};

use super::{
    AfterStateUpdated, BoxFuture, CallbackFuture, FormState, Prop, default_label, item_keys, skeleton, validation_label,
};
use crate::Context;
use crate::schema::{Component, Inner, Method};

pub(crate) type SubmittedStateFn = Arc<dyn Fn(Context, Value) -> CallbackFuture<Value> + Send + Sync>;

/// A field's `submitted_state_using()` callback.
#[doc(hidden)]
#[derive(Clone)]
pub struct SubmittedStateUsing(pub(crate) SubmittedStateFn);

impl SubmittedStateUsing {
    #[doc(hidden)]
    pub fn new<F, Fut>(submitted_state: F) -> Self
    where
        F: Fn(Context, Value) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        Self(Arc::new(move |context, value| {
            Box::pin(submitted_state(context, value))
        }))
    }
}

impl fmt::Debug for SubmittedStateUsing {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("SubmittedStateUsing").finish_non_exhaustive()
    }
}

/// A field: a component whose value its form holds, validates and submits. Filament's own
/// fields implement it, and so does a custom field:
///
/// ```no_run
/// # use filament::Context;
/// # use filament::forms::{BoxFuture, Field, FieldBase, Prop, ResolvedField};
/// # use serde_json::{Value, json};
/// #[derive(Clone, Debug)]
/// pub struct Rating {
///     field: FieldBase,
///     stars: Prop<u8>,
/// }
///
/// filament::field_builders!(Rating);
///
/// impl Rating {
///     pub fn new(name: impl Into<String>) -> Self {
///         Self { field: FieldBase::new("rating", name), stars: Prop::fixed(5) }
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
///     fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Value> {
///         Box::pin(async move { Ok(json!({ "stars": self.stars.resolve(context).await? })) })
///     }
/// }
/// ```
///
/// [`field_builders!`](crate::field_builders) gives it the builders every field has, such as
/// `label()`, `required()`, `live()` and `after_state_updated()`, and the form handles what
/// they set: hiding, disabling, hooks, live updates and partial renders. Its React component,
/// registered under the type given to [`FieldBase::new`], receives the props that every field
/// has (`name`, `label`, `helperText`, `required`, `disabled`, `runsHooks` and `live`)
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

    /// The props of the field's React component, besides those every field has, for the form's
    /// state in `context` and the field's shared settings `field`. It isn't called while the field
    /// is hidden.
    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Value>;

    /// The value the field starts with when the form fills none. `null` by default.
    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        let _ = context;
        Box::pin(async { Ok(Value::Null) })
    }

    /// A value the form filled, or a hook's `old` value, converted to the type the field's
    /// React component sends back, such as a number to the text a text input holds. Unchanged
    /// by default.
    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        let _ = context;
        Box::pin(async { Ok(value) })
    }

    /// The valid value converted to the one the submit handler receives, such as an empty text
    /// to `null`. Unchanged by default. An app's `submitted_state_using()` runs after it.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        let _ = context;
        Box::pin(async { Ok(value) })
    }

    /// The validation message for `value`, which comes from the browser, or `None` when it's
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

    /// The methods the field's React component calls, by name, made with [`Method::new`] or
    /// [`Method::write`], such as a select's `search`. None by default.
    fn methods(&self) -> BTreeMap<String, Method> {
        BTreeMap::new()
    }

    /// What's wrong with the field's setup, each as a sentence about the field, such as
    /// "it has `default()`, which a multiple select doesn't support". The panel's startup check
    /// reports them. None by default.
    fn problems(&self) -> Vec<String> {
        Vec::new()
    }

    /// The components inside each of the field's items, for a field whose value is a list of
    /// items, such as a [`Repeater`](super::Repeater), or `None` for a field with one value, as
    /// by default. The form then holds the value as items keyed in order, fills them from a
    /// list or an object, sends the browser the item keys in order at the field's state path
    /// and each item's values under `<state path>.<item key>`, renders a `repeater-item` node
    /// for each item, and submits them as a list. [`Field::browser_state`],
    /// [`Field::default_state`] and [`Field::submitted_state`] aren't called.
    fn item_schema(&self) -> Option<&[Component]> {
        None
    }

    /// The most items a field with [`Field::item_schema`] holds from a request: more fail it
    /// with a `422`, since the browser decides how many it sends and each item's components
    /// resolve for every request. [`DEFAULT_MAX_ITEMS`] by default.
    fn max_items<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, usize> {
        let _ = context;
        Box::pin(async { Ok(DEFAULT_MAX_ITEMS) })
    }
}

/// The most items a field with items holds from a request, unless it sets another with
/// [`Field::max_items`].
pub const DEFAULT_MAX_ITEMS: usize = 100;

impl<F: Field> From<F> for Component {
    fn from(field: F) -> Self {
        Component(Arc::new(Inner::Field(Arc::new(field))))
    }
}

/// What every field has, whatever its type, which [`field_builders!`](crate::field_builders)
/// sets: its type, name, key, label and the rest. A field keeps one and returns it from
/// [`Field::base`].
#[derive(Clone, Debug)]
#[non_exhaustive]
pub struct FieldBase {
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
    pub label: Prop<String>,
    #[doc(hidden)]
    pub helper_text: Prop<Option<String>>,
    #[doc(hidden)]
    pub required: Prop<bool>,
    #[doc(hidden)]
    pub disabled: Prop<bool>,
    #[doc(hidden)]
    pub hidden: Prop<bool>,
    #[doc(hidden)]
    pub submitted: Prop<bool>,
    #[doc(hidden)]
    pub submitted_when_hidden: Prop<bool>,
    #[doc(hidden)]
    pub submitted_when_disabled: Prop<bool>,
    #[doc(hidden)]
    pub submitted_state_using: Option<SubmittedStateUsing>,
    #[doc(hidden)]
    pub after_state_updated: Option<AfterStateUpdated>,
    #[doc(hidden)]
    pub live: Prop<Option<Live>>,
    #[doc(hidden)]
    pub renders_only: Prop<RendersOnly>,
}

impl FieldBase {
    /// The base of a field of the React component type `kind`, such as `rating`, for the form
    /// value `name`, labelled from its name until it gets a label: `owner_id` is labelled
    /// "Owner id".
    pub fn new(kind: impl Into<String>, name: impl Into<String>) -> Self {
        let name = name.into();

        Self {
            kind: kind.into(),
            label: Prop::fixed(default_label(&name)),
            key: None,
            name,
            helper_text: Prop::fixed(None),
            required: Prop::fixed(false),
            disabled: Prop::fixed(false),
            hidden: Prop::fixed(false),
            submitted: Prop::fixed(true),
            submitted_when_hidden: Prop::fixed(false),
            submitted_when_disabled: Prop::fixed(false),
            submitted_state_using: None,
            after_state_updated: None,
            live: Prop::fixed(None),
            renders_only: Prop::fixed(RendersOnly::default()),
        }
    }

    /// The name the field was made with: its state path inside the components around it.
    #[must_use]
    pub fn name(&self) -> &str {
        &self.name
    }

    /// Makes the field live, sending its changes on blur when `on_blur` is set and after
    /// `debounce` when it's given, besides how it was already live, for `live()` and its
    /// variants.
    #[doc(hidden)]
    pub fn make_live(&mut self, on_blur: bool, debounce: Option<Duration>) {
        let mut live = self.live.value().copied().flatten().unwrap_or_default();
        live.on_blur |= on_blur;
        live.debounce = debounce.or(live.debounce);
        self.live = Prop::fixed(Some(live));
    }

    /// The fixed keys the field renders again, for `renders_only()` and
    /// `renders_only_itself()`, which combine.
    #[doc(hidden)]
    pub fn renders_only_mut(&mut self) -> &mut RendersOnly {
        if self.renders_only.value().is_none() {
            self.renders_only = Prop::fixed(RendersOnly::default());
        }

        self.renders_only.value_mut().expect("the keys were just made fixed")
    }

    #[doc(hidden)]
    pub fn renders_only_using<F, Fut>(&mut self, keys: F)
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<String>>> + Send + 'static,
    {
        self.renders_only = Prop::using_map(keys, |components| RendersOnly {
            itself: false,
            components,
        });
    }
}

/// How a live field sends its changes, which
/// [`live_using()`](super::TextInput::live_using) returns: [`Live::default`] as
/// [`live()`](super::TextInput::live) does, changed by [`Live::on_blur`] and [`Live::debounce`],
/// which combine.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Live {
    pub(crate) on_blur: bool,
    pub(crate) debounce: Option<Duration>,
}

impl Live {
    /// Sends the field's changes when the user leaves it, as
    /// [`live_on_blur()`](super::TextInput::live_on_blur) does.
    #[must_use]
    pub fn on_blur(mut self) -> Self {
        self.on_blur = true;
        self
    }

    /// Sends the field's changes once the user stops typing for `debounce`, as
    /// [`live_debounce()`](super::TextInput::live_debounce) does. Zero leaves the debounce to
    /// the field.
    #[must_use]
    pub fn debounce(mut self, debounce: Duration) -> Self {
        self.debounce = Some(debounce);
        self
    }
}

/// What a live field renders again after a change, instead of the whole form.
#[doc(hidden)]
#[derive(Clone, Debug, Default)]
pub struct RendersOnly {
    pub(crate) itself: bool,
    pub(crate) components: Vec<String>,
}

impl RendersOnly {
    #[doc(hidden)]
    pub fn itself(&mut self) {
        self.itself = true;
    }

    #[doc(hidden)]
    pub fn components(&mut self, keys: Vec<String>) {
        self.components = keys;
    }

    /// The keys to render again, as the field names them, or `None` for the whole form. `key`
    /// is the field's own key.
    pub(crate) fn keys(&self, key: &str) -> Option<Vec<String>> {
        if !self.itself && self.components.is_empty() {
            return None;
        }

        let mut keys = self.components.clone();

        if self.itself && !keys.iter().any(|wanted| wanted == key) {
            keys.insert(0, key.to_owned());
        }

        Some(keys)
    }
}

/// A field's shared settings, worked out for one request and the form's state. A field inside
/// a hidden or disabled component is hidden or disabled too.
#[derive(Clone, Debug)]
pub struct ResolvedField {
    pub(crate) path: String,
    pub(crate) label: String,
    pub(crate) helper_text: Option<String>,
    pub(crate) required: bool,
    pub(crate) disabled: bool,
    pub(crate) hidden: bool,
}

impl ResolvedField {
    /// The field's state path in its form, such as `address.city`, which the browser holds its
    /// value at.
    #[must_use]
    pub fn state_path(&self) -> &str {
        &self.path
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

    /// How validation messages name the field: its label with the first letter lowercased,
    /// as in "The site name field is required."
    #[must_use]
    pub fn validation_label(&self) -> String {
        validation_label(&self.label)
    }

    /// "The … field is required." when the field is required and `value` is blank: `null`, a
    /// text of only whitespace, or an empty list or object, as Laravel's `required` rule says.
    #[must_use]
    pub fn required_error(&self, value: &Value) -> Option<String> {
        let blank = match value {
            Value::Null => true,
            Value::String(text) => text.trim().is_empty(),
            Value::Array(values) => values.is_empty(),
            Value::Object(values) => values.is_empty(),
            Value::Bool(_) | Value::Number(_) => false,
        };

        (self.required && blank).then(|| format!("The {} field is required.", self.validation_label()))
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

    pub(crate) fn renders_only(&self) -> &Prop<RendersOnly> {
        &self.base().renders_only
    }

    /// The field's own settings for `state`, at the state path `path`, before those of the
    /// components around it.
    pub(crate) async fn resolve(
        &self,
        context: &Context,
        state: &FormState,
        path: &str,
    ) -> laravel::Result<ResolvedField> {
        let base = self.base();

        Ok(ResolvedField {
            path: path.to_owned(),
            label: base.label.resolve_in(context, state).await?,
            helper_text: base.helper_text.resolve_in(context, state).await?,
            required: base.required.resolve_in(context, state).await?,
            disabled: base.disabled.resolve_in(context, state).await?,
            hidden: base.hidden.resolve_in(context, state).await?,
        })
    }

    pub(crate) async fn is_submitted(&self, context: &Context, state: &FormState) -> laravel::Result<bool> {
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
            return Ok(skeleton(item_keys(&value).filter(|key| valid_item_key(key))));
        }

        self.browser_state(&context.with_state(state.snapshot()), value).await
    }

    /// The value after the field's `submitted_state_using()` callback, if it has one.
    pub(crate) async fn apply_submitted_state(&self, context: &Context, value: Value) -> laravel::Result<Value> {
        match &self.base().submitted_state_using {
            Some(submitted_state) => (submitted_state.0)(context.clone(), value).await,
            None => Ok(value),
        }
    }

    /// The value the field starts with, for its place in `context` and `state`: no items for
    /// a field with items.
    pub(crate) async fn default(&self, context: &Context, state: &FormState) -> laravel::Result<Value> {
        if self.item_schema().is_some() {
            return Ok(Value::Object(Map::new()));
        }

        self.default_state(&context.with_state(state.snapshot())).await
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
    pub(crate) async fn validate(
        &self,
        context: &Context,
        value: &Value,
        state: &FormState,
        resolved: &ResolvedField,
    ) -> laravel::Result<Option<String>> {
        if self.item_schema().is_some() && !value.is_object() {
            return Ok(Some(format!(
                "The {} field must be a list.",
                resolved.validation_label()
            )));
        }

        self.validate_state(&context.with_state(state.snapshot()), value, resolved)
            .await
    }

    /// The field's type and props, with its settings `resolved`, or `None` for its props while
    /// it's hidden, which the browser doesn't need. `hooks` says whether a change to it runs a
    /// hook, its own or one of the components around it.
    pub(crate) async fn render(
        &self,
        context: &Context,
        state: &FormState,
        resolved: &ResolvedField,
        hooks: bool,
    ) -> laravel::Result<(&str, Option<Value>)> {
        let base = self.base();

        if resolved.hidden {
            return Ok((&base.kind, None));
        }

        let mut props = match self.props(&context.with_state(state.snapshot()), resolved).await? {
            Value::Null => Value::Object(Map::new()),
            props => props,
        };
        let live = if resolved.disabled {
            None
        } else {
            base.live.resolve_in(context, state).await?
        };

        let Value::Object(object) = &mut props else {
            return Err(laravel::Error::msg(format!(
                "the props of the field `{}` aren't a JSON object",
                resolved.path
            )));
        };

        object.extend([
            ("name".to_owned(), json!(resolved.path)),
            ("label".to_owned(), json!(resolved.label)),
            ("helperText".to_owned(), json!(resolved.helper_text)),
            ("required".to_owned(), json!(resolved.required)),
            ("disabled".to_owned(), json!(resolved.disabled)),
            ("runsHooks".to_owned(), json!(hooks && !resolved.disabled)),
            (
                "live".to_owned(),
                live.map_or(Value::Null, |live| {
                    json!({
                        "onBlur": live.on_blur,
                        "debounce": live.debounce.filter(|debounce| !debounce.is_zero()).map(|debounce| debounce.as_millis()),
                    })
                }),
            ),
        ]);

        Ok((&base.kind, Some(props)))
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
