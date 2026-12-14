use std::any::TypeId;
use std::sync::Arc;

use serde_json::{Number, Value, json};

use crate::expression::Node;
use crate::props::{Prop, Props, default_label, non_empty};
use crate::schemas::{Component, ComponentProps, CustomComponent, NodeProps};
use crate::{Alignment, Context};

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
    /// Its extra props may read [`Context::entry_state`] but must not replace entry props.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn custom(path: impl Into<String>, component: CustomComponent) -> Self {
        let path = path.into();
        assert!(
            path.split('.').all(|segment| !segment.trim().is_empty()),
            "entry paths must not contain blank segments"
        );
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
                state: None,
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
    /// [`Context::entry_state`]. A prop that replaces a shared setting fails at render time.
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
    /// Callbacks return a [`Value`]. The browser follows expressions unless the default
    /// is a callback. Every branch of a browser expression is visible to the user.
    #[must_use]
    pub fn state(mut self, state: impl Into<Prop<Value>>) -> Self {
        self.settings.state = Some(state.into());
        self
    }

    /// Accepts the same inputs as [`Self::state`], evaluated only for missing, null or blank state.
    /// With a callback, the state only updates when the server renders the entry again.
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<Value>>) -> Self {
        self.settings.default = value.into();
        self
    }

    /// Calculates the entry's state, including its default, in the caller's scope without rendering.
    /// Each call evaluates the projection anew. It doesn't bind a subject or check visibility.
    ///
    /// # Errors
    ///
    /// Returns any callback error, or an error if the state isn't a scalar or null.
    pub async fn resolve_state(&self, context: &Context) -> laravel::Result<Value> {
        let mut context = context.clone();
        context.entry_state = None;
        Ok(self.settings.resolve_state(&context).await?.state)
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
                let mut props = settings.props(&mut context).await?;
                let extra = match extra {
                    NodeProps::Invalid(error) => return Err(laravel::Error::msg(error)),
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
/// use filament::infolists::Entry;
/// use filament::schemas::{Component, CustomComponent};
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
/// let component = Component::from(score.key("review").state(4).maximum(5));
/// ```
#[macro_export]
macro_rules! entry_builders {
    ($type:ty) => {
        $crate::component_builders!($type);
        $crate::entry_builders!(@settings $type,
            /// Overrides the schema's source with a scalar or null. The browser follows expressions unless the default is a callback.
            state: $crate::__private::serde_json::Value,
            /// Supplies a fallback for missing, null or blank state. A callback keeps state updates server-side.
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
            alignment: $crate::Alignment,
            /// Sets the tooltip shown on hover and focus.
            tooltip: ::std::string::String,
            /// Links the value to a relative or HTTP(S) URL. Validate untrusted destinations first.
            url: ::std::string::String,
            /// Sets whether the link opens in a new tab.
            open_url_in_new_tab: bool,
        );
        impl $type {
            /// Calculates the entry's state in the caller's scope without rendering or checking visibility.
            ///
            /// # Errors
            ///
            /// Returns any callback error, or an error if the state isn't a scalar or null.
            pub async fn resolve_state(
                &self,
                context: &$crate::Context,
            ) -> $crate::__private::laravel::Result<$crate::__private::serde_json::Value> {
                self.component.resolve_state(context).await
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
    state: Option<Prop<Value>>,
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
    async fn resolve_state(&self, context: &Context) -> laravel::Result<ResolvedState> {
        let scope = &context.entry_scope;
        let (mut state, state_path) = if let Some(state) = &self.state {
            (state.resolve(context).await?, None)
        } else if scope.from_state {
            context.entry_state_at(&self.path)
        } else if context.subject_type() == Some(TypeId::of::<Value>())
            && let Some(subject) = context.subject::<Value>()?
        {
            let branch = scope
                .subject_path
                .as_deref()
                .map_or(subject.as_ref(), |path| lookup(&subject, path));
            (lookup(branch, &self.path).clone(), None)
        } else {
            (Value::Null, None)
        };

        let used_default = blank(&state);
        if used_default {
            state = self.default.resolve(context).await?;
            if blank(&state) {
                state = Value::Null;
            }
        }
        ensure_scalar(&state)?;

        Ok(ResolvedState {
            state,
            state_path,
            used_default,
        })
    }

    fn state_expression(
        &self,
        container: &[String],
        state_path: Option<String>,
        used_default: bool,
    ) -> Option<(Node, Node)> {
        let source = if let Some(path) = state_path {
            Node::State(path)
        } else if let Some(expression) = self
            .state
            .as_ref()
            .and_then(|state| state.expression_node_at(container))
        {
            expression
        } else if used_default && self.default.is_expression() {
            Node::Value(Value::Null)
        } else {
            return None;
        };

        let fallback = self
            .default
            .expression_node_at(container)
            .or_else(|| self.default.value().cloned().map(Node::Value))?;
        Some((source, fallback))
    }

    async fn props(&self, context: &mut Context) -> laravel::Result<Props> {
        let resolved = self.resolve_state(context).await?;
        let mut props = Props::new();
        props
            .values
            .insert("state".to_owned(), browser_scalar(&resolved.state));
        context.entry_state = Some(Arc::new(resolved.state));

        if let Some((mut source, mut fallback)) = self.state_expression(
            context.container_levels(),
            resolved.state_path,
            resolved.used_default,
        ) {
            normalize_results(&mut source)?;
            normalize_results(&mut fallback)?;
            props.expressions.insert(
                "state".to_owned(),
                json!({"entryState": [source.to_json(), fallback.to_json()]}),
            );
        }

        let props = match &self.inline_label {
            Some(inline) => props.prop("inlineLabel", inline, context).await?,
            None => props.insert("inlineLabel", context.entry_scope.inline_label),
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

struct ResolvedState {
    state: Value,
    state_path: Option<String>,
    used_default: bool,
}

fn ensure_scalar(value: &Value) -> laravel::Result<()> {
    if value.is_object() || value.is_array() {
        return Err(laravel::Error::msg(
            "entry state must be a string, number, boolean or null",
        ));
    }
    Ok(())
}

// Conditions, switch subjects and case keys must retain their comparison semantics.
fn normalize_results(node: &mut Node) -> laravel::Result<()> {
    match node {
        Node::Value(value) => {
            ensure_scalar(value)?;
            *value = browser_scalar(value);
        }
        Node::If(_, then, otherwise) => {
            normalize_results(then)?;
            normalize_results(otherwise)?;
        }
        Node::Switch {
            cases, otherwise, ..
        } => {
            for (_, then) in cases {
                normalize_results(then)?;
            }
            normalize_results(otherwise)?;
        }
        _ => {}
    }
    Ok(())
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
