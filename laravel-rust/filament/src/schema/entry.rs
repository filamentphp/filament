use std::sync::Arc;

use serde_json::{Number, Value, json};

use super::{
    Component, ComponentProps, CustomComponent, EntrySource, NodeProps, assert_entry_path,
};
use crate::Context;
use crate::forms::{Alignment, default_label, join, non_empty};
use crate::props::{Prop, Props};

const MAX_SAFE_INTEGER: u128 = 9_007_199_254_740_991;

/// Adds a labelled, read-only value to a custom component. For plain text, use
/// [`TextEntry`](super::TextEntry).
#[derive(Clone, Debug)]
pub struct Entry {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Entry);

impl Entry {
    /// Adds the entry settings to a custom component, keeping its type, methods and children.
    /// The path selects a value from the schema's source and supplies the default label.
    /// Its extra props may read [`Context::entry_value`] but must not replace entry props.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn custom(path: impl Into<String>, component: CustomComponent) -> Self {
        let path = path.into();
        assert_entry_path(&path);
        let label = default_label(&path);
        assert!(
            !label.trim().is_empty(),
            "the generated entry label must not be blank"
        );

        Self {
            component,
            settings: Settings {
                label: Prop::fixed(label),
                path,
                value: None,
                default: Prop::fixed(Value::Null),
                placeholder: Prop::fixed(String::new()),
                hidden_label: false.into(),
                inline_label: None,
                alignment: Alignment::Start.into(),
                tooltip: Prop::fixed(String::new()),
                url: Prop::fixed(String::new()),
                open_url_in_new_tab: false.into(),
            },
        }
    }

    /// Replaces the custom props, keeping the shared entry settings. A callback can read
    /// [`Context::entry_value`]. A prop that replaces a shared setting fails at render time.
    ///
    /// # Panics
    ///
    /// Panics when fixed props don't serialize to a JSON object or `null`.
    #[must_use]
    pub fn props<Kind>(mut self, props: impl Into<ComponentProps<Kind>>) -> Self {
        self.component = self.component.props(props);
        self
    }

    /// Sets a string, number, boolean or `Value::Null`, overriding the schema's source.
    /// Callbacks return a [`Value`]. Expressions run only on the server.
    #[must_use]
    pub fn value(mut self, value: impl Into<Prop<Value>>) -> Self {
        self.settings.value = Some(value.into());
        self
    }

    /// Sets a fallback as [`Self::value`] takes it, evaluated only for missing, null or blank values.
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<Value>>) -> Self {
        self.settings.default = value.into();
        self
    }

    /// Calculates the value, including its default, in the caller's scope without rendering.
    /// Each call evaluates the projection anew. It doesn't bind a subject or check visibility.
    ///
    /// # Errors
    ///
    /// Returns any callback error, or an error if the value isn't a scalar or null.
    pub async fn resolve_value(&self, context: &Context) -> laravel::Result<Value> {
        let mut context = context.clone();
        context.entry_value = None;
        let (value, _) = self.settings.resolve_value(&context).await?;
        Ok(value)
    }

    /// Sets the label. Blank text falls back to the last path segment as a field label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.settings.label = label.into().or_if_blank(default_label(&self.settings.path));
        self
    }

    /// Sets the hint shown instead of a null value, without changing the value.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.settings.placeholder = placeholder.into();
        self
    }

    /// Sets whether the label is visually hidden.
    #[must_use]
    pub fn hidden_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.settings.hidden_label = hidden.into();
        self
    }

    /// Overrides whether the label sits beside the value, inherited from the surrounding schema.
    #[must_use]
    pub fn inline_label(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.settings.inline_label = Some(inline.into());
        self
    }

    /// Aligns the value, by default at [`Alignment::Start`].
    #[must_use]
    pub fn alignment(mut self, alignment: impl Into<Prop<Alignment>>) -> Self {
        self.settings.alignment = alignment.into();
        self
    }

    /// Sets the tooltip for the displayed value.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings.tooltip = tooltip.into();
        self
    }

    /// Links the value to a relative or HTTP(S) URL. Validate untrusted destinations first.
    #[must_use]
    pub fn url(mut self, url: impl Into<Prop<String>>) -> Self {
        self.settings.url = url.into();
        self
    }

    /// Sets whether the link opens in a new tab.
    #[must_use]
    pub fn open_url_in_new_tab(mut self, open: impl Into<Prop<bool>>) -> Self {
        self.settings.open_url_in_new_tab = open.into();
        self
    }
}

impl From<Entry> for Component {
    fn from(entry: Entry) -> Self {
        let mut component = entry.component;
        let settings = Arc::new(entry.settings);
        let extra = component.props;
        component.props = NodeProps::render(move |mut context| {
            let settings = Arc::clone(&settings);
            let extra = extra.clone();

            async move {
                let (value, state_path) = settings.resolve_value(&context).await?;
                context.entry_value = Some(Arc::new(value));
                let mut props = settings.props(&context, state_path.as_deref()).await?;
                let extra = match extra {
                    NodeProps::Static(values) => Props::from(values),
                    NodeProps::Render(render) => render(context).await?,
                };
                if let Some(name) = extra
                    .values
                    .keys()
                    .find(|name| props.values.contains_key(*name))
                {
                    return Err(laravel::Error::msg(format!(
                        "a custom entry cannot replace the `{name}` prop"
                    )));
                }
                props.extend(extra);

                Ok(props)
            }
        });
        component.into()
    }
}

/// Gives a component with a `component: Entry` field the shared entry and schema builders.
/// Convert the wrapped entry into a [`Component`] after applying any extra settings.
///
/// ```
/// use filament::entry_builders;
/// use filament::schema::{Component, CustomComponent, Entry};
/// use serde_json::json;
///
/// struct Score {
///     component: Entry,
///     maximum: u8,
/// }
///
/// entry_builders!(Score);
///
/// impl Score {
///     fn maximum(mut self, maximum: u8) -> Self {
///         self.maximum = maximum;
///         self
///     }
/// }
///
/// impl From<Score> for Component {
///     fn from(score: Score) -> Self {
///         score.component.props(json!({ "maximum": score.maximum })).into()
///     }
/// }
///
/// let score = Score {
///     component: Entry::custom("rating", CustomComponent::new("score", ())),
///     maximum: 10,
/// };
/// let component = Component::from(score.key("review").value(4).maximum(5));
/// ```
#[macro_export]
macro_rules! entry_builders {
    ($type:ty) => {
        $crate::component_builders!($type);
        $crate::entry_builders!(@settings $type,
            /// Overrides the schema's source with a scalar or null. Expressions run on the server.
            value: $crate::__private::serde_json::Value,
            /// Supplies a fallback for missing, null or blank values.
            default: $crate::__private::serde_json::Value,
            /// Sets the label. Blank labels fall back to the last path segment.
            label: ::std::string::String,
            /// Shows this hint for a null value without changing the value.
            placeholder: ::std::string::String,
            /// Visually hides the label while keeping its accessible name.
            hidden_label: bool,
            /// Overrides whether the label sits beside the value.
            inline_label: bool,
            /// Aligns the value within the entry.
            alignment: $crate::forms::Alignment,
            /// Sets the tooltip shown on hover and focus.
            tooltip: ::std::string::String,
            /// Links the value to a relative or HTTP(S) URL. Validate untrusted destinations first.
            url: ::std::string::String,
            /// Sets whether the link opens in a new tab.
            open_url_in_new_tab: bool,
        );
        impl $type {
            /// Calculates the value in the caller's scope without rendering or checking visibility.
            ///
            /// # Errors
            ///
            /// Returns any callback error, or an error if the value isn't a scalar or null.
            pub async fn resolve_value(
                &self,
                context: &$crate::Context,
            ) -> $crate::__private::laravel::Result<$crate::__private::serde_json::Value> {
                self.component.resolve_value(context).await
            }
        }
    };
    (@settings $type:ty, $(#[doc = $description:literal] $method:ident: $value:ty,)+) => {
        impl $type {
            $(
                #[doc = $description]
                #[must_use]
                pub fn $method(mut self, value: impl Into<$crate::props::Prop<$value>>) -> Self {
                    self.component = self.component.$method(value);
                    self
                }
            )+
        }
    };
}

#[derive(Clone, Debug)]
struct Settings {
    path: String,
    value: Option<Prop<Value>>,
    default: Prop<Value>,
    label: Prop<String>,
    placeholder: Prop<String>,
    hidden_label: Prop<bool>,
    inline_label: Option<Prop<bool>>,
    alignment: Prop<Alignment>,
    tooltip: Prop<String>,
    url: Prop<String>,
    open_url_in_new_tab: Prop<bool>,
}

impl Settings {
    async fn resolve_value(&self, context: &Context) -> laravel::Result<(Value, Option<String>)> {
        let scope = &context.entry_scope;
        let (mut value, state_path) = match (&self.value, &scope.source) {
            (Some(value), _) => (value.resolve(context).await?, None),
            (_, Some(EntrySource::Data(data))) => {
                let branch = scope
                    .path
                    .as_deref()
                    .map_or(data.as_ref(), |path| lookup(data, path));
                (lookup(branch, &self.path).clone(), None)
            }
            (_, Some(EntrySource::State)) => {
                let path = join(scope.path.as_deref().unwrap_or_default(), &self.path);
                context.entry_state(&path)
            }
            (_, Some(EntrySource::Subject) | None) => (Value::Null, None),
        };

        if blank(&value) {
            value = self.default.resolve(context).await?;
            if blank(&value) {
                value = Value::Null;
            }
        }
        if value.is_object() || value.is_array() {
            return Err(laravel::Error::msg(
                "an entry value must be a string, number, boolean or null",
            ));
        }

        Ok((value, state_path))
    }

    async fn props(&self, context: &Context, state_path: Option<&str>) -> laravel::Result<Props> {
        let mut props = Props::new();
        props
            .values
            .insert("value".to_owned(), browser_scalar(context.entry_value()));

        if let Some(path) = state_path
            && let Some(fallback) = self.default.value()
            && !fallback.is_object()
            && !fallback.is_array()
        {
            props.expressions.insert(
                "value".to_owned(),
                json!({
                    "entryState": path,
                    "fallback": browser_scalar(fallback),
                }),
            );
        }

        let props = match &self.inline_label {
            Some(inline) => props.prop("inlineLabel", inline, context).await?,
            None => props.insert(
                "inlineLabel",
                context.entry_scope.inline_label.unwrap_or(false),
            ),
        };

        props
            .prop("label", &self.label, context)
            .await?
            .prop_map("placeholder", &self.placeholder, context, non_empty)
            .await?
            .prop("hiddenLabel", &self.hidden_label, context)
            .await?
            .prop("alignment", &self.alignment, context)
            .await?
            .prop_map("tooltip", &self.tooltip, context, non_empty)
            .await?
            .prop_map("url", &self.url, context, non_empty)
            .await?
            .prop("openUrlInNewTab", &self.open_url_in_new_tab, context)
            .await
    }
}

fn blank(value: &Value) -> bool {
    value.is_null() || value.as_str().is_some_and(|text| text.trim().is_empty())
}

fn browser_scalar(value: &Value) -> Value {
    if blank(value) {
        return Value::Null;
    }
    if let Some(integer) = value.as_number().and_then(Number::as_i128)
        && integer.unsigned_abs() > MAX_SAFE_INTEGER
    {
        // JavaScript would round the number. Keep the original integer for callbacks.
        return Value::String(integer.to_string());
    }
    value.clone()
}

fn lookup<'a>(data: &'a Value, path: &str) -> &'a Value {
    path.split('.')
        .try_fold(data, |value, segment| match value {
            Value::Array(items) => {
                if segment.starts_with('+') || (segment.starts_with('0') && segment.len() > 1) {
                    return None;
                }
                items.get(segment.parse::<usize>().ok()?)
            }
            _ => value.get(segment),
        })
        .unwrap_or(&Value::Null)
}
