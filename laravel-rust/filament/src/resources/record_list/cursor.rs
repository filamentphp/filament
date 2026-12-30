use laravel::db::{self, Condition, Direction, Driver, Expr, Value};
use laravel::model::Model;
use laravel::numeric::Decimal;
use laravel::str::{Ulid, Uuid};
use laravel::time::{
    Timestamp,
    civil::{Date, DateTime, Time},
};
use laravel_database::db::BuilderInternals;
use serde::{Deserialize, Serialize};
use serde_json::json;

use super::{ListQuery, ListSource, Paginate, Picker, Sort};
use crate::Context;
use crate::resources::{CursorScope, Pagination};

impl<M: Model, A: Sync> Paginate<'_, M, A> {
    async fn resolve_cursor(
        &self,
        prepared: &ListQuery<M, A>,
        mapped: Option<&str>,
    ) -> laravel::Result<(CursorScope, Option<Position<M::Key>>)> {
        let list = &prepared.list;
        let current;
        let context = if let Some(context) = self.context {
            context
        } else {
            current = Context::current();
            &current
        };
        CursorScope::resolve(
            context,
            prepared.mode,
            self.page,
            self.cursor.as_deref(),
            || {
                let source = match &self.source {
                    ListSource::Resource(resource) => {
                        let channel = if self.data.is_some() {
                            "data"
                        } else if self.reads.is_some() {
                            "api"
                        } else {
                            "resource"
                        };
                        json!([channel, resource.slug, self.list])
                    }
                    ListSource::Query { table, tab, .. } => json!([
                        "table",
                        context.request().uri().path(),
                        table.component.resource_reads.as_ref(),
                        tab,
                        context.surface_path.as_ref(),
                        context.component_key.as_deref()
                    ]),
                };
                let sort = list.sort.map(|sort| sort.name);
                let order = match mapped {
                    Some(field) => json!([sort, field]),
                    None => json!(sort),
                };
                json!([
                    source,
                    M::META.name,
                    list.values,
                    list.search.search,
                    list.search.column_searches,
                    order,
                    matches!(list.direction, Direction::Desc),
                    list.size
                ])
            },
        )
        .await
    }

    pub(super) async fn cursor_page(
        &self,
        prepared: &ListQuery<M, A>,
        picker: Option<&Picker>,
    ) -> laravel::Result<(Vec<M>, Pagination)>
    where
        M: Serialize,
    {
        let list = &prepared.list;
        let mapped = list
            .sort
            .and_then(|sort| match list.custom_sort(sort.name) {
                Some(Sort::Fields(fields)) => Some(fields[0].name),
                _ => None,
            });
        let (scope, position) = self.resolve_cursor(prepared, mapped).await?;
        let backwards = position.as_ref().is_some_and(|position| position.backwards);
        let ascending = matches!(list.direction, Direction::Asc) != backwards;
        let direction = if ascending {
            Direction::Asc
        } else {
            Direction::Desc
        };
        let key = M::META.key;
        let sort = list.sort.and_then(|sort| {
            let name = mapped.unwrap_or(sort.name);
            M::META
                .columns
                .iter()
                .find(|field| field.field == name && field.name != key.name())
        });
        let column = sort.map(|field| db::col(format!("{}.{}", M::META.table, field.name)));
        let mut query = prepared.query.clone().unordered();
        if let Some(column) = &column {
            query = query.order_by(column.clone().order(direction));
        }
        let query = query.order_by(key.expr().order(direction));
        let limit = (list.size + 1).min(i64::MAX as u64);
        let read = async |query: db::Builder<M>, limit| match picker {
            Some(picker) => self
                .picker_window(picker, prepared, query, 0, limit, false)
                .await
                .map(|(models, _)| models),
            None => query.limit(limit).get().await,
        };
        let mut models = if let Some(position) = &position {
            let past = if ascending {
                key.expr().gt(position.key.clone())
            } else {
                key.expr().lt(position.key.clone())
            };
            let ranges = if let Some(column) = column {
                let nulls_last = (query.driver()? == Driver::Postgres) == ascending;
                seek_ranges(column, position.value.as_ref(), past, ascending, nulls_last)
            } else {
                vec![past]
            };
            // An OR across the boundary can make SQLite scan all earlier index entries.
            let mut models = Vec::new();
            for range in ranges {
                let remaining = limit - models.len() as u64;
                if remaining == 0 {
                    break;
                }
                models.extend(read(query.clone().filter(range), remaining).await?);
            }
            models
        } else {
            read(query, limit).await?
        };
        let more = models.len() as u64 > list.size;
        if more {
            models.pop();
        }
        if backwards {
            models.reverse();
        }

        let edge = |model: &M, backwards| {
            let value = match sort {
                Some(field) => SortValue::from_column((field.value)(model))?,
                None => None,
            };
            scope.encode(Position {
                key: key.get(model),
                value,
                backwards,
            })
        };
        let previous = models
            .first()
            .filter(|_| if backwards { more } else { position.is_some() })
            .map(|model| edge(model, true))
            .transpose()?;
        let next = models
            .last()
            .filter(|_| backwards || more)
            .map(|model| edge(model, false))
            .transpose()?;
        Ok((models, Pagination::Cursor { previous, next }))
    }
}

#[derive(Serialize, Deserialize)]
struct Position<K> {
    key: K,
    value: Option<SortValue>,
    backwards: bool,
}

// Keep native bindings for dates, identifiers and exact decimals. A sparse response
// need not include the sort field and a model's serialized value need not be SQL text.
#[derive(Serialize, Deserialize)]
enum SortValue {
    Boolean(bool),
    Integer(i64),
    Unsigned(u64),
    Real(f32),
    Double(f64),
    Text(String),
    Binary(Vec<u8>),
    Date(Date),
    Time(Time),
    DateTime(DateTime),
    Timestamp(Timestamp),
    Decimal(Decimal),
    Uuid(Uuid),
    Ulid(Ulid),
}

impl SortValue {
    fn from_column(value: Value<'_>) -> laravel::Result<Option<Self>> {
        Ok(match value {
            Value::Boolean(value) => value.map(Self::Boolean),
            Value::SmallInteger(value) => value.map(|value| Self::Integer(value.into())),
            Value::Integer(value) => value.map(|value| Self::Integer(value.into())),
            Value::BigInteger(value) => value.map(Self::Integer),
            Value::UnsignedInteger(value) => value.map(Self::Unsigned),
            Value::Real(value) => value.map(Self::Real),
            Value::Double(value) => value.map(Self::Double),
            Value::Text(value) => value.map(|value| Self::Text(value.into_owned())),
            Value::Binary(value) => value.map(|value| Self::Binary(value.into_owned())),
            Value::Date(value) => value.map(Self::Date),
            Value::Time(value) => value.map(Self::Time),
            Value::DateTime(value) => value.map(Self::DateTime),
            Value::Timestamp(value) => value.map(Self::Timestamp),
            Value::Decimal(value) => value.map(|value| Self::Decimal(value.into_owned())),
            Value::Uuid(value) => value.map(Self::Uuid),
            Value::Ulid(value) => value.map(Self::Ulid),
            _ => {
                return Err(laravel::Error::msg(
                    "cursor pagination needs a scalar sort column",
                ));
            }
        })
    }

    fn binding(&self) -> Expr {
        match self {
            Self::Boolean(value) => db::expr(value),
            Self::Integer(value) => db::expr(value),
            Self::Unsigned(value) => db::expr(value),
            Self::Real(value) => db::expr(value),
            Self::Double(value) => db::expr(value),
            Self::Text(value) => db::expr(value),
            Self::Binary(value) => db::expr(value),
            Self::Date(value) => db::expr(value),
            Self::Time(value) => db::expr(value),
            Self::DateTime(value) => db::expr(value),
            Self::Timestamp(value) => db::expr(value),
            Self::Decimal(value) => db::expr(value),
            Self::Uuid(value) => db::expr(value),
            Self::Ulid(value) => db::expr(value),
        }
    }
}

fn seek_ranges(
    column: Expr,
    value: Option<&SortValue>,
    past_key: Condition,
    ascending: bool,
    nulls_last: bool,
) -> Vec<Condition> {
    let Some(value) = value else {
        let mut ranges = vec![column.clone().is_null() & past_key];
        if !nulls_last {
            ranges.push(column.is_not_null());
        }
        return ranges;
    };
    let value = value.binding();
    let ties = column.clone().eq(value.clone()) & past_key;
    let past = if ascending {
        column.clone().gt(value)
    } else {
        column.clone().lt(value)
    };
    let mut ranges = vec![ties, past];
    if nulls_last {
        ranges.push(column.is_null());
    }
    ranges
}
