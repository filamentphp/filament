#[cfg(feature = "database")]
use std::any::TypeId;
use std::str::FromStr;
use std::sync::Arc;

use bigdecimal::BigDecimal;
#[cfg(feature = "database")]
use laravel::db::{self, Condition, Driver, Expr, IntoExpr};
use serde_json::{Map, Value};

use super::operator::Comparison;
use super::{Constraint, IsFilledOperator, Operator, OperatorContext, Related};
use crate::forms::{Select, SelectOption, TextInput};
use crate::resources::AttributeName;
#[cfg(feature = "database")]
use crate::resources::RelatedValues;
use crate::schemas::{Component, Grid};
use crate::tables::summarizers::localized_number;
use crate::{Attributes, Schema};

/// Constructors for constraints with the built-in number operators.
#[derive(Debug)]
pub struct NumberConstraint;

impl NumberConstraint {
    /// Matches numbers, or only whole numbers with `integer(true)`, on a readable field, typed
    /// column, or related value or aggregate column that the table reads.
    #[must_use]
    #[expect(
        clippy::new_ret_no_self,
        reason = "number, date, text and custom constraints share one builder and can be mixed in an array"
    )]
    pub fn new<A>(name: impl Into<AttributeName>) -> Constraint<A> {
        let mut filled = IsFilledOperator::new().cast_to_string(true);
        filled.requires_nullable = true;
        let mut constraint = Constraint::new(name)
            .icon("query-builder::constraints.number")
            .operators([
                IsMinOperator::new(),
                IsMaxOperator::new(),
                IsBetweenOperator::new(),
                NumberEqualsOperator::new(),
                filled,
            ]);
        constraint.number = true;
        constraint
    }

    /// Matches numbers using the attribute's field, label and view decision.
    #[must_use]
    pub fn from_attribute<A>(case: impl Attributes) -> Constraint<A> {
        let case = Arc::new(case.attribute());
        Self::new(case.column_name()).with_case(case)
    }
}

macro_rules! number_operator {
    ($operator:ident, $kind:ident, $name:literal, $translation:literal, $doc:literal) => {
        #[doc = $doc]
        #[derive(Debug)]
        pub struct $operator;

        impl $operator {
            #[doc = concat!("Creates the `", $name, "` number operator and its inverse.")]
            #[must_use]
            #[expect(
                clippy::new_ret_no_self,
                reason = "built-in and custom operators share one builder"
            )]
            pub fn new<A>() -> Operator<A> {
                const TRANSLATION: &str = concat!(
                    "filament-query-builder::query-builder.operators.number.",
                    $translation
                );
                let mut operator = Operator::new($name).label(|_: &A, rule: &OperatorContext| {
                    crate::localization::get(if rule.is_inverse {
                        concat!(
                            "filament-query-builder::query-builder.operators.number.",
                            $translation,
                            ".label.inverse"
                        )
                    } else {
                        concat!(
                            "filament-query-builder::query-builder.operators.number.",
                            $translation,
                            ".label.direct"
                        )
                    })
                });
                operator.translation = Some(TRANSLATION);
                let comparison: Arc<dyn Comparison<A>> = Arc::new(NumberOperator::new(Kind::$kind));
                operator.comparison = Some(comparison);
                operator
            }
        }
    };
}

number_operator!(
    IsMinOperator,
    Min,
    "isMin",
    "is_min",
    "Matches numbers greater than or equal to a number. Inverse rules match smaller numbers."
);
number_operator!(
    IsMaxOperator,
    Max,
    "isMax",
    "is_max",
    "Matches numbers less than or equal to a number. Inverse rules match greater numbers."
);
number_operator!(
    IsBetweenOperator,
    Between,
    "isBetween",
    "is_between",
    "Matches numbers from the first to the second, including both. Inverse rules match numbers outside them."
);
number_operator!(
    NumberEqualsOperator,
    Equals,
    "equals",
    "equals",
    "Matches one number. Inverse rules match every other number."
);

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Kind {
    Min,
    Max,
    Between,
    Equals,
}

/// The aggregates a rule on a path to several related records may compare, with their
/// translation keys.
const AGGREGATES: [(&str, &str); 4] = [
    ("sum", "sum"),
    ("avg", "average"),
    ("max", "max"),
    ("min", "min"),
];

/// A built-in number operator with its constraint's settings. It compares stored values, related
/// values and aggregates with the numbers a rule holds at their full precision.
#[derive(Clone, Debug)]
struct NumberOperator {
    kind: Kind,
    is_integer: bool,
    /// Whether rules may choose an aggregate of several related values.
    aggregates: bool,
}

impl<A> Comparison<A> for NumberOperator {
    fn resolve(
        &self,
        access: &A,
        constraint: &Constraint<A>,
        related: Option<Related>,
    ) -> laravel::Result<Arc<dyn Comparison<A>>> {
        Ok(Arc::new(Self {
            kind: self.kind,
            is_integer: (constraint.integer.0)(access),
            aggregates: related == Some(Related::Values),
        }))
    }

    fn form(&self) -> Schema {
        let mut components: Vec<Component> = match self.kind {
            Kind::Between => vec![
                Grid::new()
                    .schema((self.input("from"), self.input("to")))
                    .into(),
            ],
            Kind::Min | Kind::Max | Kind::Equals => vec![self.input("number").into()],
        };
        if self.aggregates {
            components.push(
                Select::new("aggregate")
                    .label(label("form.aggregate.label"))
                    .options(
                        AGGREGATES
                            .iter()
                            .map(|(value, key)| {
                                SelectOption::new(*value, label(&format!("aggregates.{key}.label")))
                            })
                            .collect::<Vec<_>>(),
                    )
                    .into(),
            );
        }
        components.into()
    }

    fn validate(&self, settings: &Value) -> Option<(&'static str, String)> {
        if self.kind != Kind::Between {
            return None;
        }
        let from = number(settings, "from");
        if from.decimal() <= number(settings, "to").decimal() {
            return None;
        }
        let message = crate::localization::replace(
            "filament-query-builder::validation.number.between",
            &[("from", from.format())],
        );
        Some(("to", message))
    }

    fn summary(&self, settings: &Value) -> Vec<(&'static str, String)> {
        match self.kind {
            Kind::Between => vec![
                ("from", number(settings, "from").format()),
                ("to", number(settings, "to").format()),
            ],
            Kind::Min | Kind::Max | Kind::Equals => {
                vec![("number", number(settings, "number").format())]
            }
        }
    }

    fn summary_attribute(&self, attribute: String, settings: &Value) -> String {
        match aggregate(settings) {
            Some((_, key)) => crate::localization::replace(
                &format!(
                    "filament-query-builder::query-builder.operators.number.aggregates.{key}.summary"
                ),
                &[("attribute", attribute)],
            ),
            None => attribute,
        }
    }

    fn describe(&self, _: &OperatorContext) -> Map<String, Value> {
        Map::new()
    }

    fn compares_related(&self) -> bool {
        true
    }

    #[cfg(feature = "database")]
    fn condition(
        &self,
        column: Expr,
        _: Option<TypeId>,
        rule: &OperatorContext,
        driver: Driver,
    ) -> laravel::Result<Condition> {
        Ok(self.compare(&column, rule, driver))
    }

    #[cfg(feature = "database")]
    fn related_condition(
        &self,
        value: Expr,
        values: Option<&RelatedValues>,
        rule: &OperatorContext,
        driver: Driver,
    ) -> laravel::Result<Condition> {
        let Some(values) = values else {
            return Ok(self.compare(&value, rule, driver));
        };
        match aggregate(rule.settings) {
            Some((function, _)) => {
                let calculate: fn(Expr) -> Expr = match function {
                    "sum" => Expr::sum,
                    "avg" => Expr::avg,
                    "min" => Expr::min,
                    _ => Expr::max,
                };
                Ok(self.compare(&(values.aggregate)(calculate), rule, driver))
            }
            // Without an aggregate, a rule on several related values matches when any of them does.
            None => (values.any)(&|value| Ok(self.compare(&value, rule, driver))),
        }
    }
}

impl NumberOperator {
    fn new(kind: Kind) -> Self {
        Self {
            kind,
            is_integer: false,
            aggregates: false,
        }
    }

    fn input(&self, name: &'static str) -> TextInput {
        let input = TextInput::new(name)
            .label(label(&format!("form.{name}.label")))
            .required(true);
        if self.is_integer {
            input.integer()
        } else {
            input.numeric()
        }
    }

    /// Each comparison with the number in a setting. Inverse rules use the opposite comparisons
    /// and match when any of them does.
    #[cfg(feature = "database")]
    fn compare(&self, value: &Expr, rule: &OperatorContext, driver: Driver) -> Condition {
        let bound = |setting| parameter(&number(rule.settings, setting), driver);
        let value = value.clone();
        match (self.kind, rule.is_inverse) {
            (Kind::Min, false) => value.ge(bound("number")),
            (Kind::Min, true) => value.lt(bound("number")),
            (Kind::Max, false) => value.le(bound("number")),
            (Kind::Max, true) => value.gt(bound("number")),
            (Kind::Equals, false) => value.eq(bound("number")),
            (Kind::Equals, true) => value.ne(bound("number")),
            (Kind::Between, false) => {
                // tenantquery:allow all: Combine the range's comparisons without executing a query.
                db::all([value.clone().ge(bound("from")), value.le(bound("to"))])
            }
            (Kind::Between, true) => {
                db::any([value.clone().lt(bound("from")), value.gt(bound("to"))])
            }
        }
    }
}

/// A validated number: an integer, or decimal text such as `"19.99"`.
enum Number {
    Integer(i64),
    Decimal(String),
}

impl Number {
    fn decimal(&self) -> BigDecimal {
        match self {
            Self::Integer(number) => BigDecimal::from(*number),
            Self::Decimal(text) => BigDecimal::from_str(text).expect("validated decimal text"),
        }
    }

    /// The number in the request's locale, keeping every decimal place the rule holds.
    fn format(&self) -> String {
        let text = match self {
            Self::Integer(number) => number.to_string(),
            Self::Decimal(text) => text.clone(),
        };
        localized_number(&self.decimal()).unwrap_or(text)
    }
}

fn number(settings: &Value, setting: &str) -> Number {
    match &settings[setting] {
        Value::Number(number) if number.is_i64() => {
            Number::Integer(number.as_i64().expect("an integer"))
        }
        Value::String(text) if BigDecimal::from_str(text).is_ok() => Number::Decimal(text.clone()),
        _ => panic!("the number operator needs a validated [{setting}] setting"),
    }
}

/// A placeholder that compares decimal text exactly, instead of as a rounded float or as text.
/// Numbers too large for MySQL's widest decimal compare as floats.
#[cfg(feature = "database")]
fn parameter(number: &Number, driver: Driver) -> Expr {
    let text = match number {
        Number::Integer(number) => return (*number).into_expr(),
        Number::Decimal(text) => text,
    };
    let digits = text.trim_start_matches('-');
    let (whole, fraction) = digits.split_once('.').unwrap_or((digits, ""));
    let value = db::expr(text.clone());
    match driver {
        Driver::Sqlite => db::raw!("cast({value} as real)").into(),
        Driver::Postgres => db::raw!("cast({value} as numeric)").into(),
        Driver::MySql | Driver::MariaDb if whole.len() <= 35 && fraction.len() <= 30 => {
            db::raw!("cast({value} as decimal(65, 30))").into()
        }
        Driver::MySql | Driver::MariaDb => value,
    }
}

/// The rule's aggregate of related records, such as `sum`, with its translation key.
fn aggregate(settings: &Value) -> Option<(&'static str, &'static str)> {
    let aggregate = settings.get("aggregate")?.as_str()?;
    AGGREGATES
        .iter()
        .find(|(value, _)| *value == aggregate)
        .copied()
}

fn label(key: &str) -> String {
    crate::localization::get(&format!(
        "filament-query-builder::query-builder.operators.number.{key}"
    ))
}
