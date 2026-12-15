use std::sync::Arc;

use serde_json::{Number, Value, json};

use super::text_entry::{DateFormat, TextSettings};
use super::{Presentation, subject_value};
use crate::actions::Action;
use crate::expression::Node;
use crate::props::{Prop, Props, non_empty};
use crate::schemas::{Component, ComponentProps, ComponentSchema, CustomComponent, NodeProps};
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
super::presentation_builders!(Entry, settings.presentation);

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
        Self {
            component,
            settings: Settings {
                presentation: Presentation::new(path.into()),
                state: None,
                default: Prop::fixed(Value::Null),
                alignment: Alignment::Start.into(),
                tooltip: Prop::fixed(String::new()),
                empty_tooltip: None,
                action: None,
                url: Prop::fixed(String::new()),
                open_url_in_new_tab: false.into(),
                tooltip_date: None,
                text: None,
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
    /// Returns any callback error, or an error if the state isn't a scalar or null, or for a
    /// text entry, a list of them.
    pub async fn resolve_state(&self, context: &Context) -> laravel::Result<Value> {
        let mut context = context.clone();
        context.entry_state = None;
        Ok(self.settings.resolve_state(&context).await?.state)
    }

    /// Sets the label. Blank text falls back to the last path segment as a field label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.settings.presentation.label(label.into());
        self
    }

    /// Sets the hint shown instead of a null value, without changing the value.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.settings.presentation.placeholder = placeholder.into();
        self
    }

    /// Sets whether the label is visually hidden.
    #[must_use]
    pub fn hidden_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.settings.presentation.hidden_label = hidden.into();
        self
    }

    /// Overrides whether the label sits beside the value, inherited from the surrounding schema.
    #[must_use]
    pub fn inline_label(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.settings.presentation.inline_label = Some(inline.into());
        self
    }

    /// Aligns the value, by default at [`Alignment::Start`].
    #[must_use]
    pub fn alignment(mut self, alignment: impl Into<Prop<Alignment>>) -> Self {
        self.settings.alignment = alignment.into();
        self
    }

    /// Aligns the value at the start, as by default.
    #[must_use]
    pub fn align_start(self) -> Self {
        self.alignment(Alignment::Start)
    }

    /// Aligns the value in the middle.
    #[must_use]
    pub fn align_center(self) -> Self {
        self.alignment(Alignment::Center)
    }

    /// Aligns the value at the end.
    #[must_use]
    pub fn align_end(self) -> Self {
        self.alignment(Alignment::End)
    }

    /// Aligns the value on the left.
    #[must_use]
    pub fn align_left(self) -> Self {
        self.alignment(Alignment::Left)
    }

    /// Aligns the value on the right.
    #[must_use]
    pub fn align_right(self) -> Self {
        self.alignment(Alignment::Right)
    }

    /// Aligns the value justified.
    #[must_use]
    pub fn align_justify(self) -> Self {
        self.alignment(Alignment::Justify)
    }

    /// Aligns the value with items spread between both edges.
    #[must_use]
    pub fn align_between(self) -> Self {
        self.alignment(Alignment::Between)
    }

    pub(super) fn small_slot<Kind>(
        mut self,
        name: &str,
        components: impl Into<ComponentSchema<Kind>>,
    ) -> Self {
        self.component = self.component.small_slot(name, components);
        self
    }

    /// Replaces the `aboveLabel` slot.
    #[must_use]
    pub fn above_label<Kind>(self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.small_slot("aboveLabel", components)
    }

    /// Replaces the `belowLabel` slot.
    #[must_use]
    pub fn below_label<Kind>(self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.small_slot("belowLabel", components)
    }

    /// Replaces the `beforeLabel` slot.
    #[must_use]
    pub fn before_label<Kind>(self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.small_slot("beforeLabel", components)
    }

    /// Replaces the `afterLabel` slot.
    #[must_use]
    pub fn after_label<Kind>(self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.small_slot("afterLabel", components)
    }

    /// Replaces the `aboveContent` slot.
    #[must_use]
    pub fn above_content<Kind>(self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.small_slot("aboveContent", components)
    }

    /// Replaces the `belowContent` slot.
    #[must_use]
    pub fn below_content<Kind>(self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.small_slot("belowContent", components)
    }

    /// Replaces the `beforeContent` slot.
    #[must_use]
    pub fn before_content<Kind>(self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.small_slot("beforeContent", components)
    }

    /// Replaces the `afterContent` slot.
    #[must_use]
    pub fn after_content<Kind>(self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.small_slot("afterContent", components)
    }

    /// Sets the tooltip for the displayed value.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings.tooltip = tooltip.into();
        self.settings.tooltip_date = None;
        self
    }

    pub(super) fn date_tooltip(mut self, date: DateFormat) -> Self {
        self.settings.tooltip = Prop::fixed(String::new());
        self.settings.tooltip_date = Some(date);
        self
    }

    /// Sets the tooltip shown instead of [`tooltip()`](Self::tooltip) while the entry shows its
    /// placeholder, as `tooltip()` takes it.
    #[must_use]
    pub fn empty_tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings.empty_tooltip = Some(tooltip.into());
        self
    }

    /// Runs `action` when the value is clicked. A [`url()`](Self::url) takes precedence. An
    /// entry without a [`key()`](Self::key) keys its actions by its name.
    #[must_use]
    pub fn action(mut self, action: Action) -> Self {
        self.settings.action = Some(Box::new(action));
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

    pub(super) fn text_mut(&mut self) -> &mut TextSettings {
        Arc::make_mut(self.settings.text.get_or_insert_default())
    }

    pub(super) fn into_text_component(mut self) -> Component {
        let text = self.settings.text.get_or_insert_default();
        // A fixed schema checks the problem at startup, a dynamic one when it renders.
        if let Some(problem) = text.expression_problem() {
            self.component.props = NodeProps::Invalid(problem);
            return self.component.into();
        }
        let settings = &self.settings;
        self.component.supports_local_items = settings.presentation.supports_local_items()
            && settings.state.as_ref().is_none_or(Prop::is_local)
            && settings.default.is_local()
            && settings.alignment.is_local()
            && settings.tooltip.is_local()
            && settings.empty_tooltip.as_ref().is_none_or(Prop::is_local)
            && settings.url.is_local()
            && settings.open_url_in_new_tab.is_local()
            && settings.tooltip_date.is_none()
            && settings
                .text
                .as_ref()
                .is_some_and(|text| text.supports_local_items());
        self.into()
    }
}

impl From<Entry> for Component {
    fn from(mut entry: Entry) -> Self {
        let mut component = entry.component;
        let presentation = &entry.settings.presentation;
        let key = component.key.as_deref();
        let hint = presentation
            .hint
            .actions_slot(presentation.slot_key(key, "hintActions"));
        let action = entry.settings.action.take().map(|action| {
            CustomComponent::new("slot", json!({ "slot": "action" }))
                .key(presentation.slot_key(key, "action"))
                .schema([*action])
                .into()
        });
        component.slots.extend(hint.into_iter().chain(action));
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
            /// Sets the tooltip shown instead while the entry shows its placeholder.
            empty_tooltip: ::std::string::String,
            /// Sets the text shown under the value. Empty text shows none.
            helper_text: ::std::string::String,
            /// Sets the hint shown beside the label.
            hint: ::std::string::String,
            /// Sets the icon shown beside the hint.
            hint_icon: ::std::string::String,
            /// Sets the tooltip of the hint's icon.
            hint_icon_tooltip: ::std::string::String,
            /// Sets the color of the hint and its icon.
            hint_color: $crate::Color,
            /// Links the value to a relative or HTTP(S) URL. Validate untrusted destinations first.
            url: ::std::string::String,
            /// Sets whether the link opens in a new tab.
            open_url_in_new_tab: bool,
        );
        impl $type {
            /// Adds an action beside the hint, or a closure that works it out. Each call adds
            /// another.
            #[must_use]
            pub fn hint_action<Kind>(mut self, action: impl $crate::schemas::IntoHintAction<Kind>) -> Self {
                self.component = self.component.hint_action(action);
                self
            }

            /// Adds actions beside the hint, as `hint_action()` adds one.
            #[must_use]
            pub fn hint_actions<Kind>(
                mut self,
                actions: impl Into<$crate::schemas::ComponentSchema<Kind>>,
            ) -> Self {
                self.component = self.component.hint_actions(actions);
                self
            }

            /// Runs the action when the value is clicked. A URL takes precedence.
            #[must_use]
            pub fn action(mut self, action: $crate::actions::Action) -> Self {
                self.component = self.component.action(action);
                self
            }

            /// Sets HTML attributes for the wrapper around the label and content, replacing
            /// those set before.
            #[must_use]
            pub fn extra_entry_wrapper_attributes(
                mut self,
                attributes: impl Into<
                    $crate::props::Prop<
                        ::std::collections::BTreeMap<String, $crate::__private::serde_json::Value>,
                    >,
                >,
            ) -> Self {
                self.component = self.component.extra_entry_wrapper_attributes(attributes);
                self
            }

            /// Adds HTML attributes for the wrapper around the label and content to those set
            /// before.
            #[must_use]
            pub fn merge_extra_entry_wrapper_attributes(
                mut self,
                attributes: impl Into<
                    $crate::props::Prop<
                        ::std::collections::BTreeMap<String, $crate::__private::serde_json::Value>,
                    >,
                >,
            ) -> Self {
                self.component = self.component.merge_extra_entry_wrapper_attributes(attributes);
                self
            }

            /// Calculates the entry's state in the caller's scope without rendering or checking visibility.
            ///
            /// # Errors
            ///
            /// Returns any callback error, or an error if the state isn't a scalar or null, or for a
            /// text entry, a list of them.
            pub async fn resolve_state(
                &self,
                context: &$crate::Context,
            ) -> $crate::__private::laravel::Result<$crate::__private::serde_json::Value> {
                self.component.resolve_state(context).await
            }

            /// Aligns the value at the start, as by default.
            #[must_use]
            pub fn align_start(mut self) -> Self {
                self.component = self.component.align_start();
                self
            }

            /// Aligns the value in the middle.
            #[must_use]
            pub fn align_center(mut self) -> Self {
                self.component = self.component.align_center();
                self
            }

            /// Aligns the value at the end.
            #[must_use]
            pub fn align_end(mut self) -> Self {
                self.component = self.component.align_end();
                self
            }

            /// Aligns the value on the left.
            #[must_use]
            pub fn align_left(mut self) -> Self {
                self.component = self.component.align_left();
                self
            }

            /// Aligns the value on the right.
            #[must_use]
            pub fn align_right(mut self) -> Self {
                self.component = self.component.align_right();
                self
            }

            /// Aligns the value justified.
            #[must_use]
            pub fn align_justify(mut self) -> Self {
                self.component = self.component.align_justify();
                self
            }

            /// Aligns the value with items spread between both edges.
            #[must_use]
            pub fn align_between(mut self) -> Self {
                self.component = self.component.align_between();
                self
            }
        }
        $crate::entry_builders!(@slots $type,
            /// Replaces the `aboveLabel` slot.
            above_label,
            /// Replaces the `belowLabel` slot.
            below_label,
            /// Replaces the `beforeLabel` slot.
            before_label,
            /// Replaces the `afterLabel` slot.
            after_label,
            /// Replaces the `aboveContent` slot.
            above_content,
            /// Replaces the `belowContent` slot.
            below_content,
            /// Replaces the `beforeContent` slot.
            before_content,
            /// Replaces the `afterContent` slot.
            after_content,
        );
    };
    (@slots $type:ty, $(#[doc = $description:literal] $method:ident,)+) => {
        impl $type {
            $(
                #[doc = $description]
                #[must_use]
                pub fn $method<Kind>(
                    mut self,
                    components: impl Into<$crate::schemas::ComponentSchema<Kind>>,
                ) -> Self {
                    self.component = self.component.$method(components);
                    self
                }
            )+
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
pub(super) struct Settings {
    presentation: Presentation,
    state: Option<Prop<Value>>,
    default: Prop<Value>,
    alignment: Prop<Alignment>,
    pub(super) tooltip: Prop<String>,
    /// Replaces `tooltip` with the state formatted as a date.
    pub(super) tooltip_date: Option<DateFormat>,
    empty_tooltip: Option<Prop<String>>,
    /// Moved into an `action` slot when the entry becomes a component.
    action: Option<Box<Action>>,
    pub(super) url: Prop<String>,
    pub(super) open_url_in_new_tab: Prop<bool>,
    text: Option<Arc<TextSettings>>,
}

impl Settings {
    async fn resolve_state(&self, context: &Context) -> laravel::Result<ResolvedState> {
        let path = &self.presentation.path;
        let (mut state, state_path) = if let Some(state) = &self.state {
            (state.resolve(context).await?, None)
        } else if context.entry_scope.from_state {
            let source = context.entry_state_at(path);
            if context.entry_scope.local_items.is_some() && source.1.is_none() {
                return Err(laravel::Error::msg(
                    "a local preview needs a matching field in the item template",
                ));
            }
            // Form state shows only scalars, as the browser does.
            if self.text.is_some() && (source.0.is_array() || source.0.is_object()) {
                (Value::Null, source.1)
            } else {
                source
            }
        } else if context.entry_scope.local_items.is_some() {
            return Err(laravel::Error::msg(
                "an example item cannot read an entry from a subject",
            ));
        } else {
            (
                subject_value(context, path, |value| Ok(value.clone()))?,
                None,
            )
        };

        state = self.normalize(state, context).await?;
        let used_default = blank(&state);
        if used_default {
            state = self
                .normalize(self.default.resolve(context).await?, context)
                .await?;
            if blank(&state) {
                state = Value::Null;
            }
        }
        if self.text.is_none() {
            ensure_scalar(&state)?;
        }

        Ok(ResolvedState {
            state,
            state_path,
            used_default,
        })
    }

    async fn normalize(&self, state: Value, context: &Context) -> laravel::Result<Value> {
        match &self.text {
            Some(text) => text.normalize(state, context).await,
            None => Ok(state),
        }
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
        let ResolvedState {
            state,
            state_path,
            used_default,
        } = self.resolve_state(context).await?;
        let mut props = Props::new();
        props
            .values
            .insert("state".to_owned(), browser_scalar(&state));
        let state = Arc::new(state);
        context.entry_state = Some(Arc::clone(&state));

        // Text formatted on the server can't follow the state in the browser.
        let displays_state = self
            .text
            .as_ref()
            .is_none_or(|text| text.can_display_state_in_browser());
        if displays_state
            && let Some((mut source, mut fallback)) =
                self.state_expression(context.container_levels(), state_path, used_default)
        {
            normalize_results(&mut source)?;
            normalize_results(&mut fallback)?;
            props.expressions.insert(
                "state".to_owned(),
                json!({"entryState": [source.to_json(), fallback.to_json()]}),
            );
        }

        let mut props = self
            .presentation
            .props(props, context)
            .await?
            .prop("alignment", &self.alignment, context)
            .await?;
        if let Some(tooltip) = &self.empty_tooltip {
            props = props
                .prop_map("emptyTooltip", tooltip, context, non_empty)
                .await?;
        }
        if let Some(text) = &self.text {
            return text.props(props, context, &state, self).await;
        }
        props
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

pub(super) fn blank(value: &Value) -> bool {
    value.is_null() || value.as_str().is_some_and(|text| text.trim().is_empty())
}

fn browser_scalar(value: &Value) -> Value {
    if blank(value) || value.is_array() {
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
