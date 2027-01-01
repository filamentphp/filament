#[cfg(feature = "database")]
use std::any::TypeId;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::{Condition, Driver, Expr};
use serde_json::{Map, Value};

use super::operator::Comparison;
use super::{Constraint, IsFilledOperator, Operator, OperatorContext, Related};
use crate::resources::AttributeName;
use crate::{Attributes, Schema};

/// Constructors for constraints with the built-in boolean operators.
#[derive(Debug)]
pub struct BooleanConstraint;

impl BooleanConstraint {
    /// Matches true and false on a readable field or typed column.
    #[must_use]
    #[expect(
        clippy::new_ret_no_self,
        reason = "boolean, text and custom constraints share one builder and can be mixed in an array"
    )]
    pub fn new<A>(name: impl Into<AttributeName>) -> Constraint<A> {
        // Blank means null only, so false counts as filled even where drivers compare it with ''.
        let mut filled = IsFilledOperator::new().cast_to_string(true);
        filled.requires_nullable = true;
        Constraint::new(name)
            .icon("query-builder::constraints.boolean")
            .operators([IsTrueOperator::new(), filled])
    }

    /// Matches true and false using the attribute's field, label and view decision.
    #[must_use]
    pub fn from_attribute<A>(case: impl Attributes) -> Constraint<A> {
        let case = Arc::new(case.attribute());
        Self::new(case.column_name()).with_case(case)
    }
}

/// Matches stored true values, or stored false values for the inverse. Neither matches null.
#[derive(Debug)]
pub struct IsTrueOperator;

impl IsTrueOperator {
    /// Creates the `isTrue` operator and its inverse.
    #[must_use]
    #[expect(
        clippy::new_ret_no_self,
        reason = "built-in and custom operators share one builder"
    )]
    pub fn new<A>() -> Operator<A> {
        let mut operator = Operator::new("isTrue").label(|_: &A, rule: &OperatorContext| {
            crate::localization::get(if rule.is_inverse {
                "filament-query-builder::query-builder.operators.boolean.is_true.label.inverse"
            } else {
                "filament-query-builder::query-builder.operators.boolean.is_true.label.direct"
            })
        });
        operator.translation =
            Some("filament-query-builder::query-builder.operators.boolean.is_true");
        let comparison: Arc<dyn Comparison<A>> = Arc::new(IsTrue);
        operator.comparison = Some(comparison);
        operator
    }
}

struct IsTrue;

impl<A> Comparison<A> for IsTrue {
    fn resolve(
        &self,
        _: &A,
        _: &Constraint<A>,
        _: Option<Related>,
    ) -> laravel::Result<Arc<dyn Comparison<A>>> {
        Ok(Arc::new(Self))
    }

    // The empty form accepts no settings.
    fn form(&self) -> Schema {
        Schema::default()
    }

    fn validate(&self, _: &Value) -> Option<(&'static str, String)> {
        None
    }

    fn summary(&self, _: &Value) -> Vec<(&'static str, String)> {
        Vec::new()
    }

    fn describe(&self, rule: &OperatorContext) -> Map<String, Value> {
        Map::from_iter([("value".to_owned(), Value::Bool(!rule.is_inverse))])
    }

    #[cfg(feature = "database")]
    fn condition(
        &self,
        column: Expr,
        _: Option<TypeId>,
        rule: &OperatorContext,
        _: Driver,
    ) -> laravel::Result<Condition> {
        Ok(column.eq(!rule.is_inverse))
    }
}
