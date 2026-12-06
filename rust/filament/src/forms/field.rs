use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;
use std::time::Duration;

use serde_json::{Map, Value, json};

use super::{AfterStateUpdated, CallbackFuture, FormState, Prop, Repeater, Select, TextInput, default_label};
use crate::Context;
use crate::schema::Method;

pub(crate) type DehydrateFn = Arc<dyn Fn(Context, Value) -> CallbackFuture<Value> + Send + Sync>;

/// A field's `dehydrate_state_using()` callback.
#[derive(Clone)]
pub(crate) struct Dehydrate(pub(crate) DehydrateFn);

impl fmt::Debug for Dehydrate {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Dehydrate").finish_non_exhaustive()
    }
}

/// What every field has, whatever its type, and the builder methods that set it, which
/// [`field_builders!`](super::field_builders) adds to each field.
#[derive(Clone, Debug)]
pub(crate) struct FieldBase {
    /// The state path given to `make()`, relative to the components around the field.
    pub(crate) name: String,
    /// The key given to `key()`, or `None` to use the name.
    pub(crate) key: Option<String>,
    pub(crate) label: Prop<String>,
    pub(crate) helper_text: Prop<Option<String>>,
    pub(crate) required: Prop<bool>,
    pub(crate) disabled: Prop<bool>,
    pub(crate) hidden: Prop<bool>,
    pub(crate) saved: Prop<bool>,
    pub(crate) dehydrate: Option<Dehydrate>,
    pub(crate) after_state_updated: Option<AfterStateUpdated>,
    pub(crate) live: Option<Live>,
    pub(crate) partial_render: PartialRender,
}

/// How a [`live()`](super::TextInput::live) field sends its changes.
#[derive(Clone, Debug, Default)]
pub(crate) struct Live {
    pub(crate) on_blur: bool,
    pub(crate) debounce: Option<Duration>,
}

/// What a live field renders again after a change, instead of the whole form.
#[derive(Clone, Debug, Default)]
pub(crate) struct PartialRender {
    pub(crate) itself: bool,
    pub(crate) components: Vec<String>,
}

impl PartialRender {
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

/// A field's shared settings, worked out for one request and the form's values. A field inside
/// a hidden or disabled repeater is hidden or disabled too.
#[derive(Debug)]
pub(crate) struct Resolved {
    pub(crate) label: String,
    pub(crate) helper_text: Option<String>,
    pub(crate) required: bool,
    pub(crate) disabled: bool,
    pub(crate) hidden: bool,
}

impl FieldBase {
    /// A field for the form value `name`, labelled from its name until it gets a label.
    pub(crate) fn new(name: String) -> Self {
        Self {
            label: Prop::Value(default_label(&name)),
            key: None,
            name,
            helper_text: Prop::Value(None),
            required: Prop::Value(false),
            disabled: Prop::Value(false),
            hidden: Prop::Value(false),
            saved: Prop::Value(true),
            dehydrate: None,
            after_state_updated: None,
            live: None,
            partial_render: PartialRender::default(),
        }
    }
}

#[derive(Clone, Debug)]
pub(crate) enum Field {
    TextInput(TextInput),
    Select(Select),
    Repeater(Repeater),
}

impl Field {
    /// What the field has in common with every other field.
    pub(crate) fn base(&self) -> &FieldBase {
        match self {
            Field::TextInput(input) => &input.field,
            Field::Select(select) => &select.field,
            Field::Repeater(repeater) => &repeater.field,
        }
    }

    /// The state path given to `make()`, relative to the components around the field.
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

    pub(crate) fn partial_render(&self) -> &PartialRender {
        &self.base().partial_render
    }

    /// The repeater's components for each item, or `None` for another field.
    pub(crate) fn item_schema(&self) -> Option<&[crate::schema::Component]> {
        match self {
            Field::Repeater(repeater) => Some(&repeater.schema),
            _ => None,
        }
    }

    /// The field's own settings for `state`, before those of the repeaters around it.
    pub(crate) async fn resolve(&self, context: &Context, state: &FormState) -> laravel::Result<Resolved> {
        let base = self.base();

        Ok(Resolved {
            label: base.label.resolve(context, state).await?,
            helper_text: base.helper_text.resolve(context, state).await?,
            required: base.required.resolve(context, state).await?,
            disabled: base.disabled.resolve(context, state).await?,
            hidden: base.hidden.resolve(context, state).await?,
        })
    }

    pub(crate) async fn is_disabled(&self, context: &Context, state: &FormState) -> laravel::Result<bool> {
        self.base().disabled.resolve(context, state).await
    }

    pub(crate) async fn is_hidden(&self, context: &Context, state: &FormState) -> laravel::Result<bool> {
        self.base().hidden.resolve(context, state).await
    }

    pub(crate) async fn is_saved(&self, context: &Context, state: &FormState) -> laravel::Result<bool> {
        self.base().saved.resolve(context, state).await
    }

    /// A filled value in the type the frontend sends back, so a record's integer ID submits
    /// unchanged and finds its option's label. Other shapes are left for validation to reject.
    /// A repeater's is the skeleton of its items, which [`Field::item_keys`] reads.
    pub(crate) fn hydrate(&self, value: Value) -> Value {
        match (self, value) {
            (Field::TextInput(_), Value::Number(number)) => Value::String(number.to_string()),
            (Field::Select(select), Value::Null) if select.multiple => Value::Array(Vec::new()),
            (Field::Select(_), Value::Array(values)) => Value::Array(values.into_iter().map(to_string).collect()),
            (Field::Select(_), value) => to_string(value),
            (Field::TextInput(_), value) => value,
            (Field::Repeater(_), value) => skeleton(super::item_keys(&value).filter(|key| valid_item_key(key))),
        }
    }

    /// The value the submit handler receives: an empty text input's is `null`, as in Filament
    /// PHP, whether or not the app converts empty strings itself.
    pub(crate) fn dehydrate(&self, value: Value) -> Value {
        match (self, &value) {
            (Field::TextInput(_), Value::String(text)) if text.is_empty() => Value::Null,
            _ => value,
        }
    }

    /// The value after the field's `dehydrate_state_using()` callback, if it has one.
    pub(crate) async fn dehydrate_using(&self, context: &Context, value: Value) -> laravel::Result<Value> {
        match &self.base().dehydrate {
            Some(dehydrate) => (dehydrate.0)(context.clone(), value).await,
            None => Ok(value),
        }
    }

    pub(crate) fn default(&self) -> Value {
        match self {
            Field::TextInput(input) => Value::String(input.default.clone().unwrap_or_default()),
            Field::Select(select) if select.multiple => Value::Array(Vec::new()),
            Field::Select(select) => select.default.clone().map_or(Value::Null, Value::String),
            Field::Repeater(_) => Value::Object(Map::new()),
        }
    }

    /// The value the browser holds for the field: a repeater's is its item keys in order.
    pub(crate) fn flat(&self, value: Value) -> Value {
        match self {
            Field::Repeater(_) => Value::Array(super::item_keys(&value).map(Value::String).collect()),
            _ => value,
        }
    }

    /// The validation message for `value`, or `None` when it's valid.
    pub(crate) async fn validate(
        &self,
        context: &Context,
        value: &Value,
        state: &FormState,
        resolved: &Resolved,
    ) -> laravel::Result<Option<String>> {
        match self {
            Field::TextInput(input) => input.validate(context, value, state, resolved).await,
            Field::Select(select) => select.validate(context, value, state, resolved).await,
            Field::Repeater(_) => Ok(Repeater::validate(value, resolved)),
        }
    }

    /// The methods that the field's React component calls, by name, such as a select's
    /// `search`, which reads, or a repeater's `add`, which writes. The field's changes reach the
    /// server through its form's `afterStateUpdated`.
    pub(crate) fn methods(&self) -> BTreeMap<String, Method> {
        match self {
            Field::TextInput(_) => BTreeMap::new(),
            Field::Select(select) => select.methods(),
            Field::Repeater(repeater) => repeater.methods(),
        }
    }

    /// What's wrong with the field's own setup.
    pub(crate) fn problems(&self) -> Vec<String> {
        match self {
            Field::Select(select) => select.problems(),
            _ => Vec::new(),
        }
    }

    /// The field's type and props at the state path `path`, with its settings `resolved`, or
    /// `None` for its props while it's hidden, which the browser doesn't need. `hooks` says
    /// whether a change to it runs a hook, its own or one of the components around it.
    pub(crate) async fn props(
        &self,
        context: &Context,
        state: &FormState,
        path: &str,
        resolved: &Resolved,
        hooks: bool,
    ) -> laravel::Result<(&'static str, Option<Value>)> {
        let kind = match self {
            Field::TextInput(_) => "text-input",
            Field::Select(_) => "select",
            Field::Repeater(_) => "repeater",
        };

        if resolved.hidden {
            return Ok((kind, None));
        }

        let mut props = match self {
            Field::TextInput(input) => input.props(context, state).await?,
            Field::Select(select) => select.props(context, state, path).await?,
            Field::Repeater(repeater) => repeater.props(resolved),
        };
        let base = self.base();
        let live = base.live.as_ref().filter(|_| !resolved.disabled);

        if let Value::Object(props) = &mut props {
            props.extend([
                ("name".to_owned(), json!(path)),
                ("label".to_owned(), json!(resolved.label)),
                ("helperText".to_owned(), json!(resolved.helper_text)),
                ("required".to_owned(), json!(resolved.required)),
                ("disabled".to_owned(), json!(resolved.disabled)),
                ("afterStateUpdated".to_owned(), json!(hooks && !resolved.disabled)),
                (
                    "live".to_owned(),
                    live.map_or(Value::Null, |live| {
                        json!({
                            "onBlur": live.on_blur,
                            "debounce": live.debounce.map(|debounce| debounce.as_millis()),
                        })
                    }),
                ),
            ]);
        }

        Ok((kind, Some(props)))
    }
}

/// A repeater's value with an empty item at each of `keys`, in order, which the items' fields
/// fill.
pub(crate) fn skeleton(keys: impl Iterator<Item = String>) -> Value {
    Value::Object(keys.map(|key| (key, Value::Object(Map::new()))).collect())
}

/// Whether `key` can key a repeater's item: it can't hold a `.`, which would nest the item's
/// state path, and the browser can't send one that would.
pub(crate) fn valid_item_key(key: &str) -> bool {
    !key.is_empty()
        && key.len() <= 64
        && key
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || byte == b'-' || byte == b'_')
}

/// A number or boolean as the string a select submits for it.
fn to_string(value: Value) -> Value {
    match value {
        Value::Number(number) => Value::String(number.to_string()),
        Value::Bool(boolean) => Value::String(boolean.to_string()),
        value => value,
    }
}
