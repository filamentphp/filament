#[cfg(feature = "database")]
use std::any::TypeId;
use std::sync::Arc;

use serde_json::{Value, json};

use super::color_entry::ColorSettings;
use super::icon_entry::IconSettings;
use super::image_entry::ImageEntrySettings;
use super::key_value_entry::KeyValueSettings;
use super::text_entry::TextSettings;
use super::{Presentation, subject_value};
use crate::actions::Action;
use crate::expression::Node;
#[cfg(feature = "database")]
use crate::forms::BoxFuture;
use crate::forms::SelectOption;
use crate::props::{Prop, Props, browser_number, non_empty};
use crate::resources::{AttributeName, IntoRequirements};
use crate::schemas::{Component, ComponentProps, ComponentSchema, CustomComponent, NodeProps};
#[cfg(feature = "database")]
use crate::subject::Instance;
use crate::subject::Scope;
use crate::support::images::{ImageSettings, Signing};
use crate::support::state::LazyLoadedStateGroup;
use crate::support::text::DateFormat;
#[cfg(feature = "database")]
use crate::tree::Tree;
use crate::{Alignment, Attribute, Attributes, Context};

#[cfg(feature = "database")]
pub(crate) trait ReadDisplay: Send + Sync {
    fn view_record(&self) -> Option<(TypeId, Instance)>;

    fn related_projection<'a>(
        &'a self,
        context: &'a Context,
        name: &'a str,
    ) -> BoxFuture<'a, Option<RelatedProjection>>;

    fn view_item(&self, path: &str, position: usize) -> Option<(Instance, Arc<Value>)>;

    fn option_filter<'a>(
        &'a self,
        context: &'a Context,
        name: &'a str,
        key: &'static str,
        title: &'static str,
    ) -> BoxFuture<'a, Option<OptionFilter>>;

    fn read_fields<'a>(&'a self, context: &'a Context, tree: &'a Tree) -> BoxFuture<'a, Value>;

    fn read<'a>(
        &'a self,
        context: &'a Context,
        names: Option<&'a [AttributeName<&'a str>]>,
    ) -> BoxFuture<'a, Value>;

    /// The record's type and the record, for access checks. It never reaches the browser.
    fn record<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, (TypeId, Instance)>;
}

#[cfg(feature = "database")]
pub(crate) struct DisplaySubject(pub(crate) Box<dyn ReadDisplay>);

#[cfg(feature = "database")]
pub(crate) type RelatedProjection =
    Box<dyn Fn(&dyn std::any::Any) -> laravel::Result<Value> + Send + Sync>;

#[cfg(feature = "database")]
pub(crate) type OptionFilter =
    Box<dyn Fn(&dyn std::any::Any) -> laravel::Result<bool> + Send + Sync>;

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
                state: State::Inherited,
                requirements: None,
                default: Prop::fixed(Value::Null),
                alignment: Alignment::Start.into(),
                tooltip: Prop::fixed(String::new()),
                empty_tooltip: None,
                action: None,
                url: Prop::fixed(String::new()),
                open_url_in_new_tab: false.into(),
                tooltip_date: None,
                text: None,
                icon: None,
                color: None,
                image: None,
                key_value: None,
                lazy_loaded_state: None,
                lazy_loaded_state_group: None,
                lazy_loaded_state_key: None,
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
    pub fn state(self, state: impl Into<Prop<Value>>) -> Self {
        self.with_state(State::Setting(state.into()))
    }

    /// Selects the readable attributes for this calculation's display subject.
    #[must_use]
    pub fn requires<Kind>(mut self, names: impl IntoRequirements<Kind>) -> Self {
        self.settings.requirements = Some(names.requirements());
        self
    }

    /// Restores the default subject selection.
    #[must_use]
    pub fn without_requires(mut self) -> Self {
        self.settings.requirements = None;
        self
    }

    pub(super) fn with_state(mut self, state: State) -> Self {
        self.settings.state = state;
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
    /// Lazy-loaded state is `null`.
    ///
    /// # Errors
    ///
    /// Returns any callback error, or an error if the state doesn't fit the entry.
    pub async fn resolve_state(&self, context: &Context) -> laravel::Result<Value> {
        if let Some(condition) = self.settings.lazy_condition()
            && condition.resolve(context).await?
        {
            return Ok(Value::Null);
        }
        let mut context = context.clone();
        context.entry_state = None;
        Ok(self.settings.resolve_state(&mut context).await?.state)
    }

    /// Defers the entry's state until it enters the viewport, showing its label while it
    /// loads: a flag or a callback. `false` restores eager state, removing any group and
    /// result key.
    #[must_use]
    pub fn lazy_loaded_state(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        if condition.value() == Some(&false) {
            self.settings.lazy_loaded_state = None;
            self.settings.lazy_loaded_state_group = None;
            self.settings.lazy_loaded_state_key = None;
        } else {
            self.settings.lazy_loaded_state = Some(condition);
        }
        self
    }

    /// Loads the entry's state with the other members of `group` on the page, in one call of
    /// its [`state()`](LazyLoadedStateGroup::state) callback. The state is lazy-loaded unless
    /// [`lazy_loaded_state()`](Self::lazy_loaded_state) sets a condition.
    #[must_use]
    pub fn lazy_loaded_state_group(mut self, group: LazyLoadedStateGroup) -> Self {
        self.settings.lazy_loaded_state_group = Some(group);
        self
    }

    /// Removes the group, so the entry's state loads on its own, or eagerly without a
    /// [`lazy_loaded_state()`](Self::lazy_loaded_state) condition.
    #[must_use]
    pub fn without_lazy_loaded_state_group(mut self) -> Self {
        self.settings.lazy_loaded_state_group = None;
        self
    }

    /// Sets the key of the entry's state in its group's results, by default its name: text or
    /// a callback, such as one returning the record's ID for an entry in each item of a
    /// collection.
    #[must_use]
    pub fn lazy_loaded_state_key(mut self, key: impl Into<Prop<String>>) -> Self {
        self.settings.lazy_loaded_state_key = Some(key.into());
        self
    }

    /// Restores the entry's name as its result key.
    #[must_use]
    pub fn without_lazy_loaded_state_key(mut self) -> Self {
        self.settings.lazy_loaded_state_key = None;
        self
    }

    /// Sets the label. Blank text falls back to the last path segment as a field label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.settings.presentation.label(label.into());
        self
    }

    /// Adds the entry settings to a custom component as [`Entry::custom`] does, selecting the
    /// field name of the attribute that `case` describes, with the attribute's label.
    ///
    /// # Panics
    ///
    /// Panics if any segment of the name or the generated label is blank.
    #[must_use]
    pub fn custom_from_attribute(case: impl Attributes, component: CustomComponent) -> Self {
        let attribute = Arc::new(case.attribute());
        let mut entry = Self::custom(attribute.name(), component);
        super::authorize_view(&mut entry.component, &attribute);
        entry.settings.presentation.apply_attribute(attribute);
        entry
    }

    /// The attribute definition [`Entry::custom_from_attribute`] built the entry from, or
    /// `None` for an entry built with a path.
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.settings.presentation.attribute_case.as_deref()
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

    pub(super) fn key_value_mut(&mut self) -> &mut KeyValueSettings {
        Arc::make_mut(self.settings.key_value.get_or_insert_default())
    }

    pub(super) fn icon_mut(&mut self) -> &mut IconSettings {
        Arc::make_mut(self.settings.icon.get_or_insert_default())
    }

    pub(super) fn color_mut(&mut self) -> &mut ColorSettings {
        Arc::make_mut(self.settings.color.get_or_insert_default())
    }

    pub(super) fn image_mut(&mut self) -> &mut ImageEntrySettings {
        Arc::make_mut(self.settings.image.get_or_insert_default())
    }

    pub(super) fn text_mut(&mut self) -> &mut TextSettings {
        Arc::make_mut(self.settings.text.get_or_insert_default())
    }

    pub(super) fn into_list_component(mut self) -> Component {
        // A fixed schema checks the problem at startup, a dynamic one when it renders.
        let settings = &self.settings;
        let problem = match settings.state {
            State::Invalid(problem) => Some(problem),
            _ if let Some(text) = &settings.text => text.expression_problem(),
            _ => settings
                .color
                .as_deref()
                .and_then(ColorSettings::expression_problem)
                .or_else(|| {
                    settings
                        .image
                        .as_deref()
                        .and_then(ImageEntrySettings::expression_problem)
                }),
        };
        if let Some(problem) = problem {
            self.component.props = NodeProps::Invalid(problem);
            return self.component.into();
        }
        self.component.supports_local_items = matches!(self.component.props, NodeProps::Static(_))
            && settings.presentation.supports_local_items()
            && settings.can_display_state_in_browser()
            && !matches!(&settings.state, State::Setting(setting) if !setting.is_local())
            && settings.default.is_local()
            && settings.alignment.is_local()
            && settings.tooltip.is_local()
            && settings.empty_tooltip.as_ref().is_none_or(Prop::is_local)
            && settings.url.is_local()
            && settings.open_url_in_new_tab.is_local()
            && settings.tooltip_date.is_none()
            && settings.lazy_condition().is_none()
            && settings.image.is_none()
            && settings
                .text
                .as_deref()
                .is_none_or(TextSettings::supports_local_items)
            && settings
                .icon
                .as_deref()
                .is_none_or(IconSettings::supports_local_items)
            && settings
                .color
                .as_deref()
                .is_none_or(ColorSettings::supports_local_items);
        self.into()
    }
}

impl From<Entry> for Component {
    fn from(mut entry: Entry) -> Self {
        let mut component = entry.component;
        let action = entry.settings.action.take();
        let settings = Arc::new(entry.settings);
        component.lazy_loaded_state = settings.lazy_condition().map(|condition| {
            Arc::new(LazyLoadedState {
                condition,
                settings: Arc::clone(&settings),
            })
        });
        super::infer_key(&mut component, &settings.presentation.path);
        let presentation = &settings.presentation;
        let key = component.key.as_deref();
        let hint = presentation
            .hint
            .actions_slot(presentation.slot_key(key, "hintActions"));
        let action = action.map(|action| {
            CustomComponent::new("slot", json!({ "slot": "action" }))
                .key(presentation.slot_key(key, "action"))
                .schema([*action])
                .into()
        });
        component.slots.extend(hint.into_iter().chain(action));
        let extra = component.props;
        component.props = NodeProps::render(move |mut context| {
            let settings = Arc::clone(&settings);
            let extra = extra.clone();

            async move {
                let mut props = settings.props(&mut context).await?;
                props.entry_state.clone_from(&context.entry_state);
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
            /// Overrides the schema's source. Text, icon, color and image entries also accept a list of scalars.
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
            /// Selects the readable attributes for this calculation's display subject.
            #[must_use]
            pub fn requires<Kind>(mut self, names: impl $crate::resources::IntoRequirements<Kind>) -> Self {
                self.component = self.component.requires(names);
                self
            }

            /// Restores the default subject selection.
            #[must_use]
            pub fn without_requires(mut self) -> Self {
                self.component = self.component.without_requires();
                self
            }

            /// The attribute definition `from_attribute()` built the entry from, or `None`
            /// for an entry built with a path.
            #[must_use]
            pub fn attribute_case(&self) -> Option<&$crate::Attribute> {
                self.component.attribute_case()
            }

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

            /// Defers the entry's state until it enters the viewport: a flag or a callback.
            /// `false` restores eager state, removing any group and result key.
            #[must_use]
            pub fn lazy_loaded_state(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.component = self.component.lazy_loaded_state(condition);
                self
            }

            /// Loads the entry's state with the other members of the group, lazily unless
            /// `lazy_loaded_state()` sets a condition.
            #[must_use]
            pub fn lazy_loaded_state_group(mut self, group: $crate::support::state::LazyLoadedStateGroup) -> Self {
                self.component = self.component.lazy_loaded_state_group(group);
                self
            }

            /// Sets the key of the entry's state in its group's results, by default its name.
            #[must_use]
            pub fn lazy_loaded_state_key(mut self, key: impl Into<$crate::props::Prop<String>>) -> Self {
                self.component = self.component.lazy_loaded_state_key(key);
                self
            }

            /// Removes the group, so the state loads on its own, or eagerly without a
            /// `lazy_loaded_state()` condition.
            #[must_use]
            pub fn without_lazy_loaded_state_group(mut self) -> Self {
                self.component = self.component.without_lazy_loaded_state_group();
                self
            }

            /// Restores the entry's name as its result key.
            #[must_use]
            pub fn without_lazy_loaded_state_key(mut self) -> Self {
                self.component = self.component.without_lazy_loaded_state_key();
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

            /// Calculates the entry's state in the caller's scope without rendering or checking
            /// visibility. Lazy-loaded state is `null`.
            ///
            /// # Errors
            ///
            /// Returns any callback error, or an error if the state doesn't fit the entry.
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
            above_label, without_above_label,
            below_label, without_below_label,
            before_label, without_before_label,
            after_label, without_after_label,
            above_content, without_above_content,
            below_content, without_below_content,
            before_content, without_before_content,
            after_content, without_after_content,
        );
    };
    (@slots $type:ty, $($method:ident, $remove:ident,)+) => {
        impl $type {
            $(
                #[doc = concat!("Sets the content of the `", stringify!($method), "` slot.")]
                #[must_use]
                pub fn $method<Kind>(
                    mut self,
                    content: impl Into<$crate::forms::ContentSlot<Kind>>,
                ) -> Self {
                    self.component = self.component.$method(content);
                    self
                }

                #[doc = concat!("Removes the content set by `", stringify!($method), "()`.")]
                #[must_use]
                pub fn $remove(mut self) -> Self {
                    self.component = self.component.$remove();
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
pub(super) enum State {
    Inherited,
    Setting(Prop<Value>),
    Invalid(&'static str),
}

#[derive(Clone, Debug)]
pub(super) struct Settings {
    presentation: Presentation,
    state: State,
    requirements: Option<Prop<Vec<AttributeName>>>,
    default: Prop<Value>,
    alignment: Prop<Alignment>,
    pub(super) tooltip: Prop<String>,
    /// Replaces `tooltip` with the state formatted as a date.
    pub(super) tooltip_date: Option<DateFormat>,
    pub(super) empty_tooltip: Option<Prop<String>>,
    /// Moved into an `action` slot when the entry becomes a component.
    action: Option<Box<Action>>,
    pub(super) url: Prop<String>,
    pub(super) open_url_in_new_tab: Prop<bool>,
    text: Option<Arc<TextSettings>>,
    icon: Option<Arc<IconSettings>>,
    color: Option<Arc<ColorSettings>>,
    image: Option<Arc<ImageEntrySettings>>,
    key_value: Option<Arc<KeyValueSettings>>,
    lazy_loaded_state: Option<Prop<bool>>,
    lazy_loaded_state_group: Option<LazyLoadedStateGroup>,
    lazy_loaded_state_key: Option<Prop<String>>,
}

impl Settings {
    pub(super) fn enum_options(&self) -> &[SelectOption] {
        self.presentation
            .attribute_case
            .as_deref()
            .and_then(Attribute::enum_options)
            .unwrap_or_default()
    }

    /// Whether the state is lazy-loaded, which a group implies without a condition.
    fn lazy_condition(&self) -> Option<Prop<bool>> {
        self.lazy_loaded_state.clone().or_else(|| {
            self.lazy_loaded_state_group
                .as_ref()
                .map(|_| Prop::fixed(true))
        })
    }

    #[cfg(feature = "database")]
    async fn display_context(
        &self,
        source: &State,
        context: &Context,
    ) -> laravel::Result<Option<Context>> {
        let Some(subject) = context.view_display().or_else(|| display_subject(context)) else {
            return Ok(None);
        };
        let mut names = match &self.requirements {
            Some(requirements) => Some(requirements.resolve(context).await?),
            None if matches!(source, State::Setting(state) if !state.is_local()) => None,
            None => Some(Vec::new()),
        };
        let path;
        if matches!(source, State::Inherited) && !context.entry_scope.from_state {
            let field = &self.presentation.path;
            path = context
                .entry_scope
                .subject_path
                .as_ref()
                .map_or_else(|| field.clone(), |prefix| format!("{prefix}.{field}"));
            names.get_or_insert_default().push(path.as_str().into());
        }
        let value = match names.as_deref() {
            Some([]) => json!({}),
            selection => subject.0.read(context, selection).await?,
        };
        Ok(Some(context.clone().with_fresh_record(value)))
    }

    async fn resolve_state(&self, context: &mut Context) -> laravel::Result<ResolvedState> {
        self.resolve_state_from(&self.state, context, true).await
    }

    /// Resolves `source` in `context`, first reading the display subject's attributes the
    /// entry uses when `reads_display`.
    async fn resolve_state_from(
        &self,
        source: &State,
        context: &mut Context,
        reads_display: bool,
    ) -> laravel::Result<ResolvedState> {
        // A view uses projected values only for inherited state. Application callbacks
        // continue to receive the native subject, including labels and formatters.
        #[cfg(feature = "database")]
        let mut projected = None;
        #[cfg(feature = "database")]
        if reads_display && let Some(display) = self.display_context(source, context).await? {
            if context.view_display().is_some() {
                projected = Some(display);
            } else {
                *context = display;
            }
        }
        #[cfg(not(feature = "database"))]
        let _ = reads_display;
        let path = &self.presentation.path;
        let (mut state, state_path) = if let State::Setting(state) = source {
            (state.resolve(context).await?, None)
        } else if let State::Invalid(problem) = *source {
            return Err(laravel::Error::msg(problem));
        } else if context.entry_scope.from_state {
            let mut source = context.entry_state_at(path);
            // The browser can send any value in a form's state, so only a string is an image.
            if self.image.is_some() && !source.0.is_string() {
                source.0 = Value::Null;
            }
            if context.entry_scope.local_items.is_some() && source.1.is_none() {
                return Err(laravel::Error::msg(
                    "a local preview needs a matching field in the item template",
                ));
            }
            source
        } else if context.entry_scope.local_items.is_some() {
            return Err(laravel::Error::msg(
                "an example item cannot read an entry from a subject",
            ));
        } else {
            #[cfg(feature = "database")]
            let context = projected.as_ref().unwrap_or(context);
            (
                subject_value(context, path, |value| Ok(value.clone()))?,
                None,
            )
        };

        state = self.normalize(state, context, false).await?;
        let used_default = blank(&state);
        if used_default {
            state = self
                .normalize(self.default.resolve(context).await?, context, true)
                .await?;
            if blank(&state) {
                state = Value::Null;
            }
        }

        Ok(ResolvedState {
            state,
            state_path,
            used_default,
        })
    }

    fn can_display_state_in_browser(&self) -> bool {
        if self.image.is_some() {
            false
        } else if let Some(text) = &self.text {
            text.can_display_state_in_browser() && self.enum_options().is_empty()
        } else if let Some(color) = &self.color {
            color.can_display_state_in_browser()
                && self.tooltip.is_local()
                && !self.default.value().is_some_and(Value::is_array)
        } else if self.icon.is_some() {
            self.enum_options().is_empty() && !self.default.value().is_some_and(Value::is_array)
        } else {
            self.key_value.is_none()
        }
    }

    async fn normalize(
        &self,
        mut state: Value,
        context: &Context,
        is_default: bool,
    ) -> laravel::Result<Value> {
        if self.key_value.is_some() {
            return KeyValueSettings::normalize(state);
        }
        if self.image.is_some() {
            return ImageSettings::normalize(state);
        }
        if let Some(text) = &self.text {
            state = text.split(state, context).await?;
        } else if !is_default
            && !blank(&state)
            && let Some(separator) = self
                .color
                .as_ref()
                .and_then(|color| color.separator.as_ref())
            && let Value::String(text) = &state
            && let separator = separator.resolve(context).await?
            && !separator.is_empty()
        {
            state = text.split(separator.as_str()).map(Value::from).collect();
        }

        // A keyed object usually represents a record. Only a flat list can display its values.
        if (self.text.is_some() || self.icon.is_some() || self.color.is_some())
            && let Value::Array(items) = &mut state
        {
            items.iter().try_for_each(ensure_scalar)?;
            if self.color.is_none() {
                items.retain(|item| !blank(item));
            }
            if items.is_empty() {
                return Ok(Value::Null);
            }
        } else {
            ensure_scalar(&state)?;
        }
        Ok(state)
    }

    fn state_expression(
        &self,
        source: &State,
        container: &[String],
        state_path: Option<String>,
        used_default: bool,
    ) -> Option<(Node, Node)> {
        let source = if let Some(path) = state_path {
            Node::State(path)
        } else if let State::Setting(state) = source
            && let Some(expression) = state.expression_node_at(container)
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
        // A group's state replaces the entry's own, keeping its formatting and default, and
        // the record it was worked out for replaces the display subject.
        let loaded = context.lazy_loaded_state.take().map(|loaded| {
            context.subject.clone_from(&loaded.1);
            State::Setting(Prop::fixed(loaded.0.clone()))
        });
        let source = loaded.as_ref().unwrap_or(&self.state);
        let ResolvedState {
            state,
            state_path,
            used_default,
        } = self
            .resolve_state_from(source, context, loaded.is_none())
            .await?;
        let mut props = Props::new();
        props
            .values
            .insert("state".to_owned(), browser_scalar(&state));
        let state = Arc::new(state);
        context.entry_state = Some(Arc::clone(&state));

        // Server-formatted values can't follow the state in the browser.
        let has_items = state.is_array() && (self.icon.is_some() || self.color.is_some());
        if !has_items
            && self.can_display_state_in_browser()
            && let Some((mut source, mut fallback)) =
                self.state_expression(source, context.container_levels(), state_path, used_default)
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
        if let Some(tooltip) = &self.empty_tooltip
            && !has_items
            && self.image.is_none()
        {
            props = props
                .prop_map("emptyTooltip", tooltip, context, non_empty)
                .await?;
        }
        if let Some(icon) = &self.icon {
            return icon.props(props, context, self).await;
        }
        if let Some(color) = &self.color {
            return color.props(props, context, self).await;
        }
        if let Some(image) = &self.image {
            // A page visit renders the state the server filled. A form request's state comes
            // from the browser, so a preview of it only signs the file the server filled into
            // its field, or its own default. Expressions only return literal values.
            let signing = if matches!(source, State::Inherited)
                && context.entry_scope.from_state
                && !used_default
                && !matches!(context.request().method().as_str(), "GET" | "HEAD")
            {
                Signing::Filled(&self.presentation.path)
            } else {
                Signing::Any
            };
            return image.props(props, context, self, signing).await;
        }
        if let Some(text) = &self.text {
            return text.props(props, context, &state, self).await;
        }
        let props = props
            .prop_map("tooltip", &self.tooltip, context, non_empty)
            .await?
            .prop_map("url", &self.url, context, non_empty)
            .await?
            .prop("openUrlInNewTab", &self.open_url_in_new_tab, context)
            .await?;
        match &self.key_value {
            Some(key_value) => key_value.props(props, context, &state).await,
            None => Ok(props),
        }
    }
}

/// An entry's lazy-loaded state settings, as the schema tree reads them.
#[derive(Debug)]
pub(crate) struct LazyLoadedState {
    pub(crate) condition: Prop<bool>,
    settings: Arc<Settings>,
}

impl LazyLoadedState {
    pub(crate) fn group(&self) -> Option<&LazyLoadedStateGroup> {
        self.settings.lazy_loaded_state_group.as_ref()
    }

    /// The key of the entry's state in its group's results.
    pub(crate) async fn result_key(&self, context: &Context) -> laravel::Result<String> {
        match &self.settings.lazy_loaded_state_key {
            Some(key) => key.resolve(context).await,
            None => Ok(self.settings.presentation.path.clone()),
        }
    }

    /// The label the entry keeps while its state loads.
    pub(crate) async fn label(&self, context: &Context) -> laravel::Result<Value> {
        self.settings.presentation.label_props(context).await
    }

    /// The context the entry's condition, label, group name and result key read: with a
    /// display subject and any of them a callback, the attributes it `requires()`, and never
    /// the deferred value. Fixed settings read nothing.
    pub(crate) async fn metadata(&self, context: &Context) -> laravel::Result<Context> {
        #[cfg(feature = "database")]
        if self.has_callbacks()
            && let Some(subject) = display_subject(context)
        {
            let value = match &self.settings.requirements {
                Some(requirements) => {
                    let names = requirements.resolve(context).await?;
                    if names.is_empty() {
                        json!({})
                    } else {
                        subject.0.read(context, Some(names.as_slice())).await?
                    }
                }
                None => json!({}),
            };
            return Ok(context.clone().with_fresh_record(value));
        }
        Ok(context.clone())
    }

    /// The context the group's callback reads the entry's record from, and that formats its
    /// value: the attributes it `requires()` of a display subject, or all those the user may
    /// view. `metadata` is the context from [`Self::metadata`].
    pub(crate) async fn record(
        &self,
        context: &Context,
        metadata: &Context,
    ) -> laravel::Result<Context> {
        #[cfg(feature = "database")]
        if let Some(subject) = display_subject(context) {
            let value = match &self.settings.requirements {
                // The metadata already holds the required attributes.
                Some(_) if self.has_callbacks() => return Ok(metadata.clone()),
                Some(requirements) => {
                    let names = requirements.resolve(context).await?;
                    if names.is_empty() {
                        json!({})
                    } else {
                        subject.0.read(context, Some(names.as_slice())).await?
                    }
                }
                None => subject.0.read(context, None).await?,
            };
            return Ok(context.clone().with_fresh_record(value));
        }
        let _ = metadata;
        Ok(context.clone())
    }

    /// Whether any setting [`Self::metadata`] serves is a callback.
    #[cfg(feature = "database")]
    fn has_callbacks(&self) -> bool {
        let settings = &self.settings;
        let presentation = &settings.presentation;
        !self.condition.is_local()
            || !presentation.label.is_local()
            || !presentation.hidden_label.is_local()
            || presentation
                .inline_label
                .as_ref()
                .is_some_and(|inline| !inline.is_local())
            || settings
                .lazy_loaded_state_group
                .as_ref()
                .is_some_and(LazyLoadedStateGroup::has_dynamic_name)
            || settings
                .lazy_loaded_state_key
                .as_ref()
                .is_some_and(|key| !key.is_local())
    }

    pub(crate) fn problems(&self) -> Vec<String> {
        let mut problems = Vec::new();
        if self.condition.is_expression() {
            problems.push("lazy_loaded_state() does not accept an expression".to_owned());
        }
        if self
            .settings
            .lazy_loaded_state_key
            .as_ref()
            .is_some_and(Prop::is_expression)
        {
            problems.push("lazy_loaded_state_key() does not accept an expression".to_owned());
        }
        problems
    }
}

/// The value a lazy-loaded state group worked out for an entry, with the subject scope of the
/// record it was worked out for.
pub(crate) type LoadedState = (Value, Option<Arc<Scope>>);

#[cfg(feature = "database")]
fn display_subject(context: &Context) -> Option<Arc<DisplaySubject>> {
    context
        .subject_instance()
        .and_then(|subject| subject.downcast::<DisplaySubject>().ok())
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

pub(super) trait ListSettings {
    async fn item(
        &self,
        props: Props,
        context: &Context,
        entry: &Settings,
    ) -> laravel::Result<Props>;

    /// A single value can follow expressions in the browser. Lists keep just each item's
    /// resolved values, so its expressions never replace those on the entry.
    async fn item_props(
        &self,
        mut props: Props,
        context: &Context,
        entry: &Settings,
    ) -> laravel::Result<Props> {
        let Value::Array(values) = context.entry_state() else {
            return self.item(props, context, entry).await;
        };

        let mut items = Vec::with_capacity(values.len());
        for value in values {
            let context = item_context(context, value);
            let props = Props::new().insert("state", browser_number(value.clone()));
            items.push(Value::Object(
                self.item(props, &context, entry).await?.values,
            ));
        }
        props.values.insert("items".to_owned(), Value::Array(items));
        Ok(props.insert("tooltip", Value::Null))
    }
}

pub(super) fn item_context(context: &Context, value: &Value) -> Context {
    let mut context = context.clone();
    context.entry_state = Some(Arc::new(value.clone()));
    context
}

pub(super) fn blank(value: &Value) -> bool {
    value.is_null() || value.as_str().is_some_and(|text| text.trim().is_empty())
}

fn browser_scalar(value: &Value) -> Value {
    if blank(value) || value.is_array() {
        return Value::Null;
    }
    browser_number(value.clone())
}
