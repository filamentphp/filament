use std::any::{Any, TypeId};
use std::collections::HashSet;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::db::{self, col, expr};
use laravel::model::{CreateBuilder, IntoKeys, JoinRows, ManyToMany, Model, Relation};
use laravel_database::db::BuilderInternals;
use laravel_database::model::{AnyRelation, Parent};
use serde_json::Value;

use super::{ImportColumn, RowImportFailed};
use crate::forms::CallbackFuture;
use crate::resources::{AttributeName, IntoRequirements};
use crate::{Context, localization};

pub(super) type Associate<M> = Box<dyn Fn(CreateBuilder<M>) -> CreateBuilder<M> + Send + Sync>;
pub(super) struct Related {
    pub(super) state: Value,
    pub(super) keys: Value,
    pub(super) associate: Option<Box<dyn Any + Send + Sync>>,
}

type Resolve =
    dyn Fn(Context, Value, Vec<AttributeName>) -> CallbackFuture<Option<Related>> + Send + Sync;
type Attach = dyn Fn(Context, Value) -> CallbackFuture<()> + Send + Sync;
pub(super) type Lookup =
    dyn Fn(Context, Value) -> CallbackFuture<(Value, Vec<AttributeName>, bool)> + Send + Sync;

/// A field, a list of alternative fields or a callback returning related records.
pub trait IntoRelationshipLookup<Kind> {
    #[doc(hidden)]
    fn configure(self, column: &mut ImportColumn);
}

impl<T: Into<AttributeName>> IntoRelationshipLookup<()> for T {
    fn configure(self, column: &mut ImportColumn) {
        let name = self.into();
        column.lookup = Some(Arc::new(move |_, value| {
            Box::pin(async move { Ok((value, vec![name], false)) })
        }));
    }
}

impl<T: IntoRequirements<Kind>, Kind> IntoRelationshipLookup<(Kind,)> for T {
    fn configure(self, column: &mut ImportColumn) {
        let fields = self.requirements();
        column.lookup = Some(Arc::new(move |context, value| {
            let fields = fields.clone();
            Box::pin(async move { Ok((value, fields.resolve(&context).await?, false)) })
        }));
    }
}

impl<F, Fut, Records, N> IntoRelationshipLookup<(Fut, Records, N)> for F
where
    F: Fn(Context, Value) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Records>> + Send + 'static,
    Records: IntoIterator<Item = N>,
    N: Model,
{
    fn configure(self, column: &mut ImportColumn) {
        column.lookup = Some(Arc::new(move |context, value| {
            let multiple = value.is_array();
            let records = self(context, value);
            Box::pin(async move {
                let mut keys = records
                    .await?
                    .into_iter()
                    .map(|record| serde_json::to_value(N::META.key.get(&record)))
                    .collect::<Result<Vec<_>, _>>()?;
                let value = if multiple {
                    Value::Array(keys)
                } else if keys.len() == 1 {
                    keys.pop().unwrap_or_default()
                } else {
                    Value::Null
                };
                // Re-fetch through the native relationship and tenant, never trust the callback's model.
                Ok((value, vec![N::META.key.into()], true))
            })
        }));
    }
}

#[derive(Clone)]
pub(super) struct Relationship {
    pub(super) foreign: Option<&'static str>,
    model: TypeId,
    resolve: Arc<Resolve>,
    pub(super) attach: Option<Arc<Attach>>,
}

struct Keys<N: Model>(Vec<N::Key>);
impl<N: Model> IntoKeys<N> for Keys<N> {
    fn __push_keys(self, rows: &mut JoinRows<N>) {
        for key in self.0 {
            rows.push(key);
        }
    }
}

impl ImportColumn {
    /// Looks up a belongs-to owner or appends missing links to a many-to-many relationship.
    #[must_use]
    pub fn relationship<M: Model, N: Model>(
        mut self,
        relation: impl Relation<M, Related = N>,
    ) -> Self {
        let native = relation.__relation();
        let name = native.name().rsplit("::").next().unwrap_or_default();
        let foreign = native.parent_setter().and_then(|_| {
            M::META
                .columns
                .iter()
                .find(|column| column.relations.contains(&name))
        });
        let attach = native
            .join_table()
            .filter(|table| table.morph.is_none())
            .map(|_| {
                Arc::new(
                    move |context: Context, value: Value| -> CallbackFuture<()> {
                        Box::pin(async move {
                            let keys: Vec<N::Key> = serde_json::from_value(value)?;
                            if !keys.is_empty() {
                                let saved = context.subject::<M>()?.or_abort(404)?;
                                ManyToMany::<M, N>::__new(native, &saved)
                                    .attach_missing(Keys::<N>(keys))
                                    .await?;
                            }
                            Ok(())
                        })
                    },
                ) as Arc<Attach>
            });
        let many = attach.is_some();
        self.relationship = Some(Relationship {
            model: TypeId::of::<M>(),
            foreign: foreign.map(|column| column.field),
            resolve: Arc::new(move |context, state, columns| {
                Box::pin(Self::resolve_relationship(
                    context,
                    state,
                    native,
                    many,
                    foreign.map(|column| column.name),
                    columns,
                ))
            }),
            attach,
        });
        self
    }

    async fn resolve_relationship<M: Model, N: Model>(
        context: Context,
        state: Value,
        native: &'static dyn AnyRelation<M, N>,
        many: bool,
        foreign: Option<&'static str>,
        columns: Vec<AttributeName>,
    ) -> laravel::Result<Option<Related>> {
        if M::META.connection != N::META.connection
            || (!many && foreign.is_none())
            || many != state.is_array()
        {
            return Err(laravel::abort(422));
        }
        let mut related = Related {
            state: state.clone(),
            keys: Value::Null,
            associate: None,
        };
        if state.is_null() {
            return Ok(Some(related));
        }
        let mut query = context.new_query::<N>()?;
        if let Some(condition) = native.condition() {
            query = query.filter(condition);
        }
        let mut lookups = Vec::new();
        for column in columns {
            let name = column.resolve::<N>()?;
            lookups.push(
                N::META
                    .columns
                    .iter()
                    .find(|field| field.field == name)
                    .or_abort(422)?
                    .name,
            );
        }
        if lookups.is_empty() && many {
            lookups.push(N::META.key.name());
        }
        let mut keys = Vec::new();
        let items = match &state {
            Value::Array(values) => values.as_slice(),
            value => std::slice::from_ref(value),
        };
        let mut seen = HashSet::new();
        for item in items.iter().filter(|item| seen.insert(super::text(item))) {
            let condition = if lookups.is_empty() {
                let matched =
                    Self::owner_query(&context, native, &query, foreign.or_abort(422)?, item)?;
                N::META.key.expr().eq(matched)
            } else {
                lookups
                    .iter()
                    .map(|column| {
                        col(format!("{}.{}", N::META.table, column)).eq(super::text(item))
                    })
                    .reduce(|left, right| left | right)
                    .or_abort(422)?
            };
            let matches = query.clone().filter(condition).lock_for_update();
            if !many {
                let Some(record) = matches.first().await? else {
                    return Ok(None);
                };
                let setter = native.parent_setter().or_abort(422)?;
                let associate: Associate<M> =
                    Box::new(move |create| setter(create, Parent::Model(record.clone())));
                related.associate = Some(Box::new(associate));
                return Ok(Some(related));
            }
            let records = matches.get().await?;
            if records.is_empty() {
                return Ok(None);
            }
            for record in records {
                let value = serde_json::to_value(N::META.key.get(&record))?;
                if !keys.contains(&value) {
                    keys.push(value);
                }
            }
        }
        related.keys = Value::Array(keys);
        Ok(Some(related))
    }

    fn owner_query<M: Model, N: Model>(
        context: &Context,
        native: &'static dyn AnyRelation<M, N>,
        query: &db::Builder<N>,
        foreign: &'static str,
        item: &Value,
    ) -> laravel::Result<db::Builder> {
        // Laravel doesn't publish the owner column. Let the native relation
        // correlate the supplied foreign value against its own owner key.
        // The empty arm supplies the foreign column's type, so PostgreSQL
        // binds a numeric key as an integer rather than projecting text.
        let column = context.new_query::<M>()?.select_column(foreign).limit(0);
        let value = query
            .clone()
            .untyped()
            .select([expr(super::text(item)).alias(foreign)])
            .limit(1);
        let parent = db::union_all([column, value]);
        let key = native.aggregate_subquery(query.clone().limit(1), N::META.key.expr());
        #[expect(
            clippy::disallowed_methods,
            reason = "both queries are already scoped; the derived parent contains only the supplied foreign value"
        )]
        let matched = db::table(db::sub(parent, M::META.table)).select([key]);
        Ok(matched)
    }

    /// Matches a field or any of a list of fields, or verifies records returned by a callback.
    #[must_use]
    pub fn relationship_resolve_using<Kind>(
        mut self,
        lookup: impl IntoRelationshipLookup<Kind>,
    ) -> Self {
        lookup.configure(&mut self);
        self
    }

    /// Removes the relationship and restores the default key lookup.
    #[must_use]
    pub fn without_relationship(mut self) -> Self {
        self.relationship = None;
        self.without_relationship_resolve_using()
    }
    pub(super) async fn related<M: Model>(
        &self,
        context: &Context,
        state: &Value,
    ) -> laravel::Result<Related> {
        let relationship = self.relationship.as_ref().or_abort(422)?;
        if relationship.model != TypeId::of::<M>() {
            return Err(laravel::abort(422));
        }
        let (input, fields, custom) = match &self.lookup {
            Some(lookup) => lookup(context.clone(), state.clone()).await?,
            _ => (state.clone(), Vec::new(), false),
        };
        if let Some(mut related) = (relationship.resolve)(context.clone(), input, fields).await? {
            let enough = match (state, &related.keys) {
                (Value::Array(values), Value::Array(keys)) => {
                    !custom
                        || keys.len()
                            >= values.iter().map(super::text).collect::<HashSet<_>>().len()
                }
                _ => state.is_null() || related.associate.is_some(),
            };
            if enough {
                related.state = state.clone();
                return Ok(related);
            }
        }
        Err(RowImportFailed::new(localization::replace(
            "filament-actions::import.failure_csv.relationship",
            &[("attribute", self.validation_label(context).await?)],
        ))
        .into())
    }
}
