//! Expressions that both the server and the browser work out from a form's state, so a setting
//! follows the user's changes without a request.
//!
//! Pass an [`Expr`] to a setter instead of a fixed value or a closure:
//!
//! ```no_run
//! use filament_laravel::expr::{case, state, switch, when};
//! use filament_laravel::forms::{InputType, TextInput};
//! use filament_laravel::schema::Section;
//!
//! Section::new("Company").visible(state("has_company").is_true());
//! TextInput::new("contact")
//!     .label(when(state("contact_by").eq("phone"), "Phone number", "Email address"))
//!     .input_type(switch(state("contact_by"), InputType::Email, [case("phone", InputType::Tel)]));
//! ```
//!
//! The browser applies it as the user types, and the server applies the same rule each time it
//! renders, validates and submits, so the two agree. An expression reads only the form's state and
//! the values written into it: work out what only the server knows, such as the user's
//! permissions, while building the schema, and write it in with [`value`]. What an expression hides
//! is still sent to the browser, which needs it to show it again, so hide what the user mustn't
//! see with a closure instead.

use std::fmt;
use std::marker::PhantomData;

use serde::Serialize;
use serde_json::{Value, json};

use crate::Context;
use crate::forms::relative;

/// A setting that an expression works out from the form's state, as the [module](self) describes.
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

/// The opposite of the expression, as `!state("has_company").is_true()`.
impl<T> std::ops::Not for Expr<T> {
    type Output = Expr<bool>;

    fn not(self) -> Expr<bool> {
        Expr::new(Node::Not(Box::new(self.node)))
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

/// A value that an expression compares: the value at a state path, from [`state`], or a fixed one,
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
    Node::Value(serde_json::to_value(value).expect("an expression's value serializes to JSON"))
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
    fn compare(self, operation: fn(Box<Node>, Box<Node>) -> Node, other: Node) -> Expr<bool> {
        Expr::new(operation(Box::new(self.0), Box::new(other)))
    }

    /// Whether the value equals `value`: the same JSON, without converting between types, so
    /// `"1"` doesn't equal `1`.
    #[must_use]
    pub fn eq(self, value: impl Serialize) -> Expr<bool> {
        self.compare(Node::Eq, literal(value))
    }

    /// Whether the value equals the one at the state path `path`.
    #[must_use]
    pub fn eq_state(self, path: impl Into<String>) -> Expr<bool> {
        self.compare(Node::Eq, Node::State(path.into()))
    }

    /// Whether the value equals one of `values`, or, for a list, such as a multiple select's,
    /// whether it holds one of them.
    #[must_use]
    pub fn one_of<V: Serialize>(self, values: impl IntoIterator<Item = V>) -> Expr<bool> {
        self.compare(Node::In, literal(values.into_iter().collect::<Vec<_>>()))
    }

    /// Whether the value is a number greater than `value`, or text written as one, such as a text
    /// input's `"12.5"`. Anything else is never greater or less.
    #[must_use]
    pub fn gt(self, value: f64) -> Expr<bool> {
        self.compare(Node::Gt, number_literal(value))
    }

    /// Whether the value is a number less than `value`, as [`Operand::gt`] reads it.
    #[must_use]
    pub fn lt(self, value: f64) -> Expr<bool> {
        self.compare(Node::Lt, number_literal(value))
    }

    /// Whether the value isn't blank: `null`, text of only whitespace, or an empty list or object,
    /// as a required field needs.
    #[must_use]
    pub fn filled(self) -> Expr<bool> {
        Expr::new(Node::Filled(Box::new(self.0)))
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

/// Whether every expression holds.
#[must_use]
pub fn all(expressions: impl IntoIterator<Item = Expr<bool>>) -> Expr<bool> {
    Expr::new(Node::All(
        expressions.into_iter().map(|expression| expression.node).collect(),
    ))
}

/// Whether at least one expression holds.
#[must_use]
pub fn any(expressions: impl IntoIterator<Item = Expr<bool>>) -> Expr<bool> {
    Expr::new(Node::Any(
        expressions.into_iter().map(|expression| expression.node).collect(),
    ))
}

/// `then` while `test` holds, and `otherwise` when it doesn't, such as a label that follows a
/// checkbox.
#[must_use]
pub fn when<T: Serialize>(test: Expr<bool>, then: T, otherwise: T) -> Expr<T> {
    Expr::new(Node::If(
        Box::new(test.node),
        Box::new(literal(then)),
        Box::new(literal(otherwise)),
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
/// # use filament_laravel::expr::{case, state, switch};
/// # use filament_laravel::forms::InputType;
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

/// One operation of an expression.
#[derive(Clone, Debug)]
pub(crate) enum Node {
    State(String),
    Value(Value),
    Eq(Box<Node>, Box<Node>),
    In(Box<Node>, Box<Node>),
    Gt(Box<Node>, Box<Node>),
    Lt(Box<Node>, Box<Node>),
    Filled(Box<Node>),
    Not(Box<Node>),
    All(Vec<Node>),
    Any(Vec<Node>),
    If(Box<Node>, Box<Node>, Box<Node>),
    Switch {
        subject: Box<Node>,
        cases: Vec<(Value, Node)>,
        otherwise: Box<Node>,
    },
}

impl Node {
    /// `node`, or `fallback` when its value is blank, as [`Operand::filled`] reads it.
    pub(crate) fn or_if_blank(node: Self, fallback: Value) -> Self {
        Self::If(
            Box::new(Self::Filled(Box::new(node.clone()))),
            Box::new(node),
            Box::new(Self::Value(fallback)),
        )
    }

    /// The expression as the browser receives it, as `Expression` in `ui/core/contract.ts`
    /// types it.
    pub(crate) fn to_json(&self) -> Value {
        let list = |nodes: &[&Self]| nodes.iter().map(|node| node.to_json()).collect::<Vec<_>>();

        match self {
            Self::State(path) => json!({ "state": path }),
            Self::Value(value) => json!({ "value": value }),
            Self::Eq(left, right) => json!({ "eq": list(&[left, right]) }),
            Self::In(left, right) => json!({ "in": list(&[left, right]) }),
            Self::Gt(left, right) => json!({ "gt": list(&[left, right]) }),
            Self::Lt(left, right) => json!({ "lt": list(&[left, right]) }),
            Self::Filled(node) => json!({ "filled": node.to_json() }),
            Self::Not(node) => json!({ "not": node.to_json() }),
            Self::All(nodes) => json!({ "all": nodes.iter().map(Self::to_json).collect::<Vec<_>>() }),
            Self::Any(nodes) => json!({ "any": nodes.iter().map(Self::to_json).collect::<Vec<_>>() }),
            Self::If(test, then, otherwise) => json!({ "if": list(&[test, then, otherwise]) }),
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
        let absolute = |node: &Self| Box::new(node.absolute(container));

        match self {
            Self::State(path) => Self::State(relative(container, &[], path)),
            Self::Value(value) => Self::Value(value.clone()),
            Self::Eq(left, right) => Self::Eq(absolute(left), absolute(right)),
            Self::In(left, right) => Self::In(absolute(left), absolute(right)),
            Self::Gt(left, right) => Self::Gt(absolute(left), absolute(right)),
            Self::Lt(left, right) => Self::Lt(absolute(left), absolute(right)),
            Self::Filled(node) => Self::Filled(absolute(node)),
            Self::Not(node) => Self::Not(absolute(node)),
            Self::All(nodes) => Self::All(nodes.iter().map(|node| node.absolute(container)).collect()),
            Self::Any(nodes) => Self::Any(nodes.iter().map(|node| node.absolute(container)).collect()),
            Self::If(test, then, otherwise) => Self::If(absolute(test), absolute(then), absolute(otherwise)),
            Self::Switch {
                subject,
                cases,
                otherwise,
            } => Self::Switch {
                subject: absolute(subject),
                cases: cases.clone(),
                otherwise: otherwise.clone(),
            },
        }
    }

    /// The expression's value for the form's state in `context`, reading state paths relative to
    /// its container.
    pub(crate) fn evaluate(&self, context: &Context) -> Value {
        let holds = |node: &Self| node.evaluate(context) == Value::Bool(true);
        let numbers = |left: &Self, right: &Self| number(&left.evaluate(context)).zip(number(&right.evaluate(context)));

        match self {
            Self::State(path) => context.browser_value(path),
            Self::Value(value) => value.clone(),
            Self::Eq(left, right) => Value::Bool(same(&left.evaluate(context), &right.evaluate(context))),
            Self::In(value, options) => {
                let value = value.evaluate(context);
                let options = options.evaluate(context);
                let held = match &value {
                    Value::Array(items) => items.as_slice(),
                    value => std::slice::from_ref(value),
                };
                let options = options.as_array().map_or(&[][..], Vec::as_slice);

                Value::Bool(held.iter().any(|item| options.iter().any(|option| same(item, option))))
            }
            Self::Gt(left, right) => Value::Bool(numbers(left, right).is_some_and(|(left, right)| left > right)),
            Self::Lt(left, right) => Value::Bool(numbers(left, right).is_some_and(|(left, right)| left < right)),
            Self::Filled(node) => Value::Bool(!blank(&node.evaluate(context))),
            Self::Not(node) => Value::Bool(!holds(node)),
            Self::All(nodes) => Value::Bool(nodes.iter().all(holds)),
            Self::Any(nodes) => Value::Bool(nodes.iter().any(holds)),
            Self::If(test, then, otherwise) => {
                if holds(test) {
                    then.evaluate(context)
                } else {
                    otherwise.evaluate(context)
                }
            }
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
