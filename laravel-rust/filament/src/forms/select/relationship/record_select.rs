use std::collections::HashSet;
use std::panic::Location;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::db::{self, Builder, Condition, FromRow, Row, col, expr};
use laravel::model::{AnyRelation, Inverse, ManyToMany, Model, Relation};
use laravel::stream::TryStreamExt;
use laravel::validation::InvalidInput;
use laravel_database::db::{BuilderInternals, ConditionInternals, Operator, Test};
use laravel_database::model;
use serde_json::Value;

use super::{
    Association, Authorize, Label, MAX_LABELS, Modify, PivotKeys, Request, Select, SelectOption,
    SelectOptionLabel, Settings, column, selected_keys,
};
use crate::actions::ActionFailed;
use crate::props::Prop;
use crate::resources::{AttributeName, attribute_value};
use crate::{Context, HtmlString, localization};

#[derive(Clone)]
pub(super) struct Change {
    linking: bool,
    invalid: &'static str,
    duplicates: Prop<bool>,
    columns: Option<Prop<Vec<AttributeName<String>>>>,
}

#[derive(Clone)]
pub(crate) struct RecordSelect<M: Model, N: Model> {
    pub(crate) field: Select,
    native: &'static dyn AnyRelation<M, N>,
}

impl<M: Model, N: Model> RecordSelect<M, N> {
    pub(crate) fn new(
        mut field: Select,
        relation: impl Relation<M, Related = N>,
        title: Prop<AttributeName<String>>,
        linking: bool,
        pivot: bool,
        duplicates: Prop<bool>,
        columns: Option<Prop<Vec<AttributeName<String>>>>,
    ) -> Self {
        let native = relation.__relation();
        assert!(
            M::META.connection == N::META.connection,
            "relationship actions require the parent connection"
        );
        if pivot {
            assert!(
                native
                    .join_table()
                    .is_some_and(|table| table.morph.is_none()),
                "expected a belongs_to_many relationship"
            );
        } else {
            assert!(
                !native.holds_one()
                    && native.join_table().is_none()
                    && !matches!(native.inverse(), Some(Inverse::MorphTo(_))),
                "expected a has_many relationship"
            );
        }
        let invalid = match (linking, pivot) {
            (true, _) => "filament-forms::validation.select.invalid_option",
            (false, true) => "filament-actions::detach.single.notifications.not_related.title",
            (false, false) => "filament-actions::dissociate.single.notifications.not_related.title",
        };
        let messages = field.field.validation_messages.clone();
        field = field.validation_messages(move |context: Context| {
            let messages = messages.clone();
            async move {
                let mut messages = messages.resolve(&context).await?;
                messages
                    .entry("in".to_owned())
                    .or_insert_with(|| localization::get(invalid));
                Ok(messages)
            }
        });
        let modify = field.relationship.modify.take();
        field = field.relationship(relation, title);
        field.relationship.modify = modify;
        field.relationship.change = Some(Change {
            linking,
            invalid,
            duplicates,
            columns,
        });
        let source = field.association().expect("record select");
        assert!(
            source.problems().is_empty(),
            "{}",
            source.problems().join(", ")
        );
        Self { field, native }
    }

    pub(crate) fn name(&self) -> &'static str {
        self.native.name().rsplit("::").next().unwrap_or_default()
    }

    pub(crate) async fn selected(
        &self,
        context: &Context,
        value: &Value,
    ) -> laravel::Result<Vec<(N, Option<u64>)>> {
        let source = self.field.association().expect("record select");
        let change = source.0.settings.change.as_ref().expect("record select");
        let invalid = || InvalidInput::new().with("recordId", localization::get(change.invalid));
        let items = if source.0.multiple.resolve(context).await? {
            value
                .as_array()
                .filter(|items| !items.is_empty() && items.len() <= MAX_LABELS)
                .ok_or_else(invalid)?
                .as_slice()
        } else {
            std::slice::from_ref(value)
        };
        let mut keys = Vec::new();
        for item in items {
            let key = match item {
                Value::Number(number) if number.is_i64() || number.is_u64() => number.to_string(),
                Value::String(text) if !text.is_empty() => text.clone(),
                _ => return Err(invalid().into()),
            };
            if keys.contains(&key) {
                return Err(invalid().into());
            }
            keys.push(key);
        }

        let records = change
            .records(
                &source,
                context,
                self.native,
                Request::Selected(keys.clone()),
                true,
            )
            .await?;
        let options = source
            .0
            .disabling
            .apply(
                context,
                "recordId",
                records.iter().map(|(option, _)| option.clone()).collect(),
            )
            .await?;
        keys.iter()
            .map(|key| {
                let index = options
                    .iter()
                    .position(|option| !option.disabled && &option.value == key)
                    .ok_or_else(invalid)?;
                Ok((records[index].1.model.clone(), records[index].1.pivot))
            })
            .collect()
    }

    pub(crate) async fn write(
        &self,
        context: &Context,
        record: N,
        pivot: Option<u64>,
    ) -> laravel::Result<()> {
        let parent = context.subject::<M>()?.or_abort(404)?;
        let change = self
            .field
            .relationship
            .change
            .as_ref()
            .expect("record select");
        let linking = change.linking;
        let key = N::META.key.get(&record);
        if let Some(table) = self.native.join_table() {
            let relationship = ManyToMany::<M, N>::__new(self.native, &parent);
            let keys = PivotKeys(std::slice::from_ref(key));
            if linking {
                if self.native.condition().is_none() {
                    return relationship.attach(keys).await;
                }
                let links = context
                    .scope_query(relationship.clone().query())?
                    .filter(N::META.key.expr().eq(key.clone()))
                    .lock_for_update();
                let before = links.clone().get().await?.len();
                relationship.attach(keys).await?;
                if links.get().await?.len() != before + 1 {
                    return Err(ActionFailed.into());
                }
                return Ok(());
            }
            let removed = if let Some(id) = pivot {
                // Native detach targets a related key, not one of several locked join rows.
                let connection = db::connection(parent.__connection().name().or_abort(500)?)?;
                connection
                    .table(table.table)
                    .filter(col("id").eq(id))
                    .filter(col(table.parent_column).eq(M::META.key.get(&parent).clone()))
                    .filter(col(table.related_column).eq(key.clone()))
                    .delete()
                    .await?
            } else {
                relationship.detach(keys).await?
            };
            if removed != 1 {
                return Err(InvalidInput::new()
                    .with("recordId", localization::get(change.invalid))
                    .into());
            }
            return Ok(());
        }

        self.change_owner(context, &parent, record, linking).await
    }

    async fn change_owner(
        &self,
        context: &Context,
        parent: &M,
        record: N,
        linking: bool,
    ) -> laravel::Result<()> {
        // Laravel appends the foreign-key equality after the relationship filter. Hydrate
        // the changed model so the native save runs its updating hook and updated event.
        #[expect(
            clippy::disallowed_methods,
            reason = "inspect the relationship foreign key without executing the query"
        )]
        let membership = self.native.query(parent);
        let (foreign, owner) = foreign_key(&membership)?;
        let key = N::META.key.get(&record);
        let query = context
            .new_query::<N>()?
            .filter(N::META.key.expr().eq(key.clone()));
        let replacement = if linking {
            expr(owner.clone())
        } else {
            expr(None::<db::Expr>)
        };
        let columns = N::META
            .columns
            .iter()
            .map(|field| {
                if field.name == foreign {
                    replacement.clone()
                } else {
                    col(field.name)
                }
                .alias(field.name)
            })
            .collect::<Vec<_>>();
        let mut changed = query
            .untyped()
            .select(columns)
            .lock_for_update()
            .first::<N>()
            .await?
            .or_abort(404)?;
        let expected = |model: &N| {
            let field = N::META
                .columns
                .iter()
                .find(|field| field.name == foreign)
                .expect("foreign key");
            attribute_value((field.value)(model))
        };
        let value = expected(&changed)?;
        model::save(
            &mut changed,
            key.clone(),
            record,
            Vec::new(),
            Location::caller(),
        )
        .await?;
        if expected(&changed)? != value {
            return Err(ActionFailed.into());
        }
        Ok(())
    }
}

fn foreign_key<N: Model>(membership: &Builder<N>) -> laravel::Result<(&str, &db::Value<'static>)> {
    membership
        .filters()
        .last()
        .and_then(ConditionInternals::column_test)
        .and_then(|test| {
            if let Test::Compare(Operator::Eq, value) = test.test
                && test.qualifiers.join(".") == N::META.table
                && test.column != N::META.key.name()
                && N::META
                    .columns
                    .iter()
                    .any(|field| field.name == test.column)
            {
                return Some((test.column, value));
            }
            None
        })
        .ok_or_else(|| {
            laravel::Error::msg("expected a has_many relationship with a non-null owner key")
        })
}

struct Record<N> {
    model: N,
    pivot: Option<u64>,
}

impl<N: Model> FromRow for Record<N> {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        Ok(Self {
            model: N::from_row(row)?,
            pivot: row.try_get("filament_pivot_id")?,
        })
    }

    fn __read_from(&mut self, connection: &Arc<str>) {
        self.model.__read_from(connection);
    }
}

// Laravel applies the pivot equalities on insert, but exposes `column_test()` only
// for a single predicate. For a compound scope, accept only an exact round trip
// through the builder. Never execute SQL fragments taken from the compiled query.
fn attach_scope<N: Model>(
    query: Builder<N>,
    condition: Condition,
    table: &str,
    connection: &str,
) -> laravel::Result<Builder<N>> {
    let unsupported = || {
        laravel::Error::msg("an attach scope with pivot columns requires ANDed column equalities")
    };
    let base = db::connection(connection)?.table(N::META.table);
    let sql = base.clone().filter(condition.clone()).to_sql()?;
    let (_, filter) = sql.text().split_once(" where ").ok_or_else(unsupported)?;
    if !filter.contains(&format!("\"{table}\".")) && !filter.contains(&format!("`{table}`.")) {
        return Ok(query.filter(condition));
    }
    let mut checked = base;
    let mut choices = query;
    let mut values = sql.bindings().iter();
    for clause in filter.split(" and ") {
        let (name, _) = clause.split_once(" = ").ok_or_else(unsupported)?;
        let name = name.replace(['`', '"'], "");
        let (owner, column) = name.rsplit_once('.').ok_or_else(unsupported)?;
        let equality = col(&name).eq(values.next().ok_or_else(unsupported)?.clone());
        checked = checked.filter(equality.clone());
        if owner == N::META.table && N::META.columns.iter().any(|field| field.name == column) {
            choices = choices.filter(equality);
        } else if owner != table {
            return Err(unsupported());
        }
    }
    if values.next().is_some() || checked.to_sql()?.text() != sql.text() {
        return Err(unsupported());
    }
    Ok(choices)
}

impl Change {
    pub(super) async fn options<M: Model, N: Model>(
        &self,
        source: &Association,
        context: &Context,
        native: &'static dyn AnyRelation<M, N>,
        request: Request,
    ) -> laravel::Result<Vec<SelectOption>> {
        Ok(self
            .records(source, context, native, request, false)
            .await?
            .into_iter()
            .map(|(option, _)| option)
            .collect())
    }

    fn query<M: Model, N: Model>(
        &self,
        context: &Context,
        native: &'static dyn AnyRelation<M, N>,
        duplicates: bool,
        lock: bool,
    ) -> laravel::Result<Builder<N>> {
        let parent = context.subject::<M>()?.or_abort(404)?;
        let connection = N::META
            .connection
            .map_or_else(|| db::manager().default_connection_name(), str::to_owned);
        if parent.__connection().name() != Some(&connection) {
            return Err(laravel::Error::msg(
                "relationship actions require the parent connection",
            ));
        }
        #[expect(
            clippy::disallowed_methods,
            reason = "scope the parent's native membership query to the verified tenant immediately"
        )]
        let membership = native.query(&parent);
        if native.join_table().is_none() {
            foreign_key(&membership)?;
        }
        let mut membership = context.scope_query(membership)?;
        if !self.linking {
            return Ok(membership);
        }
        let mut query = context.new_query::<N>()?;
        if let Some(condition) = native.condition() {
            query = match native.join_table() {
                Some(table) => attach_scope(query, condition, table.table, &connection)?,
                None => query.filter(condition),
            };
        }
        if !duplicates {
            if lock {
                membership = membership.lock_for_update();
            }
            query = query.filter(
                N::META
                    .key
                    .expr()
                    .is_not_in(membership.select_column(N::META.key)),
            );
        }
        Ok(query)
    }

    async fn records<M: Model, N: Model>(
        &self,
        source: &Association,
        context: &Context,
        native: &'static dyn AnyRelation<M, N>,
        request: Request,
        lock: bool,
    ) -> laravel::Result<Vec<(SelectOption, Record<N>)>> {
        let options = &source.0;
        let settings = &options.settings;
        let title = column::<N>(
            &options
                .binding
                .title
                .as_ref()
                .expect("record title")
                .resolve(context)
                .await?,
        )?;
        let duplicates = self.duplicates.resolve(context).await?;
        let pivot = native
            .join_table()
            .filter(|_| duplicates && !self.linking)
            .map(|table| col(format!("{}.id", table.table)));
        let (search, skip, limit) = match &request {
            Request::Page {
                search,
                skip,
                limit,
            } => (search.clone(), *skip, Some(*limit)),
            _ => (None, 0, None),
        };
        let key = N::META.key;
        let base = self.query(context, native, duplicates, lock)?;
        let order = |query: Builder<N>| {
            query
                .order_by(col(format!("{}.{title}", N::META.table)).asc())
                .order_by(pivot.clone().unwrap_or_else(|| key.expr()).asc())
        };
        let mut query = if let Some(modify) = &settings.modify {
            let modify = modify
                .downcast_ref::<Modify<N>>()
                .expect("checked modifier");
            let modified = modify(context.clone(), base.clone(), search.clone()).await?;
            let connection = N::META
                .connection
                .map_or_else(|| db::manager().default_connection_name(), str::to_owned);
            let choices = order(
                context
                    .scope_query(modified.connection(connection.clone()))?
                    .filter(key.expr().is_in(base.clone().select_column(key))),
            );
            if matches!(request, Request::Page { search: None, .. }) {
                choices
            } else {
                // The derived table keeps the modifier's bounds and the ordered columns
                // required by DISTINCT. Lock real model rows, not a nullable joined side.
                let window = choices
                    .untyped()
                    .select([col(format!("{}.*", N::META.table))]);
                let keys = db::connection(&connection)?
                    .table(db::sub(window, "choices"))
                    .select([key.name()]);
                let rows = if matches!(request, Request::Selected(_)) {
                    order(base)
                } else {
                    choices.without_offset().without_limit()
                };
                rows.filter(key.expr().is_in(keys))
            }
        } else {
            order(base)
        };
        if let Request::Selected(keys) = request {
            if let Some(pivot) = &pivot {
                query = query.filter(
                    pivot
                        .clone()
                        .is_in(keys.iter().filter_map(|key| key.parse::<u64>().ok())),
                );
            } else {
                query = query.filter(key.expr().is_in(selected_keys::<N>(keys)));
            }
        } else if let Some(search) = search {
            let mut settings = settings.clone();
            if let Some(columns) = &self.columns {
                settings.columns = columns.resolve(context).await?;
            }
            query = settings.search(context, query, title, &search).await?;
        }
        if lock {
            query = query.lock_for_update();
        }
        let columns = N::META
            .columns
            .iter()
            .map(|field| col(format!("{}.{}", N::META.table, field.name)).alias(field.name))
            .collect::<Vec<_>>();
        let rows = query.untyped().select(columns).add_select([pivot
            .unwrap_or_else(|| expr(None::<u64>))
            .alias("filament_pivot_id")]);
        Self::collect(rows, context, settings, title, skip, limit).await
    }

    async fn collect<N: Model>(
        rows: Builder,
        context: &Context,
        settings: &Settings,
        title: &str,
        mut skip: u64,
        limit: Option<u64>,
    ) -> laravel::Result<Vec<(SelectOption, Record<N>)>> {
        let field = N::META
            .columns
            .iter()
            .find(|field| field.name == title)
            .expect("title column");
        let authorize = settings
            .authorize
            .as_ref()
            .and_then(|callback| callback.downcast_ref::<Authorize<N>>())
            .expect("checked authorization");
        let mut seen = HashSet::new();
        let mut results = Vec::new();
        let mut pages = rows.chunk::<Record<N>>(limit.unwrap_or(500));
        while let Some(records) = pages.try_next().await? {
            for record in records {
                let id = N::META.key.get(&record.model);
                if !seen.insert((id.clone(), record.pivot))
                    || !authorize(context.clone(), record.model.clone())
                        .await?
                        .allowed()
                {
                    continue;
                }
                if skip > 0 {
                    skip -= 1;
                    continue;
                }
                let label = if let Some(label) = &settings.label {
                    label.downcast_ref::<Label<N>>().expect("checked label")(
                        context.clone(),
                        record.model.clone(),
                    )
                    .await?
                } else {
                    match attribute_value((field.value)(&record.model))? {
                        Value::String(text) => text,
                        Value::Null => String::new(),
                        other => other.to_string(),
                    }
                    .into()
                };
                let option = if let Some(pivot) = record.pivot {
                    let label = match label {
                        SelectOptionLabel::Text(text) => format!("{text} #{pivot}").into(),
                        SelectOptionLabel::Html(html) => SelectOptionLabel::Html(HtmlString::new(
                            format!("{} #{pivot}", html.as_str()),
                        )),
                    };
                    SelectOption::new(pivot, label)
                } else {
                    SelectOption::new(id, label)
                };
                results.push((option, record));
                if limit == Some(results.len() as u64) {
                    return Ok(results);
                }
            }
        }
        Ok(results)
    }
}
