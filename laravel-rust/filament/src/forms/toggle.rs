use laravel::validation::Rule;
use serde_json::{Value, json};

use super::checkbox::{
    Boolean, IndistinctStateFix, loaded_boolean, set_fix_indistinct_state, submitted_boolean,
};
use super::field::FieldRules;
use super::rule_shortcut::RuleShortcut;
use super::{BoxFuture, Field, FieldBase, ResolvedField};
use crate::color::Color;
use crate::props::{Prop, Props, non_empty};
use crate::{Attributes, Context};

/// An on/off switch for a `true` or `false` value, the switch-style alternative to a
/// [`Checkbox`](super::Checkbox), which it stores and validates the same way.
#[derive(Clone, Debug)]
pub struct Toggle {
    pub(super) field: FieldBase,
    pub(super) default: Prop<bool>,
    pub(super) inline: Prop<bool>,
    on_icon: Prop<String>,
    off_icon: Prop<String>,
    on_color: Prop<Color>,
    off_color: Prop<Option<Color>>,
    fix_indistinct_state: IndistinctStateFix,
}

crate::field_builders!(Toggle, own_default);

impl Toggle {
    /// Creates a toggle for the form value `name`, off until the form fills it. Until
    /// [`Toggle::label`] sets one, its label comes from the name, so `is_admin` is labelled
    /// "Is admin".
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("toggle", name),
            default: Prop::fixed(false),
            inline: Prop::fixed(true),
            on_icon: Prop::fixed(String::new()),
            off_icon: Prop::fixed(String::new()),
            on_color: Prop::fixed(Color::Primary),
            off_color: Prop::fixed(None),
            fix_indistinct_state: None,
        }
    }

    /// Creates a toggle for the form value that `case` describes, with the attribute's label and
    /// rules. Settings you call afterwards replace the attribute's, and `rules()` adds to its
    /// rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Creates a toggle for a value stored on the link to the owner of a related record action,
    /// as [`from_pivot_attribute`](super::from_pivot_attribute) describes. Its state path is
    /// `pivot.` and the attribute's name.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        super::from_pivot_attribute(case, Self::new)
    }

    /// Sets whether the toggle starts on when the form has no value: a `bool`, a closure that
    /// works it out from the [`Context`], or an [`Expression`](crate::expression::Expression).
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<bool>>) -> Self {
        self.default = value.into();
        self
    }

    /// Sets whether the label sits beside the switch, `true` until it's set, or above it: a
    /// `bool`, a closure that works it out from the [`Context`], or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    /// [`inline_label()`](Self::inline_label) takes precedence.
    #[must_use]
    pub fn inline(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.inline = inline.into();
        self
    }

    /// Shows an icon in the switch while it's on, such as a [`Heroicon`](crate::Heroicon). An
    /// empty name shows none.
    #[must_use]
    pub fn on_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.on_icon = icon.into();
        self
    }

    /// Shows an icon in the switch while it's off, as [`on_icon()`](Self::on_icon) takes it.
    #[must_use]
    pub fn off_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.off_icon = icon.into();
        self
    }

    /// Sets the switch's color while it's on, [`Color::Primary`] by default.
    #[must_use]
    pub fn on_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.on_color = color.into();
        self
    }

    /// Sets the switch's color while it's off. Until it's set, the switch is a light neutral.
    #[must_use]
    pub fn off_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.off_color = color.into().optional();
        self
    }

    /// Sets whether the toggle must be on, such as to accept terms, with Laravel's `accepted`
    /// rule and message: a `bool`, a closure that works it out from the [`Context`] when the
    /// form validates, or an [`Expression`](crate::expression::Expression).
    #[must_use]
    pub fn accepted(mut self, accepted: impl Into<Prop<bool>>) -> Self {
        self.field.set_rule_shortcut(RuleShortcut::rule_when(
            "accepted",
            Rule::accepted,
            accepted.into(),
        ));
        self
    }

    /// Sets whether the toggle must be off, with Laravel's `declined` rule and message, as
    /// [`accepted()`](Self::accepted) takes it.
    #[must_use]
    pub fn declined(mut self, declined: impl Into<Prop<bool>>) -> Self {
        self.field.set_rule_shortcut(RuleShortcut::rule_when(
            "declined",
            Rule::declined,
            declined.into(),
        ));
        self
    }

    /// Sets whether turning the toggle on in a repeater item turns it off in the repeater's
    /// other items: a `bool`, or a closure that works it out from the [`Context`]. While it
    /// holds, it also makes the toggle [`distinct()`](Self::distinct) and [`live()`](Self::live).
    #[must_use]
    pub fn fix_indistinct_state(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        set_fix_indistinct_state(&mut self.field, &mut self.fix_indistinct_state, &condition);
        self.live(condition)
    }
}

impl Field for Toggle {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn configure(&mut self) {
        // Type validation precedes even `one_of()` and `regex()`.
        self.field.rules.insert(
            0,
            FieldRules::Shortcut(RuleShortcut::rule("boolean", Rule::custom(Boolean))),
        );
    }

    fn supports_local_items(&self) -> bool {
        self.inline.is_local()
            && self.on_icon.is_local()
            && self.off_icon.is_local()
            && self.on_color.is_local()
            && self.off_color.is_local()
    }

    fn has_fixed_default(&self) -> bool {
        self.default.value().is_some()
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let props = if field.fixed_inline_label == Some(true) {
                Props::new().insert("inline", false)
            } else {
                Props::new().prop("inline", &self.inline, context).await?
            };
            props
                .prop_map("onIcon", &self.on_icon, context, non_empty)
                .await?
                .prop_map("offIcon", &self.off_icon, context, non_empty)
                .await?
                .prop("onColor", &self.on_color, context)
                .await?
                .prop("offColor", &self.off_color, context)
                .await
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(Value::Bool(self.default.resolve(context).await?)) })
    }

    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(Value::Bool(loaded_boolean(&value))) })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(submitted_boolean(&value).map_or(value, Value::Bool)) })
    }

    /// A missing value is unchecked.
    fn has_default(&self) -> bool {
        true
    }

    fn json_schema(&self, _: bool) -> Value {
        json!({"type": "boolean"})
    }
}
