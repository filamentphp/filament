//! Panel-local, scoped reads and actions on Laravel models.

mod attribute;
mod attribute_name;
pub mod filters;
mod record_list;

use std::any::Any;
use std::collections::BTreeMap;
use std::fmt;
use std::future::IntoFuture;
use std::pin::Pin;
use std::sync::Arc;

use laravel::auth::{Ability, Access};
use laravel::db::{Builder, Condition, Direction, Value as DatabaseValue};
use laravel::model::{Field, Model};
use laravel::str::Str;
use serde::Serialize;
use serde_json::{Map, Value};

use crate::actions::{Action, Actions, RegisteredAction};
use crate::forms::BoxFuture;
pub use attribute::{Attribute, AttributeGroup, Attributes};
pub use attribute_name::{AttributeName, IntoAttributeNames};
pub use record_list::{IntoDefaultSort, Paginate, RecordList};

type Scope<M, A> = Box<dyn Fn(&A, Builder<M>) -> Builder<M> + Send + Sync>;
type AuthorizeResource<A> = Box<dyn Fn(&A) -> BoxFuture<'_, Access> + Send + Sync>;
type AuthorizeRecord<M, A> =
    Box<dyn for<'a> Fn(&'a A, &'a M) -> BoxFuture<'a, Access> + Send + Sync>;

/// A fixed value or a callback evaluated for the current caller.
pub struct Rule<A, T>(Box<dyn Fn(&A) -> T + Send + Sync>);

impl<A, T> fmt::Debug for Rule<A, T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Rule").finish_non_exhaustive()
    }
}

impl<A> From<bool> for Rule<A, bool> {
    fn from(value: bool) -> Self {
        Self(Box::new(move |_| value))
    }
}

impl<A> From<u64> for Rule<A, u64> {
    fn from(value: u64) -> Self {
        Self(Box::new(move |_| value))
    }
}

impl<A> From<Direction> for Rule<A, Direction> {
    fn from(direction: Direction) -> Self {
        Self(Box::new(move |_| direction))
    }
}

impl<A> From<Condition> for Rule<A, Condition> {
    fn from(condition: Condition) -> Self {
        Self(Box::new(move |_| condition.clone()))
    }
}

impl<A, T, F: Fn(&A) -> T + Send + Sync + 'static> From<F> for Rule<A, T> {
    fn from(rule: F) -> Self {
        Self(Box::new(rule))
    }
}

/// A fixed or caller-dependent collection. `Kind` is inferred.
pub trait IntoItems<A, I, Kind> {
    #[doc(hidden)]
    fn collect_using<T: Clone + Send + Sync + 'static>(
        self,
        collect: fn(I) -> laravel::Result<T>,
    ) -> Rule<A, laravel::Result<T>>;
}

impl<A, I: IntoIterator> IntoItems<A, I, ()> for I {
    fn collect_using<T: Clone + Send + Sync + 'static>(
        self,
        collect: fn(I) -> laravel::Result<T>,
    ) -> Rule<A, laravel::Result<T>> {
        let items = collect(self).unwrap_or_else(|error| panic!("{error}"));
        Rule(Box::new(move |_| Ok(items.clone())))
    }
}

impl<A, I: IntoIterator + 'static, F: Fn(&A) -> I + Send + Sync + 'static> IntoItems<A, I, (I,)>
    for F
{
    fn collect_using<T: Clone + Send + Sync + 'static>(
        self,
        collect: fn(I) -> laravel::Result<T>,
    ) -> Rule<A, laravel::Result<T>> {
        Rule(Box::new(move |access| collect(self(access))))
    }
}

/// A model query, reads and actions for callers with verified application access `A`.
pub struct Resource<M: Model, A> {
    slug: String,
    query: fn() -> Builder<M>,
    scopes: Vec<Scope<M, A>>,
    view_any: Option<AuthorizeResource<A>>,
    view: Option<AuthorizeRecord<M, A>>,
    attributes: Attributes<A>,
    list: Option<RecordList<A>>,
    lists: BTreeMap<&'static str, RecordList<A>>,
    pub(crate) actions: Actions,
}

impl<M: Model, A> Resource<M, A> {
    /// Starts with a default list and key-only results.
    ///
    /// Pass the model's query function, such as `Project::query`. Pagination uses the
    /// source's connection and conditions, not builder-specific reader/writer overrides.
    #[must_use]
    pub fn new(query: fn() -> Builder<M>) -> Self {
        Self {
            slug: M::META.name.plural().kebab(),
            query,
            scopes: Vec::new(),
            view_any: None,
            view: None,
            attributes: Vec::<Attribute<A>>::new().into(),
            list: Some(RecordList::new()),
            lists: BTreeMap::new(),
            actions: Actions::default(),
        }
    }

    /// Overrides the plural, kebab-case model name used for panel lookup.
    #[must_use]
    pub fn slug(mut self, slug: impl Into<String>) -> Self {
        self.slug = slug.into();
        self
    }

    /// Restores the slug inferred from the model name.
    #[must_use]
    pub fn without_slug(self) -> Self {
        self.slug(M::META.name.plural().kebab())
    }

    /// Adds a restriction to every lookup and list. Each callback gets a fresh query.
    #[must_use]
    pub fn modify_query_using(
        mut self,
        scope: impl Fn(&A, Builder<M>) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.scopes.push(Box::new(scope));
        self
    }

    /// Checks a policy method before either a lookup or a list query.
    #[must_use]
    pub fn authorize_resource_using<Marker: 'static>(
        mut self,
        authorize: impl Ability<A, (), Marker> + 'static,
    ) -> Self {
        self.view_any = Some(Box::new(move |access| {
            Box::pin(authorize.check(Some(access), ()))
        }));
        self
    }

    /// Checks a policy method for each lookup by key. This does not filter lists.
    #[must_use]
    pub fn authorize_record_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.view = Some(Box::new(move |access, model| {
            Box::pin(authorize.check(Some(access), model))
        }));
        self
    }

    /// Returns the resource policy's decision, allowing access if no policy was configured.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn view_any_authorization_response(&self, access: &A) -> laravel::Result<Access> {
        match &self.view_any {
            Some(authorize) => authorize(access).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the caller may access this resource.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn can_view_any(&self, access: &A) -> laravel::Result<bool> {
        Ok(self
            .view_any_authorization_response(access)
            .await?
            .allowed())
    }

    /// Enforces the resource policy.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_view_any(&self, access: &A) -> laravel::Result<()> {
        self.view_any_authorization_response(access)
            .await?
            .authorize()
    }

    /// Returns the policy decision for a loaded record, independently of resource access.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn view_authorization_response(
        &self,
        access: &A,
        record: &M,
    ) -> laravel::Result<Access> {
        match &self.view {
            Some(authorize) => authorize(access, record).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the record policy allows the caller to view this record.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn can_view(&self, access: &A, record: &M) -> laravel::Result<bool> {
        Ok(self
            .view_authorization_response(access, record)
            .await?
            .allowed())
    }

    /// Enforces the record policy independently of resource access.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_view(&self, access: &A, record: &M) -> laravel::Result<()> {
        self.view_authorization_response(access, record)
            .await?
            .authorize()
    }

    /// Replaces the attributes and groups with a fixed list or a callback evaluated per read.
    #[must_use]
    pub fn attributes(mut self, attributes: impl Into<Attributes<A>>) -> Self {
        self.attributes = attributes.into();
        self
    }

    /// Configures the default list, whose settings named lists inherit.
    #[must_use]
    pub fn list(mut self, list: RecordList<A>) -> Self {
        self.list = Some(list);
        self
    }

    /// Removes the default list and its settings, keeping named lists and lookups.
    #[must_use]
    pub fn without_list(mut self) -> Self {
        self.list = None;
        self
    }

    /// Replaces the named lists without changing the default list.
    ///
    /// # Panics
    ///
    /// Panics for empty or duplicate names.
    #[must_use]
    pub fn lists(mut self, lists: impl IntoIterator<Item = (&'static str, RecordList<A>)>) -> Self {
        self.lists.clear();
        for (name, list) in lists {
            assert!(!name.is_empty(), "a list name cannot be empty");
            assert!(
                self.lists.insert(name, list).is_none(),
                "duplicate list [{name}]"
            );
        }
        self
    }

    /// Replaces the resource's shared actions without adding routes.
    ///
    /// # Panics
    /// Panics for blank or duplicate names.
    #[must_use]
    pub fn actions<const N: usize>(mut self, actions: [&dyn RegisteredAction<Self>; N]) -> Self {
        self.actions = Actions::new(actions);
        self
    }

    /// Copies the action's UI settings for a placement.
    ///
    /// # Errors
    /// Returns an error if the name is not registered.
    pub fn action(&self, name: &str) -> laravel::Result<Action> {
        self.actions.get(name)
    }

    /// Looks up a key in the caller's scope. Awaiting returns `None` for missing or denied records.
    pub fn find<'a>(&'a self, access: &'a A, key: M::Key) -> Find<'a, M, A> {
        Find {
            resource: self,
            access,
            key,
            only: None,
        }
    }

    /// Starts a length-aware list read, initially on page one.
    pub fn paginate<'a>(&'a self, access: &'a A) -> Paginate<'a, M, A> {
        Paginate::new(self, access)
    }

    pub(crate) async fn action_record(&self, access: &A, key: M::Key) -> laravel::Result<M> {
        self.scoped(access, Some(&key)).find_or_fail(key).await
    }

    fn scoped(&self, access: &A, key: Option<&M::Key>) -> Builder<M> {
        let base = (self.query)();
        let mut query = base.clone();
        // Intersect keys so even a replacement builder or a join with duplicate matches
        // cannot broaden the scope or duplicate a model in the page count.
        for scope in &self.scopes {
            let mut keys = scope(access, base.clone()).unordered();
            // Keep a single lookup from materializing every key in the scope on SQLite.
            if let Some(key) = key {
                keys = keys.filter(M::META.key.expr().eq(key.clone()));
            }
            query = query.filter(
                M::META
                    .key
                    .expr()
                    .is_in(keys.select_column(M::META.key.expr())),
            );
        }
        query
    }
}

impl<M: Model, A> fmt::Debug for Resource<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Resource")
            .field("slug", &self.slug)
            .field("model", &M::META.name)
            .finish_non_exhaustive()
    }
}

/// A resource stored alongside other models and access types in a [`Panel`](crate::Panel).
#[derive(Clone, Debug)]
pub struct RegisteredResource {
    pub(crate) slug: String,
    pub(crate) definition: Arc<dyn Any + Send + Sync>,
}

impl<M: Model, A: 'static> From<Resource<M, A>> for RegisteredResource {
    fn from(resource: Resource<M, A>) -> Self {
        Arc::new(resource).into()
    }
}

impl<M: Model, A: 'static> From<Arc<Resource<M, A>>> for RegisteredResource {
    fn from(resource: Arc<Resource<M, A>>) -> Self {
        Self {
            slug: resource.slug.clone(),
            definition: resource,
        }
    }
}

/// A pending lookup through [`Resource::find`].
#[derive(Debug)]
#[must_use = "the query only runs when awaited"]
pub struct Find<'a, M: Model, A> {
    resource: &'a Resource<M, A>,
    access: &'a A,
    key: M::Key,
    only: Option<Vec<AttributeName<&'a str>>>,
}

impl<'a, M: Model, A> Find<'a, M, A> {
    /// Narrows the readable attributes by field name or model column.
    pub fn only<Kind>(mut self, names: impl IntoAttributeNames<'a, Kind>) -> Self {
        self.only = Some(names.into_attribute_names());
        self
    }
}

impl<'a, M: Model + Serialize, A: Sync> IntoFuture for Find<'a, M, A> {
    type Output = laravel::Result<Option<Record<M::Key>>>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            if !self.resource.can_view_any(self.access).await? {
                return Ok(None);
            }

            let query = self.resource.scoped(self.access, Some(&self.key));
            let Some(model) = query.find(self.key).await? else {
                return Ok(None);
            };
            if !self.resource.can_view(self.access, &model).await? {
                return Ok(None);
            }

            let attributes =
                self.resource
                    .attributes
                    .selected(self.access, self.only.as_deref(), None)?;
            Ok(Some(project(&model, &attributes)?))
        })
    }
}

/// The native primary key and the selected attributes of a model.
#[derive(Clone, Debug, Serialize)]
pub struct Record<K> {
    /// The model's key, even when no attributes are readable.
    pub key: K,
    /// Only the selected attributes serialized by the model.
    pub attributes: Map<String, Value>,
}

fn project<M: Model + Serialize>(
    model: &M,
    fields: &[&Field<M>],
) -> laravel::Result<Record<M::Key>> {
    let key = M::META.key.get(model).clone();
    let mut attributes = Map::new();
    if !fields.is_empty() {
        // Serde may skip a field or rename a different one to its name. Only return the
        // selected model column's own value, and only when the model also publishes it.
        let published = serde_json::to_value(model.__without_relations())?;
        for field in fields {
            if let Some(value) = published.get(field.field) {
                let native = attribute_value((field.value)(model))?;
                if native == *value {
                    attributes.insert(field.field.to_owned(), native);
                }
            }
        }
    }
    Ok(Record { key, attributes })
}

fn attribute_value(value: DatabaseValue<'_>) -> laravel::Result<Value> {
    Ok(match value {
        DatabaseValue::Boolean(value) => serde_json::to_value(value)?,
        DatabaseValue::SmallInteger(value) => serde_json::to_value(value)?,
        DatabaseValue::Integer(value) => serde_json::to_value(value)?,
        DatabaseValue::BigInteger(value) => serde_json::to_value(value)?,
        DatabaseValue::UnsignedInteger(value) => serde_json::to_value(value)?,
        DatabaseValue::Real(value) => serde_json::to_value(value)?,
        DatabaseValue::Double(value) => serde_json::to_value(value)?,
        DatabaseValue::Text(value) => serde_json::to_value(value)?,
        DatabaseValue::Binary(value) => serde_json::to_value(value)?,
        DatabaseValue::Date(value) => serde_json::to_value(value)?,
        DatabaseValue::Time(value) => serde_json::to_value(value)?,
        DatabaseValue::DateTime(value) => serde_json::to_value(value)?,
        DatabaseValue::Timestamp(value) => serde_json::to_value(value)?,
        DatabaseValue::Decimal(value) => serde_json::to_value(value)?,
        DatabaseValue::Json(value) => serde_json::to_value(value)?,
        DatabaseValue::Uuid(value) => serde_json::to_value(value)?,
        DatabaseValue::Ulid(value) => serde_json::to_value(value)?,
        DatabaseValue::Vector(value) => serde_json::to_value(value)?,
        _ => return Err(laravel::Error::msg("unsupported resource attribute type")),
    })
}
