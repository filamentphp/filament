#[cfg(feature = "database")]
use std::any::{Any, TypeId};
use std::cmp::Ordering;
use std::collections::BTreeMap;
use std::fmt;
use std::future::Future;
use std::str::FromStr;
use std::sync::Arc;

use bigdecimal::BigDecimal;
#[cfg(feature = "database")]
use laravel::db::Builder;
use laravel::hash::Password;
#[cfg(feature = "database")]
use laravel::model::{Column, Model};
use laravel::time::Timestamp;
use laravel::time::civil::Date;
use laravel::time::tz::Offset;
#[cfg(feature = "database")]
use laravel::validation::{DatabaseRules, Exists, Unique};
use laravel::validation::{
    Field as RuleField, InputValue, Message, Rule, RuleError, RuleValue, Rules, ValidationError,
    ValidationRule,
};
use laravel_http::http::identity::Identify;
#[cfg(feature = "database")]
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use super::field::FieldRules;
use super::{CallbackFuture, FieldBase, ResolvedField, get_path, relative};
use crate::Context;
use crate::props::Prop;
use crate::tree::Tree;

type BuildFn = Arc<dyn Fn(Context, Target) -> CallbackFuture<Vec<Rule>> + Send + Sync>;

/// What a date shortcut, such as [`after()`](super::TextInput::after), compares the field's date
/// with: another field, named by its path, a fixed date or timestamp, or a closure that works one
/// out from the [`Context`] each time the form validates, such as for "tomorrow".
///
/// ```no_run
/// use filament::Context;
/// use filament::forms::TextInput;
/// use laravel::time::civil::date;
/// use laravel::time::Timestamp;
///
/// TextInput::new("ends_on").after("starts_on");
/// TextInput::new("starts_on").after_or_equal(date(2027, 1, 1));
/// TextInput::new("sent_at").before(|_context: Context| async move { Ok(Timestamp::now()) });
/// ```
#[derive(Clone)]
pub enum DateComparison {
    /// The field at this path, which resolves as [`Context::get`] reads it.
    Field(String),
    /// A calendar date, which a field's date compares with, or a timestamp's date in UTC.
    Date(Date),
    /// An instant, which a field's timestamp compares with. A calendar date doesn't compare
    /// with it, so it fails.
    Timestamp(Timestamp),
    /// A closure that returns a date or timestamp each time the form validates.
    Using(Arc<dyn Fn(Context) -> CallbackFuture<DateComparison> + Send + Sync>),
}

impl fmt::Debug for DateComparison {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Field(path) => formatter.debug_tuple("Field").field(path).finish(),
            Self::Date(date) => formatter.debug_tuple("Date").field(date).finish(),
            Self::Timestamp(timestamp) => {
                formatter.debug_tuple("Timestamp").field(timestamp).finish()
            }
            Self::Using(_) => formatter.write_str("Using(..)"),
        }
    }
}

impl<F, Fut, T> From<F> for DateComparison
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    T: Into<Self>,
{
    fn from(callback: F) -> Self {
        Self::Using(Arc::new(move |context| {
            let date = callback(context);
            Box::pin(async move { date.await.map(Into::into) })
        }))
    }
}

impl From<&str> for DateComparison {
    fn from(field: &str) -> Self {
        Self::Field(field.to_owned())
    }
}

impl From<String> for DateComparison {
    fn from(field: String) -> Self {
        Self::Field(field)
    }
}

impl From<Date> for DateComparison {
    fn from(date: Date) -> Self {
        Self::Date(date)
    }
}

impl From<Timestamp> for DateComparison {
    fn from(timestamp: Timestamp) -> Self {
        Self::Timestamp(timestamp)
    }
}

/// A callback that changes a database rule's builder, such as to filter its rows.
#[cfg(feature = "database")]
#[doc(hidden)]
pub type ModifyRule<T> = Arc<dyn Fn(Context, T) -> CallbackFuture<T> + Send + Sync>;

/// A callback that changes the query of a scoped database rule, such as to filter its rows.
#[cfg(feature = "database")]
#[doc(hidden)]
pub type ModifyQuery<M> =
    Arc<dyn Fn(Context, Builder<M>) -> CallbackFuture<Builder<M>> + Send + Sync>;

/// What the setters prefixed `unique_`, `exists_`, `scoped_unique_` and `scoped_exists_` set,
/// which the field's database rules read when they're built, whichever order the setters run in.
#[cfg(feature = "database")]
#[doc(hidden)]
#[derive(Clone)]
pub struct DatabaseRuleSettings {
    /// `unique_ignore_record()`, or `None` for `unique_ignores_record_by_default`.
    pub unique_ignore_record: Option<Prop<bool>>,
    pub unique_ignores_record_by_default: Prop<bool>,
    /// The `Prop<Option<M>>` that `unique_ignorable()` sets, for the model `M` of `unique()`.
    pub unique_ignorable: Option<Arc<dyn Any + Send + Sync>>,
    pub unique_modify_rule_using: Option<ModifyRule<Unique>>,
    pub exists_modify_rule_using: Option<ModifyRule<Exists>>,
    /// The `ModifyQuery<M>` that `scoped_unique_modify_query_using()` sets.
    pub scoped_unique_modify_query_using: Option<Arc<dyn Any + Send + Sync>>,
    /// The `ModifyQuery<M>` that `scoped_exists_modify_query_using()` sets.
    pub scoped_exists_modify_query_using: Option<Arc<dyn Any + Send + Sync>>,
}

#[cfg(feature = "database")]
impl fmt::Debug for DatabaseRuleSettings {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("DatabaseRuleSettings")
            .finish_non_exhaustive()
    }
}

#[cfg(feature = "database")]
impl Default for DatabaseRuleSettings {
    fn default() -> Self {
        Self {
            unique_ignore_record: None,
            unique_ignores_record_by_default: Prop::fixed(true),
            unique_ignorable: None,
            unique_modify_rule_using: None,
            exists_modify_rule_using: None,
            scoped_unique_modify_query_using: None,
            scoped_exists_modify_query_using: None,
        }
    }
}

/// The rules one validation shortcut, such as `same()`, adds to a field, built when the form
/// validates, after the paths of the fields they name resolve.
#[doc(hidden)]
#[derive(Clone)]
pub struct RuleShortcut {
    /// The Laravel rule name that keys the field's `validation_messages()` override, or `None`
    /// for rules that word their own messages from them.
    pub(crate) rule: Option<&'static str>,
    /// The paths of the fields the rules name, relative to the field's container as
    /// `Context::get` reads them.
    pub(crate) fields: Vec<String>,
    build: BuildFn,
}

impl RuleShortcut {
    fn new<F, Fut>(rule: impl Into<Option<&'static str>>, fields: Vec<String>, build: F) -> Self
    where
        F: Fn(Context, Target) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<Rule>>> + Send + 'static,
    {
        Self {
            rule: rule.into(),
            fields,
            build: Arc::new(move |context, target| Box::pin(build(context, target))),
        }
    }

    /// Replace just this declaration, even if a later `one_of()` moved its position.
    pub(super) fn replace(&self, field: &mut FieldBase, replacement: Self) {
        for rules in &mut field.rules {
            if let FieldRules::Shortcut(shortcut) = rules
                && Arc::ptr_eq(&shortcut.build, &self.build)
            {
                *shortcut = replacement;
                return;
            }
        }
    }

    /// A shortcut for one fixed rule.
    #[must_use]
    pub fn rule(name: &'static str, rule: Rule) -> Self {
        Self::new(name, Vec::new(), move |_, _| {
            let rule = rule.clone();
            async move { Ok(vec![rule]) }
        })
    }

    pub(super) fn rule_when(
        name: &'static str,
        build: fn() -> Rule,
        condition: Prop<bool>,
    ) -> Self {
        Self::new(name, Vec::new(), move |context, _| {
            let condition = condition.clone();
            async move {
                Ok(if condition.resolve(&context).await? {
                    vec![build()]
                } else {
                    Vec::new()
                })
            }
        })
    }

    /// A `required` shortcut for while `condition` holds, for which a value of only Unicode spaces
    /// is blank too.
    pub(super) fn required_when(condition: Prop<bool>) -> Self {
        Self::new("required", Vec::new(), move |context, target| {
            let condition = condition.clone();
            async move {
                Ok(if condition.resolve(&context).await? {
                    vec![Rule::required(), Rule::custom(NotBlank(target))]
                } else {
                    Vec::new()
                })
            }
        })
    }

    /// A shortcut for a rule naming the field at `path`.
    #[must_use]
    pub fn field(name: &'static str, path: String, build: fn(String) -> Rule) -> Self {
        Self::new(name, vec![path], move |_, mut target| {
            let field = target.fields.swap_remove(0);
            async move { Ok(vec![build(field)]) }
        })
    }

    /// A date shortcut, with the rule `build` for another field, or Filament's own for a fixed
    /// date, which passes when the order of the field's date and it is `expected`.
    #[must_use]
    pub fn date(
        name: &'static str,
        comparison: DateComparison,
        build: fn(String) -> Rule,
        expected: fn(Ordering) -> bool,
    ) -> Self {
        let fixed = match comparison {
            DateComparison::Field(path) => return Self::field(name, path, build),
            DateComparison::Date(date) => FixedDate::Date(date),
            DateComparison::Timestamp(timestamp) => FixedDate::Timestamp(timestamp),
            DateComparison::Using(callback) => {
                return Self::new(name, Vec::new(), move |context, _| {
                    let date = callback(context);
                    async move {
                        let fixed = match date.await? {
                            DateComparison::Date(date) => FixedDate::Date(date),
                            DateComparison::Timestamp(timestamp) => FixedDate::Timestamp(timestamp),
                            DateComparison::Field(_) | DateComparison::Using(_) => {
                                return Err(laravel::Error::msg(
                                    "a date rule's closure must return a date or timestamp",
                                ));
                            }
                        };

                        Ok(vec![Rule::custom(CompareDate {
                            fixed,
                            rule: name,
                            expected,
                        })])
                    }
                });
            }
        };
        let rule = Rule::custom(CompareDate {
            fixed,
            rule: name,
            expected,
        });

        Self::rule(name, rule)
    }

    /// A `distinct` shortcut, which compares the field with the same field in its parent
    /// repeater's other items.
    #[must_use]
    pub fn distinct() -> Self {
        Self::distinct_when(Prop::fixed(true))
    }

    /// A `distinct` shortcut that applies while `condition` holds.
    #[must_use]
    pub fn distinct_when(condition: Prop<bool>) -> Self {
        Self::new(None, Vec::new(), move |context, target| {
            let condition = condition.clone();

            async move {
                Ok(if condition.resolve(&context).await? {
                    vec![Rule::custom(Distinct {
                        context,
                        target,
                        exact: false,
                    })]
                } else {
                    Vec::new()
                })
            }
        })
    }

    /// A `distinct` shortcut that compares exact values, so `1` and `01` differ.
    pub(super) fn distinct_exact() -> Self {
        Self::new(None, Vec::new(), |context, target| async move {
            Ok(vec![Rule::custom(Distinct {
                context,
                target,
                exact: true,
            })])
        })
    }

    /// A shortcut for a rule comparing the field at `path` with `value`.
    #[must_use]
    pub fn field_value(
        name: &'static str,
        path: String,
        value: RuleValue,
        build: fn(String, RuleValue) -> Rule,
    ) -> Self {
        Self::new(name, vec![path], move |_, mut target| {
            let rule = build(target.fields.swap_remove(0), value.clone());
            async move { Ok(vec![rule]) }
        })
    }

    /// A shortcut for a rule naming the fields at `paths`, or none without paths.
    #[must_use]
    pub fn fields(name: &'static str, paths: Vec<String>, build: fn(Vec<String>) -> Rule) -> Self {
        Self::new(name, paths, move |_, target| async move {
            Ok(if target.fields.is_empty() {
                Vec::new()
            } else {
                vec![build(target.fields)]
            })
        })
    }

    /// An `in` shortcut, or a `not_in` one when `negated`, for `values` worked out when the form
    /// validates, or none without values. A list passes when each of its values does.
    #[must_use]
    pub fn choice(values: Prop<Vec<String>>, negated: bool) -> Self {
        let name = if negated { "not_in" } else { "in" };

        Self::new(name, Vec::new(), move |context, _| {
            let values = values.clone();
            async move {
                let values = values.resolve(&context).await?;
                Ok(if values.is_empty() {
                    Vec::new()
                } else {
                    vec![Rule::custom(Choice { values, negated })]
                })
            }
        })
    }

    /// A `regex` shortcut, or a `not_regex` one when `negated`.
    ///
    /// # Panics
    ///
    /// Panics when the pattern doesn't compile.
    #[must_use]
    #[track_caller]
    pub fn regex(pattern: &str, negated: bool) -> Self {
        let (name, rule) = if negated {
            ("not_regex", Rule::not_regex(pattern))
        } else {
            ("regex", Rule::regex(pattern))
        };

        match rule {
            Ok(rule) => Self::rule(name, rule),
            Err(error) => panic!("the {name} pattern `{pattern}` is invalid: {error}"),
        }
    }

    /// A `current_password` shortcut, which checks the password with the form's request, since
    /// the form validates rules without one.
    #[must_use]
    pub fn current_password() -> Self {
        Self::new("current_password", Vec::new(), |context, _| async move {
            Ok(vec![Rule::custom(CurrentPassword(context))])
        })
    }

    /// A `unique` shortcut, which skips the row that the field's `unique_ignorable()` returns, or
    /// the row of the field's subject when it's a `M` and `unique_ignore_record()` holds, then
    /// applies `unique_modify_rule_using()`.
    #[cfg(feature = "database")]
    #[must_use]
    #[track_caller]
    pub fn unique<M, C>(column: Column<M, C>) -> Self
    where
        M: Model + Sync,
        C: DeserializeOwned + Into<laravel::db::Value<'static>>,
    {
        #[expect(
            clippy::disallowed_methods,
            reason = "Laravel checks uniqueness across the table unless the application narrows the rule"
        )]
        let rule = Rule::unique(column);

        Self::new("unique", Vec::new(), move |context, target| {
            let mut rule = rule.clone();
            let settings = target.database;
            async move {
                if let Some(record) = ignored_record::<M>(&context, &settings).await? {
                    rule = rule.filter(M::META.key.ne(M::META.key.get(&record).clone()));
                }

                if let Some(modify) = &settings.unique_modify_rule_using {
                    rule = modify(context, rule).await?;
                }

                Ok(vec![rule.into()])
            }
        })
    }

    /// A `unique` shortcut that queries the model with [`Context::new_query`], so the current
    /// tenant's scope applies. It skips the same record as [`unique()`](Self::unique), then
    /// narrows the query with `scoped_unique_modify_query_using()`.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn scoped_unique<M, C>(column: Column<M, C>) -> Self
    where
        M: Model + Sync,
        C: DeserializeOwned + Into<laravel::db::Value<'static>> + Send + Sync + 'static,
    {
        Self::new("scoped_unique", Vec::new(), move |context, target| {
            let settings = target.database;
            async move {
                let ignored = ignored_record::<M>(&context, &settings)
                    .await?
                    .map(|record| M::META.key.get(&record).clone());
                let modify = modify_query::<M>(
                    settings.scoped_unique_modify_query_using.as_ref(),
                    "scoped_unique",
                )?;

                Ok(vec![Rule::custom(ScopedLookup {
                    context,
                    column,
                    ignored,
                    modify,
                    unique: true,
                })])
            }
        })
    }

    /// An `exists` shortcut, which applies `exists_modify_rule_using()`.
    #[cfg(feature = "database")]
    #[must_use]
    #[track_caller]
    pub fn exists<M, C>(column: Column<M, C>) -> Self
    where
        M: Model,
        C: DeserializeOwned + Into<laravel::db::Value<'static>>,
    {
        #[expect(
            clippy::disallowed_methods,
            reason = "the application sets the scope of Laravel's exists rule with exists_modify_rule_using"
        )]
        let rule = Rule::exists(column);

        Self::new("exists", Vec::new(), move |context, target| {
            let rule = rule.clone();
            let modify = target.database.exists_modify_rule_using;
            async move {
                Ok(vec![
                    match modify {
                        Some(modify) => modify(context, rule).await?,
                        None => rule,
                    }
                    .into(),
                ])
            }
        })
    }

    /// An `exists` shortcut that queries the model with [`Context::new_query`], so the current
    /// tenant's scope applies, then narrows the query with `scoped_exists_modify_query_using()`.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn scoped_exists<M, C>(column: Column<M, C>) -> Self
    where
        M: Model,
        C: DeserializeOwned + Into<laravel::db::Value<'static>> + Send + Sync + 'static,
    {
        Self::new("scoped_exists", Vec::new(), move |context, target| {
            let modify = modify_query::<M>(
                target.database.scoped_exists_modify_query_using.as_ref(),
                "scoped_exists",
            );
            async move {
                Ok(vec![Rule::custom(ScopedLookup {
                    context,
                    column,
                    ignored: None,
                    modify: modify?,
                    unique: false,
                })])
            }
        })
    }

    /// The rules for the field's place in `context`, with `fields` naming the shortcut's fields as
    /// the rules read them, worded by the field's `validation_messages()` in `resolved`.
    pub(super) async fn resolve(
        &self,
        context: Context,
        siblings: &SiblingValues,
        fields: Vec<String>,
        base: &FieldBase,
        resolved: &ResolvedField,
    ) -> laravel::Result<Vec<Rule>> {
        let messages: BTreeMap<String, String> = resolved
            .validation_messages
            .iter()
            .filter(|(_, message)| !message.trim().is_empty())
            .map(|(rule, message)| (rule.clone(), message.clone()))
            .collect();
        // Scoped shortcuts keep their own slot but use the messages of the rule they scope.
        let message = self
            .rule
            .map(|rule| rule.strip_prefix("scoped_").unwrap_or(rule))
            .and_then(|rule| messages.get(rule))
            .cloned();
        let rules = (self.build)(
            context,
            Target {
                fields,
                siblings: siblings.clone(),
                #[cfg(feature = "database")]
                database: base.database_rules.as_deref().cloned().unwrap_or_default(),
                name: base.name.clone(),
                required: resolved.required,
                messages,
            },
        )
        .await?;

        Ok(match message {
            Some(message) => rules
                .into_iter()
                .map(|rule| rule.message(&message))
                .collect(),
            None => rules,
        })
    }
}

impl fmt::Debug for RuleShortcut {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RuleShortcut")
            .field("rule", &self.rule)
            .field("fields", &self.fields)
            .finish_non_exhaustive()
    }
}

/// What a shortcut's rules are built for.
struct Target {
    fields: Vec<String>,
    siblings: SiblingValues,
    #[cfg(feature = "database")]
    database: DatabaseRuleSettings,
    /// The field's name, relative to its container.
    name: String,
    required: bool,
    /// The field's non-blank `validation_messages()`.
    messages: BTreeMap<String, String>,
}

impl Target {
    fn message(&self, rule: &str, default: &str) -> String {
        self.messages
            .get(rule)
            .map_or_else(|| default.to_owned(), Clone::clone)
    }
}

/// A fixed date or timestamp that a date shortcut compares with.
#[derive(Clone, Copy)]
enum FixedDate {
    Date(Date),
    Timestamp(Timestamp),
}

/// Compares a date or timestamp with a fixed one, parsed as laravel-rust's `date` and `datetime`
/// rules accept them.
struct CompareDate {
    fixed: FixedDate,
    rule: &'static str,
    expected: fn(Ordering) -> bool,
}

impl ValidationRule for CompareDate {
    async fn validate(&self, field: &RuleField<'_>) -> Result<(), RuleError> {
        let text = field.value.and_then(InputValue::as_str).unwrap_or_default();
        let date = accepts(Rule::date(), text)
            .await?
            .then(|| text.parse::<Date>().ok())
            .flatten();
        let timestamp = accepts(Rule::datetime(), text)
            .await?
            .then(|| text.parse::<Timestamp>().ok())
            .flatten();
        let order = match (date, timestamp, self.fixed) {
            (Some(date), _, FixedDate::Date(fixed)) => Some(date.cmp(&fixed)),
            (_, Some(timestamp), FixedDate::Date(fixed)) => {
                Some(Offset::UTC.to_datetime(timestamp).date().cmp(&fixed))
            }
            (_, Some(timestamp), FixedDate::Timestamp(fixed)) => Some(timestamp.cmp(&fixed)),
            // A value that isn't a date, or a calendar date against an instant, fails the rule.
            (Some(_), None, FixedDate::Timestamp(_)) | (None, None, _) => None,
        };

        if order.is_some_and(self.expected) {
            return Ok(());
        }

        let fixed = match self.fixed {
            FixedDate::Date(date) => date.to_string(),
            FixedDate::Timestamp(timestamp) => timestamp.to_string(),
        };
        let template = match self.rule {
            "after" => "The :attribute field must be a date after :date.",
            "after_or_equal" => "The :attribute field must be a date after or equal to :date.",
            "before" => "The :attribute field must be a date before :date.",
            _ => "The :attribute field must be a date before or equal to :date.",
        };

        Err(field.reject(Message::new(template).with("date", fixed)))
    }
}

/// Requires one of `values`, or none of them when `negated`, with laravel-rust's own comparison,
/// for a scalar or each value of a list.
struct Choice {
    values: Vec<String>,
    negated: bool,
}

impl ValidationRule for Choice {
    async fn validate(&self, field: &RuleField<'_>) -> Result<(), RuleError> {
        let rule = || {
            if self.negated {
                Rule::not_one_of(self.values.clone())
            } else {
                Rule::one_of(self.values.clone())
            }
        };
        let list = field.value.and_then(InputValue::as_array);
        let values = match list {
            Some(values) => values.iter().map(json).collect(),
            None => vec![field.value.map_or(Value::Null, json)],
        };

        let is_list = list.is_some();

        for value in values {
            // laravel-rust skips a blank value, but a blank list item is a value that `in` must
            // allow, as in Laravel.
            let blank_item = is_list && crate::expression::blank(&value);
            let allowed = if blank_item {
                self.negated || self.values.iter().any(String::is_empty)
            } else {
                passes(rule(), value).await?
            };

            if !allowed {
                return Err(field.reject("The selected :attribute is invalid."));
            }
        }

        Ok(())
    }
}

/// Whether `rule` accepts `text`, so a fixed date compares with the values laravel-rust's own
/// date rules parse.
async fn accepts(rule: Rule, text: &str) -> laravel::Result<bool> {
    passes(rule, Value::String(text.to_owned())).await
}

/// Whether `rule` accepts `value` on its own.
async fn passes(rule: Rule, value: Value) -> laravel::Result<bool> {
    let input = Map::from_iter([("value".to_owned(), value)]);

    match Rules::new().field("value", [rule]).validate(&input).await {
        Ok(()) => Ok(true),
        Err(ValidationError::Invalid(_)) => Ok(false),
        Err(ValidationError::Failed(error)) => Err(error),
    }
}

/// When validating one item, its siblings haven't gone through cleanup and conversion.
#[derive(Clone)]
pub(super) enum SiblingValues {
    Checked(Arc<Map<String, Value>>),
    Unchecked(Arc<Tree>),
}

/// Refuses text of only Unicode spaces, which laravel-rust's `required` rule accepts.
struct NotBlank(Target);

impl ValidationRule for NotBlank {
    fn validate(&self, field: &RuleField<'_>) -> impl Future<Output = Result<(), RuleError>> {
        let is_blank = crate::expression::blank(&field.value.map_or(Value::Null, json));

        std::future::ready(if is_blank {
            Err(field.reject(
                self.0
                    .message("required", "The :attribute field is required."),
            ))
        } else {
            Ok(())
        })
    }
}

/// Requires a value that the same field in the parent repeater's other items doesn't hold.
struct Distinct {
    context: Context,
    target: Target,
    exact: bool,
}

impl ValidationRule for Distinct {
    async fn validate(&self, field: &RuleField<'_>) -> Result<(), RuleError> {
        let value = field.value.map_or(Value::Null, json);

        if crate::expression::blank(&value) {
            return Ok(());
        }

        let context = match &self.target.siblings {
            SiblingValues::Checked(values) => self.context.with_state(Arc::clone(values)),
            SiblingValues::Unchecked(_) => self.context.clone(),
        };
        let mut siblings = Vec::new();
        for (path, mut sibling) in sibling_repeater_item_states(&context, &self.target.name) {
            if let SiblingValues::Unchecked(tree) = &self.target.siblings
                && let Some((index, other)) = tree
                    .fields_at(&path)
                    .filter(|(_, other)| other.item_schema().is_none())
                    .last()
            {
                let at = tree.at(&context.with_state(context.state().snapshot()), index);
                if other.base().has_state_cleanup()
                    && let Value::String(text) = &mut sibling
                {
                    other.base().clean_state(&at, text).await?;
                }
                sibling = other.submitted_state(&at, sibling).await?;
            }
            siblings.push(sibling);
        }

        let failure = match &value {
            value if self.exact => siblings
                .contains(value)
                .then(|| self.target.message("distinct", DUPLICATE_MESSAGE)),
            Value::Bool(selected) => {
                let sibling_selected = siblings.contains(&Value::Bool(true));
                if *selected && sibling_selected {
                    Some(self.target.message(
                        "distinct.only_one_must_be_selected",
                        &crate::localization::get(
                            "filament-forms::validation.distinct.only_one_must_be_selected",
                        ),
                    ))
                } else if !selected
                    && !sibling_selected
                    && !siblings.is_empty()
                    && self.target.required
                {
                    Some(self.target.message(
                        "distinct.must_be_selected",
                        &crate::localization::get(
                            "filament-forms::validation.distinct.must_be_selected",
                        ),
                    ))
                } else {
                    None
                }
            }
            Value::Array(values) => siblings
                .iter()
                .any(|sibling| match sibling {
                    // Lists compare as text, as PHP's `array_intersect()` does.
                    Value::Array(others) => values.iter().any(|value| {
                        scalar_text(value).is_some_and(|value| {
                            others
                                .iter()
                                .any(|other| scalar_text(other).as_ref() == Some(&value))
                        })
                    }),
                    _ => false,
                })
                .then(|| self.target.message("distinct", DUPLICATE_MESSAGE)),
            value => siblings
                .iter()
                .filter(|sibling| !crate::expression::blank(sibling))
                .any(|sibling| loosely_equal(value, sibling))
                .then(|| self.target.message("distinct", DUPLICATE_MESSAGE)),
        };

        match failure {
            Some(message) => Err(field.reject(message)),
            None => Ok(()),
        }
    }
}

/// The field `name`, relative to the context's container, in each other item of its parent
/// repeater: the absolute state path of the field in that item, and its value there.
pub(crate) fn sibling_repeater_item_states(context: &Context, name: &str) -> Vec<(String, Value)> {
    let (Some(repeater), Some(key)) = (
        context.parent_repeater_state_path(),
        context.parent_repeater_item_key(),
    ) else {
        return Vec::new();
    };
    let absolute = relative(context.container_levels(), &[], name);
    let Some(path) = absolute.strip_prefix(&format!("{repeater}.{key}.")) else {
        return Vec::new();
    };

    match get_path(&context.state().snapshot(), repeater) {
        Some(Value::Object(items)) => items
            .iter()
            .filter(|(item, _)| *item != key)
            .filter_map(|(item, values)| {
                let values = values.as_object()?;

                Some((
                    format!("{repeater}.{item}.{path}"),
                    get_path(values, path).cloned().unwrap_or(Value::Null),
                ))
            })
            .collect(),
        _ => Vec::new(),
    }
}

/// A submitted scalar or list as JSON. Objects and files never match another item's value, so
/// they become `null`.
fn json(value: &InputValue) -> Value {
    match value {
        value if let Some(boolean) = value.as_bool() => Value::Bool(boolean),
        value if let Some(number) = value.as_number() => {
            serde_json::to_value(number).unwrap_or(Value::Null)
        }
        value if let Some(text) = value.as_str() => Value::String(text.to_owned()),
        value if let Some(values) = value.as_array() => {
            Value::Array(values.iter().map(json).collect())
        }
        _ => Value::Null,
    }
}

/// A string or number as text, or `None` for anything else.
pub(crate) fn scalar_text(value: &Value) -> Option<String> {
    match value {
        Value::String(text) => Some(text.clone()),
        Value::Number(number) => Some(number.to_string()),
        _ => None,
    }
}

const DUPLICATE_MESSAGE: &str = "The :attribute field has a duplicate value.";

/// Whether two scalars are equal as text, or as numbers when both are numeric, so `1` and `"1.0"`
/// are equal.
fn loosely_equal(left: &Value, right: &Value) -> bool {
    match (scalar_text(left), scalar_text(right)) {
        (Some(left), Some(right)) => {
            match (
                BigDecimal::from_str(left.trim()),
                BigDecimal::from_str(right.trim()),
            ) {
                (Ok(left), Ok(right)) => left == right,
                _ => left == right,
            }
        }
        _ => left == right && !left.is_null(),
    }
}

/// Requires the logged-in user's password, with the request of the form's `Context`.
struct CurrentPassword(Context);

impl ValidationRule for CurrentPassword {
    async fn validate(&self, field: &RuleField<'_>) -> Result<(), RuleError> {
        let matches = match field.value.and_then(InputValue::as_str) {
            Some(password) => {
                laravel::container::resolve::<dyn Identify>()
                    .await?
                    .check_password(self.0.request(), &Password::from(password))
                    .await?
            }
            None => false,
        };

        if matches {
            Ok(())
        } else {
            Err(field.reject("The password is incorrect."))
        }
    }
}

/// The record whose row a `unique` shortcut skips: `unique_ignorable()`'s, or the form's subject
/// while it's a `M` and `unique_ignore_record()` holds.
#[cfg(feature = "database")]
async fn ignored_record<M: Model + Sync>(
    context: &Context,
    settings: &DatabaseRuleSettings,
) -> laravel::Result<Option<M>> {
    if let Some(ignorable) = &settings.unique_ignorable {
        let ignorable = ignorable
            .downcast_ref::<Prop<Option<M>>>()
            .ok_or_else(|| {
                laravel::Error::msg(
                    "unique_ignorable() returns a record of a different model than the unique rule's column",
                )
            })?
            .resolve(context)
            .await?;
        if ignorable.is_some() {
            return Ok(ignorable);
        }
    }

    if settings
        .unique_ignore_record
        .as_ref()
        .unwrap_or(&settings.unique_ignores_record_by_default)
        .resolve(context)
        .await?
        && context.subject_type() == Some(TypeId::of::<M>())
    {
        return Ok(context.subject::<M>()?.map(|record| (*record).clone()));
    }
    Ok(None)
}

/// The query modifier that `{method}_modify_query_using()` set for the model `M`.
#[cfg(feature = "database")]
fn modify_query<M: Model>(
    modify: Option<&Arc<dyn Any + Send + Sync>>,
    method: &str,
) -> laravel::Result<Option<ModifyQuery<M>>> {
    modify
        .map(|modify| {
            modify.downcast_ref::<ModifyQuery<M>>().cloned().ok_or_else(|| {
                laravel::Error::msg(format!(
                    "{method}_modify_query_using() takes a query of a different model than {method}()'s column"
                ))
            })
        })
        .transpose()
}

/// Looks the value up in `column` through the model's tenant-aware query, failing when a row
/// has it for `unique`, or when none has it for `exists`.
#[cfg(feature = "database")]
struct ScopedLookup<M: Model, C> {
    context: Context,
    column: Column<M, C>,
    ignored: Option<M::Key>,
    modify: Option<ModifyQuery<M>>,
    unique: bool,
}

#[cfg(feature = "database")]
impl<M, C> ValidationRule for ScopedLookup<M, C>
where
    M: Model,
    C: DeserializeOwned + Into<laravel::db::Value<'static>> + Send + Sync + 'static,
{
    async fn validate(&self, field: &RuleField<'_>) -> Result<(), RuleError> {
        let value: laravel::db::Value<'static> = match field.value.map(InputValue::deserialize::<C>)
        {
            Some(Ok(value)) => value.into(),
            Some(Err(message)) => return Err(field.reject(message)),
            None if self.unique => return Ok(()),
            None => return Err(field.reject("The selected :attribute is invalid.")),
        };
        let mut query = self
            .context
            .new_query::<M>()?
            .filter(self.column.expr().eq(value));
        if let Some(key) = &self.ignored {
            query = query.filter(M::META.key.ne(key.clone()));
        }
        if let Some(modify) = &self.modify {
            // Intersect keys so a modifier that adds an `or` or replaces the query can't reach
            // rows outside the tenant's scope, the value or the ignored record.
            let keys = modify(self.context.clone(), query.clone())
                .await?
                .unordered();
            query = query.filter(
                M::META
                    .key
                    .expr()
                    .is_in(keys.select_column(M::META.key.expr())),
            );
        }

        match (query.exists().await?, self.unique) {
            (true, true) => Err(field.reject("The :attribute has already been taken.")),
            (false, false) => Err(field.reject("The selected :attribute is invalid.")),
            _ => Ok(()),
        }
    }
}

/// Adds the validation rule shortcuts to the field type `$field`, for
/// [`field_builders!`](crate::field_builders).
#[doc(hidden)]
#[macro_export]
macro_rules! __rule_shortcut_builders {
    (@fixed $field:ty; $($(#[doc = $doc:literal])* $name:ident),* $(,)?) => {
        impl $field {
            $(
                $(#[doc = $doc])*
                #[must_use]
                pub fn $name(mut self) -> Self {
                    $crate::forms::Field::base_mut(&mut self).add_rule_shortcut(
                        $crate::__private::RuleShortcut::rule(
                            stringify!($name),
                            $crate::__private::laravel::validation::Rule::$name(),
                        ),
                    );
                    self
                }
            )*
        }
    };
    (@field $field:ty; $($(#[doc = $doc:literal])* $name:ident),* $(,)?) => {
        impl $field {
            $(
                $(#[doc = $doc])*
                #[must_use]
                pub fn $name(mut self, field: impl Into<String>) -> Self {
                    $crate::forms::Field::base_mut(&mut self).add_rule_shortcut(
                        $crate::__private::RuleShortcut::field(
                            stringify!($name),
                            field.into(),
                            |field| $crate::__private::laravel::validation::Rule::$name(field),
                        ),
                    );
                    self
                }
            )*
        }
    };
    (@field_value $field:ty; $($(#[doc = $doc:literal])* $name:ident),* $(,)?) => {
        impl $field {
            $(
                $(#[doc = $doc])*
                #[must_use]
                pub fn $name(
                    mut self,
                    field: impl Into<String>,
                    value: impl Into<$crate::__private::laravel::validation::RuleValue>,
                ) -> Self {
                    $crate::forms::Field::base_mut(&mut self).add_rule_shortcut(
                        $crate::__private::RuleShortcut::field_value(
                            stringify!($name),
                            field.into(),
                            value.into(),
                            |field, value| $crate::__private::laravel::validation::Rule::$name(field, value),
                        ),
                    );
                    self
                }
            )*
        }
    };
    (@fields $field:ty; $($(#[doc = $doc:literal])* $name:ident),* $(,)?) => {
        impl $field {
            $(
                $(#[doc = $doc])*
                #[must_use]
                pub fn $name(mut self, fields: impl IntoIterator<Item = impl Into<String>>) -> Self {
                    $crate::forms::Field::base_mut(&mut self).add_rule_shortcut(
                        $crate::__private::RuleShortcut::fields(
                            stringify!($name),
                            fields.into_iter().map(Into::into).collect(),
                            $crate::__private::laravel::validation::Rule::$name,
                        ),
                    );
                    self
                }
            )*
        }
    };
    (@dates $field:ty; $($(#[doc = $doc:literal])* $name:ident => $expected:path),* $(,)?) => {
        impl $field {
            $(
                $(#[doc = $doc])*
                #[must_use]
                pub fn $name(mut self, date: impl Into<$crate::forms::DateComparison>) -> Self {
                    $crate::forms::Field::base_mut(&mut self).add_rule_shortcut(
                        $crate::__private::RuleShortcut::date(
                            stringify!($name),
                            date.into(),
                            |field| $crate::__private::laravel::validation::Rule::$name(field),
                            $expected,
                        ),
                    );
                    self
                }
            )*
        }
    };
    (@affixes $field:ty; $($(#[doc = $doc:literal])* $name:ident),* $(,)?) => {
        impl $field {
            $(
                $(#[doc = $doc])*
                #[must_use]
                pub fn $name(mut self, values: impl IntoIterator<Item = impl Into<String>>) -> Self {
                    $crate::forms::Field::base_mut(&mut self).add_rule_shortcut(
                        $crate::__private::RuleShortcut::rule(
                            stringify!($name),
                            $crate::__private::laravel::validation::Rule::$name(values),
                        ),
                    );
                    self
                }
            )*
        }
    };
    ($field:ty) => {
        $crate::__rule_shortcut_builders!(@fixed $field;
            /// Requires Unicode letters and combining marks only, with Laravel's `alpha` rule.
            alpha,
            /// Requires letters, numbers, dashes or underscores only, with Laravel's `alpha_dash` rule.
            alpha_dash,
            /// Requires letters and numbers only, with Laravel's `alpha_num` rule.
            alpha_num,
            /// Requires ASCII characters only, with Laravel's `ascii` rule.
            ascii,
            /// Requires the same value in the sibling field `<name>_confirmation`, with Laravel's
            /// `confirmed` rule.
            confirmed,
            /// Requires a value that isn't empty when the field is submitted, with Laravel's
            /// `filled` rule.
            filled,
            /// Requires a hexadecimal color, such as `#ff0000`, with Laravel's `hex_color` rule.
            hex_color,
            /// Requires an IPv4 or IPv6 address, with Laravel's `ip` rule.
            ip,
            /// Requires an IPv4 address, with Laravel's `ipv4` rule.
            ipv4,
            /// Requires an IPv6 address, with Laravel's `ipv6` rule.
            ipv6,
            /// Requires text that holds valid JSON, with Laravel's `json` rule.
            json,
            /// Requires a MAC address, with Laravel's `mac_address` rule.
            mac_address,
            /// Requires the field to be empty, with Laravel's `prohibited` rule.
            prohibited,
            /// Requires text, with Laravel's `string` rule.
            string,
            /// Requires a ULID, with Laravel's `ulid` rule.
            ulid,
        );
        $crate::__rule_shortcut_builders!(@field $field;
            /// Requires a value different from the field at `field`, with Laravel's `different`
            /// rule. Each shortcut that names a field reads it as
            /// [`Context::get`]($crate::Context::get) does: relative to the field's container,
            /// with `../` going up a level and a leading `/` starting from the form.
            different,
            /// Requires the same value as the field at `field`, with Laravel's `same` rule.
            same,
            /// Requires a value greater than the field at `field`, with Laravel's `gt` rule.
            gt,
            /// Requires a value greater than or equal to the field at `field`, with Laravel's
            /// `gte` rule.
            gte,
            /// Requires a value less than the field at `field`, with Laravel's `lt` rule.
            lt,
            /// Requires a value less than or equal to the field at `field`, with Laravel's `lte`
            /// rule.
            lte,
            /// Requires a value when the field at `field` is accepted, with Laravel's
            /// `required_if_accepted` rule.
            required_if_accepted,
            /// Requires a value when the field at `field` is declined, with Laravel's
            /// `required_if_declined` rule.
            required_if_declined,
        );
        $crate::__rule_shortcut_builders!(@dates $field;
            /// Requires a date after `date`: the field at a path, as [`same()`](Self::same) names
            /// it, or a fixed date or timestamp, with Laravel's `after` rule.
            after => std::cmp::Ordering::is_gt,
            /// Requires a date on or after `date`, as [`after()`](Self::after) takes it, with
            /// Laravel's `after_or_equal` rule.
            after_or_equal => std::cmp::Ordering::is_ge,
            /// Requires a date before `date`, as [`after()`](Self::after) takes it, with
            /// Laravel's `before` rule.
            before => std::cmp::Ordering::is_lt,
            /// Requires a date on or before `date`, as [`after()`](Self::after) takes it, with
            /// Laravel's `before_or_equal` rule.
            before_or_equal => std::cmp::Ordering::is_le,
        );
        $crate::__rule_shortcut_builders!(@field_value $field;
            /// Requires a value when the field at `field` holds `value`, with Laravel's
            /// `required_if` rule.
            required_if,
            /// Requires a value unless the field at `field` holds `value`, with Laravel's
            /// `required_unless` rule.
            required_unless,
            /// Requires the field to be empty when the field at `field` holds `value`, with
            /// Laravel's `prohibited_if` rule.
            prohibited_if,
            /// Requires the field to be empty unless the field at `field` holds `value`, with
            /// Laravel's `prohibited_unless` rule.
            prohibited_unless,
        );
        $crate::__rule_shortcut_builders!(@fields $field;
            /// Requires a value when any of the fields at `fields` is filled, with Laravel's
            /// `required_with` rule.
            required_with,
            /// Requires a value when all the fields at `fields` are filled, with Laravel's
            /// `required_with_all` rule.
            required_with_all,
            /// Requires a value when any of the fields at `fields` is empty, with Laravel's
            /// `required_without` rule.
            required_without,
            /// Requires a value when all the fields at `fields` are empty, with Laravel's
            /// `required_without_all` rule.
            required_without_all,
            /// Requires the fields at `fields` to be empty while this field is filled, with
            /// Laravel's `prohibits` rule.
            prohibits,
        );
        $crate::__rule_shortcut_builders!(@affixes $field;
            /// Requires text starting with one of `values`, with Laravel's `starts_with` rule.
            starts_with,
            /// Requires text ending with one of `values`, with Laravel's `ends_with` rule.
            ends_with,
            /// Rejects text starting with one of `values`, with Laravel's `doesnt_start_with`
            /// rule.
            doesnt_start_with,
            /// Rejects text ending with one of `values`, with Laravel's `doesnt_end_with` rule.
            doesnt_end_with,
        );
        $crate::__database_rule_builders!($field);

        impl $field {
            /// Lets the field be empty, the same as `required(false)`.
            #[must_use]
            pub fn nullable(self) -> Self {
                self.required(false)
            }

            /// Requires a UUID of any version, with Laravel's `uuid` rule.
            #[must_use]
            pub fn uuid(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).add_rule_shortcut(
                    $crate::__private::RuleShortcut::rule(
                        "uuid",
                        $crate::__private::laravel::validation::Rule::uuid(None),
                    ),
                );
                self
            }

            /// Requires one of `values`, with Laravel's `in` rule, which keys its message:
            /// values, or a closure or an [`Expression`]($crate::expression::Expression) that
            /// works them out when the form validates. A list, such as a multiple select's,
            /// needs each of its values to be one of them. No values add no rule. A later call
            /// replaces the values, and the rule runs before the field's other rules.
            #[must_use]
            pub fn one_of(mut self, values: impl Into<$crate::props::Prop<Vec<String>>>) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .set_one_of($crate::__private::RuleShortcut::choice(values.into(), false));
                self
            }

            /// Rejects each of `values`, with Laravel's `not_in` rule, which keys its message,
            /// taking them as [`one_of()`](Self::one_of) does. A list fails when any of its
            /// values is one of them.
            #[must_use]
            pub fn not_one_of(mut self, values: impl Into<$crate::props::Prop<Vec<String>>>) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .add_rule_shortcut($crate::__private::RuleShortcut::choice(values.into(), true));
                self
            }

            /// Requires a value that the same field in its parent repeater's other items doesn't
            /// hold, as [`Context::parent_repeater`]($crate::Context::parent_repeater) finds it,
            /// with Laravel's `distinct` rule. A list fails when it shares a value with another
            /// item's list. A `true` boolean fails `distinct.only_one_must_be_selected` when
            /// another item's is `true`, and a required `false` one fails
            /// `distinct.must_be_selected` when no other item's is. A blank value, or a field
            /// outside a repeater, passes.
            #[must_use]
            pub fn distinct(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .add_rule_shortcut($crate::__private::RuleShortcut::distinct());
                self
            }

            /// Requires a multiple of `divisor`, with Laravel's `multiple_of` rule.
            #[must_use]
            pub fn multiple_of(
                mut self,
                divisor: impl Into<$crate::__private::laravel::validation::Number>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).add_rule_shortcut(
                    $crate::__private::RuleShortcut::rule(
                        "multiple_of",
                        $crate::__private::laravel::validation::Rule::multiple_of(divisor),
                    ),
                );
                self
            }

            /// Requires text matching the [regex](https://docs.rs/regex) `pattern`, such as
            /// `^[A-Z]{3}$`, with Laravel's `regex` rule. The pattern matches anywhere in the
            /// text unless it's anchored. A later call replaces the pattern, and the rule runs
            /// after [`one_of()`](Self::one_of)'s, before the field's other rules.
            ///
            /// # Panics
            ///
            /// Panics when the pattern doesn't compile.
            #[must_use]
            #[track_caller]
            pub fn regex(mut self, pattern: impl AsRef<str>) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .set_regex($crate::__private::RuleShortcut::regex(pattern.as_ref(), false));
                self
            }

            /// Rejects text matching the [regex](https://docs.rs/regex) `pattern`, with
            /// Laravel's `not_regex` rule.
            ///
            /// # Panics
            ///
            /// Panics when the pattern doesn't compile.
            #[must_use]
            #[track_caller]
            pub fn not_regex(mut self, pattern: impl AsRef<str>) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .add_rule_shortcut($crate::__private::RuleShortcut::regex(pattern.as_ref(), true));
                self
            }
        }
    };
}

/// Adds the shortcuts for database rules to the field type `$field`.
#[doc(hidden)]
#[cfg(feature = "database")]
#[macro_export]
macro_rules! __database_rule_builders {
    ($field:ty) => {
        impl $field {
            /// Requires a value that no row of the model's table has in `column`, such as
            /// `User::email`, with Laravel's `unique` rule. While the form's subject is a record
            /// of that model, the rule skips its row, unless
            /// [`unique_ignore_record(false)`](Self::unique_ignore_record). Calling it again
            /// replaces the column.
            #[must_use]
            #[track_caller]
            pub fn unique<M, C>(
                mut self,
                column: $crate::__private::laravel::model::Column<M, C>,
            ) -> Self
            where
                M: $crate::__private::laravel::model::Model + Sync,
                C: $crate::__private::serde::de::DeserializeOwned
                    + Into<$crate::__private::laravel::db::Value<'static>>,
            {
                $crate::forms::Field::base_mut(&mut self)
                    .set_rule_shortcut($crate::__private::RuleShortcut::unique(column));
                self
            }

            /// Sets whether [`unique()`](Self::unique) and
            /// [`scoped_unique()`](Self::scoped_unique) skip the row of the form's subject when
            /// the subject is the column's model, which
            /// [`unique_validation_ignores_record_by_default()`](Self::unique_validation_ignores_record_by_default)
            /// decides until it's set.
            #[must_use]
            pub fn unique_ignore_record(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .database_rules
                    .get_or_insert_default()
                    .unique_ignore_record = Some(condition.into());
                self
            }

            /// Sets the record whose row [`unique()`](Self::unique) and
            /// [`scoped_unique()`](Self::scoped_unique) skip, usually a closure
            /// that finds it from the [`Context`]($crate::Context), instead of the form's
            /// subject. When it returns `None`, [`unique_ignore_record()`](Self::unique_ignore_record)
            /// decides whether the subject's row is skipped. The record's model must be the
            /// column's.
            #[must_use]
            pub fn unique_ignorable<M>(
                mut self,
                ignorable: impl Into<$crate::props::Prop<Option<M>>>,
            ) -> Self
            where
                M: $crate::__private::laravel::model::Model + Sync,
            {
                $crate::forms::Field::base_mut(&mut self)
                    .database_rules
                    .get_or_insert_default()
                    .unique_ignorable = Some(std::sync::Arc::new(ignorable.into()));
                self
            }

            /// Changes the builder of [`unique()`](Self::unique)'s rule with `modify`, which
            /// receives the [`Context`]($crate::Context) and the builder, such as to filter the
            /// rows it checks.
            #[must_use]
            pub fn unique_modify_rule_using<F, Fut>(mut self, modify: F) -> Self
            where
                F: Fn($crate::Context, $crate::__private::laravel::validation::Unique) -> Fut
                    + Send
                    + Sync
                    + 'static,
                Fut: std::future::Future<
                        Output = $crate::__private::laravel::Result<
                            $crate::__private::laravel::validation::Unique,
                        >,
                    > + Send
                    + 'static,
            {
                $crate::forms::Field::base_mut(&mut self)
                    .database_rules
                    .get_or_insert_default()
                    .unique_modify_rule_using = Some(std::sync::Arc::new(move |context, rule| {
                    Box::pin(modify(context, rule))
                }));
                self
            }

            /// Sets whether [`unique()`](Self::unique) and
            /// [`scoped_unique()`](Self::scoped_unique) skip the row of the form's subject when
            /// [`unique_ignore_record()`](Self::unique_ignore_record) isn't set, `true` until
            /// it's set.
            #[must_use]
            pub fn unique_validation_ignores_record_by_default(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .database_rules
                    .get_or_insert_default()
                    .unique_ignores_record_by_default = condition.into();
                self
            }

            /// Requires a value that some row of the model's table has in `column`, such as
            /// `Category::id`, with Laravel's `exists` rule. Calling it again replaces the
            /// column.
            #[must_use]
            #[track_caller]
            pub fn exists<M, C>(
                mut self,
                column: $crate::__private::laravel::model::Column<M, C>,
            ) -> Self
            where
                M: $crate::__private::laravel::model::Model,
                C: $crate::__private::serde::de::DeserializeOwned
                    + Into<$crate::__private::laravel::db::Value<'static>>,
            {
                $crate::forms::Field::base_mut(&mut self)
                    .set_rule_shortcut($crate::__private::RuleShortcut::exists(column));
                self
            }

            /// Changes the builder of [`exists()`](Self::exists)'s rule with `modify`, as
            /// [`unique_modify_rule_using()`](Self::unique_modify_rule_using) changes
            /// `unique()`'s.
            #[must_use]
            pub fn exists_modify_rule_using<F, Fut>(mut self, modify: F) -> Self
            where
                F: Fn($crate::Context, $crate::__private::laravel::validation::Exists) -> Fut
                    + Send
                    + Sync
                    + 'static,
                Fut: std::future::Future<
                        Output = $crate::__private::laravel::Result<
                            $crate::__private::laravel::validation::Exists,
                        >,
                    > + Send
                    + 'static,
            {
                $crate::forms::Field::base_mut(&mut self)
                    .database_rules
                    .get_or_insert_default()
                    .exists_modify_rule_using = Some(std::sync::Arc::new(move |context, rule| {
                    Box::pin(modify(context, rule))
                }));
                self
            }

            /// Requires a value that no record of the model has in `column`, like
            /// [`unique()`](Self::unique), but queries the model with
            /// [`Context::new_query()`]($crate::Context::new_query), so the current tenant's
            /// scope applies. It skips the same record as `unique()`. Calling it again replaces
            /// the column.
            #[must_use]
            pub fn scoped_unique<M, C>(
                mut self,
                column: $crate::__private::laravel::model::Column<M, C>,
            ) -> Self
            where
                M: $crate::__private::laravel::model::Model + Sync,
                C: $crate::__private::serde::de::DeserializeOwned
                    + Into<$crate::__private::laravel::db::Value<'static>>
                    + Send
                    + Sync
                    + 'static,
            {
                $crate::forms::Field::base_mut(&mut self)
                    .set_rule_shortcut($crate::__private::RuleShortcut::scoped_unique(column));
                self
            }

            /// Narrows the query of [`scoped_unique()`](Self::scoped_unique) with `modify`,
            /// which receives the [`Context`]($crate::Context) and the query, such as to
            /// filter the records it checks. The rule only counts records the tenant's scope
            /// already includes, so the query can't be widened.
            #[must_use]
            pub fn scoped_unique_modify_query_using<M, F, Fut>(mut self, modify: F) -> Self
            where
                M: $crate::__private::laravel::model::Model,
                F: Fn($crate::Context, $crate::__private::laravel::db::Builder<M>) -> Fut
                    + Send
                    + Sync
                    + 'static,
                Fut: std::future::Future<
                        Output = $crate::__private::laravel::Result<
                            $crate::__private::laravel::db::Builder<M>,
                        >,
                    > + Send
                    + 'static,
            {
                let modify: $crate::__private::ModifyQuery<M> =
                    std::sync::Arc::new(move |context, query| Box::pin(modify(context, query)));
                $crate::forms::Field::base_mut(&mut self)
                    .database_rules
                    .get_or_insert_default()
                    .scoped_unique_modify_query_using = Some(std::sync::Arc::new(modify));
                self
            }

            /// Requires a value that some record of the model has in `column`, like
            /// [`exists()`](Self::exists), but queries the model with
            /// [`Context::new_query()`]($crate::Context::new_query), so the current tenant's
            /// scope applies. Calling it again replaces the column.
            #[must_use]
            pub fn scoped_exists<M, C>(
                mut self,
                column: $crate::__private::laravel::model::Column<M, C>,
            ) -> Self
            where
                M: $crate::__private::laravel::model::Model,
                C: $crate::__private::serde::de::DeserializeOwned
                    + Into<$crate::__private::laravel::db::Value<'static>>
                    + Send
                    + Sync
                    + 'static,
            {
                $crate::forms::Field::base_mut(&mut self)
                    .set_rule_shortcut($crate::__private::RuleShortcut::scoped_exists(column));
                self
            }

            /// Narrows the query of [`scoped_exists()`](Self::scoped_exists) with `modify`, as
            /// [`scoped_unique_modify_query_using()`](Self::scoped_unique_modify_query_using)
            /// narrows `scoped_unique()`'s.
            #[must_use]
            pub fn scoped_exists_modify_query_using<M, F, Fut>(mut self, modify: F) -> Self
            where
                M: $crate::__private::laravel::model::Model,
                F: Fn($crate::Context, $crate::__private::laravel::db::Builder<M>) -> Fut
                    + Send
                    + Sync
                    + 'static,
                Fut: std::future::Future<
                        Output = $crate::__private::laravel::Result<
                            $crate::__private::laravel::db::Builder<M>,
                        >,
                    > + Send
                    + 'static,
            {
                let modify: $crate::__private::ModifyQuery<M> =
                    std::sync::Arc::new(move |context, query| Box::pin(modify(context, query)));
                $crate::forms::Field::base_mut(&mut self)
                    .database_rules
                    .get_or_insert_default()
                    .scoped_exists_modify_query_using = Some(std::sync::Arc::new(modify));
                self
            }
        }
    };
}

/// Without the database, fields have no database rules.
#[doc(hidden)]
#[cfg(not(feature = "database"))]
#[macro_export]
macro_rules! __database_rule_builders {
    ($field:ty) => {};
}
