use std::any::{Any, TypeId};
use std::collections::btree_map::Entry;
use std::collections::{BTreeMap, BTreeSet, HashMap};
use std::fmt;
use std::sync::{Arc, Mutex, OnceLock};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::{self, Builder, FromRow};
use laravel::model::{Eager, Model, Relation};
use laravel_database::db::{BuilderInternals, ConditionInternals, Operator, Test};
use serde::Serialize;
use serde_json::{Map, Value};

use super::{
    AttributeName, Attributes, ListLayers, Record, RecordList, Resource, Rule, SelectedField,
    attribute_value, project, request_extension_access, request_user_access,
};
use crate::forms::BoxFuture;
use crate::infolists::{DisplaySubject, ReadDisplay};
use crate::props::Prop;
use crate::subject::Instance;
use crate::tables::{Cell, ResolveAccess};
use crate::tree::lock;
use crate::{Context, Subject};

type With<M> = dyn Fn(&Context, Builder<M>) -> laravel::Result<Builder<M>> + Send + Sync;
type Load<M> = dyn for<'a> Fn(&'a Context, &'a [M]) -> BoxFuture<'a, Vec<Value>> + Send + Sync;

struct Relationship<M> {
    load: Box<Load<M>>,
    has_field: Box<dyn Fn(&str) -> bool + Send + Sync>,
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
    let name = name(relation);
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
            let mut record = parent.__without_relations();
            definition.put(&mut record, vec![model.clone()])?;
            let published = serde_json::to_value(record)?;
            let mut verified = Map::new();
            for field in R::Related::META.columns {
                if let Some(value) = published[name].get(field.field)
                    && attribute_value((field.value)(&model))? == *value
                {
                    verified.insert(field.field.to_owned(), value.clone());
                }
            }
            Ok(Value::Object(verified))
        })
        .collect()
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
                has_field: Box::new(move |field| {
                    relation.__relation().holds_one()
                        && R::Related::META
                            .columns
                            .iter()
                            .any(|column| column.field == field)
                }),
            },
        );
    }
}

impl<M> Relationships<M> {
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
    pub(super) only: Option<&'a [AttributeName]>,
    pub(crate) named: Option<&'a RecordList<A>>,
    pub(crate) tab: Option<(&'a str, Option<&'a str>)>,
}

pub(crate) struct DisplayPlan<'a, M: Model> {
    context: &'a Context,
    pub(super) declared: BTreeSet<&'static str>,
    pub(crate) visible: BTreeSet<&'static str>,
    pub(crate) inputs: BTreeMap<&'static str, Vec<AttributeName>>,
    pub(super) private: Vec<SelectedField<M>>,
    relationships: Relationships<M>,
    paths: Vec<(&'static str, &'static str, &'static str)>,
    /// The definitions of related paths, checked against the root record.
    cases: BTreeMap<&'static str, Arc<crate::Attribute>>,
    aggregates: Vec<(&'static str, &'a Aggregate)>,
}

impl<'a, M: Model + Serialize> DisplayPlan<'a, M> {
    pub(crate) async fn new<A>(
        context: &'a Context,
        registered: Option<DisplaySource<'_, M, A>>,
        access: &A,
        layers: ListLayers<'_, A>,
        cells: &[&'a Cell],
        opening: bool,
    ) -> laravel::Result<Self> {
        let resource = registered.as_ref().map(|source| source.resource);
        let mut plan = Self {
            context,
            declared: BTreeSet::new(),
            visible: BTreeSet::new(),
            inputs: BTreeMap::new(),
            private: Vec::new(),
            relationships: Relationships(BTreeMap::new()),
            paths: Vec::new(),
            cases: BTreeMap::new(),
            aggregates: Vec::new(),
        };
        let mut requested = BTreeMap::new();
        let mut aggregates = BTreeMap::new();
        for cell in cells {
            cell.name.resolve::<M>()?;
            if cell.bound() && layers.allows(cell.name.name, false) {
                requested.insert(cell.name.name, cell.name);
                plan.visible.insert(cell.name.name);
            }
            if !opening && cell.related() && layers.allows(cell.name.name, true) {
                requested.insert(cell.name.name, cell.name);
                if let Some(aggregate) = &cell.aggregate {
                    aggregates.insert(cell.name.name, aggregate);
                }
            }
            if !opening && let Some(requirements) = &cell.requirements {
                let names = requirements.resolve(context).await?;
                for field in &names {
                    field.resolve::<M>()?;
                    if layers.allows(field.name, true) {
                        requested.insert(field.name, *field);
                    }
                }
                plan.inputs.insert(cell.name.name, names);
            }
        }
        // The mounted table may have been built from another resource with the same slug.
        if let Some(only) = registered.and_then(|source| source.only) {
            requested.retain(|name, _| only.iter().any(|field| field.name == *name));
        }
        if let Some(table) = resource.and_then(|resource| resource.readable_attributes().1) {
            requested.retain(|name, _| aggregates.contains_key(name) || !table.has_aggregate(name));
        }
        let names: Vec<_> = requested.into_values().collect();
        let names = if let Some(attributes) =
            resource.and_then(|resource| resource.attributes.as_ref())
        {
            let mut readable = Vec::new();
            plan.declared =
                Attributes::readable::<M>(Some(attributes), access, Some(&names), |attribute| {
                    let field = attribute.field;
                    if let Some(case) = &attribute.case
                        && field.name.contains('.')
                    {
                        plan.cases.insert(field.name, Arc::clone(case));
                    }
                    readable.push(field);
                    Ok(())
                })?;
            readable
        } else {
            names
        };
        if let Some(resource) = resource
            && names
                .iter()
                .any(|field| field.name.contains('.') || aggregates.contains_key(field.name))
        {
            plan.relationships = resource.allowed_relationships(access);
        }
        let mut allowed = BTreeSet::new();
        for field in names {
            if let Some(aggregate) = aggregates.get(field.name) {
                if !plan.relationships.0.contains_key(aggregate.relationship) {
                    continue;
                }
                plan.aggregates.push((field.name, aggregate));
            } else if let Some((relationship, column)) = field.name.split_once('.') {
                if !plan
                    .relationships
                    .0
                    .get(relationship)
                    .is_some_and(|relation| (relation.has_field)(column))
                {
                    continue;
                }
                plan.paths.push((field.name, relationship, column));
            } else if !plan.visible.contains(field.name) {
                plan.private.push(SelectedField::new(field)?);
            }
            allowed.insert(field.name);
        }
        plan.visible.retain(|name| allowed.contains(name));
        Ok(plan)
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

    pub(super) fn apply(&self, mut query: Builder<M>) -> laravel::Result<Builder<M>> {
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

    fn allowed_relationships(&self, access: &A) -> Relationships<M> {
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
                key: key.clone(),
                caller,
                root: OnceLock::new(),
                related: Mutex::default(),
            };
            async move { Ok(DisplaySubject(Box::new(subject))) }
        })
    }
}

struct RecordSubject<M: Model, A> {
    slug: String,
    key: Prop<M::Key>,
    caller: ResolveAccess<A>,
    root: OnceLock<Arc<M>>,
    related: Mutex<BTreeMap<&'static str, Value>>,
}

impl<M: Model + Serialize, A: Send + Sync + 'static> RecordSubject<M, A> {
    /// Finds the record once, as the caller may view it.
    async fn root(
        &self,
        context: &Context,
        resource: &Resource<M, A>,
        access: &A,
    ) -> laravel::Result<&Arc<M>> {
        if self.root.get().is_none() {
            let record = resource
                .find_viewable(access, self.key.resolve(context).await?, false)
                .await?
                .or_abort(404)?;
            let _ = self.root.set(Arc::new(record));
        }
        self.root.get().or_abort(404)
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> ReadDisplay for RecordSubject<M, A> {
    fn read<'a>(
        &'a self,
        context: &'a Context,
        paths: Option<&'a [AttributeName<&'a str>]>,
    ) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let resource = context.panel.resource::<M, A>(&self.slug)?;
            let access = (self.caller)(context).await?;
            let model = &**self.root(context, resource, &access).await?;
            let (Some(attributes), table) = resource.readable_attributes() else {
                return Ok(Value::Object(Map::new()));
            };
            let names = attributes.names::<M>(&access, paths)?;
            let relationships = resource.allowed_relationships(&access);
            let mut fields = Vec::new();
            let mut values = Map::new();
            for (field, case) in names {
                if let Some((name, column)) = field.name.split_once('.') {
                    let Some(relation) = relationships
                        .0
                        .get(name)
                        .filter(|relation| (relation.has_field)(column))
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
