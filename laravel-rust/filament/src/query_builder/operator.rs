#[cfg(feature = "database")]
use std::any::{Any, TypeId};
use std::fmt;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::{Builder, Condition, Driver, Expr};
#[cfg(feature = "database")]
use laravel::model::Model;
use laravel::str::Str;
#[cfg(feature = "database")]
use laravel_database::db::{BuilderInternals, ExprInternals};
use serde_json::{Map, Value};

use super::{Constraint, Related};
use crate::forms::{Form, TextInput};
use crate::props::{Prop, default_label};
use crate::resources::Rule;
#[cfg(feature = "database")]
use crate::resources::{RelatedValues, matches_keys};
use crate::schemas::ComponentSchema;
#[cfg(feature = "database")]
use crate::tables::PaginationMode;
use crate::{Context, Schema};

/// One use of an operator. Labels receive empty settings before the user enters a value.
#[derive(Debug)]
pub struct OperatorContext<'a> {
    /// The name used to select the constraint.
    pub constraint: &'static str,
    /// The authorized Rust field name, which may differ from `constraint`.
    pub attribute: &'static str,
    /// The operator name without the `.inverse` suffix.
    pub operator: &'static str,
    /// Whether the user chose the inverse comparison.
    pub is_inverse: bool,
    /// The validated input of this rule alone.
    pub settings: &'a Value,
}

type TextCallback<A> = dyn Fn(&A, &OperatorContext) -> String + Send + Sync;

/// A label or summary, fixed or computed from the caller and rule.
pub struct OperatorText<A>(Box<TextCallback<A>>);

impl<A> fmt::Debug for OperatorText<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("OperatorText")
            .finish_non_exhaustive()
    }
}

impl<A> From<&str> for OperatorText<A> {
    fn from(label: &str) -> Self {
        label.to_owned().into()
    }
}

impl<A> From<String> for OperatorText<A> {
    fn from(label: String) -> Self {
        Self(Box::new(move |_, _| label.clone()))
    }
}

impl<A, F: Fn(&A, &OperatorContext) -> String + Send + Sync + 'static> From<F> for OperatorText<A> {
    fn from(build: F) -> Self {
        Self(Box::new(build))
    }
}

#[cfg(feature = "database")]
type Query<A> = Arc<dyn Fn(&A, Expr, &OperatorContext) -> Condition + Send + Sync>;
#[cfg(feature = "database")]
type BaseQuery<A> = Arc<
    dyn Fn(&A, &dyn Any, PaginationMode, &OperatorContext) -> laravel::Result<Condition>
        + Send
        + Sync,
>;

/// A built-in operator's settings form, validation, summary and condition. Data sources other
/// than models receive its description instead of its condition.
pub(super) trait Comparison<A>: Send + Sync {
    /// The comparison with the constraint's settings for this caller, on a related value when
    /// the target is one.
    fn resolve(
        &self,
        access: &A,
        constraint: &Constraint<A>,
        related: Option<Related>,
    ) -> laravel::Result<Arc<dyn Comparison<A>>>;

    /// The settings form.
    fn form(&self) -> Schema;

    /// The validated setting that the comparison can't use, with the reason.
    fn validate(&self, settings: &Value) -> Option<(&'static str, String)>;

    /// The replacements of the default summary besides `attribute`.
    fn summary(&self, settings: &Value) -> Vec<(&'static str, String)>;

    /// The attribute in the default summary, such as an aggregate of it.
    fn summary_attribute(&self, attribute: String, _settings: &Value) -> String {
        attribute
    }

    /// What data sources other than models receive beside the rule's settings.
    fn describe(&self, rule: &OperatorContext) -> Map<String, Value>;

    /// Whether the comparison applies to related values and aggregates the table reads.
    fn compares_related(&self) -> bool {
        false
    }

    /// The condition on the qualified column, whose attribute holds `value_type` when known.
    #[cfg(feature = "database")]
    fn condition(
        &self,
        column: Expr,
        value_type: Option<TypeId>,
        rule: &OperatorContext,
        driver: Driver,
    ) -> laravel::Result<Condition>;

    /// The condition on a related value's scalar subquery, or on the values of a path to several
    /// related records.
    #[cfg(feature = "database")]
    fn related_condition(
        &self,
        _value: Expr,
        _values: Option<&RelatedValues>,
        _rule: &OperatorContext,
        _driver: Driver,
    ) -> laravel::Result<Condition> {
        Err(laravel::Error::msg(
            "this comparison can't compare related values",
        ))
    }
}

/// A comparison and its inverse, with optional settings collected by a form.
pub struct Operator<A = Context> {
    name: &'static str,
    label: Arc<OperatorText<A>>,
    summary: Option<Arc<OperatorText<A>>>,
    hidden: Arc<Rule<A, bool>>,
    visible: Arc<Rule<A, bool>>,
    pub(super) requires_nullable: bool,
    form: Option<Arc<Prop<Schema>>>,
    text_pattern: Option<(&'static str, &'static str)>,
    pub(super) translation: Option<&'static str>,
    pub(super) comparison: Option<Arc<dyn Comparison<A>>>,
    cast_to_string: Option<Arc<Rule<A, bool>>>,
    #[cfg(feature = "database")]
    query: Option<Query<A>>,
    #[cfg(feature = "database")]
    base_query: Option<BaseQuery<A>>,
}

impl<A> Operator<A> {
    /// Creates an operator whose label comes from its name.
    ///
    /// # Panics
    /// Panics for a blank name or one ending in the reserved `.inverse` suffix.
    #[must_use]
    pub fn new(name: &'static str) -> Self {
        assert!(
            !name.trim().is_empty() && !name.ends_with(".inverse"),
            "invalid query builder operator name"
        );
        Self {
            name,
            label: Arc::new(default_label(name).into()),
            summary: None,
            hidden: Arc::new(false.into()),
            visible: Arc::new(true.into()),
            requires_nullable: false,
            form: None,
            text_pattern: None,
            translation: None,
            comparison: None,
            cast_to_string: None,
            #[cfg(feature = "database")]
            query: None,
            #[cfg(feature = "database")]
            base_query: None,
        }
    }

    /// The operator's name without `.inverse`.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.name
    }

    /// Sets the option label for each direction.
    #[must_use]
    pub fn label(mut self, label: impl Into<OperatorText<A>>) -> Self {
        self.label = Arc::new(label.into());
        self.translation = None;
        self
    }

    /// Sets the indicator text for one validated rule.
    #[must_use]
    pub fn summary(mut self, summary: impl Into<OperatorText<A>>) -> Self {
        self.summary = Some(Arc::new(summary.into()));
        self
    }

    /// Restores the operator's default summary.
    #[must_use]
    pub fn without_summary(mut self) -> Self {
        self.summary = None;
        self
    }

    /// Removes both directions from the picker and accepted input. Takes precedence over `visible()`.
    #[must_use]
    pub fn hidden(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.hidden = Arc::new(condition.into());
        self
    }

    /// Offers both directions when the condition holds.
    #[must_use]
    pub fn visible(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.visible = Arc::new(condition.into());
        self
    }

    /// Collects and validates settings using the same direct-submit fields as a filter form.
    #[must_use]
    pub fn form<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.form = Some(Arc::new(schema.into().0));
        self
    }

    /// Removes the settings form.
    #[must_use]
    pub fn without_form(mut self) -> Self {
        self.form = None;
        self
    }

    /// Compares a non-text column as text for blank and filled tests.
    /// Has no effect on other operators.
    #[must_use]
    pub fn cast_to_string(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        if let Some(cast) = &mut self.cast_to_string {
            *cast = Arc::new(condition.into());
        }
        self
    }

    /// Builds a condition on the constraint's qualified column.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn query(
        mut self,
        build: impl Fn(&A, Expr, &OperatorContext) -> Condition + Send + Sync + 'static,
    ) -> Self {
        self.query = Some(Arc::new(build));
        self
    }

    /// Restores a built-in operator's comparison.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_query(mut self) -> Self {
        self.query = None;
        self
    }

    /// Matches keys from a scoped model query in this branch instead of calling `query()`.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn base_query<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &OperatorContext) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.base_query = Some(Arc::new(move |access, scope, mode, rule| {
            let scope = scope.downcast_ref::<Builder<M>>().ok_or_else(|| {
                laravel::Error::msg("operator query belongs to a different model")
            })?;
            let matching = modify(access, scope.clone(), rule);
            matches_keys(matching, mode, None)
        }));
        self
    }

    /// Restores the column comparison.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_base_query(mut self) -> Self {
        self.base_query = None;
        self
    }

    /// Whether a rule can compare a related value or aggregate with this operator.
    pub(crate) fn compares_related(&self) -> bool {
        #[cfg(feature = "database")]
        if self.base_query.is_some() {
            return true;
        }
        #[cfg(feature = "database")]
        if self.query.is_some() {
            return false;
        }
        self.comparison
            .as_ref()
            .is_some_and(|comparison| comparison.compares_related())
    }

    pub(crate) fn is_visible(&self, access: &A, constraint: &Constraint<A>) -> bool {
        !(self.hidden.0)(access)
            && (self.visible.0)(access)
            && (!self.requires_nullable || (constraint.nullable.0)(access))
    }

    pub(crate) fn resolve_label(&self, access: &A, rule: &OperatorContext) -> String {
        (self.label.0)(access, rule)
    }

    pub(crate) fn resolve_summary(
        &self,
        access: &A,
        rule: &OperatorContext,
        constraint: &Constraint<A>,
        label: &str,
    ) -> String {
        if let Some(summary) = &self.summary {
            return (summary.0)(access, rule);
        }
        let attribute_label = constraint
            .attribute_label
            .as_ref()
            .map(|label| (label.0)(access, rule));
        let mut label = attribute_label.as_deref().unwrap_or(label).to_owned();
        if let Some(comparison) = &self.comparison {
            label = comparison.summary_attribute(label, rule.settings);
        }
        if let Some(translation) = self.translation {
            let mut replacements = vec![("attribute", label)];
            if let Some(comparison) = &self.comparison {
                replacements.extend(comparison.summary(rule.settings));
            } else {
                replacements.push((
                    "text",
                    rule.settings["text"]
                        .as_str()
                        .unwrap_or_default()
                        .to_owned(),
                ));
            }
            return crate::localization::replace(
                &format!(
                    "{translation}.summary.{}",
                    if rule.is_inverse { "inverse" } else { "direct" }
                ),
                &replacements,
            );
        }
        let comparison = self.resolve_label(access, rule).lower_first();
        if let Some(values) = &self.comparison {
            let values = values.summary(rule.settings);
            let values: Vec<_> = values.iter().map(|(_, value)| value.as_str()).collect();
            return format!("{label} {comparison} {}", values.join(" "));
        }
        if self.text_pattern.is_some()
            && let Some(text) = rule.settings["text"].as_str()
        {
            return format!("{label} {comparison} {text}");
        }
        format!("{label} {comparison}")
    }

    pub(crate) async fn resolve_form(&self, context: &Context) -> laravel::Result<Option<Form>> {
        let schema = match (&self.form, &self.comparison) {
            (Some(schema), _) => schema.resolve(context).await?,
            (None, Some(comparison)) => comparison.form(),
            (None, None) => return Ok(None),
        };
        Ok(Some(
            Form::new("settings").submit_directly(true).schema(schema),
        ))
    }

    /// The setting that the validated form accepted but the operator can't use, with its message.
    pub(crate) fn settings_error(&self, settings: &Value) -> Option<(&'static str, String)> {
        if let Some(comparison) = &self.comparison {
            return comparison.validate(settings);
        }
        let (prefix, suffix) = self.text_pattern?;
        let text = settings["text"].as_str().unwrap_or_default();
        let message = if text.is_empty() {
            "filament-query-builder::validation.text.required"
        } else if text.contains('\0') {
            "filament-query-builder::validation.text.null_bytes"
        } else {
            // SQLite limits LIKE patterns to 50,000 bytes. Count the escapes added by `like_text()`.
            let escapes = text
                .bytes()
                .filter(|byte| matches!(byte, b'\\' | b'%' | b'_'))
                .count();
            if prefix.len() + text.len() + escapes + suffix.len() <= 50_000 {
                return None;
            }
            "filament-query-builder::validation.text.pattern_too_long"
        };
        Some(("text", crate::localization::get(message)))
    }

    /// What data sources other than models receive about the rule beside its settings.
    pub(crate) fn describe(&self, rule: &OperatorContext) -> Map<String, Value> {
        match &self.comparison {
            Some(comparison) => comparison.describe(rule),
            None => Map::new(),
        }
    }

    #[cfg(feature = "database")]
    pub(crate) fn condition<M: Model>(
        &self,
        access: &A,
        scope: &Builder<M>,
        mode: PaginationMode,
        column: Expr,
        value_type: Option<TypeId>,
        rule: &OperatorContext,
    ) -> laravel::Result<Condition> {
        if let Some(build) = &self.base_query {
            return build(access, scope, mode, rule);
        }
        if let Some(build) = &self.query {
            return Ok(build(access, column, rule));
        }
        if let Some((prefix, suffix)) = self.text_pattern {
            let text = rule.settings["text"]
                .as_str()
                .ok_or_else(|| laravel::Error::msg("a text comparison needs a text setting"))?;
            let matches = column.like_text(prefix, text, suffix);
            return Ok(if rule.is_inverse { !matches } else { matches });
        }
        if let Some(comparison) = &self.comparison {
            return comparison.condition(column, value_type, rule, scope.driver()?);
        }
        let Some(cast) = &self.cast_to_string else {
            return Err(laravel::Error::msg("an operator on a model needs a query"));
        };
        // LIKE uses the driver's text conversion, avoiding a numeric comparison of zero with ''.
        let empty = if (cast.0)(access) || scope.driver()? == Driver::Postgres {
            column.clone().like("")
        } else {
            column.clone().eq("")
        };
        let blank = column.is_null() | empty;
        Ok(if rule.is_inverse { blank } else { !blank })
    }

    /// The condition on a related value or aggregate, for an operator that
    /// [`compares_related()`](Self::compares_related).
    #[cfg(feature = "database")]
    pub(crate) fn related_condition<M: Model>(
        &self,
        access: &A,
        scope: &Builder<M>,
        mode: PaginationMode,
        value: Expr,
        values: Option<&RelatedValues>,
        rule: &OperatorContext,
    ) -> laravel::Result<Condition> {
        if let Some(build) = &self.base_query {
            return build(access, scope, mode, rule);
        }
        let comparison = self
            .comparison
            .as_ref()
            .filter(|comparison| comparison.compares_related())
            .ok_or_else(|| laravel::Error::msg("this operator can't compare related values"))?;
        comparison.related_condition(value, values, rule, scope.driver()?)
    }
}

impl<A> Clone for Operator<A> {
    fn clone(&self) -> Self {
        Self {
            name: self.name,
            label: self.label.clone(),
            summary: self.summary.clone(),
            translation: self.translation,
            comparison: self.comparison.clone(),
            hidden: self.hidden.clone(),
            visible: self.visible.clone(),
            requires_nullable: self.requires_nullable,
            form: self.form.clone(),
            text_pattern: self.text_pattern,
            cast_to_string: self.cast_to_string.clone(),
            #[cfg(feature = "database")]
            query: self.query.clone(),
            #[cfg(feature = "database")]
            base_query: self.base_query.clone(),
        }
    }
}

impl<A> fmt::Debug for Operator<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Operator")
            .field("name", &self.name)
            .finish_non_exhaustive()
    }
}

macro_rules! text_operator {
    ($operator:ident, $name:literal, $label:literal, $inverse:literal, $translation:literal, $prefix:literal, $suffix:literal) => {
        #[doc = concat!("The `", $name, "` text comparison.")]
        #[derive(Debug)]
        pub struct $operator;

        impl $operator {
            #[doc = concat!("Offers “", $label, "” and “", $inverse, "”.")]
            #[must_use]
            #[expect(
                clippy::new_ret_no_self,
                reason = "built-in and custom operators share one builder"
            )]
            pub fn new<A>() -> Operator<A> {
                let mut operator = Operator::new($name)
                    .label(|_: &A, rule: &OperatorContext| {
                        crate::localization::get(if rule.is_inverse {
                            concat!(
                                "filament-query-builder::query-builder.operators.text.",
                                $translation,
                                ".label.inverse"
                            )
                        } else {
                            concat!(
                                "filament-query-builder::query-builder.operators.text.",
                                $translation,
                                ".label.direct"
                            )
                        })
                    })
                    .form([TextInput::new("text")
                        .label(Prop::translated(
                            "filament-query-builder::query-builder.operators.text.form.text.label",
                        ))
                        .required(true)
                        .trim(true)]);
                operator.text_pattern = Some(($prefix, $suffix));
                operator.translation = Some(concat!(
                    "filament-query-builder::query-builder.operators.text.",
                    $translation
                ));
                operator
            }
        }
    };
}

text_operator!(
    ContainsOperator,
    "contains",
    "Contains",
    "Does not contain",
    "contains",
    "%",
    "%"
);
text_operator!(
    StartsWithOperator,
    "startsWith",
    "Starts with",
    "Does not start with",
    "starts_with",
    "",
    "%"
);
text_operator!(
    EndsWithOperator,
    "endsWith",
    "Ends with",
    "Does not end with",
    "ends_with",
    "%",
    ""
);
text_operator!(
    EqualsOperator,
    "equals",
    "Equals",
    "Does not equal",
    "equals",
    "",
    ""
);

/// The blank and filled comparison.
#[derive(Debug)]
pub struct IsFilledOperator;

impl IsFilledOperator {
    /// Matches values other than null and the empty string, or the inverse.
    #[must_use]
    #[expect(
        clippy::new_ret_no_self,
        reason = "built-in and custom operators share one builder"
    )]
    pub fn new<A>() -> Operator<A> {
        let mut operator = Operator::new("isFilled").label(|_: &A, rule: &OperatorContext| {
            if rule.is_inverse {
                crate::localization::get(
                    "filament-query-builder::query-builder.operators.is_filled.label.inverse",
                )
            } else {
                crate::localization::get(
                    "filament-query-builder::query-builder.operators.is_filled.label.direct",
                )
            }
        });
        operator.translation = Some("filament-query-builder::query-builder.operators.is_filled");
        operator.cast_to_string = Some(Arc::new(false.into()));
        operator
    }
}
