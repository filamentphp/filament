use std::future::ready;

use laravel::validation::{Field as RuleField, InputValue, Rule, RuleError, ValidationRule};
use serde_json::{Value, json};

use super::field::FieldRules;
use super::rule_shortcut::{RuleShortcut, sibling_repeater_item_states};
use super::{AfterStateUpdated, BoxFuture, Field, FieldBase, ResolvedField};
use crate::props::{Prop, Props};
use crate::{Attributes, Context};

/// A checkbox for a `true` or `false` value, such as agreeing to terms.
#[derive(Clone, Debug)]
pub struct Checkbox {
    pub(super) field: FieldBase,
    pub(super) default: Prop<bool>,
    pub(super) inline: Prop<bool>,
    fix_indistinct_state: IndistinctStateFix,
}

crate::field_builders!(Checkbox, own_default);

impl Checkbox {
    /// Creates a checkbox for the form value `name`, unchecked until the form fills it. Until
    /// [`Checkbox::label`] sets one, its label comes from the name, so `accepts_terms` is
    /// labelled "Accepts terms".
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("checkbox", name),
            default: Prop::fixed(false),
            inline: Prop::fixed(true),
            fix_indistinct_state: None,
        }
    }

    /// Creates a checkbox for the form value that `case` describes, with the attribute's label and
    /// rules. Settings you call afterwards replace the attribute's, and `rules()` adds to its
    /// rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Creates a checkbox for a value stored on the link to the owner of a related record action,
    /// as [`from_pivot_attribute`](super::from_pivot_attribute) describes. Its state path is
    /// `pivot.` and the attribute's name.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        super::from_pivot_attribute(case, Self::new)
    }

    /// Sets whether the box starts checked when the form has no value: a `bool`, a closure that
    /// works it out from the [`Context`], or an [`Expression`](crate::expression::Expression).
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<bool>>) -> Self {
        self.default = value.into();
        self
    }

    /// Sets whether the label sits beside the box, `true` until it's set, or above it: a `bool`,
    /// a closure that works it out from the [`Context`], or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    /// [`inline_label()`](Self::inline_label) takes precedence.
    #[must_use]
    pub fn inline(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.inline = inline.into();
        self
    }

    /// Sets whether the box must be checked, such as to accept terms, with Laravel's `accepted`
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

    /// Sets whether the box must be unchecked, with Laravel's `declined` rule and message, as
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

    /// Sets whether checking the box in a repeater item unchecks it in the repeater's other
    /// items: a `bool`, or a closure that works it out from the [`Context`]. While it holds, it
    /// also makes the checkbox [`distinct()`](Self::distinct) and [`live()`](Self::live).
    #[must_use]
    pub fn fix_indistinct_state(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        set_fix_indistinct_state(&mut self.field, &mut self.fix_indistinct_state, &condition);
        self.live(condition)
    }
}

impl Field for Checkbox {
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
    }

    fn has_fixed_default(&self) -> bool {
        self.default.value().is_some()
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            if field.fixed_inline_label == Some(true) {
                return Ok(Props::new().insert("inline", false));
            }
            Props::new().prop("inline", &self.inline, context).await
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

pub(super) struct Boolean;

impl ValidationRule for Boolean {
    fn validate(&self, field: &RuleField<'_>) -> impl Future<Output = Result<(), RuleError>> {
        ready(if field.value.is_some_and(InputValue::is_bool) {
            Ok(())
        } else {
            Err(field.reject("The :attribute field must be true or false."))
        })
    }
}

/// Whether a loaded value checks the box: anything but a blank value, `false`, `0` or `"0"`,
/// as PHP's `boolval()` reads it, or the text `"false"` in any case, as query strings spell it.
pub(super) fn loaded_boolean(value: &Value) -> bool {
    match value {
        Value::Null => false,
        Value::Bool(checked) => *checked,
        Value::Number(number) => number.as_f64().is_some_and(|number| number != 0.0),
        Value::String(text) => {
            !text.trim().is_empty() && text != "0" && !text.eq_ignore_ascii_case("false")
        }
        Value::Array(items) => !items.is_empty(),
        Value::Object(entries) => !entries.is_empty(),
    }
}

/// The boolean to validate and submit, or `None` for an invalid value.
pub(super) fn submitted_boolean(value: &Value) -> Option<bool> {
    match value {
        Value::Bool(checked) => Some(*checked),
        Value::Null => Some(false),
        Value::Number(number) => match number.as_i64() {
            Some(0) => Some(false),
            Some(1) => Some(true),
            _ => None,
        },
        Value::String(text) if text == "0" || text.trim().is_empty() => Some(false),
        Value::String(text) if text == "1" => Some(true),
        _ => None,
    }
}

/// What [`set_fix_indistinct_state()`] added to a boolean field, which its next call replaces.
pub(super) type IndistinctStateFix = Option<Box<(RuleShortcut, AfterStateUpdated)>>;

/// Makes `field` distinct and unchecks it in its repeater's other items while `condition`
/// holds, replacing what an earlier call added.
pub(super) fn set_fix_indistinct_state(
    field: &mut FieldBase,
    fix: &mut IndistinctStateFix,
    condition: &Prop<bool>,
) {
    let name = field.name.clone();
    let unchecks = condition.clone();
    let hook = AfterStateUpdated::new(move |context| {
        let condition = unchecks.clone();
        let name = name.clone();

        async move { uncheck_sibling_items(&context, &name, &condition).await }
    });
    let distinct = RuleShortcut::distinct_when(condition.clone());
    if let Some(previous) = fix {
        previous.0.replace(field, distinct.clone());
        if let Some(hooks) = &mut field.after_state_updated {
            hooks.replace(&previous.1, &hook);
        }
    } else {
        field.add_rule_shortcut(distinct.clone());
        let hooks = &mut field.after_state_updated;
        *hooks = AfterStateUpdated::add(hooks.take(), hook.clone());
    }
    *fix = Some(Box::new((distinct, hook)));
}

/// Unchecks the field `name` in its repeater's other items once it's checked and `condition`
/// holds.
pub(super) async fn uncheck_sibling_items(
    context: &Context,
    name: &str,
    condition: &Prop<bool>,
) -> laravel::Result<()> {
    if context.get(name) == Value::Bool(true) && condition.resolve(context).await? {
        for (path, sibling) in sibling_repeater_item_states(context, name) {
            // The last selection wins when several clicks arrive together.
            if sibling == Value::Bool(true)
                && !context
                    .later_updates
                    .as_ref()
                    .is_some_and(|later| later.contains(&path))
            {
                context.set(&format!("/{path}"), false);
            }
        }
    }

    Ok(())
}
