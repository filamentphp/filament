//! Conditions that both the server and the browser work out from a form's state, so a setting
//! follows the user's changes without a request.
//!
//! Pass an [`Expr`] to a setter instead of a fixed value or a closure:
//!
//! ```no_run
//! use filament::expr::{case, state, switch, when};
//! use filament::forms::{InputType, TextInput};
//! use filament::schema::Section;
//!
//! Section::new("Company").visible(state("has_company").is_true());
//! TextInput::new("contact")
//!     .label(when(state("contact_by").eq("phone"), "Phone number", "Email address"))
//!     .input_type(switch(state("contact_by"), InputType::Email, [case("phone", InputType::Tel)]));
//! ```
//!
//! The browser applies it as the user types, and the server applies the same rule each time it
//! renders, validates and submits, so the two agree. A condition reads only the form's state and
//! the values written into it: work out what only the server knows, such as the user's
//! permissions, while building the schema, and write it in with [`value`]. What a condition hides
//! is still sent to the browser, which needs it to show it again, so hide what the user mustn't
//! see with a closure instead.

use std::fmt;
use std::marker::PhantomData;

use serde::Serialize;
use serde_json::{Value, json};

use crate::Context;
use crate::forms::relative;

/// A setting that a condition works out from the form's state, as the [module](self) describes.
pub struct Expr<T> {
    pub(crate) node: Node,
    kind: PhantomData<fn() -> T>,
}

impl<T> Expr<T> {
    fn new(node: Node) -> Self {
        Self {
            node,
            kind: PhantomData,
        }
    }
}

/// The opposite of the condition, as `!state("has_company").is_true()`.
impl<T> std::ops::Not for Expr<T> {
    type Output = Expr<bool>;

    fn not(self) -> Expr<bool> {
        Expr::new(Node::Operation("not", vec![self.node]))
    }
}

impl<T> Clone for Expr<T> {
    fn clone(&self) -> Self {
        Self::new(self.node.clone())
    }
}

impl<T> fmt::Debug for Expr<T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(formatter, "{}", self.node.to_json())
    }
}

/// A value that a condition compares: the value at a state path, from [`state`], or a fixed one,
/// from [`value`].
#[derive(Clone, Debug)]
pub struct Operand(Node);

/// The value at the state path `path`, relative to the component's container as
/// [`Context::get`] reads it, such as a sibling's name. Each leading `../` leaves one level, and a
/// leading `/` starts from the form.
#[must_use]
pub fn state(path: impl Into<String>) -> Operand {
    Operand(Node::State(path.into()))
}

/// A fixed value, such as one the server worked out while building the schema.
///
/// # Panics
///
/// Panics when `value` doesn't serialize to JSON.
#[must_use]
pub fn value(value: impl Serialize) -> Operand {
    Operand(literal(value))
}

fn literal(value: impl Serialize) -> Node {
    Node::Value(serde_json::to_value(value).expect("a condition's value serializes to JSON"))
}

/// `value` as JSON, a whole number without a fraction, as the browser and Go write it.
fn number_literal(value: f64) -> Node {
    #[expect(
        clippy::cast_possible_truncation,
        reason = "only whole numbers in range are converted"
    )]
    let whole = value as i64;

    #[expect(
        clippy::cast_precision_loss,
        clippy::float_cmp,
        reason = "the round trip checks the conversion is exact"
    )]
    if value.fract() == 0.0 && whole as f64 == value {
        Node::Value(Value::from(whole))
    } else {
        literal(value)
    }
}

impl Operand {
    fn compare(self, op: &'static str, other: Node) -> Expr<bool> {
        Expr::new(Node::Operation(op, vec![self.0, other]))
    }

    /// Whether the value equals `value`: the same JSON, without converting between types, so
    /// `"1"` doesn't equal `1`.
    #[must_use]
    pub fn eq(self, value: impl Serialize) -> Expr<bool> {
        self.compare("eq", literal(value))
    }

    /// Whether the value equals the one at the state path `path`.
    #[must_use]
    pub fn eq_state(self, path: impl Into<String>) -> Expr<bool> {
        self.compare("eq", Node::State(path.into()))
    }

    /// Whether the value equals one of `values`, or, for a list, such as a multiple select's,
    /// whether it holds one of them.
    #[must_use]
    pub fn one_of<V: Serialize>(self, values: impl IntoIterator<Item = V>) -> Expr<bool> {
        self.compare("in", literal(values.into_iter().collect::<Vec<_>>()))
    }

    /// Whether the value is a number greater than `value`, or text written as one, such as a text
    /// input's `"12.5"`. Anything else is never greater or less.
    #[must_use]
    pub fn gt(self, value: f64) -> Expr<bool> {
        self.compare("gt", number_literal(value))
    }

    /// Whether the value is a number less than `value`, as [`Operand::gt`] reads it.
    #[must_use]
    pub fn lt(self, value: f64) -> Expr<bool> {
        self.compare("lt", number_literal(value))
    }

    /// Whether the value isn't blank: `null`, text of only whitespace, or an empty list or object,
    /// as a required field needs.
    #[must_use]
    pub fn filled(self) -> Expr<bool> {
        Expr::new(Node::Operation("filled", vec![self.0]))
    }

    /// Whether the value is blank, the opposite of [`Operand::filled`].
    #[must_use]
    pub fn blank(self) -> Expr<bool> {
        !self.filled()
    }

    /// Whether the value is `true`, such as a checked checkbox's.
    #[must_use]
    pub fn is_true(self) -> Expr<bool> {
        self.eq(true)
    }
}

/// Whether every condition holds.
#[must_use]
pub fn all(conditions: impl IntoIterator<Item = Expr<bool>>) -> Expr<bool> {
    Expr::new(Node::Operation(
        "all",
        conditions.into_iter().map(|condition| condition.node).collect(),
    ))
}

/// Whether at least one condition holds.
#[must_use]
pub fn any(conditions: impl IntoIterator<Item = Expr<bool>>) -> Expr<bool> {
    Expr::new(Node::Operation(
        "any",
        conditions.into_iter().map(|condition| condition.node).collect(),
    ))
}

/// `then` while `condition` holds, and `otherwise` when it doesn't, such as a label that follows
/// a checkbox.
#[must_use]
pub fn when<T: Serialize>(condition: Expr<bool>, then: T, otherwise: T) -> Expr<T> {
    Expr::new(Node::Operation(
        "if",
        vec![condition.node, literal(then), literal(otherwise)],
    ))
}

/// One case of a [`switch`], made with [`case`].
#[derive(Debug)]
pub struct Case<T> {
    when: Value,
    then: Node,
    kind: PhantomData<fn() -> T>,
}

/// `then` while the subject of its [`switch`] equals `when`, as [`Operand::eq`] compares them.
#[must_use]
pub fn case<T: Serialize>(when: impl Serialize, then: T) -> Case<T> {
    let Node::Value(when) = literal(when) else {
        unreachable!("a literal is a value")
    };

    Case {
        when,
        then: literal(then),
        kind: PhantomData,
    }
}

/// The value of the first case whose value `subject` equals, or `otherwise`, such as an input
/// type for each contact method:
///
/// ```no_run
/// # use filament::expr::{case, state, switch};
/// # use filament::forms::InputType;
/// switch(state("contact_by"), InputType::Email, [case("phone", InputType::Tel)]);
/// ```
#[must_use]
pub fn switch<T: Serialize>(subject: Operand, otherwise: T, cases: impl IntoIterator<Item = Case<T>>) -> Expr<T> {
    Expr::new(Node::Switch {
        subject: Box::new(subject.0),
        cases: cases.into_iter().map(|case| (case.when, case.then)).collect(),
        otherwise: Box::new(literal(otherwise)),
    })
}

/// One operation of a condition.
#[derive(Clone, Debug)]
pub(crate) enum Node {
    State(String),
    Value(Value),
    Operation(&'static str, Vec<Node>),
    Switch {
        subject: Box<Node>,
        cases: Vec<(Value, Node)>,
        otherwise: Box<Node>,
    },
}

impl Node {
    /// The operation as the browser receives it, as `Expression` in `ui/core/contract.ts` types
    /// it.
    pub(crate) fn to_json(&self) -> Value {
        match self {
            Self::State(path) => json!({ "state": path }),
            Self::Value(value) => json!({ "value": value }),
            Self::Operation(op @ ("filled" | "not"), args) => json!({ *op: args[0].to_json() }),
            Self::Operation(op, args) => json!({ *op: args.iter().map(Self::to_json).collect::<Vec<_>>() }),
            Self::Switch {
                subject,
                cases,
                otherwise,
            } => json!({
                "switch": subject.to_json(),
                "cases": cases.iter().map(|(when, then)| json!([when, then.to_json()])).collect::<Vec<_>>(),
                "otherwise": otherwise.to_json(),
            }),
        }
    }

    /// A copy whose state paths are absolute in the form, for a component in the container with
    /// the state path levels `container`, so the browser reads them without knowing where the
    /// component is.
    pub(crate) fn absolute(&self, container: &[String]) -> Self {
        match self {
            Self::State(path) => Self::State(relative(container, &[], path)),
            Self::Value(value) => Self::Value(value.clone()),
            Self::Operation(op, args) => Self::Operation(op, args.iter().map(|arg| arg.absolute(container)).collect()),
            Self::Switch {
                subject,
                cases,
                otherwise,
            } => Self::Switch {
                subject: Box::new(subject.absolute(container)),
                cases: cases.clone(),
                otherwise: otherwise.clone(),
            },
        }
    }

    /// The condition's value for the form's state in `context`, reading state paths relative to
    /// its container.
    pub(crate) fn evaluate(&self, context: &Context) -> Value {
        match self {
            Self::State(path) => context.browser_value(path),
            Self::Value(value) => value.clone(),
            Self::Operation("eq", args) => Value::Bool(same(&args[0].evaluate(context), &args[1].evaluate(context))),
            Self::Operation("in", args) => {
                let value = args[0].evaluate(context);
                let options = args[1].evaluate(context);
                let held = match &value {
                    Value::Array(items) => items.as_slice(),
                    value => std::slice::from_ref(value),
                };
                let options = options.as_array().map_or(&[][..], Vec::as_slice);

                Value::Bool(held.iter().any(|item| options.iter().any(|option| same(item, option))))
            }
            Self::Operation(op @ ("gt" | "lt"), args) => {
                let (left, right) = (number(&args[0].evaluate(context)), number(&args[1].evaluate(context)));

                Value::Bool(match (left, right) {
                    (Some(left), Some(right)) if *op == "gt" => left > right,
                    (Some(left), Some(right)) => left < right,
                    _ => false,
                })
            }
            Self::Operation("filled", args) => Value::Bool(!blank(&args[0].evaluate(context))),
            Self::Operation("not", args) => Value::Bool(args[0].evaluate(context) != Value::Bool(true)),
            Self::Operation("all", args) => {
                Value::Bool(args.iter().all(|arg| arg.evaluate(context) == Value::Bool(true)))
            }
            Self::Operation("any", args) => {
                Value::Bool(args.iter().any(|arg| arg.evaluate(context) == Value::Bool(true)))
            }
            Self::Operation("if", args) => {
                if args[0].evaluate(context) == Value::Bool(true) {
                    args[1].evaluate(context)
                } else {
                    args[2].evaluate(context)
                }
            }
            Self::Operation(op, _) => unreachable!("the condition `{op}` is built only by this module"),
            Self::Switch {
                subject,
                cases,
                otherwise,
            } => {
                let subject = subject.evaluate(context);

                cases
                    .iter()
                    .find(|(when, _)| same(&subject, when))
                    .map_or_else(|| otherwise.evaluate(context), |(_, then)| then.evaluate(context))
            }
        }
    }
}

/// Whether two JSON values are equal, comparing numbers by value, so `1` equals `1.0`.
fn same(left: &Value, right: &Value) -> bool {
    match (left, right) {
        (Value::Number(left), Value::Number(right)) => left.as_f64() == right.as_f64(),
        (Value::Array(left), Value::Array(right)) => {
            left.len() == right.len() && left.iter().zip(right).all(|(left, right)| same(left, right))
        }
        (Value::Object(left), Value::Object(right)) => {
            left.len() == right.len()
                && left
                    .iter()
                    .all(|(key, value)| right.get(key).is_some_and(|other| same(value, other)))
        }
        _ => left == right,
    }
}

/// The value of a JSON number, or of text written as a decimal number such as `"-12.5"`, which is
/// how a text input holds one. Both are 64-bit floats, as in the browser.
fn number(value: &Value) -> Option<f64> {
    match value {
        Value::Number(number) => number.as_f64(),
        Value::String(text) if decimal(text) => text.parse().ok(),
        _ => None,
    }
}

/// Whether `text` matches `^-?[0-9]+(\.[0-9]+)?$`.
fn decimal(text: &str) -> bool {
    let digits = text.strip_prefix('-').unwrap_or(text);
    let (whole, fraction) = digits
        .split_once('.')
        .map_or((digits, None), |(whole, fraction)| (whole, Some(fraction)));
    let all_digits = |part: &str| !part.is_empty() && part.bytes().all(|byte| byte.is_ascii_digit());

    all_digits(whole) && fraction.is_none_or(all_digits)
}

/// Whether a JSON value is blank: `null`, text of only whitespace, or an empty list or object,
/// which a required field rejects and `filled()` is false for.
pub(crate) fn blank(value: &Value) -> bool {
    match value {
        Value::Null => true,
        Value::String(text) => text.trim().is_empty(),
        Value::Array(items) => items.is_empty(),
        Value::Object(items) => items.is_empty(),
        Value::Bool(_) | Value::Number(_) => false,
    }
}
