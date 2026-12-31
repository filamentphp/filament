use std::any::{Any, TypeId};
use std::fmt;
use std::mem;
use std::panic::Location;
use std::sync::Arc;

use laravel::db::{self, Builder, IntoExpr};
use laravel::model::{
    Column, CreateBuilder, Field, Fill, Model, Morph, MorphField, MorphQuery, MorphRelation,
    MorphType, Relation, UpdateBuilder,
};
use laravel_database::model::{self, Assignments, Parent};
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use super::{
    ColumnBinding, EditSnapshot, ModelPersistence, Operation, Plan, RelationshipSubject,
    RetainedSchema, Source, StructureConflict, TenantOwnership, related_context, relationship_name,
    short_type_name, singular_path,
};
use crate::forms::{BoxFuture, CallbackFuture, FieldName, join};
use crate::props::Prop;
use crate::resources::attribute_value;
use crate::schemas::CustomComponent;
use crate::subject::Instance;
use crate::{Context, Subject};

type Query = Box<dyn Any + Send>;
type Associate<M> = Box<dyn Fn(&dyn Any) -> CreateBuilder<M> + Send + Sync>;
pub(super) type Choice = Arc<dyn Fn(Context) -> CallbackFuture<Option<&'static str>> + Send + Sync>;

struct BelongsTo<M: Model> {
    query: Box<dyn Fn(&M) -> Query + Send + Sync>,
    associate: Associate<M>,
}

// Laravel exposes the native owner-key setter on creates. Both builders accept the
// same Fill assignments, so move just that setter's values to the locked row's update.
pub(crate) struct LinkValues<'a, M: Model>(pub(crate) &'a mut Assignments<M>);

impl<M: Model> Fill<M> for LinkValues<'_, M> {
    fn __fill(self, values: &mut Assignments<M>) {
        mem::swap(self.0, values);
    }
}

/// A native `#[has_one]`, `#[morph_one]`, `#[belongs_to]` or `#[morph_to]` relationship method.
pub trait LayoutRelationship<M, Q> {
    #[doc(hidden)]
    fn bind(self, component: &mut CustomComponent);
}

impl<M: Model, N: Model, R> LayoutRelationship<M, Builder<N>> for R
where
    R: Relation<M, Related = N> + Fn(&M) -> Builder<N>,
{
    fn bind(self, component: &mut CustomComponent) {
        let binding = &mut component.relationship_binding;
        let native = self.__relation();
        let Some(set_parent) = native.parent_setter() else {
            binding.relation(self, false);
            return;
        };
        let name = relationship_name(native.name());
        let foreign = M::META
            .columns
            .iter()
            .find(|field| field.relations.contains(&name))
            .expect("belongs_to foreign key");
        Arc::make_mut(binding.0.get_or_insert_default()).bind = Some(Arc::new(
            move |_, binding| {
                let descriptor = Descriptor {
                    name,
                    foreign,
                    kind: None,
                    belongs_to: Some(BelongsTo {
                        query: Box::new(move |parent| Box::new(self(parent))),
                        associate: Box::new(move |record| {
                            let record = record
                                .downcast_ref::<N>()
                                .expect("checked belongs_to policy");
                            #[expect(
                                clippy::disallowed_methods,
                                reason = "only capture the native foreign key assignment, never insert"
                            )]
                            let create = CreateBuilder::new();
                            set_parent(create, Parent::Model(record.clone()))
                        }),
                    }),
                    choice: None,
                    policies: binding.persistence.clone().unwrap_or_default(),
                };
                let problem = if binding.related_model.is_some() {
                    Some("relationship_related_model() requires a morph_to relationship".to_owned())
                } else {
                    descriptor.problem(&[TypeId::of::<N>()])
                };
                (descriptor.subject(), problem)
            },
        ));
    }
}

impl<M: Model, K: MorphField<Parent = M>, R> LayoutRelationship<M, MorphQuery<K>> for R
where
    R: MorphRelation<M, Field = K>,
{
    fn bind(self, component: &mut CustomComponent) {
        let binding = &mut component.relationship_binding;
        Arc::make_mut(binding.0.get_or_insert_default()).bind =
            Some(Arc::new(move |_, binding| {
                let choice = binding
                    .related_model
                    .as_ref()
                    .filter(|(model, _)| *model == TypeId::of::<K::Enum>())
                    .map(|(_, choice)| Arc::clone(choice));
                let field = |name| {
                    M::META
                        .columns
                        .iter()
                        .find(|field| field.name == name)
                        .expect("morph_to column")
                };
                let descriptor = Descriptor {
                    name: relationship_name(K::NAME),
                    foreign: field(K::ID.name()),
                    kind: Some(field(K::TYPE.name())),
                    belongs_to: None,
                    choice,
                    policies: binding.persistence.clone().unwrap_or_default(),
                };
                let problem = if binding.related_model.is_some() && descriptor.choice.is_none() {
                    Some(
                        "relationship_related_model() must use the relationship's morph enum"
                            .to_owned(),
                    )
                } else {
                    descriptor.problem(
                        &K::Enum::__VARIANTS
                            .iter()
                            .map(|variant| variant.model())
                            .collect::<Vec<_>>(),
                    )
                };
                (descriptor.subject(), problem)
            }));
    }
}

impl<E: Morph> From<MorphType<E>> for Prop<MorphType<E>> {
    fn from(value: MorphType<E>) -> Self {
        Self::fixed(value)
    }
}

/// One related model's persistence or a tuple of policies for a morph enum.
#[derive(Clone, Default, Debug)]
pub struct RelationshipPersistence(Vec<Arc<dyn Policy>>);

impl RelationshipPersistence {
    pub(super) fn single<N: Model>(&self) -> Option<&ModelPersistence<N>> {
        let [policy] = self.0.as_slice() else {
            return None;
        };
        (policy.as_ref() as &dyn Any).downcast_ref()
    }

    pub(super) fn names(&self) -> String {
        self.0
            .iter()
            .map(|policy| policy.name())
            .collect::<Vec<_>>()
            .join(", ")
    }
}

impl<N: Model> From<ModelPersistence<N>> for RelationshipPersistence {
    fn from(value: ModelPersistence<N>) -> Self {
        Self(vec![Arc::new(value)])
    }
}

macro_rules! morph_variants {
    ($($model:ident $value:ident $index:tt),+) => {
        impl<$($model: Model),+> From<($(ModelPersistence<$model>,)+)> for RelationshipPersistence {
            fn from(policies: ($(ModelPersistence<$model>,)+)) -> Self {
                Self(vec![$(Arc::new(policies.$index)),+])
            }
        }

        impl<$($model: Model, $value),+> From<($(Column<$model, $value>,)+)> for FieldName
        where
            $($value: Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync + 'static,)+
        {
            fn from(columns: ($(Column<$model, $value>,)+)) -> Self {
                let name = columns.0.name();
                let choices = [$( (TypeId::of::<$model>(), ColumnBinding::new(columns.$index)), )+];
                Self {
                    name: name.to_owned(),
                    attribute: Some(ColumnBinding::alternatives(name, choices)),
                }
            }
        }
    };
}

morph_variants!(A TA 0, B TB 1);
morph_variants!(A TA 0, B TB 1, C TC 2);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7, I TI 8);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7, I TI 8, J TJ 9);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7, I TI 8, J TJ 9, K TK 10);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7, I TI 8, J TJ 9, K TK 10, L TL 11);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7, I TI 8, J TJ 9, K TK 10, L TL 11, M TM 12);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7, I TI 8, J TJ 9, K TK 10, L TL 11, M TM 12, N TN 13);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7, I TI 8, J TJ 9, K TK 10, L TL 11, M TM 12, N TN 13, O TO 14);
morph_variants!(A TA 0, B TB 1, C TC 2, D TD 3, E TE 4, F TF 5, G TG 6, H TH 7, I TI 8, J TJ 9, K TK 10, L TL 11, M TM 12, N TN 13, O TO 14, P TP 15);

pub(crate) struct LinkedSubject {
    pub(crate) model: Option<TypeId>,
    pub(crate) record: Option<Instance>,
}

pub(super) struct Descriptor<M: Model> {
    name: &'static str,
    foreign: &'static Field<M>,
    kind: Option<&'static Field<M>>,
    belongs_to: Option<BelongsTo<M>>,
    choice: Option<Choice>,
    policies: RelationshipPersistence,
}

impl<M: Model> Descriptor<M> {
    fn problem(&self, models: &[TypeId]) -> Option<String> {
        let policies = &self.policies.0;
        if policies.len() != models.len()
            || models
                .iter()
                .any(|model| !policies.iter().any(|policy| policy.model() == *model))
        {
            return Some("a linked relationship requires explicit authorization with relationship_persistence() for each related model".to_owned());
        }
        policies.iter().find_map(|policy| {
            policy
                .check(M::META.connection)
                .err()
                .map(|error| error.to_string())
        })
    }

    fn subject(self) -> RelationshipSubject {
        let descriptor = Arc::new(self);
        let read = Arc::clone(&descriptor);
        let subject = Subject::of::<LinkedSubject>().optional_resolve_using(move |context| {
            let read = Arc::clone(&read);
            async move {
                read.check_access(&context)?;
                let parent = context.subject::<M>()?;
                let policy = read.policy(parent.as_deref())?;
                let record = match (parent, policy) {
                    (Some(parent), Some(policy)) => {
                        read.fetch(&context, &parent, policy, false).await?
                    }
                    _ => None,
                };
                Ok(Some(LinkedSubject {
                    model: policy.map(Policy::model),
                    record,
                }))
            }
        });
        RelationshipSubject {
            name: descriptor.name,
            linked: true,
            subject,
            factory: Box::new(descriptor),
            view_items: Box::new(|_| unreachable!("a layout has no items")),
            load_items: Box::new(|_, _, _| unreachable!("a layout has no items")),
        }
    }

    fn policy(&self, parent: Option<&M>) -> laravel::Result<Option<&dyn Policy>> {
        let policies = &self.policies.0;
        let Some(kind) = self.kind else {
            return Ok(policies.first().map(AsRef::as_ref));
        };
        let Some(parent) = parent else {
            return Ok(None);
        };
        let name = attribute_value((kind.value)(parent))?;
        Ok(policies
            .iter()
            .find(|policy| name == policy.morph())
            .map(AsRef::as_ref))
    }

    fn columns(&self) -> impl Iterator<Item = &'static Field<M>> {
        std::iter::once(self.foreign).chain(self.kind)
    }

    fn check_access(&self, context: &Context) -> laravel::Result<()> {
        if self
            .columns()
            .any(|field| !context.allows_form_column(field.name))
        {
            return Err(laravel::abort(404));
        }
        Ok(())
    }

    async fn fetch(
        &self,
        context: &Context,
        parent: &M,
        policy: &dyn Policy,
        writing: bool,
    ) -> laravel::Result<Option<Instance>> {
        let key = (self.foreign.value)(parent);
        if attribute_value(key.clone())?.is_null() {
            return Ok(None);
        }
        let query = self
            .belongs_to
            .as_ref()
            .map(|relation| (relation.query)(parent));
        let cache = EditSnapshot::relationship(parent, self.name, "")?;
        policy
            .fetch(context.clone(), query, key.into_owned(), cache, writing)
            .await
    }
}

#[derive(Clone)]
pub(super) struct Linked<M: Model> {
    pub(super) descriptor: Arc<Descriptor<M>>,
    pub(super) path: String,
    pub(super) values_path: String,
    pub(super) condition: bool,
    pub(super) schema: RetainedSchema,
    pub(super) plans: Vec<Plan>,
    pub(super) source: Option<Source>,
}

impl<M: Model> Linked<M> {
    pub(super) fn check(
        &self,
        mapping: &ModelPersistence<M>,
        context: &Context,
        owner: Option<&TenantOwnership<M>>,
    ) -> laravel::Result<()> {
        self.descriptor.check_access(context)?;
        for field in self.descriptor.columns() {
            if owner.is_some_and(|owner| owner.column == field.name) {
                return Err(laravel::abort(404));
            }
            if field.name == M::META.key.name()
                || mapping
                    .attributes
                    .iter()
                    .any(|attribute| attribute.column() == field.name)
                || mapping
                    .associations
                    .iter()
                    .any(|link| link.association.foreign() == Some(field.name))
                || mapping.linked.iter().any(|link| {
                    link.path != self.path
                        && link
                            .descriptor
                            .columns()
                            .any(|other| other.name == field.name)
                })
            {
                return Err(laravel::Error::msg(
                    "a linked layout requires its own foreign key columns",
                ));
            }
        }
        Ok(())
    }

    pub(super) async fn load(
        &self,
        context: &Context,
        parent: &M,
        owner: &str,
        scope: &str,
    ) -> laravel::Result<Value> {
        let link = &self.descriptor;
        link.check_access(context)?;
        let context = related_context::<M>(context, &self.path, None);
        let policy = link.policy(Some(parent))?;
        let record = match policy {
            Some(policy) => link.fetch(&context, parent, policy, false).await?,
            None => None,
        };
        let owner = join(owner, &self.path);
        let binding = context.edit.as_ref().map(|edit| {
            let binding = singular_path(&owner, scope, link.name);
            edit.parent(&binding, scope);
            edit.singular(&binding, record.is_some());
            binding
        });
        match (policy, record) {
            (Some(policy), Some(record)) => {
                policy
                    .load(context, record, self.schema.clone(), owner, binding)
                    .await
            }
            _ => Ok(Value::Null),
        }
    }

    async fn creation_policy(&self, source: &Context) -> laravel::Result<Option<&dyn Policy>> {
        let Some(choice) = &self.descriptor.choice else {
            return Ok(None);
        };
        let here = self
            .schema
            .owner
            .as_ref()
            .map_or_else(|| source.clone(), |owner| source.at(owner));
        let Some(name) = choice(here).await? else {
            return Ok(None);
        };
        Ok(self
            .descriptor
            .policies
            .0
            .iter()
            .find(|policy| policy.morph() == name)
            .map(AsRef::as_ref))
    }

    pub(super) async fn write(
        &self,
        context: &Context,
        original: Option<&M>,
        parent: &mut M,
        value: &Value,
    ) -> laravel::Result<()> {
        let link = &self.descriptor;
        let query = context
            .new_query::<M>()?
            .lock_for_update()
            .filter(M::META.key.expr().eq(M::META.key.get(parent).clone()));
        let stored = query.first_or_fail().await?;
        for field in link.columns() {
            let before = original
                .map(|record| attribute_value((field.value)(record)))
                .transpose()?
                .unwrap_or_default();
            if before != attribute_value((field.value)(&stored))?
                || before != attribute_value((field.value)(parent))?
            {
                return Err(StructureConflict.into());
            }
        }
        let source = self
            .source
            .as_ref()
            .map_or_else(|| context.clone(), |source| source.context(context));
        let existing = link.policy(Some(parent))?;
        let record = match existing {
            Some(policy) => link.fetch(context, parent, policy, true).await?,
            None => None,
        };
        // A filtered, dangling or out-of-tenant target is not a free slot.
        if record.is_none() {
            for field in link.columns() {
                if !attribute_value((field.value)(parent))?.is_null() {
                    return Ok(());
                }
            }
        }
        let creating = record.is_none();
        let saved = if !self.condition || value.is_null() {
            if record.is_none() {
                return Ok(());
            }
            None
        } else {
            let policy = match existing {
                Some(policy) => policy,
                None => match self.creation_policy(&source).await? {
                    Some(policy) => policy,
                    None => return Ok(()),
                },
            };
            let values = value.as_object().ok_or_else(|| {
                laravel::Error::msg("a singular relationship requires an object or null")
            })?;
            let here = related_context::<M>(&source, &self.path, None);
            let mut source = Source::new(&here);
            source.item = None;
            let write = LinkedWrite {
                values: values.clone(),
                schema: self.schema.clone(),
                plans: self.plans.clone(),
                source,
                values_path: self.values_path.clone(),
            };
            let saved = policy.write(here, record, write).await?;
            Some((policy, saved))
        };
        // A belongs-to owner key may have changed. Laravel's update builder skips
        // both the write and its hooks when the native setter assigns the same key.
        let expected_key = if link.belongs_to.is_some() || creating || saved.is_none() {
            self.associate(query.clone(), stored, saved.as_ref())
                .await?
        } else {
            attribute_value((link.foreign.value)(parent))?
        };
        // A hook or trigger may silently change or discard the link, even on an update.
        let fresh = query.first_or_fail().await?;
        if attribute_value((link.foreign.value)(&fresh))? != expected_key {
            return Err(StructureConflict.into());
        }
        if let Some(kind) = link.kind
            && attribute_value((kind.value)(&fresh))?
                != saved
                    .as_ref()
                    .map_or(Value::Null, |(policy, _)| Value::from(policy.morph()))
        {
            return Err(StructureConflict.into());
        }
        if let Some((policy, saved)) = saved {
            let related = link
                .fetch(context, &fresh, policy, true)
                .await?
                .ok_or_else(|| laravel::abort(404))?;
            if policy.key(related.as_ref()) != policy.key(saved.as_ref()) {
                return Err(StructureConflict.into());
            }
        }
        *parent = fresh;
        Ok(())
    }

    async fn associate(
        &self,
        query: Builder<M>,
        mut stored: M,
        saved: Option<&(&dyn Policy, Instance)>,
    ) -> laravel::Result<Value> {
        if let (Some(relation), Some((_, record))) = (&self.descriptor.belongs_to, saved) {
            let mut values = Assignments::default();
            drop((relation.associate)(record.as_ref()).fill(LinkValues(&mut values)));
            #[expect(
                clippy::disallowed_methods,
                reason = "the tenant-scoped parent is locked and its foreign key is authorized"
            )]
            let update = UpdateBuilder::new(&mut stored);
            update.fill(LinkValues(&mut values)).await?;
            return attribute_value((self.descriptor.foreign.value)(&stored));
        }
        // Project a cleared link or morph pair into a native model to keep updating hooks and events.
        let key = saved.map_or(db::Value::BigInteger(None), |(policy, record)| {
            policy.key(record.as_ref())
        });
        let columns = M::META
            .columns
            .iter()
            .map(|field| {
                let expression = if field.name == self.descriptor.foreign.name {
                    key.clone().into_expr()
                } else if self
                    .descriptor
                    .kind
                    .is_some_and(|kind| kind.name == field.name)
                {
                    saved.map(|(policy, _)| policy.morph()).into_expr()
                } else {
                    db::col(field.name)
                };
                expression.alias(field.name)
            })
            .collect::<Vec<_>>();
        let mut updated: M = query
            .select_column(M::META.key.expr())
            .select(columns)
            .first_or_fail()
            .await?;
        *updated.__connection_mut() = stored.__connection().clone();
        model::save(
            &mut updated,
            M::META.key.get(&stored).clone(),
            stored,
            Vec::new(),
            Location::caller(),
        )
        .await?;
        attribute_value(key)
    }
}

struct LinkedWrite {
    values: Map<String, Value>,
    schema: RetainedSchema,
    plans: Vec<Plan>,
    source: Source,
    values_path: String,
}

// Dispatch only to the concrete persistence registered for the native relationship.
trait Policy: Any + fmt::Debug + Send + Sync {
    fn model(&self) -> TypeId;
    fn morph(&self) -> &'static str;
    fn name(&self) -> &'static str;
    fn key(&self, record: &dyn Any) -> db::Value<'static>;
    fn check(&self, connection: Option<&str>) -> laravel::Result<()>;
    fn fetch(
        &self,
        context: Context,
        query: Option<Query>,
        key: db::Value<'static>,
        cache: String,
        writing: bool,
    ) -> BoxFuture<'_, Option<Instance>>;
    fn load(
        &self,
        context: Context,
        record: Instance,
        schema: RetainedSchema,
        owner: String,
        binding: Option<String>,
    ) -> CallbackFuture<Value>;
    fn write(
        &self,
        context: Context,
        record: Option<Instance>,
        write: LinkedWrite,
    ) -> BoxFuture<'_, Instance>;
}

impl<N: Model> Policy for ModelPersistence<N> {
    fn model(&self) -> TypeId {
        TypeId::of::<N>()
    }
    fn morph(&self) -> &'static str {
        N::META.morph
    }
    fn name(&self) -> &'static str {
        short_type_name::<N>()
    }

    fn key(&self, record: &dyn Any) -> db::Value<'static> {
        let field = N::META
            .columns
            .iter()
            .find(|field| field.name == N::META.key.name())
            .expect("primary key");
        (field.value)(record.downcast_ref::<N>().expect("checked linked record")).into_owned()
    }

    fn check(&self, connection: Option<&str>) -> laravel::Result<()> {
        if connection != N::META.connection {
            return Err(laravel::Error::msg(
                "a persistence tree must use one database connection",
            ));
        }
        if self.modify_query.is_some() || self.modify_records.is_some() {
            return Err(laravel::Error::msg(
                "a singular relationship doesn't support modify_query_using() or modify_records_using()",
            ));
        }
        self.check_child()
    }

    fn fetch(
        &self,
        context: Context,
        query: Option<Query>,
        key: db::Value<'static>,
        cache: String,
        writing: bool,
    ) -> BoxFuture<'_, Option<Instance>> {
        Box::pin(async move {
            let edit = context.edit.as_ref();
            let checked = edit.and_then(|edit| edit.loaded::<N>(&cache));
            let records = if !writing && let Some(records) = checked {
                records
            } else {
                let query = match query {
                    Some(query) => *query
                        .downcast::<Builder<N>>()
                        .expect("checked belongs_to policy"),
                    None => context.new_query::<N>()?.filter(N::META.key.expr().eq(key)),
                };
                let records = self
                    .select(
                        &context,
                        query,
                        false,
                        writing || edit.is_some_and(|edit| edit.locking),
                    )
                    .await?;
                if let Some(edit) = edit
                    && !writing
                {
                    edit.remember(cache, records.clone());
                }
                records
            };
            let Some(record) = records.into_iter().next() else {
                return Ok(None);
            };
            let authorize = self.authorize.as_ref().ok_or_else(|| {
                laravel::Error::msg("linked persistence requires explicit authorization")
            })?;
            authorize(context.for_record(Some(record.clone())), Operation::Read).await?;
            Ok(Some(Arc::new(record) as Instance))
        })
    }

    fn load(
        &self,
        context: Context,
        record: Instance,
        schema: RetainedSchema,
        owner: String,
        binding: Option<String>,
    ) -> CallbackFuture<Value> {
        let mut mapping = self.clone();
        mapping.schema = schema;
        let record = record
            .downcast_ref::<N>()
            .expect("checked linked record")
            .clone();
        Box::pin(async move {
            Arc::new(mapping)
                .load(context, record, owner, binding)
                .await
                .map(Value::Object)
        })
    }

    fn write(
        &self,
        context: Context,
        record: Option<Instance>,
        write: LinkedWrite,
    ) -> BoxFuture<'_, Instance> {
        let mut mapping = self.clone();
        mapping.schema = write.schema;
        mapping.plans = write.plans;
        mapping.source = Some(write.source);
        mapping.values_path = write.values_path;
        let record = record.map(|record| {
            record
                .downcast_ref::<N>()
                .expect("checked linked record")
                .clone()
        });
        Box::pin(async move {
            #[expect(
                clippy::disallowed_methods,
                reason = "write associates the new linked record with its verified tenant"
            )]
            let create = CreateBuilder::new();
            let saved = Arc::new(mapping)
                .write(context, record, write.values, create)
                .await?;
            Ok(Arc::new(saved) as Instance)
        })
    }
}
