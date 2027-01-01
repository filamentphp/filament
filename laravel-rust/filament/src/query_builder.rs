//! Constraints and operators for [`QueryBuilder`](crate::resources::filters::QueryBuilder).

mod boolean;
mod date;
mod number;
mod operator;

use std::sync::Arc;

use crate::props::{Prop, default_label};
use crate::resources::{AttributeName, IntoDefaultSort as IntoAttribute, Rule};
use crate::{Attribute, Attributes, Context};
pub use boolean::{BooleanConstraint, IsTrueOperator};
pub use date::{
    DateConstraint, IsAfterOperator, IsBeforeOperator, IsDateOperator, IsMonthOperator,
    IsYearOperator,
};
pub use number::{
    IsBetweenOperator, IsMaxOperator, IsMinOperator, NumberConstraint, NumberEqualsOperator,
};
pub use operator::{
    ContainsOperator, EndsWithOperator, EqualsOperator, IsFilledOperator, Operator,
    OperatorContext, OperatorText, StartsWithOperator,
};

/// A named target and the operations a user may perform on it.
#[derive(Debug)]
pub struct Constraint<A = Context> {
    pub(crate) name: AttributeName,
    pub(crate) group: Option<&'static str>,
    pub(crate) label: Prop<String>,
    pub(crate) icon: Prop<Option<String>>,
    attribute_label: Option<OperatorText<A>>,
    pub(crate) operators: Vec<Operator<A>>,
    attribute: Option<Rule<A, Option<AttributeName>>>,
    case: Option<Arc<Attribute>>,
    nullable: Rule<A, bool>,
    integer: Rule<A, bool>,
    time: Rule<A, bool>,
    timezone: Rule<A, String>,
    /// Whether it is a number constraint, the only kind that compares related values.
    pub(crate) number: bool,
}

impl<A> Constraint<A> {
    /// Starts a custom constraint with no operators. A typed column supplies its Rust field name.
    ///
    /// # Panics
    /// Panics for an empty name.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        let name = name.into();
        assert!(!name.name.trim().is_empty(), "a constraint needs a name");
        Self {
            name,
            group: None,
            label: default_label(name.name).into(),
            icon: Prop::fixed(None),
            attribute_label: None,
            operators: Vec::new(),
            attribute: None,
            case: None,
            nullable: false.into(),
            integer: false.into(),
            time: false.into(),
            timezone: "UTC".into(),
            number: false,
        }
    }

    /// Uses the attribute's field, label and view decision.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let case = Arc::new(case.attribute());
        Self::new(case.column_name()).with_case(case)
    }

    pub(crate) fn with_case(mut self, case: Arc<Attribute>) -> Self {
        if let Some(label) = &case.label {
            self.label = label.clone();
        }
        self.case = Some(case);
        self
    }

    /// The attribute definition this constraint was built from, even after remapping the target.
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.case.as_deref()
    }

    /// Identifies the constraint in a rule.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.name.name
    }

    /// Places the constraint under a heading in the picker.
    #[must_use]
    pub fn group(mut self, label: &'static str) -> Self {
        self.group = Some(label);
        self
    }

    /// Replaces the picker label and default attribute label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.label = label.into();
        self
    }

    /// Shows an icon beside the picker label.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.icon = icon.into().optional();
        self
    }

    /// Removes the constraint's default icon.
    #[must_use]
    pub fn without_icon(mut self) -> Self {
        self.icon = Prop::fixed(None);
        self
    }

    /// Replaces the attribute label for each rule's summary without changing the picker.
    #[must_use]
    pub fn attribute_label(mut self, label: impl Into<OperatorText<A>>) -> Self {
        self.attribute_label = Some(label.into());
        self
    }

    /// Uses the constraint's picker label in summaries again.
    #[must_use]
    pub fn without_attribute_label(mut self) -> Self {
        self.attribute_label = None;
        self
    }

    /// Maps the constraint to a field name, typed column or callback returning one.
    #[must_use]
    pub fn attribute<Kind>(mut self, attribute: impl IntoAttribute<A, Kind>) -> Self {
        self.attribute = Some(attribute.into_default_sort());
        self
    }

    /// Uses the constraint's own name again.
    #[must_use]
    pub fn without_attribute(mut self) -> Self {
        self.attribute = None;
        self
    }

    pub(crate) fn target(&self, access: &A) -> AttributeName {
        self.attribute
            .as_ref()
            .and_then(|rule| (rule.0)(access))
            .unwrap_or(self.name)
    }

    /// Enables the built-in constraints' blank and filled comparisons.
    #[must_use]
    pub fn nullable(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.nullable = condition.into();
        self
    }

    /// Accepts only whole numbers. Only affects the number operators.
    #[must_use]
    pub fn integer(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.integer = condition.into();
        self
    }

    /// Compares dates and times instead of calendar dates. Only affects the date operators.
    #[must_use]
    pub fn time(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.time = condition.into();
        self
    }

    /// Picks times, counts rolling windows and, with [`time()`](Self::time), starts days in this
    /// IANA time zone instead of UTC. Only affects the date operators.
    #[must_use]
    pub fn timezone(mut self, timezone: impl Into<Rule<A, String>>) -> Self {
        self.timezone = timezone.into();
        self
    }

    /// The operator with this caller's settings for the constraint, on a related value when the
    /// target is one.
    pub(crate) fn resolve_operator(
        &self,
        access: &A,
        operator: &Operator<A>,
        related: Option<Related>,
    ) -> laravel::Result<Operator<A>> {
        let mut operator = operator.clone();
        if let Some(comparison) = operator.comparison.take() {
            operator.comparison = Some(comparison.resolve(access, self, related)?);
        }
        Ok(operator)
    }

    /// Replaces all operators, including those supplied by the constraint.
    #[must_use]
    pub fn operators(mut self, operators: impl IntoIterator<Item = Operator<A>>) -> Self {
        self.operators.clear();
        self.push_operators(operators)
    }

    /// Appends operators, replacing existing definitions by name in place.
    #[must_use]
    pub fn push_operators(mut self, operators: impl IntoIterator<Item = Operator<A>>) -> Self {
        for operator in operators {
            if let Some(current) = self
                .operators
                .iter_mut()
                .find(|item| item.name() == operator.name())
            {
                *current = operator;
            } else {
                self.operators.push(operator);
            }
        }
        self
    }

    /// Moves each operator to the start, replacing any earlier definition of the same name.
    #[must_use]
    pub fn unshift_operators(mut self, operators: impl IntoIterator<Item = Operator<A>>) -> Self {
        for operator in operators {
            self.operators.retain(|item| item.name() != operator.name());
            self.operators.insert(0, operator);
        }
        self
    }
}

/// How a constraint's target reads other records through the table's authorized subqueries.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
#[cfg_attr(
    not(feature = "database"),
    expect(dead_code, reason = "only model tables read related values")
)]
pub(crate) enum Related {
    /// One value per record: a to-one path, or a count or other aggregate column.
    Value,
    /// A path to several related records, which rules can also aggregate.
    Values,
}

/// Constructors for constraints with the built-in text operators.
#[derive(Debug)]
pub struct TextConstraint;

impl TextConstraint {
    /// Matches literal text on a readable field or typed column.
    #[must_use]
    #[expect(
        clippy::new_ret_no_self,
        reason = "text and custom constraints share one builder and can be mixed in an array"
    )]
    pub fn new<A>(name: impl Into<AttributeName>) -> Constraint<A> {
        let mut filled = IsFilledOperator::new();
        filled.requires_nullable = true;
        Constraint::new(name)
            .icon("query-builder::constraints.text")
            .operators([
                ContainsOperator::new(),
                StartsWithOperator::new(),
                EndsWithOperator::new(),
                EqualsOperator::new(),
                filled,
            ])
    }

    /// Matches text using the attribute's field, label and view decision.
    #[must_use]
    pub fn from_attribute<A>(case: impl Attributes) -> Constraint<A> {
        let case = Arc::new(case.attribute());
        Self::new(case.column_name()).with_case(case)
    }
}
