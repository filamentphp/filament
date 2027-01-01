//! Opt-in persistence of a form's root record and its relationships.

mod linked;

use std::any::{Any, TypeId};
use std::collections::{HashMap, HashSet};
use std::fmt;
use std::future::Future;
use std::sync::{Arc, OnceLock};

use laravel::db::{self, Builder, IntoExpr};
use laravel::model::{
    AnyRelation, Column, CreateBuilder, Model, ModelNotFound, Morph, MorphType, Relation,
    UpdateBuilder,
};
use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use super::PersistentForm;
use super::edit::{EditSnapshot, StructureConflict, item, singular_path};
use crate::actions::{ActionFailed, Membership, Pending, PivotAttributes};
#[cfg(feature = "agents")]
use crate::collaboration::audience::record_target;
use crate::context::PersistenceMode;
use crate::forms::{
    Association, CallbackFuture, FormState, ItemPermissions, RESOLVE_LIMIT, get_path, join,
    set_path, submitted_anyway,
};
use crate::history::Change;
use crate::infolists::EntryScope;
use crate::models::TenantOwnership;
use crate::props::Prop;
use crate::schemas::{Component, Inner};
use crate::subject::Instance;
use crate::tree::{self, Children, Mode, Tree};
use crate::{Context, Schema, Subject};
use linked::{Choice, Descriptor, Linked};
pub use linked::{LayoutRelationship, RelationshipPersistence};
pub(crate) use linked::{LinkValues, LinkedSubject};

type Authorize = Arc<dyn Fn(Context, Operation) -> CallbackFuture<()> + Send + Sync>;
type ReadCheck = dyn Fn(Context) -> CallbackFuture<()> + Send + Sync;
type AfterSave = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;
type Save<M> = Arc<dyn Fn(Context, Value) -> CallbackFuture<M> + Send + Sync>;
type Create<M> = Arc<dyn Fn(Context, CreateBuilder<M>) -> CallbackFuture<M> + Send + Sync>;
pub(crate) type Prepare<M> =
    Arc<dyn Fn(Context, CreateBuilder<M>) -> CallbackFuture<CreateBuilder<M>> + Send + Sync>;
type AfterRootWrite<M> = Arc<dyn Fn(Context, M, bool) -> CallbackFuture<()> + Send + Sync>;
type Generation<M> = Arc<dyn Fn(&M) -> Value + Send + Sync>;
type LoadRelated<M> = Arc<dyn Fn(Context, M, String, &str) -> CallbackFuture<Value> + Send + Sync>;
type PrepareRelated<M> =
    Arc<dyn Fn(Context, M, Value) -> CallbackFuture<CallbackFuture<()>> + Send + Sync>;
type CheckRelated<M> = Arc<dyn Fn(Context, M) -> CallbackFuture<()> + Send + Sync>;
type CaptureRelated<M> = Arc<dyn Fn(Context, M, String) -> CallbackFuture<()> + Send + Sync>;
type RemoveRelated<M> = Arc<dyn Fn(Context, M) -> CallbackFuture<()> + Send + Sync>;
type Check = Arc<dyn Fn() -> laravel::Result<()> + Send + Sync>;
type AfterWrite = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<()> + Send + Sync>;
type MutateData =
    Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<Map<String, Value>> + Send + Sync>;
type MutateAction<M> =
    Arc<dyn Fn(Context, SaveData<M>) -> CallbackFuture<SaveData<M>> + Send + Sync>;
type LockQuery<M> = Arc<dyn Fn(Context) -> CallbackFuture<Builder<M>> + Send + Sync>;
type Parent<M> =
    Arc<dyn Fn(Context, Option<M>, Operation) -> CallbackFuture<Membership<M>> + Send + Sync>;
type ModifyQuery<M> = Arc<dyn Fn(Builder<M>) -> Builder<M> + Send + Sync>;
type ModifyRecords<M> = Arc<dyn Fn(Vec<M>) -> Vec<M> + Send + Sync>;

/// A component's native relationship and the [`ModelPersistence`] that
/// `relationship_persistence()` gives it, in either order. Both keep their model types
/// erased, so a persistence for another model than the related one is a startup problem.
#[derive(Clone, Default)]
pub(crate) struct RelationshipBinding(Option<Arc<Binding>>);

/// Behind one pointer, since every layout component holds a [`RelationshipBinding`].
#[derive(Clone, Default)]
struct Binding {
    bind: Option<Arc<BindRelationship>>,
    persistence: Option<RelationshipPersistence>,
    related_model: Option<(TypeId, Choice)>,
}

type BindRelationship =
    dyn Fn(Option<&OrderColumn>, &Binding) -> (RelationshipSubject, Option<String>) + Send + Sync;

impl RelationshipBinding {
    /// Sets the native relationship, a collection's or a singular one's.
    pub(crate) fn relation<M: Model, N: Model, R>(&mut self, relation: R, collection: bool)
    where
        R: Relation<M, Related = N> + Fn(&M) -> Builder<N>,
    {
        Arc::make_mut(self.0.get_or_insert_default()).bind = Some(Arc::new(
            move |order, binding| {
                let (mut persistence, problem) = match &binding.persistence {
                    None => (ModelPersistence::<N>::new(), None),
                    Some(persistence) => match persistence.single::<N>() {
                        Some(persistence) => (persistence.clone(), None),
                        None => (
                            ModelPersistence::new(),
                            Some(format!(
                                "its relationship_persistence() is for the {} model, but the relationship's related model is {}",
                                persistence.names(),
                                short_type_name::<N>()
                            )),
                        ),
                    },
                };
                let problem =
                    unsupported_relationship(relation.__relation(), collection).or(problem);
                let problem = problem.or_else(|| {
                    binding.related_model.as_ref().map(|_| {
                        "relationship_related_model() requires a morph_to relationship".to_owned()
                    })
                });
                let problem = problem.or_else(|| {
                    (persistence.after_save.is_some() || persistence.create.is_some()).then(|| {
                        "related persistence cannot configure an after_save or create_using hook"
                            .to_owned()
                    })
                });
                // A filtered-out record would leave a singular relationship looking empty, so
                // saving would add a second record.
                let problem = problem.or_else(|| {
                    (!collection
                        && (persistence.modify_query.is_some()
                            || persistence.modify_records.is_some()))
                    .then(|| {
                        "a singular relationship doesn't support modify_query_using() or modify_records_using()".to_owned()
                    })
                });
                persistence.order_column = order
                    .and_then(|order| order.0.downcast_ref::<Arc<dyn Attribute<N>>>().cloned());
                let problem = problem.or_else(|| {
                    (order.is_some() && persistence.order_column.is_none()).then(|| {
                        "order_column() needs a column of the relationship's related model"
                            .to_owned()
                    })
                });
                (
                    RelationshipSubject::new(relation, persistence, collection),
                    problem,
                )
            },
        ));
    }

    /// Adds child checks, server values, hooks or a custom save to the relationship.
    pub(crate) fn persistence(&mut self, persistence: impl Into<RelationshipPersistence>) {
        Arc::make_mut(self.0.get_or_insert_default()).persistence = Some(persistence.into());
    }

    pub(crate) fn related_model<
        E: Morph,
        T: Into<Option<MorphType<E>>> + Clone + Send + Sync + 'static,
    >(
        &mut self,
        model: Prop<T>,
    ) {
        let choice: Choice = Arc::new(move |context| {
            let model = model.clone();
            Box::pin(async move { Ok(model.resolve(&context).await?.into().map(MorphType::name)) })
        });
        Arc::make_mut(self.0.get_or_insert_default()).related_model =
            Some((TypeId::of::<E>(), choice));
    }

    pub(crate) fn without_related_model(&mut self) {
        Arc::make_mut(self.0.get_or_insert_default()).related_model = None;
    }

    /// The bound relationship, with `order` as its persistence's order column, or `None`
    /// without a relationship.
    pub(crate) fn subject(&self, order: Option<&OrderColumn>) -> Option<Arc<RelationshipSubject>> {
        let binding = self.0.as_deref()?;
        let bind = binding.bind.as_ref()?;
        Some(Arc::new(bind(order, binding).0))
    }

    /// Problems with the persistence or order column for this relationship.
    pub(crate) fn problems(&self, order: Option<&OrderColumn>) -> Vec<String> {
        let Some(binding) = self.0.as_deref() else {
            return Vec::new();
        };
        match (&binding.bind, &binding.persistence) {
            (None, Some(_)) => {
                vec!["it has relationship_persistence() without relationship()".to_owned()]
            }
            (Some(bind), _) => bind(order, binding).1.into_iter().collect(),
            (None, None) if binding.related_model.is_some() => {
                vec!["it has relationship_related_model() without relationship()".to_owned()]
            }
            _ => Vec::new(),
        }
    }
}

impl fmt::Debug for RelationshipBinding {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RelationshipBinding")
            .finish_non_exhaustive()
    }
}

/// The name of the type `T` without its module path, such as `Comment`.
fn short_type_name<T>() -> &'static str {
    let name = std::any::type_name::<T>();
    name.rsplit("::").next().unwrap_or(name)
}

/// An integer column of a repeater's related model that stores each item's position, which
/// [`Repeater::order_column`](crate::forms::Repeater::order_column) takes, such as
/// `Comment::position`.
#[derive(Clone)]
pub struct OrderColumn(Arc<dyn std::any::Any + Send + Sync>);

impl<N, T> From<Column<N, T>> for OrderColumn
where
    N: Model,
    T: Serialize + DeserializeOwned + IntoExpr + TryFrom<usize> + Clone + Send + Sync + 'static,
{
    fn from(column: Column<N, T>) -> Self {
        let attribute: Arc<dyn Attribute<N>> = Arc::new(MappedColumn {
            path: None,
            column,
            value: None,
        });
        Self(Arc::new(attribute))
    }
}

impl fmt::Debug for OrderColumn {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("OrderColumn")
            .finish_non_exhaustive()
    }
}

/// Record access checked by the root or an optional child persistence authorizer.
/// These operations are not UI modes or application-defined policy abilities.
#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub enum Operation {
    /// Reading a record into form state or callback context.
    Read,
    /// Creating a new record.
    Create,
    /// Updating an existing record.
    Update,
    /// Removing an owned related record.
    Delete,
}

/// Validated form values and typed model attributes added by a create or edit action.
pub struct SaveData<M> {
    values: Map<String, Value>,
    attributes: Vec<Arc<dyn Attribute<M>>>,
}

impl SaveData<crate::resources::Record<String>> {
    pub(crate) fn source(values: Map<String, Value>) -> Self {
        Self {
            values,
            attributes: Vec::new(),
        }
    }

    pub(crate) fn into_values(self) -> Map<String, Value> {
        self.values
    }
}

impl<M: Model> SaveData<M> {
    /// Adds a server-controlled column, including one not present in the form.
    ///
    /// # Errors
    /// Returns an error if the value cannot be serialized.
    pub fn set<T>(&mut self, column: Column<M, T>, value: T) -> laravel::Result<()>
    where
        T: Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync + 'static,
    {
        let path = column.name().to_owned();
        self.values
            .insert(path.clone(), serde_json::to_value(value)?);
        self.attributes.push(Arc::new(MappedColumn {
            path: Some(path),
            column,
            value: None,
        }));
        Ok(())
    }
}

impl<M> std::ops::Deref for SaveData<M> {
    type Target = Map<String, Value>;

    fn deref(&self) -> &Self::Target {
        &self.values
    }
}

impl<M> std::ops::DerefMut for SaveData<M> {
    fn deref_mut(&mut self) -> &mut Self::Target {
        &mut self.values
    }
}

impl<M> fmt::Debug for SaveData<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("SaveData").finish_non_exhaustive()
    }
}

#[doc(hidden)]
#[derive(Clone)]
pub struct WriteHooks<M> {
    pub(crate) mutate_action: Option<MutateAction<M>>,
    pub(crate) before_write: Option<AfterSave>,
    pub(crate) after_write: Option<AfterRootWrite<M>>,
}

impl<M> Default for WriteHooks<M> {
    fn default() -> Self {
        Self {
            mutate_action: None,
            before_write: None,
            after_write: None,
        }
    }
}

impl<M> fmt::Debug for WriteHooks<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("WriteHooks").finish_non_exhaustive()
    }
}

/// The mapping and access rules for one model in a form's persistence tree.
/// Only configured attributes are loaded or written. Every form owns its own
/// root; configuring persistence never makes a sibling form save with it.
#[derive(Clone)]
pub struct ModelPersistence<M: Model> {
    authorize: Option<Authorize>,
    generation: Option<Generation<M>>,
    attributes: Vec<Arc<dyn Attribute<M>>>,
    associations: Vec<Link<M>>,
    linked: Vec<Linked<M>>,
    related: Vec<Related<M>>,
    pub(crate) save: Option<Save<M>>,
    pub(crate) lock_query: Option<LockQuery<M>>,
    pub(crate) parent: Option<Parent<M>>,
    before_commit: Option<AfterSave>,
    pub(crate) create: Option<Create<M>>,
    /// Fills a new record's builder before its mapped values, such as with a copied record.
    pub(crate) seed: Option<Prepare<M>>,
    /// Changes a new record's builder after its values, before the default insert.
    pub(crate) before_insert: Option<Prepare<M>>,
    pub(crate) hooks: WriteHooks<M>,
    api_failure: Option<&'static str>,
    after_save: Option<AfterSave>,
    after_create: Option<AfterWrite>,
    after_update: Option<AfterWrite>,
    after_delete: Option<AfterSave>,
    mutate_data_before_fill: Option<MutateData>,
    mutate_data_before_create: Option<MutateData>,
    mutate_data_before_save: Option<MutateData>,
    modify_query: Option<ModifyQuery<M>>,
    modify_records: Option<ModifyRecords<M>>,
    schema: RetainedSchema,
    source: Option<Source>,
    plans: Vec<Plan>,
    order_column: Option<Arc<dyn Attribute<M>>>,
    position: Option<usize>,
    /// Where this mapping's values are in the submitted form, by position, which its
    /// relationships' validation errors are keyed under.
    values_path: String,
    collection: bool,
    /// The attributes a related record action may write to the link to its owner.
    pub(crate) pivot: PivotAttributes,
}

impl<M: Model> ModelPersistence<M> {
    /// Configures a new root record, or the mapping of an owned related model.
    /// Roots require `authorize_using()`; their write gate protects every descendant.
    /// Owned children may add checks but need no separate authorizer.
    #[must_use]
    pub fn new() -> Self {
        Self {
            authorize: None,
            generation: None,
            attributes: Vec::new(),
            associations: Vec::new(),
            linked: Vec::new(),
            related: Vec::new(),
            save: None,
            create: None,
            seed: None,
            before_insert: None,
            before_commit: None,
            lock_query: None,
            parent: None,
            hooks: WriteHooks::default(),
            api_failure: None,
            after_save: None,
            after_create: None,
            after_update: None,
            after_delete: None,
            mutate_data_before_fill: None,
            mutate_data_before_create: None,
            mutate_data_before_save: None,
            modify_query: None,
            modify_records: None,
            schema: RetainedSchema::fixed(Schema::default()),
            source: None,
            plans: Vec::new(),
            order_column: None,
            position: None,
            values_path: String::new(),
            collection: false,
            pivot: PivotAttributes::default(),
        }
    }

    pub(crate) fn for_api(&self, failure: &'static str) -> Arc<Self> {
        let mut mapping = self.clone();
        mapping.api_failure = Some(failure);
        Arc::new(mapping)
    }

    pub(crate) fn with_before_commit<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.before_commit = Some(Arc::new(move |context| Box::pin(callback(context))));
        self
    }

    /// Authorizes each operation with its existing record, if any, in `subject()`.
    /// For related models, `parent_subject()` supplies the immediate owner.
    /// Child checks supplement the root gate and cannot bypass a root denial.
    /// The callback may run more than once and must not write data.
    #[must_use]
    pub fn authorize_using<F, Fut>(mut self, authorize: F) -> Self
    where
        F: Fn(Context, Operation) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.authorize = Some(Arc::new(move |context, operation| {
            Box::pin(authorize(context, operation))
        }));
        self
    }

    /// Identifies a record's lifetime when its primary key can be reused. Return a string
    /// or integer that changes on recreation or restore, but not on ordinary edits.
    #[must_use]
    pub fn generation_using<T: Into<Value>>(
        mut self,
        generation: impl Fn(&M) -> T + Send + Sync + 'static,
    ) -> Self {
        self.generation = Some(Arc::new(move |record| generation(record).into()));
        self
    }

    /// Supplies a server-controlled column value without exposing it as form
    /// state. It replaces a mapped value of the same column, if any.
    /// Repeated calls for the same column replace the previous value or callback.
    #[must_use]
    pub fn value<T>(mut self, column: Column<M, T>, value: impl Into<Prop<T>>) -> Self
    where
        T: Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync + 'static,
    {
        let attribute = Arc::new(MappedColumn {
            path: None,
            column,
            value: Some(value.into()),
        });
        if let Some(existing) = self
            .attributes
            .iter_mut()
            .find(|existing| existing.server_only() && existing.column() == attribute.column())
        {
            *existing = attribute;
        } else {
            self.attributes.push(attribute);
        }
        self
    }

    /// Loads and saves an owned singular relationship at `path`. A submitted
    /// object creates or updates it; explicit `null` deletes it after authorization.
    /// An absent path leaves it unchanged.
    #[must_use]
    #[expect(
        clippy::too_many_lines,
        reason = "owned load, save, and recursive delete closures share the typed relationship"
    )]
    fn has_one<N: Model>(
        mut self,
        path: impl Into<String>,
        relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
        mapping: ModelPersistence<N>,
    ) -> Self {
        let path = path.into();
        let load_path = path.clone();
        let save_path = path.clone();
        let remove_path = path.clone();
        let mapping = Arc::new(mapping);
        let load = Arc::clone(&mapping);
        let check = Arc::clone(&mapping);
        let remove = Arc::clone(&mapping);
        self.related.push(Related {
            check_membership: check_membership("", relation, &mapping),
            capture: capture_deletion("", relation, &mapping),
            path,
            condition: true,
            connection: N::META.connection,
            check: Arc::new(move || {
                check.check_child()?;
                if let Some(problem) = unsupported_relationship(relation.__relation(), false) {
                    return Err(laravel::Error::msg(problem));
                }
                Ok(())
            }),
            load: Arc::new(move |context, parent, owner, scope| {
                let mapping = Arc::clone(&load);
                let context = related_context::<N>(&context, &load_path, None);
                let path = load_path.clone();
                let binding = context.edit.as_ref().map(|edit| {
                    let binding = singular_path(
                        &owner,
                        scope,
                        relationship_name(relation.__relation().name()),
                    );
                    edit.parent(&binding, scope);
                    binding
                });
                Box::pin(async move {
                    let record = mapping
                        .loaded(&context, &parent, relation, &path, false)
                        .await?
                        .into_iter()
                        .next();
                    if let (Some(edit), Some(binding)) = (&context.edit, &binding) {
                        edit.singular(binding, record.is_some());
                    }
                    match record {
                        Some(record) => mapping
                            .load(context, record, owner, binding)
                            .await
                            .map(Value::Object),
                        None => Ok(Value::Null),
                    }
                })
            }),
            prepare: prepare_related_save(
                relation,
                save_path.clone(),
                Arc::clone(&mapping),
                false,
                move |context, parent, value, records| {
                    let mut mapping = (*mapping).clone();
                    let source = mapping
                        .source
                        .as_ref()
                        .map_or_else(|| context.clone(), |source| source.context(&context));
                    let context = related_context::<N>(&source, &save_path, None);
                    if let Some(source) = &mut mapping.source {
                        source.container = context.container_levels().to_vec();
                        source.item = None;
                    }
                    let mapping = Arc::new(mapping);
                    Box::pin(async move {
                        let record = records.into_iter().next();
                        match value {
                            Value::Null => {
                                if let Some(record) = record {
                                    mapping.delete(context, record, None).await?;
                                }
                            }
                            Value::Object(values) => {
                                // Creating and checking ownership use the unmodified relationship.
                                let saved = mapping
                                    .write(
                                        context.clone(),
                                        record,
                                        values,
                                        relation(&parent).create().into(),
                                    )
                                    .await?;
                                context
                                    .scope_query(relation(&parent))?
                                    .find_or_fail(N::META.key.get(&saved).clone())
                                    .await?;
                            }
                            _ => {
                                return Err(laravel::Error::msg(
                                    "a singular relationship requires an object or null",
                                ));
                            }
                        }
                        Ok(())
                    })
                },
            ),
            remove: Arc::new(move |context, parent| {
                let mapping = Arc::clone(&remove);
                let context = related_context::<N>(&context, &remove_path, None);
                let path = remove_path.clone();
                Box::pin(async move {
                    for record in children(&context, &parent, relation, &path).await? {
                        mapping.delete(context.clone(), record, None).await?;
                    }
                    Ok(())
                })
            }),
        });
        self
    }

    /// Loads and saves an owned collection. `_record` is an untrusted record
    /// selector, unrelated to a repeater's browser key. Missing selectors create;
    /// existing selectors must belong to this relationship. Omitted existing
    /// rows are individually authorized and deleted. An absent path does nothing.
    #[must_use]
    #[expect(
        clippy::too_many_lines,
        reason = "owned load, save, and recursive delete closures share the typed relationship"
    )]
    fn has_many<N: Model>(
        mut self,
        path: impl Into<String>,
        relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
        mapping: ModelPersistence<N>,
    ) -> Self {
        let path = path.into();
        let load_path = path.clone();
        let save_path = path.clone();
        let remove_path = path.clone();
        let mapping = Arc::new(mapping);
        let load = Arc::clone(&mapping);
        let check = Arc::clone(&mapping);
        let remove = Arc::clone(&mapping);
        self.related.push(Related {
            check_membership: check_membership(&path, relation, &mapping),
            capture: capture_deletion(&path, relation, &mapping),
            path,
            condition: true,
            connection: N::META.connection,
            check: Arc::new(move || {
                check.check_child()?;
                if let Some(problem) = unsupported_relationship(relation.__relation(), true) {
                    return Err(laravel::Error::msg(problem));
                }
                Ok(())
            }),
            load: Arc::new(move |context, parent, owner, scope| {
                let mapping = Arc::clone(&load);
                let path = load_path.clone();
                if let Some(edit) = &context.edit
                    && !owner.is_empty()
                {
                    edit.parent(&owner, scope);
                }
                Box::pin(async move {
                    let mut values = Vec::new();
                    let records = mapping
                        .loaded(&context, &parent, relation, &path, true)
                        .await?;
                    // Removing the parent deletes even the children filtered out of the repeater.
                    if context.edit.is_some()
                        && !owner.is_empty()
                        && owner != path
                        && (mapping.modify_query.is_some() || mapping.modify_records.is_some())
                    {
                        capture_children(
                            &context,
                            &parent,
                            relation,
                            &path,
                            &owner,
                            &records,
                            &mapping.schema,
                        )
                        .await?;
                    }
                    for record in records {
                        let key = serde_json::to_value(N::META.key.get(&record))?;
                        let source = related_context::<N>(
                            &context,
                            &path,
                            Some((&key, values.len().to_string(), values.len())),
                        );
                        let row = item(&owner, &key)?;
                        if let Some(edit) = &context.edit {
                            edit.parent(&row, &owner);
                        }
                        let mut attributes = mapping.load(source, record, row, None).await?;
                        attributes.insert("_record".to_owned(), key);
                        values.push(Value::Object(attributes));
                    }
                    Ok(Value::Array(values))
                })
            }),
            prepare: prepare_related_save(
                relation,
                save_path.clone(),
                Arc::clone(&mapping),
                true,
                move |context, parent, value, loaded| {
                    let mapping = Arc::clone(&mapping);
                    let path = save_path.clone();
                    let source = mapping
                        .source
                        .as_ref()
                        .map_or_else(|| context.clone(), |source| source.context(&context));
                    Box::pin(async move {
                        let Value::Array(items) = value else {
                            return Err(laravel::Error::msg(
                                "a collection relationship requires a list",
                            ));
                        };
                        // Only records the form loaded can be updated or deleted, so a forged `_record`
                        // can't reach one that `modify_records_using()` hides.
                        let loaded_by_key: HashMap<N::Key, N> = loaded
                            .iter()
                            .map(|record| (N::META.key.get(record).clone(), record.clone()))
                            .collect();
                        // A submission can't drop or reorder saved items past the repeater's
                        // settings, as its own methods can't.
                        let permissions = mapping.schema.item_permissions.as_ref();
                        if let Some(permissions) = permissions
                            && mapping.order_column.is_some()
                            && !permissions.can_reorder_items(&source).await?
                        {
                            let submitted: Vec<N::Key> = items
                                .iter()
                                .filter_map(|item| record_key::<N>(item.get("_record")?).ok())
                                .filter(|key| loaded_by_key.contains_key(key))
                                .collect();
                            if loaded
                                .iter()
                                .map(|record| N::META.key.get(record))
                                .filter(|key| submitted.contains(key))
                                .ne(submitted.iter())
                            {
                                return Err(InvalidInput::new()
                                    .with(
                                        &mapping.values_path,
                                        crate::localization::get(
                                            "filament-forms::validation.cannot_reorder",
                                        ),
                                    )
                                    .into());
                            }
                        }
                        let guard = permissions
                            .map(|permissions| (permissions.clone(), mapping.values_path.clone()));
                        let mut retained = HashSet::new();
                        let mut consumed = HashSet::new();
                        for (position, value) in items.into_iter().enumerate() {
                            let Value::Object(mut values) = value else {
                                return Err(laravel::Error::msg(
                                    "a related item requires an object",
                                ));
                            };
                            let selector =
                                values.remove("_record").filter(|value| !value.is_null());
                            let plan = mapping.plans.iter().enumerate().find(|(index, plan)| {
                                !consumed.contains(index)
                                    && match (
                                        selector.as_ref(),
                                        plan.selector.as_ref().filter(|value| !value.is_null()),
                                    ) {
                                        (None, None) => true,
                                        (Some(selector), Some(original)) => {
                                            record_key::<N>(selector)
                                                .ok()
                                                .zip(record_key::<N>(original).ok())
                                                .is_some_and(|(selector, original)| {
                                                    selector == original
                                                })
                                        }
                                        _ => false,
                                    }
                            });
                            let plan = plan.map(|(index, plan)| {
                                consumed.insert(index);
                                plan.clone()
                            });
                            let record = match selector {
                                Some(value) => {
                                    let key = record_key::<N>(&value)?;
                                    if !retained.insert(key.clone()) {
                                        return Err(InvalidInput::new()
                                            .with(
                                                "_record",
                                                crate::localization::get(
                                                    "filament-forms::validation.duplicate_record",
                                                ),
                                            )
                                            .into());
                                    }
                                    let record =
                                        loaded_by_key.get(&key).cloned().ok_or_else(|| {
                                            laravel::Error::from(ModelNotFound {
                                                model: N::META.name,
                                                key: Some(key.to_string()),
                                            })
                                        })?;
                                    Some(record)
                                }
                                None => None,
                            };
                            // The newly added row belongs to another editor. It is retained,
                            // but neither its position nor any of its descendants are ours to save.
                            if record.is_some()
                                && let (Some(edit), Some(plan)) = (&context.edit, &plan)
                                && edit.adopted(&plan.container.join("."))
                            {
                                continue;
                            }
                            let mut item_mapping = (*mapping).clone();
                            item_mapping.position = Some(position + 1);
                            item_mapping.values_path =
                                join(&mapping.values_path, &position.to_string());
                            item_mapping.source = Some(if let Some(plan) = &plan {
                                Source {
                                    values: source.state().snapshot(),
                                    container: plan.container.clone(),
                                    item: plan.item.clone(),
                                }
                            } else {
                                let created = related_context::<N>(
                                    &source,
                                    &path,
                                    Some((&Value::Null, format!("__created_{position}"), position)),
                                );
                                Source::new(&created)
                            });
                            item_mapping.plans = plan.into_iter().collect();
                            let record = Arc::new(item_mapping)
                                .write(
                                    context.clone(),
                                    record,
                                    values,
                                    relation(&parent).create().into(),
                                )
                                .await?;
                            context
                                .scope_query(relation(&parent))?
                                .find_or_fail(N::META.key.get(&record).clone())
                                .await?;
                            retained.insert(N::META.key.get(&record).clone());
                        }
                        // Only the loaded records can be removed, so repeaters can split a relationship.
                        for (position, record) in loaded.into_iter().enumerate() {
                            if !retained.contains(N::META.key.get(&record)) {
                                let key = serde_json::to_value(N::META.key.get(&record))?;
                                let context = related_context::<N>(
                                    &source,
                                    &path,
                                    Some((&key, format!("__deleted_{position}"), position)),
                                );
                                mapping.delete(context, record, guard.clone()).await?;
                            }
                        }
                        Ok(())
                    })
                },
            ),
            remove: Arc::new(move |context, parent| {
                let (mapping, path) = (Arc::clone(&remove), remove_path.clone());
                Box::pin(async move {
                    let records = children(&context, &parent, relation, &path).await?;
                    for (position, record) in records.into_iter().enumerate() {
                        let key = serde_json::to_value(N::META.key.get(&record))?;
                        let source = related_context::<N>(
                            &context,
                            &path,
                            Some((&key, format!("__deleted_{position}"), position)),
                        );
                        mapping.delete(source, record, None).await?;
                    }
                    Ok(())
                })
            }),
        });
        self
    }

    /// Replaces this model's native write, preserving authorization, the
    /// surrounding transaction and related writes. The callback must return
    /// the saved model and maintain its owning relationship when creating it.
    #[must_use]
    pub fn save_using<T, F, Fut>(mut self, save: F) -> Self
    where
        T: DeserializeOwned,
        F: Fn(Context, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        self.save = Some(Arc::new(
            move |context, value| match serde_json::from_value(value) {
                Ok(input) => Box::pin(save(context, input)),
                Err(error) => Box::pin(async move {
                    Err(laravel::Error::msg(format!(
                        "the persistence input doesn't fit its handler: {error}"
                    )))
                }),
            },
        ));
        self
    }

    /// Replaces the insert of a new record with `create`, which receives the builder that holds
    /// its mapped attributes, server values and owning relationship, and returns the created
    /// record. Use it to set a column that can't be form state, such as a `PasswordHash`, or to
    /// find an existing record before inserting. It doesn't run when [`Self::save_using`]
    /// replaces the write, and related mappings can't use it.
    #[must_use]
    pub fn create_using<F, Fut>(mut self, create: F) -> Self
    where
        F: Fn(Context, CreateBuilder<M>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        self.create = Some(Arc::new(move |context, builder| {
            Box::pin(create(context, builder))
        }));
        self
    }

    /// Runs after a root transaction commits, with its saved record available.
    /// Use it for an edit-route or server-session continuation. An error here
    /// cannot roll back committed data. Related mappings cannot use this hook.
    #[must_use]
    pub fn after_save<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_save = Some(Arc::new(move |context| Box::pin(callback(context))));
        self
    }

    /// Runs inside the transaction after creating a record, with the data it wrote and the
    /// record in [`Context::subject`]. Returning an error rolls back the save.
    #[must_use]
    pub fn after_create<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context, Map<String, Value>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_create = Some(Arc::new(move |context, data| {
            Box::pin(callback(context, data))
        }));
        self
    }

    /// Runs inside the transaction after updating a record, with the data it wrote and the
    /// record in [`Context::subject`]. Returning an error rolls back the save.
    #[must_use]
    pub fn after_update<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context, Map<String, Value>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_update = Some(Arc::new(move |context, data| {
            Box::pin(callback(context, data))
        }));
        self
    }

    /// Runs inside the transaction after deleting a record, with the deleted record in
    /// [`Context::subject`]. Returning an error rolls back the save.
    #[must_use]
    pub fn after_delete<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_delete = Some(Arc::new(move |context| Box::pin(callback(context))));
        self
    }

    /// Receives a loaded record's data, with the record in [`Context::subject`], and returns
    /// what fills the form.
    #[must_use]
    pub fn mutate_data_before_fill_using<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, Map<String, Value>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Map<String, Value>>> + Send + 'static,
    {
        self.mutate_data_before_fill = Some(Arc::new(move |context, data| {
            Box::pin(mutate(context, data))
        }));
        self
    }

    /// Receives a new record's submitted data once its creation is authorized, and returns what
    /// to write, before any attribute is written or [`Self::save_using`] runs.
    #[must_use]
    pub fn mutate_data_before_create_using<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, Map<String, Value>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Map<String, Value>>> + Send + 'static,
    {
        self.mutate_data_before_create = Some(Arc::new(move |context, data| {
            Box::pin(mutate(context, data))
        }));
        self
    }

    /// Receives an existing record's submitted data once its update is authorized, with the
    /// record in [`Context::subject`], and returns what to write, before any attribute is
    /// written or [`Self::save_using`] runs.
    #[must_use]
    pub fn mutate_data_before_save_using<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, Map<String, Value>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Map<String, Value>>> + Send + 'static,
    {
        self.mutate_data_before_save = Some(Arc::new(move |context, data| {
            Box::pin(mutate(context, data))
        }));
        self
    }

    /// Edits the related query that loads, selects and removes this mapping's records, such
    /// as with a `where`. Creating a record, checking that it belongs to its owner and deleting
    /// the children of a deleted parent use the unmodified relationship.
    #[must_use]
    pub fn modify_query_using<F>(mut self, modify: F) -> Self
    where
        F: Fn(Builder<M>) -> Builder<M> + Send + Sync + 'static,
    {
        self.modify_query = Some(Arc::new(modify));
        self
    }

    /// Filters or reorders the loaded related records that fill the form. Saving only selects
    /// and removes records that pass it, so two repeaters can split one relationship.
    #[must_use]
    pub fn modify_records_using<F>(mut self, modify: F) -> Self
    where
        F: Fn(Vec<M>) -> Vec<M> + Send + Sync + 'static,
    {
        self.modify_records = Some(Arc::new(modify));
        self
    }

    fn related_query(
        &self,
        context: &Context,
        query: Builder<M>,
    ) -> laravel::Result<(Builder<M>, bool)> {
        let ownership = TenantOwnership::<M>::for_model(context)?;
        let scoped = ownership.is_some();
        let mut query = TenantOwnership::scope(query, ownership);
        if let Some(modify) = &self.modify_query {
            // A replacement builder must still select children of this parent and tenant.
            let keys = query.clone().unordered().select_column(M::META.key.expr());
            query = modify(query).filter(M::META.key.expr().is_in(keys));
        }
        Ok((query, scoped))
    }

    /// The records of the related `query` that fill the form: one for a singular relationship,
    /// or all of a collection in order, after [`Self::modify_records_using`].
    async fn loaded<N: Model>(
        &self,
        context: &Context,
        parent: &N,
        relation: impl Fn(&N) -> Builder<M> + Copy + Send + Sync + 'static,
        path: &str,
        many: bool,
    ) -> laravel::Result<Vec<M>> {
        let snapshot = context.edit.as_deref();
        // Singular mappings never filter the native relationship. Its subject and
        // persistence loader must share the first read, including an absent row.
        let path = if many { path } else { "" };
        let key = EditSnapshot::relationship(parent, relation.__relation().name(), path)?;
        if let Some(records) = snapshot.and_then(|edit| edit.loaded(&key)) {
            return Ok(records);
        }
        let records = self
            .select(
                context,
                relation(parent),
                many,
                snapshot.is_some_and(|edit| edit.locking),
            )
            .await?;
        if let Some(edit) = snapshot {
            edit.remember(key, records.clone());
        }
        Ok(records)
    }

    async fn select(
        &self,
        context: &Context,
        query: Builder<M>,
        many: bool,
        locking: bool,
    ) -> laravel::Result<Vec<M>> {
        let (query, scoped) = self.related_query(context, query)?;
        let query = if locking {
            query.lock_for_update()
        } else {
            query
        };
        let records = if many {
            let query = match &self.order_column {
                Some(column) => query.order_by(db::col(column.column()).asc()),
                None => query,
            };
            query.order_by(M::META.key.asc()).get().await?
        } else {
            query.first().await?.into_iter().collect()
        };
        let records = match &self.modify_records {
            Some(modify) if scoped => {
                let keys: HashSet<_> = records
                    .iter()
                    .map(|record| M::META.key.get(record).clone())
                    .collect();
                let records = modify(records);
                if records
                    .iter()
                    .any(|record| !keys.contains(M::META.key.get(record)))
                {
                    return Err(laravel::abort(404));
                }
                records
            }
            Some(modify) => modify(records),
            None => records,
        };
        for record in &records {
            check_record_connection(record)?;
        }
        Ok(records)
    }

    pub(crate) fn bind_attribute(
        &mut self,
        field: &str,
        binding: &ColumnBinding,
        value: &Value,
    ) -> laravel::Result<()> {
        let factory = binding
            .factory::<M>()
            .ok_or_else(|| laravel::Error::msg("attribute belongs to a different model"))?;
        let attribute = factory(field.to_owned());
        // The API receives native JSON, not the browser's text representation of a scalar.
        if !attribute.accepts(value) {
            return Err(InvalidInput::new()
                .with(
                    field,
                    crate::localization::get("filament-forms::validation.invalid_type"),
                )
                .into());
        }
        self.attributes.push(attribute);
        Ok(())
    }

    /// Builds native assignments for already authorized attributes alongside relationship setters.
    pub(crate) fn fill_attributes(
        &self,
        mut create: CreateBuilder<M>,
        values: &Map<String, Value>,
    ) -> laravel::Result<CreateBuilder<M>> {
        for attribute in &self.attributes {
            let path = attribute.path().expect("bound attribute");
            let Write::Create(filled) =
                attribute.apply(Write::Create(create), values[path].clone())?
            else {
                unreachable!("a create cannot become an update")
            };
            create = filled;
        }
        Ok(create)
    }

    /// The resource action already authorized the operation on the locked record or collection.
    pub(crate) async fn save_attributes(
        self,
        context: &Context,
        record: Option<M>,
        input: Map<String, Value>,
    ) -> laravel::Result<M> {
        let mut mapping = self.authorize_using(|_, _| async { Ok(()) });
        mapping.plans.push(Plan::default());
        let mapping = Arc::new(mapping);
        let connection = M::META
            .connection
            .map_or_else(db::default_connection, db::connection)?;
        let mut context = context.with_state(input.clone());
        context.persistence = PersistenceMode::Bound;
        connection
            .transaction(async |_| {
                #[expect(
                    clippy::disallowed_methods,
                    reason = "write associates the verified tenant before insertion"
                )]
                let create = CreateBuilder::new();
                let saved = mapping
                    .write(context.clone(), record, input, create)
                    .await?;
                mapping.after_action_write(&context, &saved, true).await?;
                Ok(saved)
            })
            .await
    }

    /// The enclosing action authorizes the operation. Its form has independent state and
    /// must not participate in conflict resolution for the unsaved parent.
    pub(crate) async fn persist_action_form(
        context: &Context,
        form: &ActionForm,
        record: Option<M>,
        data: Option<Map<String, Value>>,
    ) -> laravel::Result<Value> {
        let mut mapping = Self::new().authorize_using(|_, _| async { Ok(()) });
        let mut context = context.at(&[]).with_state(Map::new());
        context.edit = None;
        context.persistence = PersistenceMode::Bound;
        let Some(data) = data else {
            let record = record.ok_or_else(|| laravel::abort(404))?;
            let schema = form
                .schema
                .get()
                .ok_or_else(|| laravel::Error::msg("missing action form schema"))?;
            mapping.schema = RetainedSchema::fixed(schema.clone());
            return Arc::new(mapping)
                .load(context, record, String::new(), None)
                .await
                .map(Value::Object);
        };
        let (plan, source) = form
            .submission
            .get()
            .ok_or_else(|| laravel::Error::msg("missing validated action form"))?;
        mapping.plans.push(plan.clone());
        mapping.source = Some(source.clone());
        #[expect(
            clippy::disallowed_methods,
            reason = "write associates the related record with its verified tenant"
        )]
        let create = CreateBuilder::new();
        let saved = Arc::new(mapping)
            .write(context, record, data, create)
            .await?;
        Ok(serde_json::to_value(M::META.key.get(&saved))?)
    }

    async fn lock(&self, context: Context) -> laravel::Result<()> {
        let record = context.subject::<M>()?.expect("edit subject");
        let query = match &self.lock_query {
            Some(query) => query(context.clone()).await?,
            None => context.new_query::<M>()?,
        };
        let fresh = query
            .lock_for_update()
            .find_or_fail(M::META.key.get(&record).clone())
            .await?;
        let writing = context.writing();
        writing.replace_subject(fresh)?;
        let _ = writing.publish_subject();
        let authorize = self.authorize.as_ref().expect("checked persistence");
        authorize(context.clone(), Operation::Read).await?;
        authorize(context, Operation::Update).await
    }

    #[expect(
        clippy::too_many_lines,
        reason = "the typed model and its callbacks are erased together at the form boundary"
    )]
    pub(crate) fn into_form(self) -> PersistentForm {
        let mapping = Arc::new(self);
        let authorize = mapping.authorize.clone();
        let authorize_read: Arc<ReadCheck> = Arc::new(move |context: Context| {
            let authorize = authorize.clone();
            Box::pin(async move {
                let Some(record) = context.subject::<M>()? else {
                    return Ok(());
                };
                check_record_connection(record.as_ref())?;
                let context = context.form_parent().for_record(Some((*record).clone()));
                authorize_record::<M>(authorize.as_ref(), context, Operation::Read).await?;
                Ok(())
            })
        });
        let load = Arc::clone(&mapping);
        let check = Arc::clone(&mapping);
        let lock = Arc::clone(&mapping);
        PersistentForm {
            subject: Subject::of::<M>(),
            model: TypeId::of::<M>(),
            #[cfg(feature = "agents")]
            record_target: record_target::<M>,
            connection: M::META.connection,
            lock: Arc::new(move |context| {
                let mapping = Arc::clone(&lock);
                Box::pin(async move { mapping.lock(context).await })
            }),
            authorize_read,
            check: Arc::new(move || check.check()),
            load: Arc::new(move |context, schema| {
                let mut mapping = (*load).clone();
                mapping.schema = RetainedSchema::fixed(schema);
                let mapping = Arc::new(mapping);
                Box::pin(async move {
                    mapping.check()?;
                    let Some(record) = context.subject::<M>()? else {
                        return Ok(Value::Null);
                    };
                    // Only roots come from a resolver. Related reads already scope the query.
                    if let Some(owner) = TenantOwnership::<M>::for_model(&context)? {
                        owner.check(&record, false).await?;
                    }
                    let mut values = mapping
                        .load(
                            context.form_parent(),
                            (*record).clone(),
                            String::new(),
                            None,
                        )
                        .await?;
                    if !mapping.pivot.is_empty()
                        && let Some(resolve) = &mapping.parent
                        && let Some(pivot) = mapping
                            .pivot_fill(&context, resolve, (*record).clone())
                            .await?
                    {
                        values.insert("pivot".to_owned(), Value::Object(pivot));
                    }
                    Ok(Value::Object(values))
                })
            }),
            save: Arc::new(move |context, tree, submitted, conditions| {
                let paths = Plan::check_paths(&tree);
                let mut mapping = (*mapping).clone();
                mapping.source = Some(Source {
                    values: Arc::clone(&tree.values),
                    container: Vec::new(),
                    item: None,
                });
                Box::pin(async move {
                    paths?;
                    let state = FormState::new(Arc::clone(&tree.values));
                    let hidden = tree.hidden_schemas(&context, &state, false).await?;
                    mapping.plans = vec![Plan::from_tree(
                        &tree,
                        &tree.roots,
                        "",
                        Some(&submitted),
                        &conditions,
                        &hidden,
                        false,
                    )];
                    let mapping = Arc::new(mapping);
                    mapping.check()?;
                    let record = context.subject::<M>()?.map(|record| (*record).clone());
                    let connection = M::META
                        .connection
                        .map_or_else(db::default_connection, db::connection)?;
                    let mut written = false;
                    let record = connection
                        .transaction(async |transaction| {
                            // Work after the commit, such as `after_save`, isn't part of the panel change.
                            let saved = Change::panel(context.request(), async || {
                                #[expect(clippy::disallowed_methods, reason = "write associates new roots with the verified tenant before insertion")]
                                let create = CreateBuilder::new();
                                let saved = mapping
                                    .write(
                                        context.with_subject(None),
                                        record,
                                        (*context.state().snapshot()).clone(),
                                        create,
                                    )
                                    .await?;
                                if let Some(check) = &mapping.before_commit {
                                    check(context.with_subject(None).for_record(Some(saved.clone()))).await?;
                                }
                                Ok::<_, laravel::Error>(saved)
                            })
                            .await?;
                            mapping.after_action_write(&context, &saved, false).await?;
                            mapping
                                .register_after_save(transaction, &context, &saved)
                                .await?;
                            written = true;
                            Ok(saved)
                        })
                        .await;
                    // A callback inside `write` may itself have run an unrelated transaction.
                    let record = match record {
                        Ok(record) => record,
                        Err(error) if written && error.is::<db::AfterCommitError>() => {
                            return Ok(Some(error));
                        }
                        Err(error) => return Err(error),
                    };
                    context.replace_subject(record)?;
                    Ok(None)
                })
            }),
        }
    }

    async fn after_action_write(
        &self,
        context: &Context,
        saved: &M,
        api: bool,
    ) -> laravel::Result<()> {
        if let Some(after) = &self.hooks.after_write {
            let context = if let Some(resolve) = &self.parent {
                let owner = resolve(context.clone(), Some(saved.clone()), Operation::Read)
                    .await?
                    .owner;
                context
                    .for_action_parent(owner)
                    .for_record(Some(saved.clone()))
            } else {
                context.clone().with_fresh_record(saved.clone())
            };
            after(context, saved.clone(), api).await?;
        }
        if let Some(parent) = &self.parent {
            parent(context.clone(), Some(saved.clone()), Operation::Read).await?;
        }
        Ok(())
    }

    async fn register_after_save(
        &self,
        transaction: &db::Transaction<'_>,
        context: &Context,
        saved: &M,
    ) -> laravel::Result<()> {
        let Some(after_save) = &self.after_save else {
            return Ok(());
        };
        let after_save = Arc::clone(after_save);
        let context = context.with_subject(None).for_record(Some(saved.clone()));
        let deferred = transaction.level() > if context.edit.is_some() { 2 } else { 1 };
        transaction
            .after_commit(move || async move {
                match after_save(context).await {
                    // The outer transaction commits after the form built its response.
                    // Report the failure without turning that response into a retry.
                    Err(error) if deferred => {
                        laravel::report(error);
                        Ok(())
                    }
                    result => result,
                }
            })
            .await
    }

    fn check(&self) -> laravel::Result<()> {
        if self.authorize.is_none() {
            return Err(laravel::Error::msg(
                "persistence requires explicit authorization",
            ));
        }
        if let Some(column) = &self.order_column {
            if !self.collection {
                return Err(laravel::Error::msg(
                    "an order column requires an owned collection relationship",
                ));
            }
            if column.column() == M::META.key.name() {
                return Err(laravel::Error::msg(
                    "an order column cannot be the primary key",
                ));
            }
        }
        if self
            .related
            .iter()
            .any(|relation| relation.connection != M::META.connection)
        {
            return Err(laravel::Error::msg(
                "a persistence tree must use one database connection",
            ));
        }
        for relation in &self.related {
            (relation.check)()?;
        }
        Ok(())
    }

    fn check_child(&self) -> laravel::Result<()> {
        if self.after_save.is_some() {
            return Err(laravel::Error::msg(
                "related persistence cannot configure an after_save hook",
            ));
        }
        if self.create.is_some() {
            return Err(laravel::Error::msg(
                "related persistence cannot configure a create_using hook",
            ));
        }
        self.check()
    }

    fn record_context(&self, parent: &Context, record: Option<M>) -> Context {
        parent
            .for_record(record)
            .with_entry_scope(&self.schema.defaults)
    }

    #[expect(
        clippy::too_many_lines,
        reason = "attributes, associations, related records and snapshots share one ordered load"
    )]
    fn load(
        self: &Arc<Self>,
        parent: Context,
        record: M,
        owner: String,
        singular_binding: Option<String>,
    ) -> CallbackFuture<Map<String, Value>> {
        let mapping = Arc::clone(self);
        Box::pin(async move {
            mapping.check()?;
            check_record_connection(&record)?;
            let mut context = mapping.record_context(&parent, Some(record.clone()));
            let authorize = mapping.authorize.as_ref().expect("checked persistence");
            authorize(context.clone(), Operation::Read).await?;
            context.persistence = PersistenceMode::Loading;
            let (resolved, deletion_schema) = mapping
                .resolve(&context, context.state().snapshot(), None, false)
                .await?;

            let mut values = Map::new();

            let scope = singular_binding.as_deref().unwrap_or(&owner);
            if let Some(edit) = &context.edit
                && !scope.is_empty()
                && matches!(deletion_schema, DeletionSchema::Reconstruct)
            {
                // Reconstruct on a private state, without filling deletion-only children.
                let mut source = context.clone();
                source.persistence = PersistenceMode::Bound;
                let source = mapping.reconstruct(&source, Map::new(), true).await?;
                let (deletion, _) = mapping
                    .resolve(&source, source.state().snapshot(), None, true)
                    .await?;
                for relation in &deletion.related {
                    if resolved
                        .related
                        .iter()
                        .any(|visible| visible.path == relation.path)
                    {
                        continue;
                    }
                    let path = join(scope, &relation.path);
                    edit.parent(&path, scope);
                    (relation.capture)(context.clone(), record.clone(), path).await?;
                }
            }
            let mapping = resolved;
            let snapshot = if let Some(edit) = &context.edit {
                if matches!(deletion_schema, DeletionSchema::Unverified) {
                    edit.unverified(scope);
                }
                let identity = edit.record(
                    scope,
                    &record,
                    mapping
                        .generation
                        .as_ref()
                        .map(|generation| generation(&record)),
                )?;
                Some((edit, identity))
            } else {
                None
            };
            for attribute in &mapping.attributes {
                if let Some((path, value)) = attribute.read(&record)? {
                    if let Some((edit, identity)) = &snapshot {
                        edit.attribute(&owner, identity, path, attribute.column(), &value);
                    }
                    set_path(&mut values, path, value);
                }
            }

            // An association's query reads the record's attributes, such as a department that
            // narrows a checkbox list's options, as the form will hold them.
            let mut loaded = (*context.state().snapshot()).clone();
            if owner.is_empty() {
                loaded.extend(values.clone());
            } else {
                set_path(&mut loaded, &owner, Value::Object(values.clone()));
            }
            let loaded = context.with_state(loaded);
            for link in &mapping.associations {
                let value = link
                    .association
                    .read(&link.context(&loaded, None))
                    .await?
                    .expect("loading an existing record");
                if let Some((edit, identity)) = &snapshot {
                    edit.attribute(
                        &owner,
                        identity,
                        &link.path,
                        link.association.foreign().unwrap_or(&link.path),
                        &value,
                    );
                }
                set_path(&mut values, &link.path, link.association.fill_value(value));
            }

            for relation in &mapping.related {
                let value = (relation.load)(
                    context.clone(),
                    record.clone(),
                    join(&owner, &relation.path),
                    scope,
                )
                .await?;
                set_path(&mut values, &relation.path, value);
            }
            for link in &mapping.linked {
                let value = link.load(&context, &record, &owner, scope).await?;
                set_path(&mut values, &link.path, value);
            }

            match &mapping.mutate_data_before_fill {
                Some(mutate) => mutate(context, values).await,
                None => Ok(values),
            }
        })
    }

    /// The pivot values the caller may view, from the one link a related edit changes.
    async fn pivot_fill(
        &self,
        context: &Context,
        resolve: &Parent<M>,
        record: M,
    ) -> laravel::Result<Option<Map<String, Value>>> {
        let key = M::META.key.get(&record).clone();
        let member = resolve(context.clone(), Some(record), Operation::Read).await?;
        let link = member.pivot.as_ref().ok_or_else(|| {
            laravel::Error::msg("pivot attributes require a many-to-many relationship")
        })?;
        // A save re-reads the link for its conflict check, so lock it until the link is updated.
        let locking = context.edit.as_ref().is_some_and(|edit| edit.locking);
        let Some(row) = link.row(key, context.pivot_link, locking).await? else {
            return Ok(None);
        };
        let column_value = |name: &str| row.get(name).cloned().unwrap_or_default();
        let owner = context.for_action_parent(Arc::clone(&member.owner));
        let mut values = Map::new();
        for attribute in self.pivot.iter() {
            if attribute.view_access(&owner).await?.allowed() {
                let name = attribute.name();
                let mut value = column_value(name);
                // A `Json<Vec<String>>` column holds its list as JSON text.
                if attribute.holds_list()
                    && let Value::String(text) = &value
                    && let Ok(items) = serde_json::from_str::<Vec<String>>(text)
                {
                    value = Value::from(items);
                }
                values.insert(name.to_owned(), value);
            }
        }
        Ok((!values.is_empty()).then_some(values))
    }

    #[expect(
        clippy::too_many_lines,
        reason = "hooks, attributes, related writes and deletion share one write in order"
    )]
    fn write(
        self: &Arc<Self>,
        parent: Context,
        record: Option<M>,
        values: Map<String, Value>,
        create: CreateBuilder<M>,
    ) -> CallbackFuture<M> {
        let mapping = Arc::clone(self);
        Box::pin(async move {
            mapping.check()?;
            if let Some(record) = &record {
                check_record_connection(record)?;
            }

            let operation = if record.is_some() {
                Operation::Update
            } else {
                Operation::Create
            };
            // Pivot values belong to the link to the owner, not to the related record.
            let mut values = values;
            let pivot_input = if mapping.parent.is_some() {
                let fields = mapping
                    .plans
                    .first()
                    .map_or(&[][..], |plan| plan.pivot_fields.as_slice());
                with_direct_pivot(
                    values.remove("pivot"),
                    parent.direct_pivot.as_deref(),
                    fields,
                )
            } else {
                None
            };
            let pivot_link = parent.pivot_link;
            let parent = if let Some(resolve) = &mapping.parent {
                let owner = resolve(parent.clone(), record.clone(), Operation::Read)
                    .await?
                    .owner;
                parent.for_action_parent(owner)
            } else {
                parent
            };
            let context =
                mapping.record_context(&parent.with_state(values.clone()), record.clone());
            let mut ownership =
                authorize_record::<M>(mapping.authorize.as_ref(), context.clone(), operation)
                    .await?;
            let mut mapping = (*mapping).clone();
            let mutate = match operation {
                Operation::Create => &mapping.mutate_data_before_create,
                _ => &mapping.mutate_data_before_save,
            };
            let (values, context) = if mapping.hooks.mutate_action.is_some() || mutate.is_some() {
                let mut checked = Vec::new();
                if let (Some(edit), Some(plan)) = (&context.edit, mapping.plans.first()) {
                    let container = plan.container.join(".");
                    for entry in &plan.entries {
                        if entry.relationship.is_some()
                            && edit.changed_relationship(&join(&container, &entry.path))
                        {
                            checked.push((
                                &entry.path,
                                get_path(&values, &entry.path).map(EditSnapshot::selectors),
                            ));
                        }
                    }
                }
                let values = if let Some(mutate) = &mapping.hooks.mutate_action {
                    let data = mutate(
                        context,
                        SaveData {
                            values,
                            attributes: Vec::new(),
                        },
                    )
                    .await?;
                    mapping.attributes.extend(data.attributes);
                    data.values
                } else {
                    mutate.as_ref().expect("configured mutation")(context, values).await?
                };
                for (path, selectors) in checked {
                    if get_path(&values, path).map(EditSnapshot::selectors) != selectors {
                        return Err(StructureConflict.into());
                    }
                }
                let context =
                    mapping.record_context(&parent.with_state(values.clone()), record.clone());
                (values, context)
            } else {
                (values, context)
            };
            if let Some(before) = &mapping.hooks.before_write {
                before(context.clone()).await?;
            }

            let membership = match &mapping.parent {
                Some(resolve) => Some(resolve(context.clone(), record.clone(), operation).await?),
                None => None,
            };
            let fields = mapping
                .plans
                .first()
                .map_or(&[][..], |plan| plan.pivot_fields.as_slice());
            let pivot = if let Some(member) = &membership {
                mapping
                    .pivot
                    .for_save(
                        &context.for_action_parent(Arc::clone(&member.owner)),
                        member.pivot.as_ref().map(|link| link.table),
                        fields,
                        pivot_input,
                        operation == Operation::Update,
                    )
                    .await?
            } else if let Some(name) = fields.first() {
                // Outside a related record action, nothing could save a pivot field's value.
                return Err(laravel::Error::msg(format!(
                    "allow pivot attribute [pivot.{name}] on the action using `allow_pivot_attributes()`"
                )));
            } else {
                Map::new()
            };
            let parent_key = membership
                .as_ref()
                .and_then(|member| member.foreign.as_ref());
            let is_parent_key = |column: &str| parent_key.is_some_and(|(name, _)| name == column);

            let schema_context = if mapping.plans.is_empty() {
                let source = mapping
                    .source
                    .as_ref()
                    .map_or_else(|| context.clone(), |source| source.context(&context));
                let source = mapping.reconstruct(&source, values.clone(), false).await?;
                mapping.source = Some(Source::new(&source));
                source
            } else {
                context.clone()
            };
            let (mapping, _) = mapping
                .resolve(
                    &schema_context,
                    schema_context.state().snapshot(),
                    Some(&values),
                    false,
                )
                .await?;

            for attribute in &mapping.attributes {
                if attribute.column() == M::META.key.name()
                    && attribute.source(context.clone()).await?.is_some()
                {
                    return Err(laravel::Error::msg(
                        "a primary key cannot be a writable persistence attribute",
                    ));
                }
            }

            if context.edit.is_some()
                && let Some(parent) = &record
            {
                for relation in &mapping.related {
                    if get_path(&values, &relation.path).is_some() {
                        (relation.check_membership)(context.clone(), parent.clone()).await?;
                    }
                }
            }

            for link in &mapping.linked {
                link.check(&mapping, &context, ownership.as_ref())?;
            }
            let original = (!mapping.linked.is_empty())
                .then(|| record.clone())
                .flatten();
            let mut foreign = Vec::new();
            let mut pivots = Vec::new();
            for link in &mapping.associations {
                let Some(value) = get_path(&values, &link.path) else {
                    continue;
                };
                let here = link.context(&context, mapping.source.as_ref());
                let path = join(
                    &here.container(),
                    link.path.rsplit('.').next().unwrap_or_default(),
                );
                if context
                    .edit
                    .as_ref()
                    .is_some_and(|edit| edit.preserves(&path))
                {
                    continue;
                }
                let Some(column) = &link.column else {
                    pivots.push((link, value, path));
                    continue;
                };
                if is_parent_key(column.column()) {
                    continue;
                }
                if column.column() == M::META.key.name()
                    || ownership
                        .as_ref()
                        .is_some_and(|owner| owner.column == column.column())
                {
                    return Err(laravel::Error::msg(
                        "an association cannot change the primary key or tenant",
                    ));
                }
                let mut keys = link.association.authorized(&here, &path, value).await?;
                let original = record
                    .as_ref()
                    .map(|record| column.read(record))
                    .transpose()?
                    .flatten()
                    .map_or_default(|(_, value)| value);
                // An inaccessible link isn't a blank choice that may be replaced or cleared.
                if !original.is_null() && link.association.linked_value(&here).await? != original {
                    continue;
                }
                foreign.push((link, column, keys.pop().unwrap_or_default(), original));
            }

            let mut record = if let Some(save) = &mapping.save {
                let mut input = values.clone();
                if let Some((column, value)) = parent_key {
                    input.insert(column.clone(), value.clone());
                }
                let mut saved = save(context, Value::Object(input)).await?;
                if record
                    .as_ref()
                    .is_some_and(|previous| !laravel::model::__is(previous, &saved))
                {
                    return Err(laravel::Error::msg(
                        "`save_using()` must return the record being edited",
                    ));
                }
                if !foreign.is_empty() {
                    check_record_connection(&saved)?;
                    if let Some(owner) = &ownership {
                        owner.check(&saved, true).await?;
                    }
                }
                for (_, column, value, original) in &foreign {
                    if original != value
                        && column
                            .read(&saved)?
                            .is_some_and(|(_, current)| &current == original)
                    {
                        #[expect(
                            clippy::disallowed_methods,
                            reason = "only update a checked custom save's unchanged foreign key"
                        )]
                        let write = Write::Update(UpdateBuilder::new(&mut saved));
                        if let Write::Update(update) = column.apply(write, value.clone())? {
                            update.await?;
                        }
                    }
                }
                saved
            } else {
                let container = mapping
                    .source
                    .as_ref()
                    .map_or_default(|source| source.container.join("."));
                let preserved = |attribute: &dyn Attribute<M>| {
                    context.edit.as_ref().is_some_and(|edit| {
                        attribute
                            .path()
                            .is_some_and(|path| edit.preserves(&join(&container, path)))
                    })
                };
                let mut existing = record;
                let mut write = match &mut existing {
                    #[expect(
                        clippy::disallowed_methods,
                        reason = "authorize_record locked the owned row before the update"
                    )]
                    Some(record) => Write::Update(UpdateBuilder::new(record)),
                    None => Write::Create(match &membership {
                        // Laravel applies the relationship's foreign key after all builder values.
                        Some(member) => member.query.create().into(),
                        None => create,
                    }),
                };
                if let Some(seed) = &mapping.seed
                    && let Write::Create(create) = write
                {
                    write = Write::Create(seed(context.clone(), create).await?);
                }
                // Trusted values run last, so browser input cannot replace them.
                for server_only in [false, true] {
                    if server_only {
                        for (_, column, value, _) in &foreign {
                            write = column.apply(write, value.clone())?;
                        }
                    }
                    for attribute in &mapping.attributes {
                        if attribute.server_only() == server_only
                            && !preserved(attribute.as_ref())
                            && !is_parent_key(attribute.column())
                            && ownership
                                .as_ref()
                                .is_none_or(|owner| owner.column != attribute.column())
                            && let Some(value) = attribute.source(context.clone()).await?
                        {
                            write = attribute.apply(write, value)?;
                        }
                    }
                }
                if let (Some(column), Some(position)) = (&mapping.order_column, mapping.position) {
                    write = column.apply(write, serde_json::to_value(position)?)?;
                }
                let database_refusal =
                    |error| ActionFailed::database_refusal(error, mapping.api_failure);
                match write {
                    Write::Create(create) => {
                        let create = match &mapping.before_insert {
                            Some(prepare) if mapping.create.is_none() => {
                                prepare(context.clone(), create).await?
                            }
                            _ => create,
                        };
                        let create = match &mut ownership {
                            Some(owner) => owner.associate(create)?,
                            None => create,
                        };
                        Pending::start_write();
                        match &mapping.create {
                            Some(insert) if membership.is_some() => {
                                Membership::created(insert(context.clone(), create)).await?
                            }
                            Some(insert) => insert(context.clone(), create).await?,
                            None => create.await.map_err(database_refusal)?,
                        }
                    }
                    Write::Update(update) => {
                        update.await.map_err(database_refusal)?;
                        existing.expect("an update has a record")
                    }
                }
            };

            check_record_connection(&record)?;
            if mapping.save.is_some()
                && let (Some(column), Some(position)) = (&mapping.order_column, mapping.position)
            {
                if let Some(ownership) = &ownership {
                    ownership.check(&record, true).await?;
                }
                #[expect(
                    clippy::disallowed_methods,
                    reason = "only reorder the custom save's result after checking its ownership"
                )]
                let write = Write::Update(UpdateBuilder::new(&mut record));
                if let Write::Update(update) =
                    column.apply(write, serde_json::to_value(position)?)?
                {
                    update.await?;
                }
            }
            if let Some(ownership) = &ownership {
                ownership.check(&record, true).await?;
            }

            let context =
                mapping.record_context(&parent.with_state(values.clone()), Some(record.clone()));
            // A custom owner key isn't exposed by the descriptor. Verify that the native
            // relationship actually resolves to the authorized record before committing.
            for (link, column, value, original) in foreign {
                if !value.is_null()
                    && value != original
                    && column
                        .read(&record)?
                        .is_some_and(|(_, current)| current == value)
                    && link
                        .association
                        .linked_value(&link.context(&context, mapping.source.as_ref()))
                        .await?
                        != value
                {
                    return Err(laravel::Error::msg(
                        "a belongs_to select must reference the related primary key",
                    ));
                }
            }
            for (link, value, path) in pivots {
                let here = link.context(&context, mapping.source.as_ref());
                link.association.sync(&here, &path, value).await?;
            }
            // An inverse select may have replaced all links, including the required parent.
            if let Some(member) = membership {
                let key = M::META.key.get(&record).clone();
                if operation == Operation::Create
                    && let Some(attach) = member.attach
                {
                    attach(key, pivot).await?;
                } else if !pivot.is_empty()
                    && let Some(link) = &member.pivot
                {
                    link.update(key, pivot_link, &pivot).await?;
                }
            }
            let after = match operation {
                Operation::Create => &mapping.after_create,
                _ => &mapping.after_update,
            };
            if let Some(after) = after {
                after(context.clone(), values.clone()).await?;
            }
            // A sibling may create or move a record into another repeater's filter during this save.
            let mut pending = Vec::new();
            for relation in &mapping.related {
                if let Some(value) = get_path(&values, &relation.path) {
                    let value = if relation.condition {
                        value.clone()
                    } else {
                        Value::Null
                    };
                    pending.push((relation.prepare)(context.clone(), record.clone(), value).await?);
                }
            }
            let refusal = |error: laravel::Error| {
                if context.edit.is_some() && matches!(error.status().as_u16(), 403 | 404) {
                    error.with_header("X-Filament-Edit-Refusal", "operation")
                } else {
                    error
                }
            };
            for save in pending {
                save.await.map_err(refusal)?;
            }
            for link in &mapping.linked {
                if let Some(value) = get_path(&values, &link.path) {
                    let here = context.clone().with_fresh_record(record.clone());
                    link.write(&here, original.as_ref(), &mut record, value)
                        .await
                        .map_err(refusal)?;
                }
            }

            // Keep the returned model native; loading related values is a separate read.
            Ok(record)
        })
    }

    /// Deletes `record` and its children. With `guard`, a repeater's permissions and the path
    /// of its items, it first checks the item, refilled from `record`, may be deleted.
    fn delete(
        self: &Arc<Self>,
        parent: Context,
        record: M,
        guard: Option<(ItemPermissions, String)>,
    ) -> CallbackFuture<()> {
        let mut mapping = (**self).clone();
        mapping.plans.clear();
        mapping.source = Some(Source::new(&parent));
        let mapping = Arc::new(mapping);
        Box::pin(async move {
            mapping.check()?;
            check_record_connection(&record)?;
            let context = mapping.record_context(&parent, Some(record.clone()));
            authorize_record::<M>(
                mapping.authorize.as_ref(),
                context.clone(),
                Operation::Delete,
            )
            .await?;
            let context = mapping.reconstruct(&context, Map::new(), true).await?;
            if let Some((permissions, path)) = guard
                && !permissions.can_delete_item(&context).await?
            {
                return Err(InvalidInput::new()
                    .with(
                        &path,
                        crate::localization::get("filament-forms::validation.cannot_delete"),
                    )
                    .into());
            }
            let mut mapping = (*mapping).clone();
            mapping.source = Some(Source::new(&context));
            let (mapping, _) = mapping
                .resolve(&context, context.state().snapshot(), None, true)
                .await?;

            for relation in &mapping.related {
                (relation.remove)(context.clone(), record.clone()).await?;
            }

            #[expect(
                clippy::disallowed_methods,
                reason = "authorize_record checked and locked the owned child before recursive deletion"
            )]
            laravel::model::__delete(record).await?;
            if let Some(after) = &mapping.after_delete {
                after(context).await?;
            }
            Ok(())
        })
    }

    async fn reconstruct(
        &self,
        context: &Context,
        seed: Map<String, Value>,
        discover_hidden_schemas: bool,
    ) -> laravel::Result<Context> {
        let state = FormState::new(context.state().snapshot());
        state.set(context.container(), Value::Object(seed));
        let context = context.sharing(&state);

        for _ in 0..RESOLVE_LIMIT {
            let before = state.snapshot();
            let (tree, _) = self
                .schema
                .resolve(&context, &state, discover_hidden_schemas)
                .await?;

            for (index, field, path) in tree.fields() {
                if get_path(&state.snapshot(), path).is_some() {
                    continue;
                }

                let here = tree.at(&context, index);
                let native = field
                    .base()
                    .read_attribute(&tree.at_owner(&context, index))
                    .await?;
                let normalize = native.is_some() || field.base().fill_using.is_some();
                let value = match native {
                    Some(value) => value,
                    None => field.default(&here, &state).await?,
                };
                let value = field.apply_fill(&here, &state, value).await?;
                let value = if normalize && field.item_schema().is_none() {
                    field
                        .filled_state(&here.with_state(state.snapshot()), value)
                        .await?
                } else if normalize {
                    field.to_browser(&here, &state, value).await?
                } else {
                    value
                };
                state.set(path, value);
            }

            if state.holds(&before) {
                return Ok(context);
            }
        }

        Err(laravel::Error::msg(
            "the reconstructed record's schema did not stabilize",
        ))
    }

    async fn plan(
        &self,
        context: &Context,
        values: Arc<Map<String, Value>>,
        submitted_values: Option<&Map<String, Value>>,
        discover_hidden_schemas: bool,
    ) -> laravel::Result<(Plan, DeletionSchema)> {
        let writing = submitted_values.is_some();
        let state = FormState::new(values);
        let (tree, schemas_hidden) = self
            .schema
            .resolve(context, &state, discover_hidden_schemas)
            .await?;
        Plan::check_paths(&tree)?;

        let mut submitted = HashSet::new();

        if writing {
            for (index, field, _) in tree.fields() {
                if tree.ancestors(index).iter().any(|ancestor| {
                    tree.entries[*ancestor].field().is_some() && !submitted.contains(ancestor)
                }) {
                    continue;
                }

                // A rebuilt item keeps its owner's visibility, but not its submission opt-in.
                let mut resolved = tree.resolve_field(index, context, &state).await?.field;
                resolved.hidden |= schemas_hidden;

                if (resolved.disabled || resolved.hidden)
                    && !submitted_anyway(&tree, index, &resolved, context, &state).await?
                {
                    continue;
                }

                if field.is_submitted(&tree.at(context, index), &state).await? {
                    submitted.insert(index);
                }
            }
        }

        let conditions = if let Some(values) = submitted_values {
            tree.relationship_conditions(
                context,
                &state,
                values,
                &context.container(),
                &submitted,
                None,
            )
            .await?
        } else {
            HashMap::new()
        };
        let hidden = if discover_hidden_schemas {
            HashSet::new()
        } else {
            tree.hidden_schemas(context, &state, schemas_hidden).await?
        };

        let dynamic_layout = tree.entries.iter().enumerate().any(|(index, entry)| {
            entry.dynamic
                && matches!(entry.component.as_ref().map(|component| &*component.0),
                    Some(Inner::Node(node)) if node.relationship.is_none() && node.display_items.is_none())
                && !tree.ancestors(index).iter().any(|parent| {
                    let ancestor = &tree.entries[*parent];
                    ancestor.item.is_some()
                        || matches!(ancestor.component.as_ref().map(|component| &*component.0),
                            Some(Inner::Node(node)) if node.relationship.is_some())
                })
        });
        let deletion_schema = if schemas_hidden && (self.schema.withholds_body() || dynamic_layout)
        {
            DeletionSchema::Unverified
        } else if dynamic_layout || self.schema.body.value().is_none() {
            DeletionSchema::Reconstruct
        } else {
            DeletionSchema::Complete
        };
        let plan = Plan::from_tree(
            &tree,
            &tree.roots,
            &context.container(),
            writing.then_some(&submitted),
            &conditions,
            &hidden,
            schemas_hidden,
        );
        Ok((plan, deletion_schema))
    }

    async fn resolve(
        &self,
        context: &Context,
        values: Arc<Map<String, Value>>,
        submitted_values: Option<&Map<String, Value>>,
        discover_hidden_schemas: bool,
    ) -> laravel::Result<(Self, DeletionSchema)> {
        let writing = submitted_values.is_some();
        let (plan, deletion_schema) = if let Some(plan) = self.plans.first() {
            (plan.clone(), DeletionSchema::Complete)
        } else {
            self.plan(context, values, submitted_values, discover_hidden_schemas)
                .await?
        };

        let mut mapping = self.clone();
        for entry in plan.entries {
            if let Some(attribute) = &entry.attribute
                && !context.allows_form_column(attribute.name())
            {
                continue;
            }
            if let Some((relationship, schema, children)) = entry.relationship {
                if let Some(descriptor) = relationship.factory.downcast_ref::<Arc<Descriptor<M>>>()
                {
                    mapping.linked.push(Linked {
                        descriptor: Arc::clone(descriptor),
                        values_path: join(&self.values_path, &entry.path),
                        path: entry.path,
                        condition: entry.condition,
                        schema,
                        plans: children,
                        source: self.source.clone(),
                    });
                    continue;
                }
                let factory = relationship
                    .factory
                    .downcast_ref::<RelatedFactory<M>>()
                    .ok_or_else(|| {
                        laravel::Error::msg(
                            "a relationship descriptor belongs to the wrong parent model",
                        )
                    })?;
                let mut relation = factory(
                    entry.path,
                    schema,
                    if writing { children } else { Vec::new() },
                    self.source.clone(),
                    &self.values_path,
                );
                relation.condition = entry.condition;
                mapping.related.push(relation);
            } else if let Some(association) = entry.association {
                association.check_connection()?;
                let column = if let Some(foreign) = association.foreign() {
                    let factory = entry
                        .attribute
                        .as_ref()
                        .filter(|attribute| attribute.name() == foreign)
                        .and_then(ColumnBinding::factory::<M>)
                        .ok_or_else(|| {
                            laravel::Error::msg(
                                "a belongs_to field must map its typed foreign key column",
                            )
                        })?;
                    Some(factory(entry.path.clone()))
                } else {
                    None
                };
                mapping.associations.push(Link {
                    path: entry.path,
                    association,
                    column,
                });
            } else if let Some(attribute) = entry.attribute {
                let factory = attribute.factory::<M>().ok_or_else(|| {
                    laravel::Error::msg("an attribute descriptor belongs to the wrong model")
                })?;
                mapping.attributes.push(factory(entry.path));
            }
        }
        mapping.check()?;
        Ok((mapping, deletion_schema))
    }
}

enum DeletionSchema {
    Complete,
    Reconstruct,
    Unverified,
}

impl<M: Model> Default for ModelPersistence<M> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model> fmt::Debug for ModelPersistence<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ModelPersistence")
            .field("model", &M::META.name)
            .finish_non_exhaustive()
    }
}

#[derive(Clone)]
struct Related<M> {
    path: String,
    condition: bool,
    connection: Option<&'static str>,
    check: Check,
    load: LoadRelated<M>,
    check_membership: CheckRelated<M>,
    prepare: PrepareRelated<M>,
    capture: CaptureRelated<M>,
    remove: RemoveRelated<M>,
}

fn check_membership<M: Model, N: Model>(
    path: &str,
    relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
    mapping: &Arc<ModelPersistence<N>>,
) -> CheckRelated<M> {
    let path = path.to_owned();
    let mapping = Arc::clone(mapping);
    Arc::new(move |context, parent| {
        let mapping = Arc::clone(&mapping);
        let path = path.clone();
        Box::pin(async move {
            let edit = context.edit.as_ref().expect("protected edit");
            let key = EditSnapshot::relationship(&parent, relation.__relation().name(), &path)?;
            let Some(checked) = edit.loaded::<N>(&key) else {
                return Err(StructureConflict.into());
            };
            // The merged schema can change the filter without changing the repeater's path.
            if mapping.collection && mapping.schema.dynamic_relationship {
                let selected = mapping
                    .select(&context, relation(&parent), true, true)
                    .await?;
                if selected
                    .iter()
                    .map(|record| N::META.key.get(record))
                    .ne(checked.iter().map(|record| N::META.key.get(record)))
                {
                    return Err(StructureConflict.into());
                }
            }
            Ok(())
        })
    })
}

fn capture_deletion<M: Model, N: Model>(
    path: &str,
    relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
    mapping: &Arc<ModelPersistence<N>>,
) -> CaptureRelated<M> {
    let path = path.to_owned();
    let mapping = Arc::clone(mapping);
    Arc::new(move |context, parent, owner| {
        let mapping = Arc::clone(&mapping);
        let path = path.clone();
        Box::pin(async move {
            capture_children(
                &context,
                &parent,
                relation,
                &path,
                &owner,
                &[],
                &mapping.schema,
            )
            .await
        })
    })
}

async fn capture_children<M: Model, N: Model>(
    context: &Context,
    parent: &M,
    relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
    path: &str,
    owner: &str,
    records: &[N],
    schema: &RetainedSchema,
) -> laravel::Result<()> {
    let edit = context.edit.as_ref().expect("protected edit");
    let key = EditSnapshot::relationship(parent, relation.__relation().name(), path)?;
    if edit.loaded::<N>(&format!("{key}.*")).is_none() {
        let query = context
            .scope_query(relation(parent))?
            .order_by(N::META.key.asc());
        let query = if edit.locking {
            query.lock_for_update()
        } else {
            query
        };
        let children = query.get().await?;
        // An unseen record's own schema hasn't been authorized for reading.
        // Never delete a subtree we couldn't verify without traversing it.
        if children.iter().any(|child| {
            !records
                .iter()
                .any(|record| N::META.key.get(record) == N::META.key.get(child))
        }) && may_have_relationships(&schema.body, &schema.slots)
        {
            edit.unverified(owner);
        }
        edit.remember_children(&key, owner, children);
    }
    Ok(())
}

fn may_have_relationships(body: &Prop<Schema>, slots: &[Component]) -> bool {
    let Some(schema) = body.value() else {
        return true;
    };
    schema
        .components
        .iter()
        .chain(slots)
        .any(|component| match &*component.0 {
            Inner::Node(node) => {
                node.relationship.is_some() || may_have_relationships(&node.schema, &node.slots)
            }
            Inner::Field(field) => {
                field.base().has_relationship()
                    || field
                        .item_schema()
                        .is_some_and(|schema| may_have_relationships(schema, &[]))
            }
            Inner::Form(_) => false,
        })
}

async fn children<M: Model, N: Model>(
    context: &Context,
    parent: &M,
    relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
    path: &str,
) -> laravel::Result<Vec<N>> {
    if let Some(edit) = &context.edit {
        let native = relation.__relation();
        let key = EditSnapshot::relationship(
            parent,
            native.name(),
            if native.holds_one() { "" } else { path },
        )?;
        return edit.children(&key).ok_or_else(|| StructureConflict.into());
    }
    // Recursive deletion ignores form filters, not tenant ownership.
    context.scope_query(relation(parent))?.get().await
}

fn prepare_related_save<M: Model, N: Model>(
    relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
    path: String,
    mapping: Arc<ModelPersistence<N>>,
    many: bool,
    save: impl Fn(Context, M, Value, Vec<N>) -> CallbackFuture<()> + Send + Sync + 'static,
) -> PrepareRelated<M> {
    let save = Arc::new(save);
    Arc::new(move |context, parent, value| {
        let mapping = Arc::clone(&mapping);
        let save = Arc::clone(&save);
        let path = path.clone();
        Box::pin(async move {
            let records = mapping
                .loaded(&context, &parent, relation, &path, many)
                .await?;
            Ok(save(context, parent, value, records))
        })
    })
}

enum Write<'a, M: Model> {
    Create(CreateBuilder<M>),
    Update(UpdateBuilder<'a, M>),
}

trait Attribute<M>: Send + Sync {
    fn column(&self) -> &str;
    fn path(&self) -> Option<&str>;
    fn server_only(&self) -> bool {
        self.path().is_none()
    }
    fn read<'a>(&'a self, record: &M) -> laravel::Result<Option<(&'a str, Value)>>;
    fn source(&self, context: Context) -> CallbackFuture<Option<Value>>;
    fn accepts(&self, value: &Value) -> bool;
    fn apply<'a>(&self, write: Write<'a, M>, value: Value) -> laravel::Result<Write<'a, M>>
    where
        M: Model;
}

struct MappedColumn<M, T> {
    path: Option<String>,
    column: Column<M, T>,
    value: Option<Prop<T>>,
}

type AttributeFactory<M> = Arc<dyn Fn(String) -> Arc<dyn Attribute<M>> + Send + Sync>;
type RelatedFactory<M> = Arc<
    dyn Fn(String, RetainedSchema, Vec<Plan>, Option<Source>, &str) -> Related<M> + Send + Sync,
>;

#[derive(Clone)]
struct RetainedSchema {
    // Singular schema callbacks read beside their component, not at the persistence root.
    owner: Option<Vec<String>>,
    defaults: EntryScope,
    body: Prop<Schema>,
    slots: Vec<Component>,
    hidden: Prop<bool>,
    inherited_hidden: bool,
    may_submit_when_hidden: bool,
    dynamic_relationship: bool,
    /// The owning repeater's `deletable()` and `reorderable()`, which saving checks.
    item_permissions: Option<ItemPermissions>,
}

impl RetainedSchema {
    fn fixed(schema: Schema) -> Self {
        Self {
            owner: None,
            defaults: EntryScope::default(),
            body: Prop::fixed(schema),
            slots: Vec::new(),
            hidden: Prop::fixed(false),
            inherited_hidden: false,
            may_submit_when_hidden: false,
            dynamic_relationship: false,
            item_permissions: None,
        }
    }

    fn from_entry(
        tree: &Tree,
        index: usize,
        hidden: &HashSet<usize>,
        inherited_hidden: bool,
    ) -> Self {
        let entry = &tree.entries[index];
        match entry.component.as_ref().map(|component| &*component.0) {
            Some(Inner::Node(node)) => Self {
                owner: Some(entry.container.clone()),
                defaults: entry.defaults.clone(),
                body: node.schema.clone(),
                slots: node.slots.clone(),
                hidden: node.hidden.clone(),
                inherited_hidden: inherited_hidden
                    || entry.parent.is_some_and(|parent| hidden.contains(&parent)),
                may_submit_when_hidden: entry.may_submit_when_hidden,
                dynamic_relationship: false,
                item_permissions: None,
            },
            Some(Inner::Field(field)) => Self {
                owner: None,
                defaults: entry.defaults.clone(),
                body: field
                    .item_schema()
                    .cloned()
                    .unwrap_or_else(|| Prop::fixed(Schema::default())),
                slots: Vec::new(),
                hidden: Prop::fixed(false),
                inherited_hidden: inherited_hidden || hidden.contains(&index),
                may_submit_when_hidden: entry.may_submit_when_hidden,
                dynamic_relationship: tree
                    .ancestors(index)
                    .iter()
                    .any(|parent| tree.entries[*parent].dynamic),
                item_permissions: field.base().item_permissions.clone(),
            },
            _ => Self::fixed(Schema::default()),
        }
    }

    fn withholds_body(&self) -> bool {
        self.body.value().is_none() && (self.owner.is_some() || !self.may_submit_when_hidden)
    }

    async fn resolve(
        &self,
        context: &Context,
        state: &FormState,
        discover_hidden_schemas: bool,
    ) -> laravel::Result<(Tree, bool)> {
        let owner = self.owner.as_ref().map(|container| context.at(container));
        let owner = owner.as_ref().unwrap_or(context);
        let hidden = !discover_hidden_schemas
            && (self.inherited_hidden
                || (!self.hidden.is_expression() && self.hidden.resolve(owner).await?));
        // Only item schemas opt in. Nested sections still inherit the hidden state.
        let schema = if hidden && self.withholds_body() {
            Schema::default()
        } else {
            self.body.resolve(owner).await?
        };
        let tree = tree::resolve(
            Children::new(
                &self.slots,
                &schema,
                &self.defaults,
                self.may_submit_when_hidden,
            ),
            &[],
            context.container_levels(),
            Mode::Live {
                context,
                state,
                discover_hidden_schemas,
                schemas_hidden: hidden,
            },
        )
        .await?;
        Ok((tree, hidden))
    }
}

#[derive(Clone)]
struct Source {
    values: Arc<Map<String, Value>>,
    container: Vec<String>,
    item: Option<(String, usize)>,
}

impl Source {
    fn new(context: &Context) -> Self {
        Self {
            values: context.state().snapshot(),
            container: context.container_levels().to_vec(),
            item: context
                .item_key()
                .zip(context.item_index())
                .map(|(key, index)| (key.to_owned(), index)),
        }
    }

    fn context(&self, context: &Context) -> Context {
        let context = context
            .with_state(Arc::clone(&self.values))
            .at(&self.container);
        match &self.item {
            Some((key, index)) => context.with_item(key, *index),
            None => context,
        }
    }
}

/// Request-local handoff from the modal to its action. The submitted
/// data may omit fields which determined the mapping, so never reconstruct it from that data.
#[derive(Default)]
pub(crate) struct ActionForm {
    pub(crate) schema: OnceLock<Schema>,
    submission: OnceLock<(Plan, Source)>,
}

impl fmt::Debug for ActionForm {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("ActionForm").finish_non_exhaustive()
    }
}

impl ActionForm {
    pub(crate) async fn retain_submission(
        &self,
        context: &Context,
        tree: &Tree,
        submitted: &HashSet<usize>,
        conditions: &HashMap<usize, bool>,
    ) -> laravel::Result<()> {
        Plan::check_paths(tree)?;
        let state = FormState::new(Arc::clone(&tree.values));
        let hidden = tree.hidden_schemas(context, &state, false).await?;
        let plan = Plan::from_tree(
            tree,
            &tree.roots,
            "",
            Some(submitted),
            conditions,
            &hidden,
            false,
        );
        let source = Source::new(&context.sharing(&state));
        self.submission
            .set((plan, source))
            .map_err(|_| laravel::Error::msg("action form already submitted"))
    }
}

/// The pivot values of a related save: the form's own, plus the values a direct call passed for
/// attributes without a field in the form. A field that hides or disables its value keeps it
/// out, as it does for the record's own attributes.
fn with_direct_pivot(
    submitted: Option<Value>,
    direct: Option<&Value>,
    fields: &[String],
) -> Option<Value> {
    let Some(direct) = direct else {
        return submitted;
    };
    let Value::Object(direct) = direct else {
        // Validation rejects a direct `pivot` value that isn't an object.
        return submitted.or_else(|| Some(direct.clone()));
    };
    let mut values = match submitted {
        Some(Value::Object(values)) => values,
        None => Map::new(),
        submitted => return submitted,
    };
    for (name, value) in direct {
        if !fields.contains(name) && !values.contains_key(name) {
            values.insert(name.clone(), value.clone());
        }
    }
    (!values.is_empty()).then_some(Value::Object(values))
}

#[derive(Clone, Default)]
struct Plan {
    entries: Vec<Planned>,
    container: Vec<String>,
    selector: Option<Value>,
    item: Option<(String, usize)>,
    /// The attribute names of submitted pivot fields, which the action saves on the link.
    pivot_fields: Vec<String>,
}

/// The attribute name of a field built with `from_pivot_attribute()`.
fn pivot_field_name(entry: &tree::Entry) -> Option<String> {
    entry
        .field()
        .and_then(|field| field.base().attribute_case())
        .filter(|attribute| attribute.pivot)
        .map(|attribute| attribute.name().to_owned())
}

impl Plan {
    fn check_paths(tree: &Tree) -> laravel::Result<()> {
        let mut relationships = HashSet::new();
        let mut paths = HashSet::new();
        for (index, entry) in tree.entries.iter().enumerate() {
            if !match entry.component.as_ref().map(|component| &*component.0) {
                Some(Inner::Node(node)) => node.relationship.is_some(),
                Some(Inner::Field(field)) => {
                    field.base().relationship.is_some() || field.base().association.is_some()
                }
                _ => false,
            } {
                continue;
            }
            let scope = tree.ancestors(index).into_iter().find_map(|parent| {
                let ancestor = &tree.entries[parent];
                if ancestor.item.is_some() {
                    ancestor.parent
                } else if ancestor.field().is_none() && relationships.contains(&parent) {
                    Some(parent)
                } else {
                    None
                }
            });
            if !paths.insert((scope, entry.path.as_deref())) {
                return Err(laravel::Error::msg(
                    "relationship components must have distinct state paths within their persistence scope",
                ));
            }
            relationships.insert(index);
        }
        Ok(())
    }

    fn from_tree(
        tree: &Tree,
        roots: &[usize],
        prefix: &str,
        submitted: Option<&HashSet<usize>>,
        conditions: &HashMap<usize, bool>,
        hidden: &HashSet<usize>,
        inherited_hidden: bool,
    ) -> Self {
        let mut planned = Vec::new();
        let mut pivot_fields = Vec::new();
        for index in roots {
            let entry = &tree.entries[*index];
            // A collection's slots belong to this record. Its rows are either
            // part of the attribute or planned separately by `relationship_children`.
            if entry.item.is_some() {
                continue;
            }
            // The related record action saves a pivot value on the link, not on the record. A
            // hidden field is listed too, so an attribute the action doesn't allow still fails.
            if let Some(name) = pivot_field_name(entry) {
                pivot_fields.push(name);
                continue;
            }
            if entry.field().is_some()
                && submitted.is_some_and(|submitted| !submitted.contains(index))
            {
                continue;
            }
            let path = entry.path.as_deref().unwrap_or_default();
            let relative = if prefix.is_empty() {
                path
            } else {
                path.strip_prefix(prefix)
                    .and_then(|path| path.strip_prefix('.'))
                    .unwrap_or(path)
            };
            let (attribute, relationship) =
                match entry.component.as_ref().map(|component| &*component.0) {
                    Some(Inner::Node(node)) => (None, node.relationship.as_ref()),
                    Some(Inner::Field(field)) => (
                        field.base().attribute.as_ref(),
                        field.base().relationship.as_ref(),
                    ),
                    _ => (None, None),
                };
            if let Some(relationship) = relationship {
                if entry.field().is_none() && submitted.is_some() && !conditions.contains_key(index)
                {
                    continue;
                }
                let children = Self::relationship_children(
                    tree,
                    entry,
                    submitted,
                    conditions,
                    hidden,
                    inherited_hidden,
                );
                planned.push(Planned {
                    path: relative.to_owned(),
                    condition: conditions.get(index).copied().unwrap_or(true),
                    attribute: None,
                    association: None,
                    relationship: Some((
                        Arc::clone(relationship),
                        RetainedSchema::from_entry(tree, *index, hidden, inherited_hidden),
                        children,
                    )),
                });
            } else if attribute.is_some()
                || entry
                    .field()
                    .is_some_and(|field| field.base().association.is_some())
            {
                planned.push(Planned {
                    path: relative.to_owned(),
                    condition: true,
                    attribute: attribute.cloned(),
                    association: entry
                        .field()
                        .and_then(|field| field.base().association.clone()),
                    relationship: None,
                });
            }
            if relationship.is_none() || entry.field().is_some() {
                let children = Self::from_tree(
                    tree,
                    &entry.children,
                    prefix,
                    submitted,
                    conditions,
                    hidden,
                    inherited_hidden,
                );
                planned.extend(children.entries);
                pivot_fields.extend(children.pivot_fields);
            }
        }
        Self {
            entries: planned,
            pivot_fields,
            container: prefix
                .split('.')
                .filter(|level| !level.is_empty())
                .map(str::to_owned)
                .collect(),
            selector: get_path(&tree.values, &format!("{prefix}._record")).cloned(),
            item: None,
        }
    }

    fn relationship_children(
        tree: &Tree,
        entry: &tree::Entry,
        submitted: Option<&HashSet<usize>>,
        conditions: &HashMap<usize, bool>,
        hidden: &HashSet<usize>,
        inherited_hidden: bool,
    ) -> Vec<Self> {
        if entry.field().is_some() {
            entry
                .children
                .iter()
                .filter(|index| tree.entries[**index].item.is_some())
                .enumerate()
                .map(|(position, index)| {
                    let item = &tree.entries[*index];
                    let mut plan = Self::from_tree(
                        tree,
                        &item.children,
                        item.path.as_deref().unwrap_or_default(),
                        submitted,
                        conditions,
                        hidden,
                        inherited_hidden,
                    );
                    plan.item = item.item.as_ref().map(|key| (key.clone(), position));
                    plan
                })
                .collect()
        } else {
            vec![Self::from_tree(
                tree,
                &entry.children,
                entry.path.as_deref().unwrap_or_default(),
                submitted,
                conditions,
                hidden,
                inherited_hidden,
            )]
        }
    }
}

#[derive(Clone)]
struct Planned {
    path: String,
    condition: bool,
    attribute: Option<ColumnBinding>,
    association: Option<Association>,
    relationship: Option<(Arc<RelationshipSubject>, RetainedSchema, Vec<Plan>)>,
}

#[derive(Clone)]
struct Link<M: Model> {
    path: String,
    association: Association,
    column: Option<Arc<dyn Attribute<M>>>,
}

impl<M: Model> Link<M> {
    fn context(&self, context: &Context, source: Option<&Source>) -> Context {
        let context = source.map_or_else(|| context.clone(), |source| source.context(context));
        let Some((prefix, _)) = self.path.rsplit_once('.') else {
            return context;
        };
        let mut container = context.container_levels().to_vec();
        container.extend(prefix.split('.').map(str::to_owned));
        context.at(&container)
    }
}

type ReadColumn = Arc<dyn Fn(&Context) -> laravel::Result<Option<Value>> + Send + Sync>;
type ColumnChoices = Result<HashMap<TypeId, ColumnBinding>, &'static str>;

#[derive(Clone)]
pub(crate) struct ColumnBinding(Instance, ReadColumn, &'static str);

impl ColumnBinding {
    pub(crate) fn new<M: Model, T>(column: Column<M, T>) -> Self
    where
        T: Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync + 'static,
    {
        let factory: AttributeFactory<M> = Arc::new(move |path| {
            Arc::new(MappedColumn {
                path: Some(path),
                column,
                value: None,
            })
        });
        Self(
            Arc::new(factory),
            Arc::new(move |context| {
                context
                    .subject::<M>()?
                    .map(|record| serde_json::to_value(column.get(&record)).map_err(Into::into))
                    .transpose()
            }),
            column.name(),
        )
    }

    pub(crate) fn name(&self) -> &'static str {
        self.2
    }

    fn alternatives<const N: usize>(name: &'static str, columns: [(TypeId, Self); N]) -> Self {
        let choices = HashMap::from(columns);
        let choices = Arc::new(if choices.len() != N {
            Err("shared field columns must belong to distinct models")
        } else if choices.values().any(|column| column.name() != name) {
            Err("shared field columns must have the same column name")
        } else {
            Ok(choices)
        });
        Self(
            choices.clone(),
            Arc::new(move |context| {
                let choices = choices
                    .as_ref()
                    .as_ref()
                    .map_err(|problem| laravel::Error::msg(*problem))?;
                match context.subject_type().and_then(|model| choices.get(&model)) {
                    Some(column) => column.read(context),
                    None => Ok(None),
                }
            }),
            name,
        )
    }

    pub(crate) fn problem(&self) -> Option<&'static str> {
        self.0
            .downcast_ref::<ColumnChoices>()?
            .as_ref()
            .err()
            .copied()
    }

    fn factory<M: Model>(&self) -> Option<&AttributeFactory<M>> {
        if let Some(choices) = self.0.downcast_ref::<ColumnChoices>() {
            return choices
                .as_ref()
                .ok()?
                .get(&TypeId::of::<M>())?
                .0
                .downcast_ref();
        }
        self.0.downcast_ref()
    }

    pub(crate) fn belongs_to<M: Model>(&self) -> bool {
        self.factory::<M>().is_some()
    }

    pub(crate) fn read(&self, context: &Context) -> laravel::Result<Option<Value>> {
        (self.1)(context)
    }
}

impl fmt::Debug for ColumnBinding {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ColumnBinding")
            .finish_non_exhaustive()
    }
}

type LoadItems =
    dyn Fn(Context, String, RetainedSchema) -> CallbackFuture<Option<Value>> + Send + Sync;

pub(crate) struct RelationshipSubject {
    factory: Box<dyn Any + Send + Sync>,
    pub(crate) linked: bool,
    load_items: Box<LoadItems>,
    pub(crate) view_items: Box<dyn Fn(Context) -> CallbackFuture<Vec<Instance>> + Send + Sync>,
    pub(crate) subject: Subject,
    /// The relationship's name, such as `metadata`, which a singular relationship's layout
    /// nests its state under unless it sets its own `state_path()`.
    pub(crate) name: &'static str,
}

impl RelationshipSubject {
    pub(crate) fn new<M: Model, N: Model>(
        relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
        mut persistence: ModelPersistence<N>,
        collection: bool,
    ) -> Self {
        // Only this private owned copy inherits the root boundary. Reusing the
        // caller's policy as a root must still require explicit authorization.
        persistence.collection = collection;
        persistence
            .authorize
            .get_or_insert_with(|| Arc::new(|_, _| Box::pin(async { Ok(()) })));
        let reading = Arc::new(persistence.clone());
        let name = relationship_name(relation.__relation().name());
        let view_items = Self::view_loader(Arc::clone(&reading), relation, name, collection);
        let subject = Subject::of::<N>().optional_resolve_using(move |context: Context| {
            let reading = Arc::clone(&reading);
            async move {
                if let Some(problem) = unsupported_relationship(relation.__relation(), collection) {
                    return Err(laravel::Error::msg(problem));
                }
                if M::META.connection != N::META.connection {
                    return Err(laravel::Error::msg(
                        "a persistence tree must use one database connection",
                    ));
                }
                let parent = context.subject::<M>()?;
                let path = format!("{}._record", context.container());
                let selector = get_path(&context.state().snapshot(), &path)
                    .filter(|value| !value.is_null())
                    .cloned();
                let record = match (parent, collection, selector) {
                    (Some(parent), true, Some(selector)) => {
                        let key = record_key::<N>(&selector)?;
                        let (query, _) = reading.related_query(&context, relation(&parent))?;
                        let found = query.find_or_fail(key).await;
                        if let Err(error) = &found
                            && EditSnapshot::missing_item(&context, &selector, error).await?
                        {
                            return Err(StructureConflict.into());
                        }
                        Some(found?)
                    }
                    (Some(parent), false, _) => reading
                        .loaded(&context, &*parent, relation, "", false)
                        .await?
                        .into_iter()
                        .next(),
                    (None, true, Some(_)) => return Err(laravel::abort(404)),
                    _ => None,
                };
                if let Some(record) = &record {
                    check_record_connection(record)?;
                    let authorize = reading.authorize.as_ref().expect("checked persistence");
                    authorize(context.for_record(Some(record.clone())), Operation::Read).await?;
                }
                Ok(record)
            }
        });
        let factory: RelatedFactory<M> = Arc::new(move |path, schema, plans, source, values| {
            let mut persistence = persistence.clone();
            persistence.values_path = join(values, &path);
            persistence.schema = schema;
            persistence.source = source;
            persistence.plans = plans;
            let mapping = if collection {
                ModelPersistence::<M>::new().has_many(path, relation, persistence)
            } else {
                ModelPersistence::<M>::new().has_one(path, relation, persistence)
            };
            mapping
                .related
                .into_iter()
                .next()
                .expect("one relationship")
        });
        let load = Arc::clone(&factory);
        Self {
            factory: Box::new(factory),
            linked: false,
            view_items,
            load_items: Box::new(move |context, path, schema| {
                let related = load(path, schema, Vec::new(), None, "");
                Box::pin(async move {
                    let Some(parent) = context.subject::<M>()? else {
                        return Ok(None);
                    };
                    if related.connection != M::META.connection {
                        return Err(laravel::Error::msg(
                            "a persistence tree must use one database connection",
                        ));
                    }
                    (related.check)()?;
                    (related.load)(context, (*parent).clone(), String::new(), "")
                        .await
                        .map(Some)
                })
            }),
            subject,
            name,
        }
    }

    // Use the same scoped, ordered query as persistence, without sending record selectors.
    fn view_loader<M: Model, N: Model>(
        reading: Arc<ModelPersistence<N>>,
        relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
        name: &'static str,
        collection: bool,
    ) -> Box<dyn Fn(Context) -> CallbackFuture<Vec<Instance>> + Send + Sync> {
        Box::new(move |context| {
            let reading = Arc::clone(&reading);
            Box::pin(async move {
                let Some(parent) = context.subject::<M>()? else {
                    return Ok(Vec::new());
                };
                if let Some(problem) = unsupported_relationship(relation.__relation(), true) {
                    return Err(laravel::Error::msg(problem));
                }
                if !collection || M::META.connection != N::META.connection {
                    return Err(laravel::Error::msg(
                        "a repeater requires an owned collection relationship on the parent connection",
                    ));
                }
                let records = reading
                    .loaded(&context, &*parent, relation, name, true)
                    .await?;
                let authorize = reading
                    .authorize
                    .as_ref()
                    .expect("child read authorization");
                let mut items = Vec::with_capacity(records.len());
                for record in records {
                    let record: Instance = Arc::new(record);
                    authorize(
                        context.for_instance(TypeId::of::<N>(), Some(Arc::clone(&record))),
                        Operation::Read,
                    )
                    .await?;
                    items.push(record);
                }
                Ok(items)
            })
        })
    }

    /// Loads just the missing collection from the owner already resolved for this item.
    pub(crate) async fn load_items(
        &self,
        tree: &Tree,
        index: usize,
        context: &Context,
    ) -> laravel::Result<Option<Value>> {
        let entry = &tree.entries[index];
        let field = entry.field().expect("collection field");
        let state = FormState::new(Arc::clone(&tree.values));
        let hidden = tree.hidden_schemas(context, &state, false).await?;
        let schema = RetainedSchema::from_entry(tree, index, &hidden, false);
        let owner = tree.at_owner(context, index).with_state(state.snapshot());
        (self.load_items)(owner, field.name().to_owned(), schema).await
    }
}

impl fmt::Debug for RelationshipSubject {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RelationshipSubject")
            .finish_non_exhaustive()
    }
}

impl<M: Model, T: Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync + 'static>
    Attribute<M> for MappedColumn<M, T>
{
    fn column(&self) -> &str {
        self.column.name()
    }
    fn path(&self) -> Option<&str> {
        self.path.as_deref()
    }
    fn read<'a>(&'a self, record: &M) -> laravel::Result<Option<(&'a str, Value)>> {
        self.path
            .as_deref()
            .map(|path| Ok((path, serde_json::to_value(self.column.get(record))?)))
            .transpose()
    }
    fn source(&self, context: Context) -> CallbackFuture<Option<Value>> {
        let path = self.path.clone();
        let value = self.value.clone();
        Box::pin(async move {
            match value {
                Some(value) => Ok(Some(serde_json::to_value(value.resolve(&context).await?)?)),
                None => {
                    Ok(path.and_then(|path| get_path(&context.state().snapshot(), &path).cloned()))
                }
            }
        })
    }
    fn accepts(&self, value: &Value) -> bool {
        T::deserialize(value).is_ok()
    }
    fn apply<'a>(&self, write: Write<'a, M>, value: Value) -> laravel::Result<Write<'a, M>> {
        let value = serde_json::from_value::<T>(value.clone())
            .or_else(|error| value.as_str().map_or(Err(error), serde_json::from_str))
            .map_err(|_| {
                InvalidInput::new().with(
                    self.path.as_deref().unwrap_or(self.column.name()),
                    crate::localization::get("filament-forms::validation.invalid_type"),
                )
            })?;
        Ok(match write {
            Write::Create(create) => Write::Create(create.set(self.column, value)),
            Write::Update(update) => Write::Update(update.set(self.column, value)),
        })
    }
}

// The database names a relation `Article::details`; its state path is `details`.
fn relationship_name(name: &str) -> &str {
    name.rsplit("::").next().unwrap_or(name)
}

/// Why a component can't own the records of `native`, naming the kinds it accepts. Through
/// relationships aren't distinguishable here; creating through one fails.
fn unsupported_relationship<M: Model, N: Model>(
    native: &dyn AnyRelation<M, N>,
    collection: bool,
) -> Option<String> {
    (native.holds_one() == collection
        || native.parent_setter().is_some()
        || native.join_table().is_some())
    .then(|| {
        format!(
            "`{}` isn't a relationship the component can save: a collection requires has_many or morph_many, and a layout requires has_one, morph_one, belongs_to or morph_to",
            native.name()
        )
    })
}

async fn authorize_record<M: Model>(
    authorize: Option<&Authorize>,
    context: Context,
    operation: Operation,
) -> laravel::Result<Option<TenantOwnership<M>>> {
    let authorize = authorize
        .ok_or_else(|| laravel::Error::msg("persistence requires explicit authorization"))?;
    let ownership = TenantOwnership::<M>::for_model(&context)?;
    if let Some(owner) = &ownership
        && let Some(record) = context.subject::<M>()?
    {
        owner.check(&record, operation != Operation::Read).await?;
    }
    authorize(context, operation).await?;
    Ok(ownership)
}

pub(crate) fn uses_model_connection<M: Model>(record: &M) -> bool {
    record
        .__connection()
        .name()
        .is_none_or(|connection| match M::META.connection {
            Some(expected) => connection == expected,
            None => connection == db::manager().default_connection_name(),
        })
}

fn check_record_connection<M: Model>(record: &M) -> laravel::Result<()> {
    if !uses_model_connection(record) {
        return Err(laravel::Error::msg(
            "a persisted record must use its model's configured database connection",
        ));
    }
    Ok(())
}

fn related_context<M: Model>(
    context: &Context,
    path: &str,
    item: Option<(&Value, String, usize)>,
) -> Context {
    let mut container = context.container_levels().to_vec();
    container.extend(path.split('.').map(str::to_owned));
    if let Some((selector, fallback, mut position)) = item {
        let state = context.state().snapshot();
        let key = get_path(&state, &container.join("."))
            .and_then(Value::as_object)
            .and_then(|items| {
                items.iter().enumerate().find_map(|(index, (key, value))| {
                    let existing = value.get("_record")?;
                    let matches =
                        record_key::<M>(existing).ok()? == record_key::<M>(selector).ok()?;
                    matches.then(|| {
                        position = index;
                        key.clone()
                    })
                })
            })
            .unwrap_or_else(|| {
                let mut key = fallback;
                while get_path(&state, &format!("{}.{key}", container.join("."))).is_some() {
                    key.push('_');
                }
                key
            });
        container.push(key.clone());
        return context.at(&container).with_item(&key, position);
    }
    context.at(&container)
}

fn record_key<M: Model>(value: &Value) -> laravel::Result<M::Key> {
    serde_json::from_value(value.clone())
        .or_else(|error| value.as_str().map_or(Err(error), serde_json::from_str))
        .map_err(|_| {
            InvalidInput::new()
                .with(
                    "_record",
                    crate::localization::get("filament-forms::validation.invalid_identifier"),
                )
                .into()
        })
}
