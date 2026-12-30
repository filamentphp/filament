use std::any::TypeId;

use bigdecimal::{BigDecimal, ToPrimitive};
use serde_json::{Number, Value};

use crate::Context;
use crate::infolists::entry::State;
use crate::props::Prop;
use crate::support::format;

#[derive(Clone)]
pub(super) enum Operation {
    Count,
    Sum(Prop<String>),
    Avg(Prop<String>),
    Min(Prop<String>),
    Max(Prop<String>),
}

impl Operation {
    pub(super) fn state(self, relationship: Prop<Value>) -> State {
        if relationship.is_expression() || self.column().is_some_and(Prop::is_expression) {
            return State::Invalid(
                "a relationship summary takes names or closures, not expressions",
            );
        }
        if relationship
            .value()
            .is_some_and(|value| !value.is_string() && !value.is_null())
        {
            return State::Invalid(
                "a relationship summary requires a name or a closure returning rows",
            );
        }
        State::Setting(Prop::from(move |context: Context| {
            let operation = self.clone();
            let relationship = relationship.clone();
            async move { operation.resolve(&context, &relationship).await }
        }))
    }

    fn column(&self) -> Option<&Prop<String>> {
        match self {
            Self::Count => None,
            Self::Sum(column) | Self::Avg(column) | Self::Min(column) | Self::Max(column) => {
                Some(column)
            }
        }
    }

    async fn resolve(
        &self,
        context: &Context,
        relationship: &Prop<Value>,
    ) -> laravel::Result<Value> {
        let source = relationship.resolve(context).await?;
        let subject;
        let rows = if let Value::String(name) = &source {
            if context.subject_type() != Some(TypeId::of::<Value>()) {
                return Ok(Value::Null);
            }
            subject = context.subject::<Value>()?;
            subject
                .as_ref()
                .and_then(|subject| subject.get(name))
                .unwrap_or(&Value::Null)
        } else {
            &source
        };

        match rows {
            Value::Null => Ok(Value::Null),
            Value::Array(rows) => self.summarize(rows.iter(), context).await,
            Value::Object(rows) => self.summarize(rows.values(), context).await,
            _ => Err(laravel::Error::msg(
                "a relationship summary requires a collection of records",
            )),
        }
    }

    async fn summarize<'a>(
        &self,
        rows: impl ExactSizeIterator<Item = &'a Value>,
        context: &Context,
    ) -> laravel::Result<Value> {
        let Some(column) = self.column() else {
            return Ok(rows.len().into());
        };
        let column = column.resolve(context).await?;
        if column.trim().is_empty() {
            return Err(laravel::Error::msg(
                "a relationship summary requires a column name",
            ));
        }

        let mut result: Option<BigDecimal> = None;
        let mut count = 0_u64;
        for row in rows {
            let cell = row.get(&column).ok_or_else(|| {
                laravel::Error::msg(format!("missing relationship summary column `{column}`"))
            })?;
            if cell.is_null() {
                continue;
            }
            let number = format::decimal(cell).ok_or_else(|| {
                laravel::Error::msg(format!(
                    "relationship summary column `{column}` must be numeric or null"
                ))
            })?;
            result = Some(match (self, result) {
                (_, None) => number,
                (Self::Min(_), Some(previous)) => previous.min(number),
                (Self::Max(_), Some(previous)) => previous.max(number),
                (_, Some(previous)) => previous + number,
            });
            count += 1;
        }

        let Some(result) = result else {
            return Ok(Value::Null);
        };
        let (result, exact) = if matches!(self, Self::Avg(_)) {
            let average = &result / count;
            let exact = &average * count == result;
            (average, exact)
        } else {
            (result, true)
        };
        if result.is_integer() {
            if let Some(integer) = result.to_i64() {
                return Ok(integer.into());
            }
            if let Some(integer) = result.to_u64() {
                return Ok(integer.into());
            }
        }
        let number = result
            .to_f64()
            .and_then(Number::from_f64)
            .map(Value::Number)
            .ok_or_else(|| laravel::Error::msg("a relationship summary must be a finite number"))?;
        // Keep exact decimals for further formatting, but don't turn repeating averages into text.
        if exact && format::decimal(&number).as_ref() != Some(&result) {
            return Ok(result.normalized().to_plain_string().into());
        }
        Ok(number)
    }
}
