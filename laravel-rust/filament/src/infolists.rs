//! Infolists: read-only entries in ordinary [schemas](crate::Schema).
//!
//! Use [`TextEntry`] for plain text, [`IconEntry`] for icons, [`ColorEntry`] for color swatches,
//! [`ImageEntry`] for images,
//! [`KeyValueEntry`] for named values, [`RepeatableEntry`] for collections, or build a custom
//! entry with [`Entry::custom`] and [`entry_builders!`](crate::entry_builders).

mod color_entry;
mod entry;
mod icon_entry;
mod image_entry;
mod key_value_entry;
mod repeatable_entry;
mod text_entry;

use std::any::TypeId;
use std::collections::BTreeMap;
use std::sync::Arc;

use serde_json::{Value, json};

#[cfg(feature = "database")]
use crate::actions::ActionHost;
use crate::props::{Prop, Props, attributes, default_label, non_empty};
use crate::schemas::{CustomComponent, Hint};
use crate::{Attribute, Context};

pub use crate::support::text::FormattedState;
pub use color_entry::ColorEntry;
pub use entry::Entry;
#[cfg(feature = "database")]
pub(crate) use entry::{DisplaySubject, OptionFilter, ReadDisplay, RelatedProjection};
pub(crate) use entry::{LazyLoadedState, LoadedState};
pub use icon_entry::IconEntry;
pub use image_entry::ImageEntry;
pub use key_value_entry::KeyValueEntry;
pub use repeatable_entry::{RepeatableEntry, RepeatableState};
pub use text_entry::TextEntry;

/// Settings shared by entries that display one or more individually styled values.
macro_rules! list_builders {
    (@separator $owner:ty, $settings:ident) => {
        impl $owner {
            /// Splits text state into a list at this separator. Empty text removes it.
            #[must_use]
            pub fn separator(mut self, separator: impl Into<Prop<String>>) -> Self {
                self.component.$settings().separator = crate::props::unless_empty(separator.into());
                self
            }
        }
    };
    (@wrap $owner:ty, $settings:ident) => {
        impl $owner {
            /// Sets whether the values wrap. Defaults to `true`.
            #[must_use]
            pub fn wrap(mut self, wrap: impl Into<Prop<bool>>) -> Self {
                self.component.$settings().wrap = wrap.into();
                self
            }
        }
    };
    ($owner:ty, $settings:ident) => {
        super::list_builders!(@wrap $owner, $settings);

        impl $owner {
            /// Sets the color of each value. A callback reads the value with [`Context::entry_state`].
            #[must_use]
            pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
                self.component.$settings().style.color = Some(color.into().optional());
                self
            }

            /// Removes the color, including one supplied by an enum.
            #[must_use]
            pub fn without_color(mut self) -> Self {
                self.component.$settings().style.color = Some(Prop::fixed(None));
                self
            }

            /// Sets the icon of each value. A callback reads the value with [`Context::entry_state`].
            #[must_use]
            pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
                self.component.$settings().style.icon = Some(icon.into().optional());
                self
            }

            /// Removes the icon, including one supplied by an enum.
            #[must_use]
            pub fn without_icon(mut self) -> Self {
                self.component.$settings().style.icon = Some(Prop::fixed(None));
                self
            }

            /// Sets whether each value of a list sits on its own line.
            #[must_use]
            pub fn list_with_line_breaks(mut self, enabled: impl Into<Prop<bool>>) -> Self {
                self.component.$settings().list_with_line_breaks = enabled.into();
                self
            }
        }
    };
}
use list_builders;

macro_rules! copy_builders {
    ($owner:ty, $settings:ident) => {
        impl $owner {
            /// Sets whether clicking a value copies it.
            #[must_use]
            pub fn copyable(mut self, copyable: impl Into<Prop<bool>>) -> Self {
                self.component.$settings().copy.copyable = copyable.into();
                self
            }

            /// Sets the message shown after copying. Blank text restores the translated default.
            #[must_use]
            pub fn copy_message(mut self, message: impl Into<Prop<String>>) -> Self {
                self.component.$settings().copy.message =
                    message.into().or_translated_if_blank(super::COPY_MESSAGE);
                self
            }
        }
    };
}
use copy_builders;

const COPY_MESSAGE: &str = "filament::components/copyable.messages.copied";

#[derive(Clone, Debug)]
struct CopySettings {
    copyable: Prop<bool>,
    message: Prop<String>,
}

impl CopySettings {
    fn is_local(&self) -> bool {
        self.copyable.is_local() && self.message.is_local()
    }

    async fn props(&self, props: Props, context: &Context) -> laravel::Result<Props> {
        let copyable = self.copyable.resolve(context).await?;
        if !copyable && !self.copyable.is_expression() {
            return Ok(props);
        }

        props
            .resolved("copyable", copyable, &self.copyable, context)
            .prop("copyMessage", &self.message, context)
            .await
    }
}

impl Default for CopySettings {
    fn default() -> Self {
        Self {
            copyable: false.into(),
            message: Prop::translated(COPY_MESSAGE),
        }
    }
}

/// Adds the label-wrapper setters entries share to `$owner`, which keeps them in the
/// [`Presentation`] at `$field`.
macro_rules! presentation_builders {
    (@slots $($method:ident, $remove:ident => $name:literal),+) => {
        $(
            #[doc = concat!("Replaces the `", $name, "` slot.")]
            #[must_use]
            pub fn $method<Kind>(mut self, content: impl Into<crate::forms::ContentSlot<Kind>>) -> Self {
                self.component = self.component.with_slot($name, content.into().0, true);
                self
            }

            #[doc = concat!("Removes the `", $name, "` slot.")]
            #[must_use]
            pub fn $remove(mut self) -> Self {
                self.component = self.component.without_slot($name);
                self
            }
        )+
    };
    ($owner:ty, $($field:ident).+) => {
        impl $owner {
            super::presentation_builders!(@slots
                above_label, without_above_label => "aboveLabel",
                below_label, without_below_label => "belowLabel",
                before_label, without_before_label => "beforeLabel",
                after_label, without_after_label => "afterLabel",
                above_content, without_above_content => "aboveContent",
                below_content, without_below_content => "belowContent",
                before_content, without_before_content => "beforeContent",
                after_content, without_after_content => "afterContent"
            );

            /// Sets the text shown under the value: text, a closure that works it out from the
            /// [`Context`](crate::Context), or an [`Expression`](crate::expression::Expression)
            /// that the browser follows. Empty text shows none.
            #[must_use]
            pub fn helper_text(mut self, text: impl Into<crate::props::Prop<String>>) -> Self {
                self.$($field).+.helper_text = Some(text.into());
                self
            }

            /// Sets the hint shown beside the label, as [`helper_text()`](Self::helper_text)
            /// takes it.
            #[must_use]
            pub fn hint(mut self, hint: impl Into<crate::props::Prop<String>>) -> Self {
                self.$($field).+.hint.text = Some(hint.into());
                self
            }

            /// Sets the icon shown beside the hint, such as `Heroicon::CheckBadge`.
            #[must_use]
            pub fn hint_icon(mut self, icon: impl Into<crate::props::Prop<String>>) -> Self {
                self.$($field).+.hint.set_icon(icon.into());
                self
            }

            /// Sets the tooltip of the hint's icon, as [`hint()`](Self::hint) takes it.
            #[must_use]
            pub fn hint_icon_tooltip(mut self, tooltip: impl Into<crate::props::Prop<String>>) -> Self {
                self.$($field).+.hint.icon_tooltip = Some(tooltip.into());
                self
            }

            /// Sets the color of the hint and its icon, as [`hint()`](Self::hint) takes it.
            #[must_use]
            pub fn hint_color(mut self, color: impl Into<crate::props::Prop<crate::Color>>) -> Self {
                self.$($field).+.hint.color = Some(color.into());
                self
            }

            /// Adds an action beside the hint, or a closure that works it out from the
            /// [`Context`](crate::Context). Each call adds another.
            #[must_use]
            pub fn hint_action<Kind>(mut self, action: impl crate::schemas::IntoHintAction<Kind>) -> Self {
                self.$($field).+.hint.add_actions(action.into_hint_action());
                self
            }

            /// Adds actions beside the hint: an array or a vector, or a closure that works
            /// them out, as [`hint_action()`](Self::hint_action) adds one.
            #[must_use]
            pub fn hint_actions<Kind>(
                mut self,
                actions: impl Into<crate::schemas::ComponentSchema<Kind>>,
            ) -> Self {
                self.$($field).+.hint.add_schema(actions.into());
                self
            }

            /// Sets HTML attributes for the wrapper around the label and content, replacing
            /// those set before, as
            /// [`CustomComponent::extra_attributes`](crate::schemas::CustomComponent::extra_attributes)
            /// takes them.
            #[must_use]
            pub fn extra_entry_wrapper_attributes(
                mut self,
                attributes: impl Into<crate::props::Prop<std::collections::BTreeMap<String, serde_json::Value>>>,
            ) -> Self {
                self.$($field).+.extra_entry_wrapper_attributes = vec![attributes.into()];
                self
            }

            /// Adds HTML attributes for the wrapper around the label and content to those set
            /// before. A later `class` joins an earlier one, and `false` or `null` removes one.
            #[must_use]
            pub fn merge_extra_entry_wrapper_attributes(
                mut self,
                attributes: impl Into<crate::props::Prop<std::collections::BTreeMap<String, serde_json::Value>>>,
            ) -> Self {
                self.$($field).+.extra_entry_wrapper_attributes.push(attributes.into());
                self
            }
        }
    };
}
use presentation_builders;

#[derive(Clone, Debug, Default)]
#[expect(
    clippy::struct_excessive_bools,
    reason = "the schema's inherited settings are independent"
)]
pub(crate) struct EntryScope {
    pub(crate) from_state: bool,
    pub(crate) subject_path: Option<Arc<str>>,
    pub(crate) inline_label: bool,
    pub(crate) display_only: bool,
    pub(crate) record_actions: bool,
    #[cfg(feature = "database")]
    pub(crate) action_host: Option<ActionHost>,
    pub(crate) read_only_table: bool,
    #[cfg(feature = "database")]
    pub(crate) table_uses_link_keys: bool,
    /// Collection paths and limits only while rendering a form's item template.
    pub(crate) local_items: Option<Arc<BTreeMap<String, usize>>>,
}

#[derive(Clone, Debug)]
struct Presentation {
    path: String,
    label: Prop<String>,
    placeholder: Prop<String>,
    hidden_label: Prop<bool>,
    inline_label: Option<Prop<bool>>,
    helper_text: Option<Prop<String>>,
    extra_entry_wrapper_attributes: Vec<Prop<BTreeMap<String, Value>>>,
    /// Boxed, since few entries have a hint.
    hint: Box<Hint>,
    attribute_case: Option<Arc<Attribute>>,
}

/// Hides an entry built from `attribute` on the server while the user may not view it, which
/// neither `hidden()` nor an expression lifts.
fn authorize_view(component: &mut CustomComponent, attribute: &Arc<Attribute>) {
    if !attribute.restricts_view() {
        return;
    }
    let attribute = Arc::clone(attribute);
    component.authorized = Some(Arc::new(Prop::from(move |context: Context| {
        let attribute = Arc::clone(&attribute);
        async move { Ok(attribute.view_access(&context).await?.allowed()) }
    })));
}

/// Keys an entry by its name when it needs a key, so a plain preview can share its field's
/// name without claiming the field's key. A `key()` takes precedence.
fn infer_key(component: &mut CustomComponent, path: &str) {
    if component.key.is_none() && component.needs_key() {
        component.key = Some(path.to_owned());
    }
}

impl Presentation {
    fn new(path: String) -> Self {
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
            path,
            label: label.into(),
            placeholder: String::new().into(),
            hidden_label: false.into(),
            inline_label: None,
            helper_text: None,
            extra_entry_wrapper_attributes: Vec::new(),
            hint: Box::default(),
            attribute_case: None,
        }
    }

    fn label(&mut self, label: Prop<String>) {
        self.label = label.or_if_blank(default_label(&self.path));
    }

    /// Applies the label of the attribute that `from_attribute()` built the entry from.
    fn apply_attribute(&mut self, attribute: Arc<Attribute>) {
        if let Some(label) = &attribute.label {
            self.label(label.clone());
        }
        self.attribute_case = Some(attribute);
    }

    fn supports_local_items(&self) -> bool {
        self.label.is_local()
            && self.placeholder.is_local()
            && self.hidden_label.is_local()
            && self.inline_label.as_ref().is_none_or(Prop::is_local)
            && self.helper_text.as_ref().is_none_or(Prop::is_local)
            && self
                .extra_entry_wrapper_attributes
                .iter()
                .all(|attributes| attributes.value().is_some())
            && self.hint.is_local()
    }

    /// The prefix of the entry's action slot keys: its name, when it has no key of its own.
    fn slot_key(&self, key: Option<&str>, slot: &str) -> String {
        match key {
            Some(key) if !key.is_empty() => format!("@{slot}"),
            _ => format!("{}.@{slot}", self.path),
        }
    }

    /// The label settings, worked out on the server, that a lazy-loaded entry keeps while its
    /// state loads.
    async fn label_props(&self, context: &Context) -> laravel::Result<Value> {
        let inline = match &self.inline_label {
            Some(inline) => inline.resolve(context).await?,
            None => context.entry_scope.inline_label,
        };
        Ok(json!({
            "label": self.label.resolve(context).await?,
            "hiddenLabel": self.hidden_label.resolve(context).await?,
            "inlineLabel": inline,
        }))
    }

    async fn props(&self, props: Props, context: &Context) -> laravel::Result<Props> {
        let props = match &self.inline_label {
            Some(inline) => props.prop("inlineLabel", inline, context).await?,
            None => props.insert("inlineLabel", context.entry_scope.inline_label),
        };
        let mut props = props
            .prop("label", &self.label, context)
            .await?
            .prop_map("placeholder", &self.placeholder, context, non_empty)
            .await?
            .prop("hiddenLabel", &self.hidden_label, context)
            .await?;
        if let Some(helper_text) = &self.helper_text {
            props = props
                .prop_map("helperText", helper_text, context, non_empty)
                .await?;
        }
        let attributes = attributes(
            &self.extra_entry_wrapper_attributes,
            None,
            context,
            context.state(),
        )
        .await?;
        if !attributes.is_empty() {
            props = props.insert("extraEntryWrapperAttributes", attributes);
        }
        self.hint.props(props, context).await
    }
}

fn subject_value<T>(
    context: &Context,
    path: &str,
    read: impl FnOnce(&Value) -> laravel::Result<T>,
) -> laravel::Result<T> {
    #[cfg(feature = "database")]
    if let Some(values) = context.view_item_values() {
        return read(lookup(&values, path));
    }
    if context.subject_type() == Some(TypeId::of::<Value>())
        && let Some(subject) = context.subject::<Value>()?
    {
        let branch = context
            .entry_scope
            .subject_path
            .as_deref()
            .map_or(subject.as_ref(), |path| lookup(&subject, path));
        return read(lookup(branch, path));
    }
    read(&Value::Null)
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
