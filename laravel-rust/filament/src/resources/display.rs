use std::any::{Any, TypeId};
use std::collections::{BTreeMap, BTreeSet, HashMap};
use std::fmt;
use std::sync::{Arc, Mutex, OnceLock};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::{self, Builder, Condition, Decode, Expr, FromRow, Row};
use laravel::model::{Model, Relation};
use laravel::stream::TryStreamExt;
use laravel_database::db::{BuilderInternals, ConditionInternals, Operator, Test};
use serde::Serialize;
use serde_json::{Map, Value};

use super::{
    AttributeName, Attributes, ListLayers, Record, RecordList, Resource, Rule, SelectedField, Sort,
    attribute_value, invalid_selection, project, request_extension_access, request_user_access,
};
use crate::actions::exports::ExportColumn;
use crate::forms::{Association, BoxFuture, get_path, set_path};
use crate::infolists::{DisplaySubject, OptionFilter, ReadDisplay, RelatedProjection};
use crate::persistence::model::{ColumnBinding, RelationshipSubject};
use crate::props::Prop;
use crate::query_builder::Related;
use crate::schemas::Inner;
use crate::subject::Instance;
use crate::tables::{Cell, ResolveAccess, Table, TablePivot};
use crate::tree::{Tree, lock};
use crate::{Context, Subject};

pub(super) struct Loaded {
    pub(super) values: Vec<Value>,
    calculations: Vec<(usize, Arc<Row>)>,
}

#[derive(Clone, Copy, PartialEq, Eq)]
pub(super) enum RelatedRows {
    All,
    ForFieldType,
    None,
}

pub(super) type Load<M> = dyn for<'a> Fn(&'a Context, &'a [M], Option<Builder>, RelatedRows) -> BoxFuture<'a, Loaded>
    + Send
    + Sync;
type ProjectItem<M> = dyn Fn(&M, &dyn Any) -> laravel::Result<Value> + Send + Sync;
type RelatedField = dyn Fn(&Context, &str) -> laravel::Result<RelatedQuery> + Send + Sync;

type AnyRelated =
    dyn Fn(&dyn Fn(Expr) -> laravel::Result<Condition>) -> laravel::Result<Condition> + Send + Sync;
type AggregateRelated = dyn Fn(fn(Expr) -> Expr) -> Expr + Send + Sync;

pub(super) struct RelatedQuery {
    pub order: Expr,
    pub matches: Box<dyn Fn(&str) -> Condition + Send + Sync>,
    /// The values of a path to several related records, which `order` only samples.
    pub values: Option<RelatedValues>,
}

/// The related values of a path to several related records, read through the same authorized,
/// tenant-scoped subquery as its search.
pub(crate) struct RelatedValues {
    /// Matches records with any related value meeting the condition.
    pub any: Box<AnyRelated>,
    /// Calculates an aggregate, such as `Expr::sum`, of the related values.
    pub aggregate: Box<AggregateRelated>,
}

struct RelatedTarget<'a> {
    relationship: &'static str,
    column: Option<&'static str>,
    aggregate: Option<&'a Aggregate>,
    /// The table column that reads the value, rather than a column's mapped search or sort.
    table_column: Option<&'static str>,
    query: OnceLock<RelatedQuery>,
}

struct Relationship<M> {
    queryable: bool,
    holds_one: bool,
    load: Box<Load<M>>,
    field_query: Box<RelatedField>,
    validate: fn(AttributeName) -> laravel::Result<()>,
    has_field: Box<dyn Fn(&str) -> bool + Send + Sync>,
    fields: fn() -> BTreeSet<&'static str>,
    project_item: Box<ProjectItem<M>>,
}

fn name<M: Model>(relation: impl Relation<M>) -> &'static str {
    relation
        .__relation()
        .name()
        .rsplit("::")
        .next()
        .expect("relationship name")
}

#[doc(hidden)]
pub struct Relationships<M>(BTreeMap<&'static str, Relationship<M>>);

impl<M> Default for Relationships<M> {
    fn default() -> Self {
        Self(BTreeMap::new())
    }
}

fn direct_query<M: Model, R: Relation<M>>(
    context: &Context,
    relation: R,
) -> laravel::Result<Builder<R::Related>> {
    let query = context.new_query::<R::Related>()?;
    let definition = relation.__relation();
    if definition.parent_setter().is_some() || definition.join_table().is_some() {
        return Ok(query);
    }

    // `AnyRelation` doesn't expose through models. Compile a bare projection before
    // applying caller joins: a through link joins an unscoped intermediate table,
    // while a direct link adds only a predicate or an `of_many` derived table.
    #[expect(
        clippy::disallowed_methods,
        reason = "compile the link without reading any records"
    )]
    let probe = Builder::new(
        query.on.clone(),
        "filament_related as filament_source".into(),
    );
    let count = db::col("*").count();
    let base = probe.untyped().select([count.clone()]).to_sql()?;
    let linked = definition.aggregate_subquery(probe, count);
    let sql = query.untyped().select([linked]).to_sql()?;
    let link = sql
        .text()
        .split_once(base.text())
        .map_or("", |(_, link)| link);
    let grouped = definition.holds_one() && link.starts_with(" inner join (");
    if !link.starts_with(" where ") && !grouped {
        return Err(laravel::Error::msg("expected a direct relationship"));
    }
    // Both `of_many` plans choose a winner before applying the tenant filter.
    if definition.holds_one()
        && !query.filters().is_empty()
        && (grouped || link.contains("row_number() over "))
    {
        return Err(laravel::Error::msg(
            "`of_many` cannot select from a tenant-scoped model",
        ));
    }
    Ok(query)
}

fn parent_query<M: Model>(context: &Context, parents: &[M]) -> laravel::Result<Builder> {
    let key = M::META.key;
    let mut query = context
        .new_query::<M>()?
        .filter(
            key.expr()
                .is_in(parents.iter().map(|model| key.get(model).clone())),
        )
        .untyped()
        .select([key.expr().alias("filament_key")]);
    if let Some(connection) = parents
        .first()
        .and_then(|model| model.__connection().name())
    {
        query = query.connection(connection);
    }
    Ok(query)
}

// Laravel's erased relationship can populate a slot but cannot read the native model
// back from it. Batch the scoped relationship queries, keeping the model for verification.
async fn related<M: Model + Serialize, R: Relation<M>>(
    context: &Context,
    parents: &[M],
    relation: R,
    calculations: Option<Builder>,
    rows: RelatedRows,
) -> laravel::Result<Loaded> {
    let definition = relation.__relation();
    let Some(parent) = parents.first() else {
        return Ok(Loaded {
            values: Vec::new(),
            calculations: Vec::new(),
        });
    };
    // Load shared owners only once when we don't need a separate result for each parent.
    if definition.parent_setter().is_some() && calculations.is_none() {
        let models = owners(context, parents, relation).await?;
        let values = parents
            .iter()
            .zip(models)
            .map(|(parent, model)| published_models(parent, relation, model.as_slice()))
            .collect::<laravel::Result<_>>()?;
        return Ok(Loaded {
            values,
            calculations: Vec::new(),
        });
    }

    // Several links can display the same parent. Share its related rows across all occurrences.
    let key = M::META.key;
    let mut models: HashMap<_, _> = parents
        .iter()
        .map(|parent| (key.get(parent).clone(), (Vec::new(), None)))
        .collect();
    let calculated = calculations.is_some();
    let query = if rows == RelatedRows::None {
        calculations.expect("aggregate query")
    } else if definition.holds_one() || rows == RelatedRows::ForFieldType {
        let query = match calculations {
            Some(query) => query,
            None => parent_query(context, parents)?,
        };
        // Let Laravel correlate the native owner/local key and any `of_many` selection.
        let related_key = R::Related::META.key;
        let picked = definition.aggregate_subquery(
            direct_query(context, relation)?.limit(1),
            related_key.expr(),
        );
        query
            .left_join(
                format!("{} as filament_items", R::Related::META.table),
                db::col(format!("filament_items.{}", related_key.name())).eq(picked),
            )
            .add_select([db::col("filament_items.*")])
    } else {
        let items = many(context, parent, relation, models.keys().cloned())?;
        // Without an order, MySQL can return each record's related values in join order.
        let order = |table: &str| db::col(format!("{table}.{}", R::Related::META.key.name())).asc();
        match calculations {
            Some(query) => query
                .left_join(
                    db::sub(items, "filament_items"),
                    key.expr().eq(db::col("filament_items.filament_parent")),
                )
                .add_select([db::col("filament_items.*")])
                .order_by(order("filament_items")),
            None => items.order_by(order(R::Related::META.table)),
        }
    };
    let parent_column = if calculated || definition.holds_one() {
        "filament_key"
    } else {
        "filament_parent"
    };
    let mut cursor = query.into_query().cursor();
    while let Some(row) = cursor.try_next().await? {
        let parent_key = row.try_get::<M::Key>(parent_column)?;
        let (items, result) = models.get_mut(&parent_key).or_abort(404)?;
        if rows == RelatedRows::All
            && row
                .try_get::<Option<<R::Related as Model>::Key>>(R::Related::META.key.name())?
                .is_some()
        {
            items.push(R::Related::from_row(&row)?);
        }
        if calculated && result.is_none() {
            *result = Some(Arc::new(row));
        }
    }

    let mut values = Vec::new();
    let mut calculations = Vec::new();
    for (index, parent) in parents.iter().enumerate() {
        let (items, result) = &models[key.get(parent)];
        if rows == RelatedRows::All {
            values.push(published_models(parent, relation, items)?);
        }
        if let Some(row) = result {
            calculations.push((index, Arc::clone(row)));
        }
    }
    Ok(Loaded {
        values,
        calculations,
    })
}

fn related_value(related: &Value, column: &str) -> Option<Value> {
    let Some(rows) = related.as_array() else {
        return related.get(column).cloned();
    };
    // One value per related row, even a blank one, so a calculation can pair fields of the same row.
    let values: Vec<_> = rows
        .iter()
        .filter_map(|row| row.get(column))
        .cloned()
        .collect();
    (!values.is_empty()).then_some(Value::Array(values))
}

fn publishes(value: &Value, field: Option<&str>) -> bool {
    let allowed = |item: &Value| {
        item.as_object().is_some_and(|attributes| {
            !attributes.is_empty() && field.is_none_or(|field| attributes.contains_key(field))
        })
    };
    value
        .as_array()
        .map_or_else(|| allowed(value), |items| items.iter().all(allowed))
}

// Ask Laravel to join on the native local key, which may not be the primary key
// or even have the same type. Return the parent primary key for grouping only.
fn many<M: Model, R: Relation<M>>(
    context: &Context,
    parent: &M,
    relation: R,
    keys: impl Iterator<Item = M::Key>,
) -> laravel::Result<Builder> {
    let definition = relation.__relation();
    #[expect(
        clippy::disallowed_methods,
        reason = "inspect the native link conditions before applying the verified tenant"
    )]
    let source = definition.query(parent);
    let Some((link, filters)) = source.filters().split_last() else {
        return Err(laravel::Error::msg("missing relationship link"));
    };
    let mut query = context.new_query::<R::Related>()?.untyped();
    query.on.clone_from(&source.on);
    let key = if let Some(join) = definition.join_table() {
        let related = db::col(format!("{}.{}", join.table, join.related_column));
        query = query
            .join(join.table, related.eq(R::Related::META.key.expr()))
            // tenantquery:allow all: `db::all()` combines the relationship's own conditions.
            .filter(db::all(filters.iter().cloned()));
        db::col(format!("{}.{}", join.table, join.parent_column))
    } else {
        // `join_parent()` accepts direct has-many links, not through relationships.
        if link
            .column_test()
            .is_none_or(|test| test.qualifiers.join(".") != R::Related::META.table)
        {
            return Err(laravel::Error::msg("expected a direct relationship"));
        }
        query = definition.join_parent(query, "filament_parents", definition.name());
        db::col(format!("filament_parents.{}", M::META.key.name()))
    };
    let columns: Vec<_> = R::Related::META
        .columns
        .iter()
        .map(|field| db::col(format!("{}.{}", R::Related::META.table, field.name)))
        .collect();
    Ok(query
        .filter(key.clone().is_in(keys))
        .select(columns)
        .add_select([key.alias("filament_parent")]))
}

fn published_models<M: Model + Serialize, R: Relation<M>>(
    parent: &M,
    relation: R,
    models: &[R::Related],
) -> laravel::Result<Value> {
    let mut record = parent.__without_relations();
    let definition = relation.__relation();
    if let Err(error) = definition.put(&mut record, models.to_vec()) {
        // A required to-one relationship cannot hold an empty result.
        if definition.holds_one() && models.is_empty() {
            return Ok(Value::Null);
        }
        return Err(error);
    }
    let published = serde_json::to_value(record)?;
    let Some(related) = published.get(name(relation)) else {
        return Ok(Value::Object(Map::new()));
    };
    if definition.holds_one() {
        return models
            .first()
            .map_or(Ok(Value::Null), |model| verified_fields(model, related));
    }
    // `skip_serializing_if` can hide a populated collection even if an empty
    // collection serializes. Distinguish this from a genuinely empty result.
    let Some(items) = related
        .as_array()
        .filter(|items| items.len() == models.len())
    else {
        return Ok(Value::Object(Map::new()));
    };
    models
        .iter()
        .zip(items)
        .map(|(model, item)| verified_fields(model, item))
        .collect()
}

fn verified_fields<N: Model>(model: &N, item: &Value) -> laravel::Result<Value> {
    let mut verified = Map::new();
    for field in N::META.columns {
        if let Some(value) = item.get(field.field)
            && attribute_value((field.value)(model))? == *value
        {
            verified.insert(field.field.to_owned(), value.clone());
        }
    }
    Ok(Value::Object(verified))
}

async fn owners<M: Model, R: Relation<M>>(
    context: &Context,
    parents: &[M],
    relation: R,
) -> laravel::Result<Vec<Option<R::Related>>> {
    let name = name(relation);
    let definition = relation.__relation();
    let foreign = M::META
        .columns
        .iter()
        .find(|field| field.relations.contains(&name))
        .ok_or_else(|| laravel::Error::msg("missing relationship foreign key"))?;
    let mut keys = Vec::with_capacity(parents.len());
    let mut unique = HashMap::new();
    for parent in parents {
        let key = (foreign.value)(parent);
        let value = attribute_value(key.clone())?;
        if !value.is_null() {
            unique.insert(value.clone(), key);
        }
        keys.push(value);
    }
    let Some(index) = keys.iter().position(|key| !key.is_null()) else {
        return Ok(vec![None; parents.len()]);
    };

    // Laravel appends the owner-key equality after the relation's filter. Read it
    // from the typed condition instead of assuming the owner's primary key.
    #[expect(
        clippy::disallowed_methods,
        reason = "inspect the relationship key without running the query"
    )]
    let source = definition.query(&parents[index]);
    let owner = source
        .filters()
        .last()
        .and_then(ConditionInternals::column_test)
        .filter(|test| matches!(test.test, Test::Compare(Operator::Eq, _)))
        .and_then(|test| {
            R::Related::META
                .columns
                .iter()
                .find(|field| field.name == test.column)
        })
        .ok_or_else(|| laravel::Error::msg("missing relationship owner key"))?;
    #[expect(
        clippy::disallowed_methods,
        reason = "preserve the relationship connection and apply its filter and verified tenant"
    )]
    let query = Builder::<R::Related>::new(source.on.clone(), R::Related::META.table.into())
        .filter(definition.condition())
        .filter(
            db::col(format!("{}.{}", R::Related::META.table, owner.name))
                .is_in(unique.into_values()),
        );
    let mut records = HashMap::new();
    for model in context.scope_query(query)?.get().await? {
        records.insert(attribute_value((owner.value)(&model))?, model);
    }
    Ok(keys.iter().map(|key| records.get(key).cloned()).collect())
}

impl<M: Model + Serialize> Relationships<M> {
    fn insert<R: Relation<M>>(&mut self, relation: R) {
        self.0.insert(
            name(relation),
            Relationship {
                queryable: false,
                holds_one: relation.__relation().holds_one(),
                load: Box::new(move |context, parents, calculations, rows| {
                    Box::pin(related(context, parents, relation, calculations, rows))
                }),
                field_query: Box::new(move |context, field| {
                    let definition = relation.__relation();
                    let column = SelectedField::<R::Related>::new(field.into())?.column;
                    let value = db::col(format!("{}.{}", R::Related::META.table, column.name));
                    let query = direct_query(context, relation)?;
                    let mut ordered = query.clone();
                    let mut values = None;
                    if !definition.holds_one() {
                        ordered = ordered
                            .filter(value.clone().is_not_null())
                            .order_by(value.clone().asc());
                        let (matching, field) = (query.clone(), value.clone());
                        let (aggregated, calculated) = (query.clone(), value.clone());
                        values = Some(RelatedValues {
                            any: Box::new(move |condition| {
                                let matching = matching.clone().filter(condition(field.clone())?);
                                Ok(definition.exists(matching))
                            }),
                            aggregate: Box::new(move |calculate| {
                                definition.aggregate_subquery(
                                    aggregated.clone(),
                                    calculate(calculated.clone()),
                                )
                            }),
                        });
                    }
                    Ok(RelatedQuery {
                        order: definition.aggregate_subquery(ordered.limit(1), value.clone()),
                        matches: Box::new(move |word| {
                            definition.exists(query.clone().filter(value.clone().contains(word)))
                        }),
                        values,
                    })
                }),
                validate: |field| field.resolve::<R::Related>().map(|_| ()),
                has_field: Box::new(|field| {
                    R::Related::META
                        .columns
                        .iter()
                        .any(|column| column.field == field)
                }),
                fields: || {
                    R::Related::META
                        .columns
                        .iter()
                        .map(|column| column.field)
                        .collect()
                },
                project_item: Box::new(move |parent, item| {
                    let model = item.downcast_ref::<R::Related>().or_abort(404)?;
                    let mut value =
                        published_models(parent, relation, std::slice::from_ref(model))?;
                    if let Some(items) = value.as_array_mut() {
                        return Ok(items.pop().unwrap_or_default());
                    }
                    Ok(value)
                }),
            },
        );
    }
}

impl<M> Relationship<M> {
    /// The links of a many-to-many table's rows to their owner, for sorting and searching only.
    fn pivot(pivot: Arc<TablePivot>) -> Self {
        let fields = Arc::clone(&pivot);
        Self {
            queryable: true,
            holds_one: true,
            load: Box::new(|_, parents, _, _| {
                let values = vec![Value::Null; parents.len()];
                Box::pin(async move {
                    Ok(Loaded {
                        values,
                        calculations: Vec::new(),
                    })
                })
            }),
            field_query: Box::new(move |_, field| {
                let value = pivot.value(field);
                Ok(RelatedQuery {
                    order: value.clone(),
                    matches: Box::new(move |word| value.clone().contains(word)),
                    values: None,
                })
            }),
            validate: |_| Ok(()),
            has_field: Box::new(move |field| fields.names.contains(field)),
            fields: BTreeSet::new,
            project_item: Box::new(|_, _| Ok(Value::Null)),
        }
    }
}

impl<M> Relationships<M> {
    pub(super) fn allows_group(&self, path: &str) -> bool {
        self.for_path(path)
            .is_some_and(|relation| relation.holds_one)
    }

    pub(super) fn group_input(
        mut self,
        context: &Context,
        path: &'static str,
    ) -> laravel::Result<(Expr, Box<Load<M>>)> {
        let (name, field) = path.split_once('.').expect("authorized relationship path");
        let relation = self.0.remove(name).expect("authorized relationship");
        Ok(((relation.field_query)(context, field)?.order, relation.load))
    }

    /// Whether a value such as `organization.name` names a field of an allowed relationship.
    pub(super) fn allows_path(&self, path: &str) -> bool {
        self.for_path(path).is_some()
    }

    fn for_path(&self, path: &str) -> Option<&Relationship<M>> {
        let (name, column) = path.split_once('.')?;
        self.0
            .get(name)
            .filter(|relation| !column.contains('.') && (relation.has_field)(column))
    }
}

impl<M> fmt::Debug for Relationships<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_list().entries(self.0.keys()).finish()
    }
}

/// An array or tuple of native relationship methods, or a caller-dependent selection.
pub trait IntoRelationships<M: Model, A, Kind> {
    #[doc(hidden)]
    fn into_relationships(self) -> Rule<A, Relationships<M>>;
}

impl<M: Model + Serialize, A, R: Relation<M>, I> IntoRelationships<M, A, fn() -> R> for I
where
    I: IntoIterator<Item = R>,
{
    fn into_relationships(self) -> Rule<A, Relationships<M>> {
        let relations: Vec<_> = self.into_iter().collect();
        let build = move || {
            let mut result = Relationships(BTreeMap::new());
            for relation in &relations {
                result.insert(*relation);
            }
            result
        };
        // The fixed set lets inspection check related values without a caller.
        let fixed = build();
        Rule(Box::new(move |_| build()), Some(fixed))
    }
}

impl<M: Model, A, I, Kind, F> IntoRelationships<M, A, fn(I) -> Kind> for F
where
    F: Fn(&A) -> I + Send + Sync + 'static,
    I: IntoRelationships<M, A, Kind>,
{
    fn into_relationships(self) -> Rule<A, Relationships<M>> {
        Rule(
            Box::new(move |access| {
                let rule = self(access).into_relationships();
                rule.1.unwrap_or_else(|| (rule.0)(access))
            }),
            None,
        )
    }
}

macro_rules! relationships {
    ($($item:ident $index:tt),+) => {
        impl<M: Model + Serialize, Access, $($item: Relation<M>),+> IntoRelationships<M, Access, Self> for ($($item,)+) {
            fn into_relationships(self) -> Rule<Access, Relationships<M>> {
                let build = move || {
                    let mut result = Relationships(BTreeMap::new());
                    $(result.insert(self.$index);)+
                    result
                };
                Rule(Box::new(move |_| build()), Some(build()))
            }
        }
    };
}

relationships!(A 0);
relationships!(A 0, B 1);
relationships!(A 0, B 1, C 2);
relationships!(A 0, B 1, C 2, D 3);
relationships!(A 0, B 1, C 2, D 3, E 4);
relationships!(A 0, B 1, C 2, D 3, E 4, F 5);
relationships!(A 0, B 1, C 2, D 3, E 4, F 5, G 6);
relationships!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7);
relationships!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8);
relationships!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9);
relationships!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10);
relationships!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11);

type AggregateExpression = dyn Fn(&Context) -> laravel::Result<Expr> + Send + Sync;

pub(crate) struct Aggregate {
    /// The calculation, such as `count` or `sum`.
    operation: &'static str,
    relationship: &'static str,
    parent: TypeId,
    column: Option<&'static str>,
    needs_field_type: bool,
    expression: Box<AggregateExpression>,
    decode: fn(&Row, usize, Option<&str>) -> laravel::Result<Value>,
}

impl Aggregate {
    fn source(&self) -> Option<String> {
        self.column
            .map(|column| format!("{}.{column}", self.relationship))
    }

    // A grant for a calculated value doesn't override a denial on its input.
    fn denied_sources<M: Model, A>(
        resource: &Resource<M, A>,
        access: &A,
    ) -> laravel::Result<BTreeSet<&'static str>> {
        let mut allowed = BTreeSet::new();
        let mut declared =
            Attributes::readable::<M>(resource.attributes.as_ref(), access, None, |attribute| {
                if attribute
                    .case
                    .as_ref()
                    .is_none_or(|case| !case.restricts_view())
                {
                    allowed.insert(attribute.field.name);
                }
                Ok(())
            })?;
        declared.retain(|field| !allowed.contains(field));
        Ok(declared)
    }

    pub(crate) fn new<M: Model, R: Relation<M>>(
        operation: &'static str,
        relation: R,
        column: Option<AttributeName>,
        calculate: fn(Expr) -> Expr,
        needs_field_type: bool,
        decode: fn(&Row, usize, Option<&str>) -> laravel::Result<Value>,
        modify: impl Fn(&Context, Builder<R::Related>) -> Builder<R::Related> + Send + Sync + 'static,
    ) -> Self {
        Self {
            operation,
            relationship: name(relation),
            parent: TypeId::of::<M>(),
            column: column.map(|field| field.name),
            needs_field_type: needs_field_type
                && column.is_some_and(|field| field.value_type.is_none()),
            expression: Box::new(move |context| {
                let definition = relation.__relation();
                let field = match column {
                    Some(column) => {
                        let field = SelectedField::<R::Related>::new(column)?.column;
                        db::col(format!("{}.{}", R::Related::META.table, field.name))
                    }
                    None => db::col("*"),
                };
                let scope = direct_query(context, relation)?;
                // Keep joins added by the callback, but enforce the original filters even on a replacement builder.
                let query =
                    // tenantquery:allow all: `db::all()` combines the scope's own conditions.
                    modify(context, scope.clone()).filter(db::all(scope.filters().iter().cloned()));
                Ok(definition.aggregate_subquery(query, calculate(field)))
            }),
            decode,
        }
    }

    pub(crate) fn decode<T: Decode + Serialize>(
        row: &Row,
        index: usize,
        _: Option<&str>,
    ) -> laravel::Result<Value> {
        Ok(serde_json::to_value(row.try_get::<Option<T>>(index)?)?)
    }

    // A named column has no Rust type at registration. The joined model retains
    // the field's database type even when its value is a typed NULL.
    pub(crate) fn decode_field<N: Model>(
        row: &Row,
        index: usize,
        name: Option<&str>,
    ) -> laravel::Result<Value> {
        use laravel::db::Value as Field;
        use laravel::numeric::Decimal;
        use laravel::time::{
            Timestamp,
            civil::{Date, DateTime, Time},
        };

        if row.try_get::<Option<N::Key>>(N::META.key.name())?.is_none() {
            return Ok(Value::Null);
        }
        let column = SelectedField::<N>::new(name.expect("aggregate field").into())?.column;
        let model = N::from_row(row)?;
        let decode = match (column.value)(&model) {
            Field::SmallInteger(_) | Field::Integer(_) | Field::BigInteger(_) => {
                Self::decode::<i64>
            }
            Field::UnsignedInteger(_) => Self::decode::<u64>,
            Field::Real(_) | Field::Double(_) => Self::decode::<f64>,
            Field::Text(_) => Self::decode::<String>,
            Field::Decimal(_) => Self::decode::<Decimal>,
            Field::Date(_) => Self::decode::<Date>,
            Field::Time(_) => Self::decode::<Time>,
            Field::DateTime(_) => Self::decode::<DateTime>,
            Field::Timestamp(_) => Self::decode::<Timestamp>,
            _ => return Err(laravel::Error::msg("unsupported aggregate field")),
        };
        decode(row, index, name)
    }

    fn expression<M: Model>(&self, context: &Context) -> laravel::Result<Expr> {
        if self.parent != TypeId::of::<M>() {
            return Err(laravel::Error::msg(
                "aggregate must belong to the resource model",
            ));
        }
        (self.expression)(context)
    }
}

pub(crate) struct DisplaySource<'a, M: Model, A> {
    pub(crate) resource: &'a Resource<M, A>,
    pub(crate) only: Option<&'a [AttributeName]>,
    pub(crate) named: Option<&'a RecordList<A>>,
    pub(crate) tab: Option<(&'a str, Option<&'a str>)>,
}

pub(crate) struct DisplayPlan<'a, M: Model> {
    context: &'a Context,
    pub(super) declared: BTreeSet<&'static str>,
    pub(crate) visible: BTreeSet<&'static str>,
    pub(super) projected: Option<BTreeSet<&'static str>>,
    pub(super) searchable: BTreeSet<String>,
    targets: BTreeMap<String, RelatedTarget<'a>>,
    related_scope: OnceLock<Builder<M>>,
    pub(crate) inputs: BTreeMap<&'static str, Vec<AttributeName>>,
    pub(super) private: Vec<SelectedField<M>>,
    relationships: Relationships<M>,
    paths: Vec<(&'static str, &'static str, &'static str)>,
    /// Check search targets without a record and related paths against the root record.
    pub(super) cases: BTreeMap<&'static str, Arc<crate::Attribute>>,
    column_cases: BTreeMap<&'static str, &'a crate::Attribute>,
    pub(super) related_columns: BTreeSet<&'static str>,
    aggregates: Vec<(&'static str, &'a Aggregate)>,
}

impl<'a, M: Model + Serialize> DisplayPlan<'a, M> {
    fn export_query_table(context: &Context) -> Option<(&Table, &Context)> {
        let request = context.table.as_ref()?;
        let table = (&*request.table as &dyn Any).downcast_ref::<Table>()?;
        Some((table, &request.context))
    }

    pub(crate) async fn export_columns<A>(
        context: &Context,
        resource: Option<&Resource<M, A>>,
        access: &A,
        layers: Option<ListLayers<'_, A>>,
        only: Option<&[AttributeName]>,
        columns: Vec<ExportColumn>,
    ) -> laravel::Result<(Vec<ExportColumn>, Relationships<M>)> {
        let attributes = resource.and_then(|resource| resource.attributes.as_ref());
        let (declared, readable) = Attributes::access::<M>(attributes, access)?;
        let mut denied = resource
            .map(|resource| Aggregate::denied_sources(resource, access))
            .transpose()?
            .unwrap_or_default();
        let table = resource.and_then(|resource| resource.readable_attributes().1);
        let query_table = Self::export_query_table(context);
        let relationships = if let Some(resource) = resource {
            resource.allowed_relationships(access)
        } else if let Some((table, caller)) = query_table {
            denied.extend(table.columns.iter().filter_map(|column| {
                column
                    .attribute_case()?
                    .restricts_view()
                    .then_some(column.cell.name.name)
            }));
            table.query_relationships(caller)?
        } else {
            Relationships::default()
        };
        let mut seen = BTreeSet::new();
        let mut allowed = Vec::new();
        for column in columns {
            let name = column.name();
            if !seen.insert(name) {
                return Err(laravel::Error::msg(format!(
                    "duplicate export column [{name}]"
                )));
            }
            let cell = &column.column.cell;
            cell.name.resolve::<M>()?;
            if layers.as_ref().is_some_and(|layers| !layers.selects(name))
                || only.is_some_and(|fields| !fields.iter().any(|field| field.name == name))
                || !readable.contains(name)
                    && (declared.contains(name) || attributes.is_some() && column.state.is_none())
            {
                continue;
            }
            if let Some(aggregate) = &cell.aggregate {
                if !relationships.0.contains_key(aggregate.relationship)
                    || aggregate
                        .source()
                        .is_some_and(|source| denied.contains(source.as_str()))
                {
                    continue;
                }
            } else if table.is_some_and(|table| table.has_aggregate(name))
                || query_table.is_some_and(|(table, _)| table.has_aggregate(name))
                || name.contains('.') && !relationships.allows_path(name)
            {
                continue;
            }
            if column.allowed::<M>(context, None).await? {
                allowed.push(column);
            }
        }
        Ok((allowed, relationships))
    }

    pub(crate) fn export<A>(
        context: &'a Context,
        resource: Option<&Resource<M, A>>,
        access: &A,
        columns: &'a [ExportColumn],
        relationships: Relationships<M>,
    ) -> laravel::Result<Self> {
        let mut plan = Self::empty(context);
        plan.relationships = relationships;
        if columns.iter().any(|column| column.column.cell.related()) {
            if let Some(attributes) = resource.and_then(|resource| resource.attributes.as_ref()) {
                for (field, case) in attributes.names::<M>(access, None)? {
                    if let Some(case) = case {
                        plan.cases.insert(field.name, case);
                    }
                }
            } else if let Some((table, _)) = Self::export_query_table(context) {
                for column in &table.columns {
                    if let Some(case) = column.attribute_case() {
                        plan.column_cases.insert(column.cell.name.name, case);
                    }
                }
            }
        }
        for column in columns {
            let cell = &column.column.cell;
            if let Some(aggregate) = &cell.aggregate {
                plan.aggregates.push((column.name(), aggregate));
            } else if let Some((relationship, field)) = column.name().split_once('.') {
                plan.paths.push((column.name(), relationship, field));
            } else if column.state.is_none()
                || M::META
                    .columns
                    .iter()
                    .any(|field| field.field == column.name())
            {
                plan.private.push(SelectedField::new(cell.name)?);
            }
        }
        Ok(plan)
    }

    pub(crate) async fn export_records(
        &self,
        models: &[M],
    ) -> laravel::Result<Vec<Record<M::Key>>> {
        let mut records = Vec::with_capacity(models.len());
        for model in models {
            records.push(project(model, &self.private)?);
        }
        self.project_related(models, &mut records, true, None)
            .await?;
        Ok(records)
    }

    fn empty(context: &'a Context) -> Self {
        Self {
            context,
            declared: BTreeSet::new(),
            visible: BTreeSet::new(),
            projected: None,
            searchable: BTreeSet::new(),
            targets: BTreeMap::new(),
            related_scope: OnceLock::new(),
            inputs: BTreeMap::new(),
            private: Vec::new(),
            relationships: Relationships(BTreeMap::new()),
            paths: Vec::new(),
            cases: BTreeMap::new(),
            column_cases: BTreeMap::new(),
            related_columns: BTreeSet::new(),
            aggregates: Vec::new(),
        }
    }

    pub(crate) async fn new<A>(
        context: &'a Context,
        registered: Option<&DisplaySource<'_, M, A>>,
        access: &A,
        table: &'a Table<A>,
        layers: &ListLayers<'_, A>,
    ) -> laravel::Result<Self> {
        let mut plan = Self::empty(context);
        let mut requested = BTreeMap::new();
        let mut aggregates = BTreeMap::new();
        for column in &table.columns {
            let cell = &column.cell;
            cell.name.resolve::<M>()?;
            if cell.bound() && layers.allows(cell.name.name, false) {
                requested.insert(cell.name.name, cell.name);
                plan.visible.insert(cell.name.name);
            }
            if cell.related() {
                plan.related_columns.insert(cell.name.name);
                // The owner decides access to a pivot column once for the whole table.
                if let Some(case) = column.attribute_case().filter(|case| !case.pivot) {
                    plan.column_cases.insert(cell.name.name, case);
                }
                if layers.allows(cell.name.name, true) {
                    requested.insert(cell.name.name, cell.name);
                }
            }
            if let Some(aggregate) = &cell.aggregate {
                aggregates.insert(cell.name.name, aggregate);
            }
        }
        for field in table.search_columns() {
            let name = field.resolve::<M>()?;
            if layers.allows(name, true) {
                requested.entry(field.name).or_insert(field);
                plan.searchable.insert(field.name.to_owned());
            }
        }
        let pivot_names = table.take_pivot_columns(&mut requested);
        let mut allowed: BTreeSet<_> = plan
            .readable(registered, access, requested, &aggregates)?
            .into_iter()
            .map(|field| field.name)
            .collect();
        allowed.extend(pivot_names);
        plan.visible.retain(|name| allowed.contains(name));
        plan.searchable
            .retain(|name| allowed.contains(name.as_str()));
        plan.relationships = match registered {
            Some(source) => source.resource.allowed_relationships(access),
            None => table.query_relationships(access)?,
        };
        if let Some(pivot) = table.relationship_pivot() {
            plan.relationships
                .0
                .insert("pivot", Relationship::pivot(Arc::clone(pivot)));
        }
        for name in allowed {
            let aggregate = aggregates.get(name).copied();
            let (relationship, field) = if let Some(aggregate) = aggregate {
                (aggregate.relationship, aggregate.column)
            } else if let Some((relationship, field)) = name.split_once('.') {
                (relationship, Some(field))
            } else {
                continue;
            };
            if !plan
                .relationships
                .0
                .get(relationship)
                .is_some_and(|relation| field.is_none_or(|field| (relation.has_field)(field)))
                || plan
                    .cases
                    .get(name)
                    .is_some_and(|case| case.restricts_view())
                || plan
                    .column_cases
                    .get(name)
                    .is_some_and(|case| case.restricts_view())
            {
                plan.searchable.remove(name);
                continue;
            }
            plan.targets.insert(
                name.to_owned(),
                RelatedTarget {
                    relationship,
                    column: field,
                    aggregate,
                    table_column: Some(name),
                    query: OnceLock::new(),
                },
            );
        }
        for (&name, case) in &plan.cases {
            if plan.searchable.contains(name)
                && !case
                    .view_authorization_response(None::<&M>)
                    .await?
                    .allowed()
            {
                plan.searchable.remove(name);
            }
        }
        plan.map_related_fields(registered, access, table, layers)?;
        Ok(plan)
    }

    fn map_related_fields<A>(
        &mut self,
        registered: Option<&DisplaySource<'_, M, A>>,
        access: &A,
        table: &Table<A>,
        layers: &ListLayers<'_, A>,
    ) -> laravel::Result<()> {
        let mut readable = None;
        for column in &table.columns {
            let name = column.cell.name.name;
            let Some((parent, _)) = name.split_once('.') else {
                continue;
            };
            if !self.targets.contains_key(name) {
                continue;
            }
            let sorts = match column.sort.as_deref() {
                Some(Sort::Fields(fields)) => fields.as_slice(),
                _ => &[],
            };
            for field in column.mapped_search_columns().chain(sorts.iter().copied()) {
                let (relationship, target) =
                    field.name.split_once('.').unwrap_or((parent, field.name));
                let path = field.relative_to(name);
                let Some(relation) = self.relationships.0.get(relationship) else {
                    continue;
                };
                (relation.validate)(field)?;
                if !(relation.has_field)(target)
                    || !layers.allows(&path, true)
                    || registered
                        .and_then(|source| source.only)
                        .is_some_and(|fields| !fields.iter().any(|field| field.name == path))
                    || self
                        .column_cases
                        .get(path.as_str())
                        .is_some_and(|case| case.restricts_view())
                {
                    continue;
                }
                if let Some(attributes) =
                    registered.and_then(|source| source.resource.attributes.as_ref())
                {
                    if readable.is_none() {
                        readable = Some(attributes.names::<M>(access, None)?);
                    }
                    if !readable.as_ref().unwrap().iter().any(|(field, case)| {
                        field.name == path
                            && case.as_ref().is_none_or(|case| !case.restricts_view())
                    }) {
                        continue;
                    }
                }
                self.searchable.insert(path.clone());
                self.targets.entry(path).or_insert(RelatedTarget {
                    relationship,
                    column: Some(target),
                    aggregate: None,
                    table_column: None,
                    query: OnceLock::new(),
                });
            }
        }
        Ok(())
    }

    pub(super) fn can_query(&self, name: &str) -> bool {
        self.targets.contains_key(name)
    }

    pub(super) fn prepare_related(
        &self,
        scope: &Builder<M>,
        names: BTreeSet<&str>,
    ) -> laravel::Result<()> {
        for name in names {
            let Some(target) = self.targets.get(name) else {
                continue;
            };
            if target.query.get().is_some() {
                continue;
            }
            let relation = &self.relationships.0[target.relationship];
            if !relation.queryable {
                self.related_scope.get_or_init(|| scope.clone());
            }
            let query = if let Some(aggregate) = target.aggregate {
                let value = aggregate.expression::<M>(self.context)?;
                RelatedQuery {
                    order: value.clone(),
                    matches: Box::new(move |word| value.clone().contains(word)),
                    values: None,
                }
            } else {
                (relation.field_query)(self.context, target.column.expect("related field"))?
            };
            let _ = target.query.set(query);
        }
        Ok(())
    }

    pub(super) fn related_query(&self, name: &str) -> Option<&RelatedQuery> {
        self.targets.get(name)?.query.get()
    }

    /// How a query builder rule reads a related value or aggregate column that the table reads.
    pub(super) fn related_value(&self, name: &str) -> Option<Related> {
        let target = self.targets.get(name)?;
        target.table_column?;
        // A target never has a view restriction, so rules may also aggregate a path's values.
        let many =
            target.aggregate.is_none() && !self.relationships.0[target.relationship].holds_one;
        Some(if many {
            Related::Values
        } else {
            Related::Value
        })
    }

    /// The count, sum, average, minimum and maximum columns the table reads, with whether each
    /// counts records and the attribute that declares it.
    pub(super) fn number_aggregates(
        &self,
    ) -> impl Iterator<Item = (&'static str, bool, Option<Arc<crate::Attribute>>)> {
        self.targets.values().filter_map(|target| {
            let operation = target.aggregate?.operation;
            let name = target.table_column?;
            matches!(operation, "count" | "sum" | "avg" | "min" | "max")
                .then(|| (name, operation == "count", self.cases.get(name).cloned()))
        })
    }

    fn readable<A>(
        &mut self,
        registered: Option<&DisplaySource<'_, M, A>>,
        access: &A,
        mut requested: BTreeMap<&'static str, AttributeName>,
        aggregates: &BTreeMap<&'static str, &'a Aggregate>,
    ) -> laravel::Result<Vec<AttributeName>> {
        let resource = registered.map(|source| source.resource);
        // The mounted table may have been built from another resource with the same slug.
        if let Some(only) = registered.and_then(|source| source.only) {
            requested.retain(|name, _| only.iter().any(|field| field.name == *name));
        }
        if let Some(table) = resource.and_then(|resource| resource.readable_attributes().1) {
            requested.retain(|name, _| aggregates.contains_key(name) || !table.has_aggregate(name));
        }
        if aggregates
            .values()
            .any(|aggregate| aggregate.column.is_some())
        {
            let denied = resource
                .map(|resource| Aggregate::denied_sources(resource, access))
                .transpose()?
                .unwrap_or_default();
            requested.retain(|name, _| {
                aggregates
                    .get(name)
                    .and_then(|aggregate| aggregate.source())
                    .is_none_or(|source| {
                        !denied.contains(source.as_str())
                            && self
                                .column_cases
                                .get(source.as_str())
                                .is_none_or(|case| !case.restricts_view())
                    })
            });
        }
        let requested = requested.into_values().collect::<Vec<_>>();
        let Some(attributes) = resource.and_then(|resource| resource.attributes.as_ref()) else {
            return Ok(requested);
        };
        let mut names = Vec::new();
        self.declared =
            Attributes::readable::<M>(Some(attributes), access, Some(&requested), |attribute| {
                let field = attribute.field;
                names.push(field);
                if let Some(case) = &attribute.case
                    && (field.name.contains('.')
                        || aggregates.contains_key(field.name)
                        || self.searchable.contains(field.name))
                {
                    self.cases.insert(field.name, Arc::clone(case));
                }
                Ok(())
            })?;
        Ok(names)
    }

    // Filters, sorts and searches use all authorized bindings. Resolve extra inputs only
    // after the manager has selected the columns that will actually render.
    pub(crate) async fn project_columns<A>(
        &mut self,
        registered: Option<&DisplaySource<'_, M, A>>,
        access: &A,
        layers: &ListLayers<'_, A>,
        cells: &[&'a Cell],
        visible: &[usize],
        mut needs_bound: bool,
    ) -> laravel::Result<()> {
        let mut needed = BTreeSet::new();
        let mut requested = BTreeMap::new();
        for &index in visible {
            let cell = cells[index];
            needs_bound |= cell.needs_bound_attributes();
            needed.insert(cell.name.name);
            // The table reads pivot values from each row's link after reading the page.
            if cell.related() && !cell.is_pivot() && layers.allows(cell.name.name, true) {
                requested.insert(cell.name.name, cell.name);
            }
            if let Some(requirements) = &cell.requirements {
                let names = requirements.resolve(self.context).await?;
                for field in &names {
                    field.resolve::<M>()?;
                    if !self.visible.contains(field.name) && layers.allows(field.name, true) {
                        requested.insert(field.name, *field);
                    }
                }
                self.inputs.insert(cell.name.name, names);
            }
        }
        if !needs_bound {
            self.projected = Some(needed);
        }
        if requested.is_empty() {
            return Ok(());
        }
        let aggregates = cells
            .iter()
            .filter_map(|cell| Some((cell.name.name, cell.aggregate.as_ref()?)))
            .collect();
        let names = self.readable(registered, access, requested, &aggregates)?;
        for field in names {
            if let Some(aggregate) = aggregates.get(field.name) {
                if !self.relationships.0.contains_key(aggregate.relationship) {
                    continue;
                }
                self.aggregates.push((field.name, aggregate));
            } else if let Some((relationship, column)) = field.name.split_once('.') {
                if !self
                    .relationships
                    .0
                    .get(relationship)
                    .is_some_and(|relation| (relation.has_field)(column))
                {
                    continue;
                }
                self.paths.push((field.name, relationship, column));
            } else {
                self.private.push(SelectedField::new(field)?);
            }
        }
        Ok(())
    }

    pub(super) fn global_search<A>(
        context: &'a Context,
        resource: &Resource<M, A>,
        access: &A,
        paths: impl Iterator<Item = (&'static str, Option<Arc<crate::Attribute>>)>,
    ) -> Self {
        let mut plan = Self::empty(context);
        plan.relationships = resource.allowed_relationships(access);
        for (path, case) in paths {
            let Some(relation) = plan.relationships.for_path(path) else {
                continue;
            };
            let (relationship, column) = path.split_once('.').expect("related path");
            // Collections can match in SQL but have no bounded projection per result.
            if relation.holds_one {
                plan.paths.push((path, relationship, column));
            }
            // A search must never scan the whole resource to verify Serde visibility.
            if relation.queryable && !case.as_ref().is_some_and(|case| case.restricts_view()) {
                plan.targets.insert(
                    path.to_owned(),
                    RelatedTarget {
                        relationship,
                        column: Some(column),
                        aggregate: None,
                        table_column: None,
                        query: OnceLock::new(),
                    },
                );
            }
            if let Some(case) = case {
                plan.cases.insert(path, case);
            }
        }
        plan
    }

    /// Keeps the `visible` fields and loads the related values that `load` accepts. Each path
    /// must name one field of a relationship the resource allows.
    pub(super) fn data<A>(
        context: &'a Context,
        resource: &Resource<M, A>,
        access: &A,
        visible: BTreeSet<&'static str>,
        paths: &[&'static str],
        cases: BTreeMap<&'static str, Arc<crate::Attribute>>,
        load: impl Fn(&str) -> bool,
    ) -> laravel::Result<Self> {
        let relationships = if paths.is_empty() {
            Relationships(BTreeMap::new())
        } else {
            resource.allowed_relationships(access)
        };
        let mut plan = Self {
            visible,
            relationships,
            cases,
            ..Self::empty(context)
        };
        for &path in paths {
            let (relationship, column) = path
                .split_once('.')
                .filter(|(relationship, column)| {
                    !column.contains('.')
                        && plan
                            .relationships
                            .0
                            .get(relationship)
                            .is_some_and(|relation| (relation.has_field)(column))
                })
                .ok_or_else(|| {
                    laravel::Error::msg(format!(
                        "data source value [{path}] needs a relationship listed in `relationships()`"
                    ))
                })?;
            if load(path) {
                plan.paths.push((path, relationship, column));
            }
        }
        Ok(plan)
    }

    pub(super) fn select_fields(
        &self,
        attributes: &mut Vec<SelectedField<M>>,
        required: &[&'static str],
    ) -> laravel::Result<BTreeSet<&'static str>> {
        // Check serialization of extra targets without exposing them to cells or record URLs.
        let mut search_only = BTreeSet::new();
        for &name in required {
            if self.searchable.contains(name)
                && !attributes.iter().any(|field| field.column.field == name)
            {
                attributes.push(SelectedField::new(name.into())?);
                search_only.insert(name);
            }
        }
        Ok(search_only)
    }

    pub(super) async fn project_related(
        &self,
        models: &[M],
        records: &mut [Record<M::Key>],
        null_if_missing: bool,
        group: Option<&str>,
    ) -> laravel::Result<Option<Vec<Value>>> {
        let mut checks = BTreeMap::<_, BTreeSet<_>>::new();
        let Some(scope) = self.related_scope.get() else {
            return self
                .project_batch(models, records, null_if_missing, &checks, group)
                .await;
        };
        for target in self.targets.values().filter(|target| {
            target.query.get().is_some() && !self.relationships.0[target.relationship].queryable
        }) {
            checks
                .entry(target.relationship)
                .or_default()
                .insert(target.column);
        }
        // Serde may hide a field on any row, even one excluded by the search.
        // Verify the whole scope, loading page values in the same first batch.
        let key = M::META.key;
        let mut batches = scope
            .clone()
            .filter(
                key.expr()
                    .is_not_in(models.iter().map(|model| key.get(model).clone())),
            )
            .order_by(key.expr().asc())
            .chunk(400);
        let mut first = models.to_vec();
        if let Some(others) = batches.try_next().await? {
            first.extend(others);
        }
        let grouped = self
            .project_batch(&first, records, null_if_missing, &checks, group)
            .await?;
        while let Some(others) = batches.try_next().await? {
            self.project_batch(&others, &mut [], false, &checks, None)
                .await?;
        }
        Ok(grouped)
    }

    async fn project_batch(
        &self,
        parents: &[M],
        records: &mut [Record<M::Key>],
        null_if_missing: bool,
        checks: &BTreeMap<&str, BTreeSet<Option<&str>>>,
        group: Option<&str>,
    ) -> laravel::Result<Option<Vec<Value>>> {
        let mut grouped = None;
        let mut names: BTreeSet<_> = checks.keys().copied().collect();
        if !records.is_empty() {
            names.extend(self.paths.iter().map(|path| path.1));
            names.extend(
                self.aggregates
                    .iter()
                    .map(|(_, aggregate)| aggregate.relationship),
            );
        }
        for relationship in names {
            let relation = self.relationships.0.get(relationship).or_abort(404)?;
            let fields = checks.get(relationship);
            let models = if fields.is_some() {
                parents
            } else {
                &parents[..records.len()]
            };
            let paths: Vec<_> = self
                .paths
                .iter()
                .copied()
                .filter(|path| path.1 == relationship)
                .collect();
            let pending: Vec<_> = self
                .aggregates
                .iter()
                .copied()
                .filter(|(_, aggregate)| aggregate.relationship == relationship)
                .collect();
            let calculations = if pending.is_empty() || records.is_empty() {
                None
            } else {
                let mut query = parent_query(self.context, models)?;
                for (index, (name, aggregate)) in pending.iter().enumerate() {
                    let expression = match self.related_query(name) {
                        Some(query) => query.order.clone(),
                        None => aggregate.expression::<M>(self.context)?,
                    };
                    query =
                        query.add_select([expression.alias(format!("filament_aggregate_{index}"))]);
                }
                Some(query)
            };
            let rows = if !relation.queryable || !paths.is_empty() || group == Some(relationship) {
                RelatedRows::All
            } else if pending
                .iter()
                .any(|(_, aggregate)| aggregate.needs_field_type)
            {
                RelatedRows::ForFieldType
            } else {
                RelatedRows::None
            };
            let mut loaded = (relation.load)(self.context, models, calculations, rows).await?;
            if let Some(fields) = fields {
                for value in &loaded.values {
                    if !value.is_null() && fields.iter().any(|field| !publishes(value, *field)) {
                        return Err(invalid_selection("columns"));
                    }
                }
            }
            for (index, row) in loaded.calculations {
                if index >= records.len() {
                    continue;
                }
                for (position, (name, aggregate)) in pending.iter().enumerate() {
                    if !relation.queryable
                        && !loaded.values[index].is_null()
                        && !publishes(&loaded.values[index], aggregate.column)
                        || !self.allows_value(name, &models[index]).await?
                    {
                        continue;
                    }
                    records[index].attributes.insert(
                        (*name).to_owned(),
                        (aggregate.decode)(&row, position + 1, aggregate.column)?,
                    );
                }
            }
            for (path, _, column) in paths {
                for ((record, model), root) in records.iter_mut().zip(&loaded.values).zip(models) {
                    if !self.allows_value(path, root).await? {
                        continue;
                    }
                    if let Some(value) = related_value(model, column) {
                        record.attributes.insert(path.to_owned(), value);
                    } else if null_if_missing {
                        record.attributes.insert(path.to_owned(), Value::Null);
                    }
                }
            }
            if group == Some(relationship) {
                // Reuse the page's related models without publishing the group field to cells.
                loaded.values.truncate(records.len());
                grouped = Some(loaded.values);
            }
        }
        Ok(grouped)
    }

    async fn allows_value(&self, name: &str, model: &M) -> laravel::Result<bool> {
        for case in [
            self.cases.get(name).map(Arc::as_ref),
            self.column_cases.get(name).copied(),
        ]
        .into_iter()
        .flatten()
        {
            if !case
                .view_authorization_response(Some(model))
                .await?
                .allowed()
            {
                return Ok(false);
            }
        }
        Ok(true)
    }
}

impl<M: Model, A> Resource<M, A> {
    /// Allows display reads through the specified native relationships only.
    #[must_use]
    pub fn relationships<Kind>(
        mut self,
        relationships: impl IntoRelationships<M, A, Kind>,
    ) -> Self {
        self.relationships = Some(relationships.into_relationships());
        self
    }

    /// Removes all allowed display relationships.
    #[must_use]
    pub fn without_relationships(mut self) -> Self {
        self.relationships = None;
        self
    }

    /// Confirms that SQL may search, sort and aggregate these allowed relationships
    /// without checking per-record Serde visibility. Does not grant display access.
    #[must_use]
    pub fn queryable_relationships<Kind>(
        mut self,
        relationships: impl IntoRelationships<M, A, Kind>,
    ) -> Self {
        self.queryable_relationships = Some(relationships.into_relationships());
        self
    }

    /// Restores Serde checks for all relationship queries.
    #[must_use]
    pub fn without_queryable_relationships(mut self) -> Self {
        self.queryable_relationships = None;
        self
    }

    pub(super) fn allowed_relationships(&self, access: &A) -> Relationships<M> {
        let mut allowed = self
            .relationships
            .as_ref()
            .map_or_else(|| Relationships(BTreeMap::new()), |rule| (rule.0)(access));
        if let Some(queryable) = &self.queryable_relationships {
            for name in (queryable.0)(access).0.keys() {
                if let Some(relation) = allowed.0.get_mut(name) {
                    relation.queryable = true;
                }
            }
        }
        allowed
    }

    pub(crate) async fn find_viewable(
        &self,
        access: &A,
        key: M::Key,
        use_write_connection: bool,
    ) -> laravel::Result<Option<M>> {
        if !self.can_view_any(access).await? {
            return Ok(None);
        }
        let query = self.scoped(access, Some(&key))?;
        let query = if use_write_connection {
            query.use_write_connection()
        } else {
            query
        };
        let Some(model) = query.find(key).await? else {
            return Ok(None);
        };
        Ok(self.can_view(access, &model).await?.then_some(model))
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    /// Resolves a display subject on demand as the authenticated user.
    #[must_use]
    pub fn get_record_subject(&self, key: impl Into<Prop<M::Key>>) -> Subject
    where
        A: Authenticatable,
    {
        self.record_subject(key.into(), request_user_access::<A>)
    }

    /// Resolves a display subject using verified middleware access.
    #[must_use]
    pub fn get_record_subject_from_extension(&self, key: impl Into<Prop<M::Key>>) -> Subject {
        self.record_subject(key.into(), request_extension_access::<A>)
    }

    fn record_subject(&self, key: Prop<M::Key>, caller: ResolveAccess<A>) -> Subject {
        let slug = self.slug.clone();
        Subject::of::<DisplaySubject>().resolve_using(move |_| {
            let subject = RecordSubject::<M, A> {
                slug: Some(slug.clone()),
                key: Some(key.clone()),
                caller,
                root: OnceLock::new(),
                related: Mutex::default(),
                items: Mutex::default(),
                values: None,
                replaces_data: false,
            };
            async move { Ok(DisplaySubject(Box::new(subject))) }
        })
    }

    // The page or action has already resolved and authorized the record.
    pub(crate) fn view_subject(
        owner: Option<&Self>,
        record: Arc<M>,
        caller: ResolveAccess<A>,
    ) -> RecordSubject<M, A> {
        RecordSubject {
            slug: owner.map(|resource| resource.slug.clone()),
            key: None,
            caller,
            root: OnceLock::from(record),
            related: Mutex::default(),
            items: Mutex::default(),
            values: None,
            replaces_data: false,
        }
    }
}

type ViewItem = (Instance, Arc<Value>);

pub(crate) struct RecordSubject<M: Model, A> {
    slug: Option<String>,
    key: Option<Prop<M::Key>>,
    caller: ResolveAccess<A>,
    root: OnceLock<Arc<M>>,
    related: Mutex<BTreeMap<&'static str, Value>>,
    items: Mutex<BTreeMap<String, Vec<ViewItem>>>,
    pub(crate) values: Option<Map<String, Value>>,
    pub(crate) replaces_data: bool,
}

impl<M: Model + Serialize, A: Send + Sync + 'static> RecordSubject<M, A> {
    fn resource<'a>(&'a self, context: &'a Context) -> laravel::Result<Option<&'a Resource<M, A>>> {
        self.slug
            .as_deref()
            .map(|slug| context.panel.resource(slug))
            .transpose()
    }

    pub(crate) async fn retain_view_values(
        &self,
        context: &Context,
        changed: &mut Map<String, Value>,
        readable: &Map<String, Value>,
    ) -> laravel::Result<()> {
        let resource = self.resource(context)?;
        let access = (self.caller)(context).await?;
        let relationships = resource.map(|resource| resource.allowed_relationships(&access));
        changed.retain(|name, value| {
            if let Some(original) = readable.get(name) {
                if let (Value::Object(values), Value::Object(original)) = (value, original) {
                    values.retain(|name, _| original.contains_key(name));
                }
                return true;
            }
            resource.is_none_or(|resource| resource.attributes.is_none())
                && !name.contains('.')
                && !relationships
                    .as_ref()
                    .is_some_and(|relationships| relationships.0.contains_key(name.as_str()))
                && !M::META.columns.iter().any(|column| {
                    column.name == name
                        || column.field == name
                        || column.relations.contains(&name.as_str())
                })
        });
        Ok(())
    }

    async fn view_relationship(
        &self,
        context: &Context,
        name: &str,
    ) -> laravel::Result<Option<(Relationship<M>, BTreeSet<&'static str>)>> {
        let Some(resource) = self.resource(context)? else {
            return Ok(None);
        };
        let access = (self.caller)(context).await?;
        let Some(relation) = resource.allowed_relationships(&access).0.remove(name) else {
            return Ok(None);
        };
        let columns = (relation.fields)();
        let Some(attributes) = &resource.attributes else {
            return Ok(Some((relation, columns)));
        };
        let model = &**self.root(context, Some(resource), &access).await?;
        let mut readable = BTreeSet::new();
        for (field, case) in attributes.names::<M>(&access, None)? {
            let Some((relationship, column)) = field.name.split_once('.') else {
                continue;
            };
            if relationship != name || !columns.contains(column) {
                continue;
            }
            if let Some(case) = case
                && !case
                    .view_authorization_response(Some(model))
                    .await?
                    .allowed()
            {
                continue;
            }
            readable.insert(column);
        }
        Ok((!readable.is_empty()).then_some((relation, readable)))
    }

    async fn view_rows(
        &self,
        context: &Context,
        here: Context,
        binding: &RelationshipSubject,
    ) -> laravel::Result<Vec<ViewItem>> {
        let mut rows = Vec::new();
        if here.view_display().is_some()
            && let Some((relation, readable)) =
                self.view_relationship(context, binding.name).await?
        {
            let parent = self.root.get().or_abort(404)?;
            for record in (binding.view_items)(here).await? {
                let mut values = (relation.project_item)(parent, record.as_ref())?;
                let Some(columns) = values.as_object_mut() else {
                    continue;
                };
                columns.retain(|name, _| readable.contains(name.as_str()));
                rows.push((record, Arc::new(values)));
            }
        }
        Ok(rows)
    }

    /// Finds the record once, as the caller may view it.
    async fn root(
        &self,
        context: &Context,
        resource: Option<&Resource<M, A>>,
        access: &A,
    ) -> laravel::Result<&Arc<M>> {
        if let Some(key) = &self.key
            && self.root.get().is_none()
        {
            let record = resource
                .or_abort(404)?
                .find_viewable(access, key.resolve(context).await?, false)
                .await?
                .or_abort(404)?;
            let _ = self.root.set(Arc::new(record));
        }
        self.root.get().or_abort(404)
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> ReadDisplay for RecordSubject<M, A> {
    fn view_record(&self) -> Option<(TypeId, Instance)> {
        self.key.is_none().then(|| {
            (
                TypeId::of::<M>(),
                self.root.get().expect("view record").clone() as Instance,
            )
        })
    }

    fn related_projection<'a>(
        &'a self,
        context: &'a Context,
        name: &'a str,
    ) -> BoxFuture<'a, Option<RelatedProjection>> {
        Box::pin(async move {
            let Some((relation, readable)) = self.view_relationship(context, name).await? else {
                return Ok(None);
            };
            let parent = self.root.get().or_abort(404)?.clone();
            let resource = self.resource(context)?;
            let changed = self
                .values
                .as_ref()
                .filter(|_| {
                    self.replaces_data
                        || resource.is_some_and(|resource| resource.attributes.is_some())
                })
                .map(|data| data.get(name).cloned().unwrap_or_default());
            Ok(Some(Box::new(move |record: &dyn Any| {
                let mut values = (relation.project_item)(&parent, record)?;
                if let Some(columns) = values.as_object_mut() {
                    columns.retain(|column, value| {
                        if !readable.contains(column.as_str()) {
                            return false;
                        }
                        if let Some(changed) = &changed {
                            let Some(replacement) = changed.get(column) else {
                                return false;
                            };
                            value.clone_from(replacement);
                        }
                        true
                    });
                }
                Ok(values)
            }) as RelatedProjection))
        })
    }

    fn view_item(&self, path: &str, position: usize) -> Option<ViewItem> {
        lock(&self.items).get(path)?.get(position).cloned()
    }

    fn option_filter<'a>(
        &'a self,
        context: &'a Context,
        name: &'a str,
        key: &'static str,
        title: &'static str,
    ) -> BoxFuture<'a, Option<OptionFilter>> {
        Box::pin(async move {
            let Some((relation, readable)) = self.view_relationship(context, name).await? else {
                return Ok(None);
            };
            if !readable.contains(key) {
                return Ok(None);
            }
            let parent = self.root.get().or_abort(404)?.clone();
            Ok(Some(Box::new(move |item: &dyn Any| {
                let values = (relation.project_item)(&parent, item)?;
                Ok(values.get(key).is_some() && values.get(title).is_some())
            }) as OptionFilter))
        })
    }

    fn read_fields<'a>(&'a self, context: &'a Context, tree: &'a Tree) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let mut fields = Vec::new();
            let mut state = Map::new();
            'fields: for (index, field, path) in tree.state_fields() {
                let here = tree.at(context, index);
                if !field.can_preserve_value(&here).await? {
                    continue;
                }
                if let Some(case) = field.base().attribute_case()
                    && !case.view_access(&here).await?.allowed()
                {
                    continue;
                }
                if let Some(binding) = &field.base().relationship {
                    if !lock(&self.items).contains_key(path) {
                        let rows = self.view_rows(context, here, binding).await?;
                        lock(&self.items).insert(path.to_owned(), rows);
                    }
                    let count = lock(&self.items)[path].len();
                    set_path(
                        &mut state,
                        path,
                        Value::Array(vec![Value::Object(Map::new()); count]),
                    );
                    continue;
                }
                let mut name = field.name().to_owned();
                let association = field.base().association.as_ref();
                if let Some(association) = association
                    && association.foreign().is_none()
                {
                    if here.view_display().is_some() {
                        set_path(&mut state, path, association.linked_value(&here).await?);
                    }
                    continue;
                }
                if let Some(row) = here.view_item_values() {
                    if let Some(value) = row.get(&name)
                        && (match association {
                            Some(association) => association.linked_value(&here).await? == *value,
                            None => true,
                        })
                    {
                        set_path(&mut state, path, value.clone());
                    }
                    continue;
                }
                if let Some(binding) = association
                    .and_then(Association::foreign)
                    .or_else(|| field.base().attribute.as_ref().map(ColumnBinding::name))
                    && let Some(column) =
                        M::META.columns.iter().find(|column| column.name == binding)
                {
                    column.field.clone_into(&mut name);
                }
                for ancestor in tree.ancestors(index) {
                    if tree.entries[ancestor].item.is_some() {
                        continue 'fields;
                    }
                    if let Some(Inner::Node(node)) = tree.entries[ancestor]
                        .component
                        .as_ref()
                        .map(|component| &*component.0)
                        && let Some(relation) = &node.relationship
                    {
                        if !tree.at(context, ancestor).has_subject() {
                            continue 'fields;
                        }
                        name = format!("{}.{name}", relation.name);
                    }
                }
                fields.push((index, path, name, association));
            }
            if fields.is_empty() {
                return Ok(Value::Object(state));
            }
            let paths: Vec<_> = fields
                .iter()
                .map(|(_, _, name, _)| name.as_str().into())
                .collect();
            if let Value::Object(data) = self.read(context, Some(&paths)).await? {
                for (index, path, name, association) in fields {
                    if let Some(value) = get_path(&data, &name) {
                        if let Some(association) = association
                            && association.linked_value(&tree.at(context, index)).await? != *value
                        {
                            continue;
                        }
                        set_path(&mut state, path, value.clone());
                    }
                }
            }
            Ok(Value::Object(state))
        })
    }

    fn read<'a>(
        &'a self,
        context: &'a Context,
        paths: Option<&'a [AttributeName<&'a str>]>,
    ) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let resource = self.resource(context)?;
            let mut values = Map::new();
            if let Some(changed) = &self.values {
                let Some(paths) = paths else {
                    return Ok(Value::Object(changed.clone()));
                };
                for path in paths {
                    let name = path.resolve::<M>()?;
                    if let Some(value) = get_path(changed, name) {
                        set_path(&mut values, name, value.clone());
                    }
                }
                // Inferred relationships aren't part of the root data passed to the
                // mutation. Keep loading them only when a component asks for them.
                if self.replaces_data
                    || resource.is_some_and(|resource| resource.attributes.is_some())
                    || !paths.iter().any(|path| path.name.contains('.'))
                {
                    return Ok(Value::Object(values));
                }
            }
            let access = (self.caller)(context).await?;
            let model = &**self.root(context, resource, &access).await?;
            let (attributes, table) = resource.map_or((None, None), Resource::readable_attributes);
            // The view schema, not the list table, selects display attributes. An explicit
            // resource declaration still limits both the values and callback inputs.
            let names = if self.key.is_none()
                && resource.is_none_or(|resource| resource.attributes.is_none())
            {
                let columns = M::META.columns;
                let requested = paths.map_or_else(
                    || columns.iter().map(|column| column.field.into()).collect(),
                    <[_]>::to_vec,
                );
                let mut names = Vec::new();
                for field in requested {
                    let name = field.resolve::<M>()?;
                    if name.contains('.')
                        || (self.values.is_none()
                            && columns.iter().any(|column| column.field == name))
                    {
                        names.push((field, None));
                    }
                }
                names
            } else if let Some(attributes) = attributes {
                attributes.names::<M>(&access, paths)?
            } else {
                return Ok(Value::Object(Map::new()));
            };
            let relationships = resource.map_or_else(
                || Relationships(BTreeMap::new()),
                |resource| resource.allowed_relationships(&access),
            );
            let mut fields = Vec::new();
            for (field, case) in names {
                if let Some((name, column)) = field.name.split_once('.') {
                    let Some((&name, relation)) = relationships
                        .0
                        .get_key_value(name)
                        .filter(|(_, relation)| (relation.has_field)(column))
                    else {
                        continue;
                    };
                    // The root record decides, as the related record is never loaded for checks.
                    if let Some(case) = &case
                        && !case
                            .view_authorization_response(Some(model))
                            .await?
                            .allowed()
                    {
                        continue;
                    }
                    if !lock(&self.related).contains_key(name) {
                        let mut related = (relation.load)(
                            context,
                            std::slice::from_ref(model),
                            None,
                            RelatedRows::All,
                        )
                        .await?
                        .values;
                        lock(&self.related).insert(name, related.pop().unwrap_or_default());
                    }
                    if let Some(value) = related_value(&lock(&self.related)[name], column) {
                        let branch = values
                            .entry(name)
                            .or_insert_with(|| Value::Object(Map::new()));
                        branch[column] = value;
                    }
                } else if !table.is_some_and(|table| table.has_aggregate(field.name)) {
                    fields.push(SelectedField::new(field)?.with_case(case));
                }
            }
            let mut record = project(model, &fields)?;
            SelectedField::hide_denied(&fields, model, &mut record.attributes).await?;
            values.extend(record.attributes);
            Ok(Value::Object(values))
        })
    }

    fn record<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, (TypeId, Instance)> {
        Box::pin(async move {
            let resource = self.resource(context)?;
            let access = (self.caller)(context).await?;
            let record: Instance = self.root(context, resource, &access).await?.clone();
            Ok((TypeId::of::<M>(), record))
        })
    }
}
