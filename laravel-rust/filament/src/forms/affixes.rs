use crate::Context;
use crate::color::Color;
use crate::props::{Prop, Props, non_empty};

/// Text and icons shown before and after a field's input, which
/// [`affix_builders!`](crate::affix_builders) adds setters for.
#[derive(Clone, Debug)]
pub struct Affixes {
    pub(crate) prefix: Prop<String>,
    pub(crate) suffix: Prop<String>,
    pub(crate) prefix_icon: Prop<String>,
    pub(crate) suffix_icon: Prop<String>,
    pub(crate) prefix_icon_color: Prop<Color>,
    pub(crate) suffix_icon_color: Prop<Color>,
    pub(crate) inline_prefix: Prop<bool>,
    pub(crate) inline_suffix: Prop<bool>,
}

impl Default for Affixes {
    fn default() -> Self {
        Self {
            prefix: Prop::fixed(String::new()),
            suffix: Prop::fixed(String::new()),
            prefix_icon: Prop::fixed(String::new()),
            suffix_icon: Prop::fixed(String::new()),
            prefix_icon_color: Prop::fixed(Color::Gray),
            suffix_icon_color: Prop::fixed(Color::Gray),
            inline_prefix: Prop::fixed(false),
            inline_suffix: Prop::fixed(false),
        }
    }
}

impl Affixes {
    /// Adds the affix props to `props`, as a field's [`props()`](super::Field::props) sends
    /// them.
    ///
    /// # Errors
    ///
    /// Returns a setting's closure's error.
    pub async fn props(&self, props: Props, context: &Context) -> laravel::Result<Props> {
        props
            .prop_map("prefix", &self.prefix, context, non_empty)
            .await?
            .prop_map("suffix", &self.suffix, context, non_empty)
            .await?
            .prop_map("prefixIcon", &self.prefix_icon, context, non_empty)
            .await?
            .prop_map("suffixIcon", &self.suffix_icon, context, non_empty)
            .await?
            .prop("prefixIconColor", &self.prefix_icon_color, context)
            .await?
            .prop("suffixIconColor", &self.suffix_icon_color, context)
            .await?
            .prop("inlinePrefix", &self.inline_prefix, context)
            .await?
            .prop("inlineSuffix", &self.inline_suffix, context)
            .await
    }

    /// Whether no setting is a closure, so a repeater can add items in the browser.
    #[must_use]
    pub fn is_local(&self) -> bool {
        self.prefix.is_local()
            && self.suffix.is_local()
            && self.prefix_icon.is_local()
            && self.suffix_icon.is_local()
            && self.prefix_icon_color.is_local()
            && self.suffix_icon_color.is_local()
            && self.inline_prefix.is_local()
            && self.inline_suffix.is_local()
    }
}

/// Adds `prefix()`, `suffix()`, `inline_prefix()`, `inline_suffix()`, `prefix_icon()`,
/// `suffix_icon()`, `prefix_icon_color()` and `suffix_icon_color()` to the field type `$field`,
/// which keeps them in its [`Affixes`](crate::forms::Affixes) field `$affixes`. Each takes a
/// fixed value, a closure or an [`Expression`](crate::expression::Expression) that the browser follows.
#[macro_export]
macro_rules! affix_builders {
    ($field:ty, $affixes:ident) => {
        impl $field {
            /// Adds an action before the input.
            #[must_use]
            pub fn prefix_action<Kind>(
                mut self,
                action: impl $crate::schemas::IntoHintAction<Kind>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .add_affix_actions("prefixActions", action.into_hint_action());
                self
            }

            /// Adds actions before the input, after earlier prefix actions.
            #[must_use]
            pub fn prefix_actions<Kind>(
                mut self,
                actions: impl Into<$crate::schemas::ComponentSchema<Kind>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .add_affix_schema("prefixActions", actions.into());
                self
            }

            /// Adds an action after the input.
            #[must_use]
            pub fn suffix_action<Kind>(
                mut self,
                action: impl $crate::schemas::IntoHintAction<Kind>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .add_affix_actions("suffixActions", action.into_hint_action());
                self
            }

            /// Adds actions after the input, after earlier suffix actions.
            #[must_use]
            pub fn suffix_actions<Kind>(
                mut self,
                actions: impl Into<$crate::schemas::ComponentSchema<Kind>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .add_affix_schema("suffixActions", actions.into());
                self
            }

            /// Shows text before the input, such as `https://`, without adding it to the value.
            /// An empty text shows none.
            #[must_use]
            pub fn prefix(mut self, label: impl Into<$crate::props::Prop<String>>) -> Self {
                self.$affixes.prefix = label.into();
                self
            }

            /// Shows text after the input, such as a unit, as [`prefix()`](Self::prefix) takes it.
            #[must_use]
            pub fn suffix(mut self, label: impl Into<$crate::props::Prop<String>>) -> Self {
                self.$affixes.suffix = label.into();
                self
            }

            /// Shows the prefix inside the input, without a divider.
            #[must_use]
            pub fn inline_prefix(
                mut self,
                is_inline: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                self.$affixes.inline_prefix = is_inline.into();
                self
            }

            /// Shows the suffix inside the input, without a divider.
            #[must_use]
            pub fn inline_suffix(
                mut self,
                is_inline: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                self.$affixes.inline_suffix = is_inline.into();
                self
            }

            /// Shows an icon before the input, such as a [`Heroicon`]($crate::Heroicon). An empty
            /// name shows none.
            #[must_use]
            pub fn prefix_icon(mut self, icon: impl Into<$crate::props::Prop<String>>) -> Self {
                self.$affixes.prefix_icon = icon.into();
                self
            }

            /// Shows an icon after the input, as [`prefix_icon()`](Self::prefix_icon) takes it.
            #[must_use]
            pub fn suffix_icon(mut self, icon: impl Into<$crate::props::Prop<String>>) -> Self {
                self.$affixes.suffix_icon = icon.into();
                self
            }

            /// Sets the prefix icon's color, [`Color::Gray`]($crate::Color::Gray) by default.
            #[must_use]
            pub fn prefix_icon_color(
                mut self,
                color: impl Into<$crate::props::Prop<$crate::Color>>,
            ) -> Self {
                self.$affixes.prefix_icon_color = color.into();
                self
            }

            /// Sets the suffix icon's color, [`Color::Gray`]($crate::Color::Gray) by default.
            #[must_use]
            pub fn suffix_icon_color(
                mut self,
                color: impl Into<$crate::props::Prop<$crate::Color>>,
            ) -> Self {
                self.$affixes.suffix_icon_color = color.into();
                self
            }
        }
    };
}
