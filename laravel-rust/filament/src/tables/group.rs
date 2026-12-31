use std::fmt;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::{Builder, Expr};
#[cfg(feature = "database")]
use laravel::model::Model;
use serde::Serialize;
use serde_json::Value;

#[cfg(feature = "database")]
use super::Direction;
use crate::Attribute;
use crate::props::default_label;
#[cfg(feature = "database")]
use crate::resources::Sort;
use crate::resources::{AttributeName, Record, Rule};
use crate::support::date;

/// A record's group. Its identity is the ID and nullable key, not the displayed title.
#[derive(Clone, Debug, Serialize, PartialEq, Eq)]
pub struct RecordGroup {
    /// The grouping chosen for the list.
    pub id: &'static str,
    /// The group's stored or computed value.
    pub key: Option<String>,
    /// Plain text for the heading.
    pub title: String,
    /// Optional text below the heading.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub description: Option<String>,
}

type FromRecord<A> = Arc<dyn Fn(&A, &Record<String>) -> Value + Send + Sync>;
type Description<A> = Arc<dyn Fn(&A, &Record<String>, &str) -> Value + Send + Sync>;
#[cfg(feature = "database")]
type SummaryKey<A> = Arc<dyn Fn(&A) -> Expr + Send + Sync>;

/// One grouping offered by a [`RecordList`](crate::resources::RecordList).
#[expect(
    clippy::struct_excessive_bools,
    reason = "the grouping's display settings are independent"
)]
pub struct Group<A = crate::Context> {
    pub(crate) id: AttributeName,
    column: Option<AttributeName>,
    label: Option<Arc<Rule<A, String>>>,
    pub(crate) collapsible: bool,
    pub(crate) date: bool,
    pub(crate) prefixed: bool,
    key: Option<FromRecord<A>>,
    title: Option<FromRecord<A>>,
    description: Option<Description<A>>,
    #[cfg(feature = "database")]
    pub(crate) order: Option<Arc<Sort<A>>>,
    #[cfg(feature = "database")]
    summary_key: Option<SummaryKey<A>>,
    pub(crate) summaries_in_header: bool,
}

impl<A> Group<A> {
    /// Starts a grouping whose ID also names its field unless `column()` overrides it.
    #[must_use]
    pub fn new(id: impl Into<AttributeName>) -> Self {
        Self {
            id: id.into(),
            column: None,
            label: None,
            collapsible: false,
            date: false,
            prefixed: true,
            key: None,
            title: None,
            description: None,
            #[cfg(feature = "database")]
            order: None,
            #[cfg(feature = "database")]
            summary_key: None,
            summaries_in_header: false,
        }
    }

    /// Changes the public identifier of this grouping.
    #[must_use]
    pub fn id(mut self, id: impl Into<AttributeName>) -> Self {
        self.id = id.into();
        self
    }

    /// The name used to select this grouping.
    #[must_use]
    pub fn identifier(&self) -> &'static str {
        self.id.name
    }

    /// Uses a different readable attribute for the group value.
    #[must_use]
    pub fn column(mut self, column: impl Into<AttributeName>) -> Self {
        self.column = Some(column.into());
        self
    }

    /// Uses the grouping ID as the field name again.
    #[must_use]
    pub fn without_column(mut self) -> Self {
        self.column = None;
        self
    }

    pub(crate) fn field(&self) -> AttributeName {
        self.column.unwrap_or(self.id)
    }

    /// Replaces the generated label for the selector and title prefix.
    #[must_use]
    pub fn label(mut self, label: impl Into<Rule<A, String>>) -> Self {
        self.label = Some(Arc::new(label.into()));
        self
    }

    /// Restores the label inferred from the grouping ID.
    #[must_use]
    pub fn without_label(mut self) -> Self {
        self.label = None;
        self
    }

    pub(crate) fn resolve_label(&self, access: &A) -> String {
        let id = self.identifier();
        self.label.as_ref().map_or_else(
            || default_label(id.rsplit_once('.').map_or(id, |(path, _)| path)),
            |label| (label.0)(access),
        )
    }

    /// Lets users collapse this group's rows.
    #[must_use]
    pub fn collapsible(mut self, condition: bool) -> Self {
        self.collapsible = condition;
        self
    }

    /// Groups timestamps by calendar day.
    #[must_use]
    pub fn date(mut self, condition: bool) -> Self {
        self.date = condition;
        self
    }

    /// Shows the label before each group title by default.
    #[must_use]
    pub fn title_prefixed_with_label(mut self, condition: bool) -> Self {
        self.prefixed = condition;
        self
    }

    /// Computes the group key from a projected record.
    #[must_use]
    pub fn get_key_from_record_using<T: Into<Value>>(
        mut self,
        callback: impl Fn(&A, &Record<String>) -> T + Send + Sync + 'static,
    ) -> Self {
        self.key = Some(Arc::new(move |access, record| {
            callback(access, record).into()
        }));
        self
    }

    /// Restores the stored grouping value as the key.
    #[must_use]
    pub fn without_get_key_from_record_using(mut self) -> Self {
        self.key = None;
        self
    }

    /// Computes the title independently of the group key.
    #[must_use]
    pub fn get_title_from_record_using<T: Into<Value>>(
        mut self,
        callback: impl Fn(&A, &Record<String>) -> T + Send + Sync + 'static,
    ) -> Self {
        self.title = Some(Arc::new(move |access, record| {
            callback(access, record).into()
        }));
        self
    }

    /// Restores the stored value, enum label or date as the title.
    #[must_use]
    pub fn without_get_title_from_record_using(mut self) -> Self {
        self.title = None;
        self
    }

    /// Adds a description based on the record and the resolved title.
    #[must_use]
    pub fn get_description_from_record_using<T: Into<Value>>(
        mut self,
        callback: impl Fn(&A, &Record<String>, &str) -> T + Send + Sync + 'static,
    ) -> Self {
        self.description = Some(Arc::new(move |access, record, title| {
            callback(access, record, title).into()
        }));
        self
    }

    /// Removes the description.
    #[must_use]
    pub fn without_get_description_from_record_using(mut self) -> Self {
        self.description = None;
        self
    }

    /// Orders matching models by group before applying the list's sort.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn order_query_using<M: Model>(
        mut self,
        order: impl Fn(&A, Builder<M>, Direction) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.order = Some(Arc::new(Sort::by_query(order)));
        self
    }

    /// Restores ordering by the grouping field.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_order_query_using(mut self) -> Self {
        self.order = None;
        self
    }

    /// Groups the summary query by the expression this returns, which must produce the same
    /// keys as `get_key_from_record_using()`. It reads the records' columns under the model's
    /// table name. Without it, a group with a custom key has no summaries.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn group_query_using<E: Into<Expr>>(
        mut self,
        key: impl Fn(&A) -> E + Send + Sync + 'static,
    ) -> Self {
        self.summary_key = Some(Arc::new(move |access| key(access).into()));
        self
    }

    /// Shows the group's summaries in its heading, aligned with the columns, instead of in a
    /// row after its last record.
    #[must_use]
    pub fn summaries_in_header(mut self, condition: bool) -> Self {
        self.summaries_in_header = condition;
        self
    }

    /// Whether summaries can find this grouping's keys in the database.
    #[cfg(feature = "database")]
    pub(crate) fn can_summarize(&self) -> bool {
        self.key.is_none() || self.summary_key.is_some()
    }

    #[cfg(feature = "database")]
    pub(crate) fn summary_key_expression(&self, access: &A) -> Option<Expr> {
        self.summary_key.as_ref().map(|key| key(access))
    }

    /// The key of the group whose stored value the summary query returned.
    #[cfg(feature = "database")]
    pub(crate) fn summary_key(&self, value: &Value) -> laravel::Result<Option<String>> {
        let key = text(value)?;
        Ok(if key.trim().is_empty() {
            None
        } else if self.date {
            Some(day(&key, "%Y-%m-%d")?)
        } else {
            Some(key)
        })
    }

    pub(crate) fn describe(
        &self,
        access: &A,
        record: &Record<String>,
        case: Option<&Attribute>,
    ) -> laravel::Result<RecordGroup> {
        let value = record
            .attributes
            .get(self.field().name)
            .unwrap_or(&Value::Null);
        let key = self.key.as_ref().map(|callback| callback(access, record));
        let key = text(key.as_ref().unwrap_or(value))?;
        let key = if key.trim().is_empty() {
            None
        } else if self.date {
            Some(day(&key, "%Y-%m-%d")?)
        } else {
            Some(key)
        };
        let title = if let Some(callback) = &self.title {
            text(&callback(access, record))?
        } else if let Some(option) = case
            .and_then(Attribute::enum_options)
            .and_then(|options| options.iter().find(|option| option.key() == value))
        {
            option.label().into_owned()
        } else {
            let title = text(value)?;
            if self.date && !title.trim().is_empty() {
                day(&title, "%b %-d, %Y")?
            } else {
                title
            }
        };
        let description = self
            .description
            .as_ref()
            .map(|callback| callback(access, record, &title))
            .filter(|value| !value.is_null())
            .as_ref()
            .map(text)
            .transpose()?;
        Ok(RecordGroup {
            id: self.identifier(),
            key,
            title,
            description,
        })
    }
}

impl<A> Clone for Group<A> {
    fn clone(&self) -> Self {
        Self {
            id: self.id,
            column: self.column,
            label: self.label.clone(),
            collapsible: self.collapsible,
            date: self.date,
            prefixed: self.prefixed,
            key: self.key.clone(),
            title: self.title.clone(),
            description: self.description.clone(),
            #[cfg(feature = "database")]
            order: self.order.clone(),
            #[cfg(feature = "database")]
            summary_key: self.summary_key.clone(),
            summaries_in_header: self.summaries_in_header,
        }
    }
}

impl<A> fmt::Debug for Group<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Group")
            .field("id", &self.id)
            .field("column", &self.column)
            .finish_non_exhaustive()
    }
}

impl<A, N: Into<AttributeName>> From<N> for Group<A> {
    fn from(name: N) -> Self {
        Self::new(name)
    }
}

fn text(value: &Value) -> laravel::Result<String> {
    match value {
        Value::Null => Ok(String::new()),
        Value::Bool(value) => Ok(u8::from(*value).to_string()),
        Value::Number(value) => Ok(value.to_string()),
        Value::String(value) => Ok(value.clone()),
        _ => Err(laravel::Error::msg("expected a scalar group value or null")),
    }
}

fn day(value: &str, pattern: &str) -> laravel::Result<String> {
    let value = if value.len() == 10 {
        format!("{value}T00:00:00")
    } else {
        value.to_owned()
    };
    let moment = date::moment(&Value::String(value))
        .ok_or_else(|| laravel::Error::msg("expected a group date"))?;
    date::date(moment, "UTC", Some(pattern), &laravel::lang::locale())
}
