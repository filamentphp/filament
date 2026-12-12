use std::sync::Arc;

use serde_json::{Number, Value};

use super::{Component, CustomComponent, NodeProps};
use crate::Context;
use crate::forms::{Alignment, default_label, non_empty};
use crate::props::{Prop, Props};

const MAX_SAFE_INTEGER: u128 = 9_007_199_254_740_991;

/// Displays a labelled scalar without registering a field or submitting a value.
#[derive(Clone, Debug)]
pub struct Entry {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Entry);

impl Entry {
    /// Creates an entry. The path selects a value from [`Self::data`] and supplies the
    /// default label. It isn't a key, a form state path or a subject attribute.
    #[must_use]
    pub fn new(path: impl Into<String>) -> Self {
        Self::custom(path, CustomComponent::new("entry", ()))
    }

    /// Adds the entry settings to a custom component, keeping its type, methods and children.
    /// Its extra props may read [`Context::entry_value`] but must not replace entry props.
    #[must_use]
    pub fn custom(path: impl Into<String>, component: CustomComponent) -> Self {
        let path = path.into();
        Self {
            component,
            settings: Settings {
                label: Prop::fixed(default_label(&path)),
                path,
                data: Prop::fixed(Value::Null),
                value: None,
                default: Prop::fixed(Value::Null),
                placeholder: Prop::fixed(String::new()),
                hidden_label: false.into(),
                inline_label: false.into(),
                alignment: Alignment::Start.into(),
                tooltip: Prop::fixed(String::new()),
                url: Prop::fixed(String::new()),
                open_url_in_new_tab: false.into(),
            },
        }
    }

    /// Supplies JSON data for the dotted path, including zero-based array indices. Only the
    /// selected scalar is sent to the browser. Callbacks and expressions run on the server.
    #[must_use]
    pub fn data(mut self, data: impl Into<Prop<Value>>) -> Self {
        self.settings.data = data.into();
        self
    }

    /// Sets a string, number, boolean or `Value::Null`, overriding [`Self::data`] in either
    /// order. Callbacks return a [`Value`]. Expressions run only on the server.
    #[must_use]
    pub fn value(mut self, value: impl Into<Prop<Value>>) -> Self {
        self.settings.value = Some(value.into());
        self
    }

    /// Sets a fallback as [`Self::value`] takes it, evaluated only for a missing or null value.
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<Value>>) -> Self {
        self.settings.default = value.into();
        self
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

    /// Sets whether the label sits beside the value.
    #[must_use]
    pub fn inline_label(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.settings.inline_label = inline.into();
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
                context.entry_value = Some(Arc::new(settings.resolve_value(&context).await?));
                let mut props = settings.props(&context).await?;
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

#[derive(Clone, Debug)]
struct Settings {
    path: String,
    data: Prop<Value>,
    value: Option<Prop<Value>>,
    default: Prop<Value>,
    label: Prop<String>,
    placeholder: Prop<String>,
    hidden_label: Prop<bool>,
    inline_label: Prop<bool>,
    alignment: Prop<Alignment>,
    tooltip: Prop<String>,
    url: Prop<String>,
    open_url_in_new_tab: Prop<bool>,
}

impl Settings {
    async fn resolve_value(&self, context: &Context) -> laravel::Result<Value> {
        let mut value = if let Some(value) = &self.value {
            value.resolve(context).await?
        } else {
            let data = match self.data.value() {
                Some(data) => data,
                None => &self.data.resolve(context).await?,
            };
            self.path
                .split('.')
                .try_fold(data, |value, segment| match value {
                    Value::Array(items) => items.get(segment.parse::<usize>().ok()?),
                    _ => value.get(segment),
                })
                .cloned()
                .unwrap_or(Value::Null)
        };

        if value.is_null() {
            value = self.default.resolve(context).await?;
        }
        if value.is_object() || value.is_array() {
            return Err(laravel::Error::msg(
                "an entry value must be a string, number, boolean or null",
            ));
        }

        Ok(value)
    }

    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let value = context.entry_value();
        let props = if let Some(integer) = value.as_number().and_then(Number::as_i128)
            && integer.unsigned_abs() > MAX_SAFE_INTEGER
        {
            // JavaScript would round the number. Keep the original integer for callbacks.
            Props::new().insert("value", integer.to_string())
        } else {
            Props::new().insert("value", value)
        };

        props
            .prop("label", &self.label, context)
            .await?
            .prop_map("placeholder", &self.placeholder, context, non_empty)
            .await?
            .prop("hiddenLabel", &self.hidden_label, context)
            .await?
            .prop("inlineLabel", &self.inline_label, context)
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
