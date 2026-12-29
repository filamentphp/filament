use std::any::{Any, TypeId};
use std::collections::btree_map::Entry;
use std::collections::{BTreeMap, BTreeSet, HashMap};
use std::fmt;
use std::sync::{Arc, Mutex, OnceLock};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::{self, Builder, Expr, FromRow};
use laravel::model::{Eager, Model, Relation};
use laravel_database::db::{BuilderInternals, ConditionInternals, Operator, Test};
use serde::Serialize;
use serde_json::{Map, Value};

use super::{
    AttributeName, Attributes, ListLayers, Record, RecordList, Resource, Rule, SelectedField,
    attribute_value, project, request_extension_access, request_user_access,
};
use crate::actions::exports::ExportColumn;
use crate::forms::{Association, BoxFuture, get_path, set_path};
use crate::infolists::{DisplaySubject, OptionFilter, ReadDisplay, RelatedProjection};
use crate::persistence::model::{ColumnBinding, RelationshipSubject};
use crate::props::Prop;
use crate::schemas::Inner;
use crate::subject::Instance;
use crate::tables::{Cell, ResolveAccess, Table};
use crate::tree::{Tree, lock};
use crate::{Context, Subject};

type With<M> = dyn Fn(&Context, Builder<M>) -> laravel::Result<Builder<M>> + Send + Sync;
pub(super) type Load<M> =
    dyn for<'a> Fn(&'a Context, &'a [M]) -> BoxFuture<'a, Vec<Value>> + Send + Sync;
type GroupValue = dyn Fn(&Context, &str) -> laravel::Result<Expr> + Send + Sync;
type ProjectItem<M> = dyn Fn(&M, &dyn Any) -> laravel::Result<Value> + Send + Sync;

struct Relationship<M> {
    load: Box<Load<M>>,
    group_value: Box<GroupValue>,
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

// Laravel's erased relationship can populate a slot but cannot read the native model
// back from it. Batch the scoped relationship queries, keeping the model for verification.
async fn related<M: Model + Serialize, R: Relation<M>>(
    context: &Context,
    parents: &[M],
    relation: R,
) -> laravel::Result<Vec<Value>> {
    let definition = relation.__relation();
    let models = if definition.parent_setter().is_some() {
        owners(context, parents, relation).await?
    } else {
        singular(context, parents, relation).await?
    };
    parents
        .iter()
        .zip(models)
        .map(|(parent, model)| {
            let Some(model) = model else {
                return Ok(Value::Null);
            };
            published_related(parent, relation, &model)
        })
        .collect()
}

fn published_related<M: Model + Serialize, R: Relation<M>>(
    parent: &M,
    relation: R,
    model: &R::Related,
) -> laravel::Result<Value> {
    let mut record = parent.__without_relations();
    let definition = relation.__relation();
    definition.put(&mut record, vec![model.clone()])?;
    let published = serde_json::to_value(record)?;
    let related = &published[name(relation)];
    let item = if definition.holds_one() {
        related
    } else {
        &related[0]
    };
    if !item.is_object() {
        return Ok(Value::Null);
    }
    let mut verified = Map::new();
    for field in R::Related::META.columns {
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

// Keep Laravel's joins and per-parent selection for has-one and through relationships.
async fn singular<M: Model, R: Relation<M>>(
    context: &Context,
    parents: &[M],
    relation: R,
) -> laravel::Result<Vec<Option<R::Related>>> {
    let definition = relation.__relation();
    let mut queries = Vec::new();
    for (index, parent) in parents.iter().enumerate() {
        #[expect(
            clippy::disallowed_methods,
            reason = "apply the verified tenant to each relationship query"
        )]
        let query = context.scope_query(definition.query(parent))?;
        let columns = R::Related::META
            .columns
            .iter()
            .map(|field| db::col(format!("{}.{}", R::Related::META.table, field.name)))
            .collect::<Vec<_>>();
        queries.push(
            query
                .select_column(R::Related::META.key.expr())
                .select(columns)
                .add_select([db::expr(index.to_string()).alias("filament_parent")])
                .limit(1),
        );
    }
    let mut models = vec![None; queries.len()];
    // Stay below SQLite's compound-select limit even on large pages.
    for batch in queries.chunks(400) {
        for row in db::union_all(batch.iter().cloned())
            .into_query()
            .select()
            .await?
        {
            let index = row.try_get::<String>(row.len() - 1)?.parse::<usize>()?;
            models[index] = Some(R::Related::from_row(&row)?);
        }
    }
    Ok(models)
}

impl<M: Model + Serialize> Relationships<M> {
    fn insert<R: Relation<M>>(&mut self, relation: R) {
        self.0.insert(
            name(relation),
            Relationship {
                load: Box::new(move |context, parents| {
                    Box::pin(related(context, parents, relation))
                }),
                group_value: Box::new(move |context, field| {
                    let column = R::Related::META
                        .columns
                        .iter()
                        .find(|column| column.field == field)
                        .ok_or_else(|| laravel::Error::msg("unknown related grouping field"))?;
                    // Laravel supplies the correlation and relationship constraints. Scope the
                    // scalar read to the same verified tenant as the projected relationship.
                    Ok(relation.__relation().aggregate_subquery(
                        context.new_query::<R::Related>()?.limit(1),
                        db::col(format!("{}.{}", R::Related::META.table, column.name)),
                    ))
                }),
                has_field: Box::new(move |field| {
                    relation.__relation().holds_one()
                        && R::Related::META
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
                    published_related(parent, relation, model)
                }),
            },
        );
    }
}

impl<M> Relationships<M> {
    pub(super) fn group_input(
        mut self,
        context: &Context,
        path: &'static str,
    ) -> laravel::Result<(Expr, Box<Load<M>>)> {
        let (name, field) = path.split_once('.').expect("authorized relationship path");
        let relation = self.0.remove(name).expect("authorized relationship");
        Ok(((relation.group_value)(context, field)?, relation.load))
    }

    /// Whether a value such as `organization.name` names a field of an allowed relationship.
    pub(super) fn allows_path(&self, path: &str) -> bool {
        path.split_once('.').is_some_and(|(relationship, column)| {
            !column.contains('.')
                && self
                    .0
                    .get(relationship)
                    .is_some_and(|relation| (relation.has_field)(column))
        })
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

pub(crate) struct Aggregate {
    relationship: &'static str,
    key: String,
    with: Box<dyn Any + Send + Sync>,
}

impl Aggregate {
    pub(crate) fn new<M: Model, R: Relation<M>>(
        relation: R,
        suffix: &str,
        load: impl Fn(Builder<M>, Eager<M, R::Related>) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        let relationship = name(relation);
        let with: Box<With<M>> = Box::new(move |context, query| {
            Ok(load(query, relation.query(context.tenant_scope()?)))
        });
        Self {
            relationship,
            key: format!("{relationship}_{suffix}"),
            with: Box::new(with),
        }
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
    pub(super) searchable: BTreeSet<&'static str>,
    pub(crate) inputs: BTreeMap<&'static str, Vec<AttributeName>>,
    pub(super) private: Vec<SelectedField<M>>,
    relationships: Relationships<M>,
    paths: Vec<(&'static str, &'static str, &'static str)>,
    /// Check search targets without a record and related paths against the root record.
    cases: BTreeMap<&'static str, Arc<crate::Attribute>>,
    aggregates: Vec<(&'static str, &'a Aggregate)>,
}

impl<'a, M: Model + Serialize> DisplayPlan<'a, M> {
    pub(crate) async fn export_columns<A>(
        context: &Context,
        resource: &Resource<M, A>,
        access: &A,
        layers: ListLayers<'_, A>,
        only: Option<&[AttributeName]>,
        columns: Vec<ExportColumn>,
    ) -> laravel::Result<Vec<ExportColumn>> {
        let (declared, readable) = Attributes::access::<M>(resource.attributes.as_ref(), access)?;
        let (_, table) = resource.readable_attributes();
        let relationships = resource.allowed_relationships(access);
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
            if !layers.selects(name)
                || only.is_some_and(|fields| !fields.iter().any(|field| field.name == name))
                || !readable.contains(name)
                    && (declared.contains(name)
                        || resource.attributes.is_some() && column.state.is_none())
            {
                continue;
            }
            if let Some(aggregate) = &cell.aggregate {
                if !relationships.0.contains_key(aggregate.relationship) {
                    continue;
                }
            } else if table.is_some_and(|table| table.has_aggregate(name))
                || name.contains('.') && !relationships.allows_path(name)
            {
                continue;
            }
            if column.allowed::<M>(context, None).await? {
                allowed.push(column);
            }
        }
        Ok(allowed)
    }

    pub(crate) fn export<A>(
        context: &'a Context,
        resource: &Resource<M, A>,
        access: &A,
        columns: &'a [ExportColumn],
    ) -> laravel::Result<Self> {
        let paths: Vec<_> = columns
            .iter()
            .map(ExportColumn::name)
            .filter(|name| name.contains('.'))
            .collect();
        let mut plan = Self::data(
            context,
            resource,
            access,
            BTreeSet::new(),
            &paths,
            BTreeMap::new(),
            |_| true,
        )?;
        for column in columns {
            let cell = &column.column.cell;
            if let Some(aggregate) = &cell.aggregate {
                plan.aggregates.push((column.name(), aggregate));
            } else if !column.name().contains('.')
                && (column.state.is_none()
                    || M::META
                        .columns
                        .iter()
                        .any(|field| field.field == column.name()))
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
            let mut record = project(model, &self.private)?;
            self.project(model, &mut record.attributes)?;
            records.push(record);
        }
        self.project_related(models, &mut records, true).await?;
        Ok(records)
    }

    pub(crate) async fn new<A>(
        context: &'a Context,
        registered: Option<&DisplaySource<'_, M, A>>,
        access: &A,
        table: &Table<A>,
        layers: &ListLayers<'_, A>,
    ) -> laravel::Result<Self> {
        let mut plan = Self {
            context,
            declared: BTreeSet::new(),
            visible: BTreeSet::new(),
            projected: None,
            searchable: BTreeSet::new(),
            inputs: BTreeMap::new(),
            private: Vec::new(),
            relationships: Relationships(BTreeMap::new()),
            paths: Vec::new(),
            cases: BTreeMap::new(),
            aggregates: Vec::new(),
        };
        let mut requested = BTreeMap::new();
        for column in &table.columns {
            let cell = &column.cell;
            cell.name.resolve::<M>()?;
            if cell.bound() && layers.allows(cell.name.name, false) {
                requested.insert(cell.name.name, cell.name);
                plan.visible.insert(cell.name.name);
            }
        }
        for field in table.search_columns() {
            let name = field.resolve::<M>()?;
            if !name.contains('.') && !table.has_aggregate(name) && layers.allows(name, true) {
                requested.entry(field.name).or_insert(field);
                plan.searchable.insert(field.name);
            }
        }
        let allowed: BTreeSet<_> = plan
            .readable(registered, access, requested, &BTreeMap::new())?
            .into_iter()
            .map(|field| field.name)
            .collect();
        plan.visible.retain(|name| allowed.contains(name));
        plan.searchable.retain(|name| allowed.contains(name));
        for (name, case) in &plan.cases {
            if !case
                .view_authorization_response(None::<&M>)
                .await?
                .allowed()
            {
                plan.searchable.remove(name);
            }
        }
        Ok(plan)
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
                    && (field.name.contains('.') || self.searchable.contains(field.name))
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
        checks_selection: bool,
    ) -> laravel::Result<()> {
        let mut needed = BTreeSet::new();
        let mut requested = BTreeMap::new();
        let mut needs_bound = checks_selection;
        for &index in visible {
            let cell = cells[index];
            needs_bound |= cell.needs_bound_attributes();
            needed.insert(cell.name.name);
            if cell.related() && layers.allows(cell.name.name, true) {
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
        if let Some(source) = registered
            && names
                .iter()
                .any(|field| field.name.contains('.') || aggregates.contains_key(field.name))
        {
            self.relationships = source.resource.allowed_relationships(access);
        }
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
            context,
            declared: BTreeSet::new(),
            visible,
            projected: None,
            searchable: BTreeSet::new(),
            inputs: BTreeMap::new(),
            private: Vec::new(),
            relationships,
            paths: Vec::new(),
            cases,
            aggregates: Vec::new(),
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

    pub(crate) fn apply_aggregates(&self, mut query: Builder<M>) -> laravel::Result<Builder<M>> {
        let mut summaries = BTreeSet::new();
        for (_, aggregate) in &self.aggregates {
            let with = aggregate
                .with
                .downcast_ref::<Box<With<M>>>()
                .ok_or_else(|| {
                    laravel::Error::msg("aggregate must belong to the resource model")
                })?;
            if summaries.insert(&aggregate.key) {
                query = with(self.context, query)?;
            }
        }
        Ok(query)
    }

    pub(super) async fn project_related(
        &self,
        models: &[M],
        records: &mut [Record<M::Key>],
        null_if_missing: bool,
    ) -> laravel::Result<()> {
        let mut loaded = BTreeMap::new();
        for &(path, relationship, column) in &self.paths {
            let related = match loaded.entry(relationship) {
                Entry::Occupied(entry) => entry.into_mut(),
                Entry::Vacant(entry) => entry
                    .insert((self.relationships.0[relationship].load)(self.context, models).await?),
            };
            for ((record, model), root) in records.iter_mut().zip(related).zip(models) {
                if let Some(case) = self.cases.get(path)
                    && !case
                        .view_authorization_response(Some(root))
                        .await?
                        .allowed()
                {
                    continue;
                }
                if let Some(value) = model.get(column) {
                    record.attributes.insert(path.to_owned(), value.clone());
                } else if null_if_missing {
                    record.attributes.insert(path.to_owned(), Value::Null);
                }
            }
        }
        Ok(())
    }

    pub(super) fn project(
        &self,
        model: &M,
        values: &mut Map<String, Value>,
    ) -> laravel::Result<()> {
        if !self.aggregates.is_empty() {
            let published = serde_json::to_value(model)?;
            for &(name, aggregate) in &self.aggregates {
                if let Some(value) = published.get(&aggregate.key) {
                    values.insert(name.to_owned(), value.clone());
                }
            }
        }
        Ok(())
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

    pub(super) fn allowed_relationships(&self, access: &A) -> Relationships<M> {
        self.relationships
            .as_ref()
            .map_or_else(|| Relationships(BTreeMap::new()), |rule| (rule.0)(access))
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
                slug: slug.clone(),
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
}

impl<M: Model + Serialize, A: Authenticatable> Resource<M, A> {
    // View actions have already resolved and authorized the record through this resource.
    pub(crate) fn view_subject(&self, record: Arc<M>) -> RecordSubject<M, A> {
        RecordSubject {
            slug: self.slug.clone(),
            key: None,
            caller: request_user_access::<A>,
            root: OnceLock::from(record),
            related: Mutex::default(),
            items: Mutex::default(),
            values: None,
            replaces_data: false,
        }
    }

    pub(crate) async fn view_heading(&self, context: &Context) -> laravel::Result<String> {
        let mut label = self.title_case_label();
        if let Some(attribute) = self.record_title_attribute {
            let record = context.subject::<M>()?.or_abort(404)?;
            let values = self
                .view_subject(record)
                .read(context, Some(&[attribute]))
                .await?;
            if let Some(value) = values
                .as_object()
                .and_then(|values| get_path(values, attribute.name))
            {
                match value {
                    Value::String(title) if !title.trim().is_empty() => label.clone_from(title),
                    Value::Number(_) | Value::Bool(_) => label = value.to_string(),
                    _ => {}
                }
            }
        }
        Ok(crate::localization::replace(
            "filament-actions::view.single.modal.heading",
            &[("label", label)],
        ))
    }
}

type ViewItem = (Instance, Arc<Value>);

pub(crate) struct RecordSubject<M: Model, A> {
    slug: String,
    key: Option<Prop<M::Key>>,
    caller: ResolveAccess<A>,
    root: OnceLock<Arc<M>>,
    related: Mutex<BTreeMap<&'static str, Value>>,
    items: Mutex<BTreeMap<String, Vec<ViewItem>>>,
    pub(crate) values: Option<Map<String, Value>>,
    pub(crate) replaces_data: bool,
}

impl<M: Model + Serialize, A: Send + Sync + 'static> RecordSubject<M, A> {
    pub(crate) async fn retain_view_values(
        &self,
        context: &Context,
        changed: &mut Map<String, Value>,
        readable: &Map<String, Value>,
    ) -> laravel::Result<()> {
        let resource = context.panel.resource::<M, A>(&self.slug)?;
        let access = (self.caller)(context).await?;
        let relationships = resource.allowed_relationships(&access);
        changed.retain(|name, value| {
            if let Some(original) = readable.get(name) {
                if let (Value::Object(values), Value::Object(original)) = (value, original) {
                    values.retain(|name, _| original.contains_key(name));
                }
                return true;
            }
            resource.attributes.is_none()
                && !name.contains('.')
                && !relationships.0.contains_key(name.as_str())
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
        let resource = context.panel.resource::<M, A>(&self.slug)?;
        let access = (self.caller)(context).await?;
        let Some(relation) = resource.allowed_relationships(&access).0.remove(name) else {
            return Ok(None);
        };
        let columns = (relation.fields)();
        let Some(attributes) = &resource.attributes else {
            return Ok(Some((relation, columns)));
        };
        let model = &**self.root(context, resource, &access).await?;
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
        resource: &Resource<M, A>,
        access: &A,
    ) -> laravel::Result<&Arc<M>> {
        if let Some(key) = &self.key
            && self.root.get().is_none()
        {
            let record = resource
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
            let resource = context.panel.resource::<M, A>(&self.slug)?;
            let changed = self
                .values
                .as_ref()
                .filter(|_| self.replaces_data || resource.attributes.is_some())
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
            let resource = context.panel.resource::<M, A>(&self.slug)?;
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
                    || resource.attributes.is_some()
                    || !paths.iter().any(|path| path.name.contains('.'))
                {
                    return Ok(Value::Object(values));
                }
            }
            let access = (self.caller)(context).await?;
            let model = &**self.root(context, resource, &access).await?;
            let (attributes, table) = resource.readable_attributes();
            // The view schema, not the list table, selects display attributes. An explicit
            // resource declaration still limits both the values and callback inputs.
            let names = if self.key.is_none() && resource.attributes.is_none() {
                let requested = paths.map_or_else(
                    || {
                        M::META
                            .columns
                            .iter()
                            .map(|column| column.field.into())
                            .collect()
                    },
                    <[_]>::to_vec,
                );
                let mut names = Vec::new();
                for field in requested {
                    let name = field.resolve::<M>()?;
                    if name.contains('.')
                        || (self.values.is_none()
                            && M::META.columns.iter().any(|column| column.field == name))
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
            let relationships = resource.allowed_relationships(&access);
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
                        let mut related =
                            (relation.load)(context, std::slice::from_ref(model)).await?;
                        lock(&self.related).insert(name, related.pop().unwrap_or_default());
                    }
                    if let Some(value) = lock(&self.related)[name].get(column) {
                        let branch = values
                            .entry(name)
                            .or_insert_with(|| Value::Object(Map::new()));
                        branch[column] = value.clone();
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
            let resource = context.panel.resource::<M, A>(&self.slug)?;
            let access = (self.caller)(context).await?;
            let record: Instance = self.root(context, resource, &access).await?.clone();
            Ok((TypeId::of::<M>(), record))
        })
    }
}
