//! Panel-local, scoped reads of Laravel models.

mod list_read;

use std::any::Any;
use std::collections::BTreeMap;
use std::fmt;
use std::future::IntoFuture;
use std::pin::Pin;
use std::sync::Arc;

use laravel::auth::{Ability, Access};
use laravel::db::{Builder, Value as DatabaseValue};
use laravel::model::{Field, Model};
use laravel::str::Str;
use serde::Serialize;
use serde_json::{Map, Value};

use crate::forms::BoxFuture;
pub use list_read::{ListRead, Paginate};

type Scope<M, A> = Box<dyn Fn(&A, Builder<M>) -> Builder<M> + Send + Sync>;
type Authorize<M, A> = Box<dyn for<'a> Fn(&'a A, &'a M) -> BoxFuture<'a, Access> + Send + Sync>;
type Select<A> = Box<dyn Fn(&A) -> Vec<&'static str> + Send + Sync>;

/// A model query and the reads available to callers with verified application access `A`.
pub struct Resource<M: Model, A> {
    slug: String,
    query: fn() -> Builder<M>,
    scope: Option<Scope<M, A>>,
    authorize: Option<Authorize<M, A>>,
    attributes: Attributes<A>,
    records: BTreeMap<Option<String>, RecordRead>,
    lists: BTreeMap<Option<String>, ListRead>,
}

impl<M: Model, A> Resource<M, A> {
    /// Starts both an unnamed record read and an unnamed list read, returning keys only.
    #[must_use]
    pub fn new(query: fn() -> Builder<M>) -> Self {
        Self {
            slug: M::META.name.plural().kebab(),
            query,
            scope: None,
            authorize: None,
            attributes: [].into(),
            records: BTreeMap::from([(None, RecordRead::default())]),
            lists: BTreeMap::from([(None, ListRead::default())]),
        }
    }

    /// Overrides the plural, kebab-case model name used for panel lookup.
    #[must_use]
    pub fn slug(mut self, slug: impl Into<String>) -> Self {
        self.slug = slug.into();
        self
    }

    /// Scopes a fresh model query for every record and list read.
    #[must_use]
    pub fn modify_query_using(
        mut self,
        scope: impl Fn(&A, Builder<M>) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.scope = Some(Box::new(scope));
        self
    }

    /// Checks a policy method for each lookup by key. This does not filter lists.
    #[must_use]
    pub fn authorize_record_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.authorize = Some(Box::new(move |access, model| {
            Box::pin(authorize.check(Some(access), model))
        }));
        self
    }

    /// Replaces the readable field names with a fixed list or a callback evaluated per read.
    #[must_use]
    pub fn attributes(mut self, attributes: impl Into<Attributes<A>>) -> Self {
        self.attributes = attributes.into();
        self
    }

    /// Replaces all reads, including both unnamed defaults.
    ///
    /// # Panics
    ///
    /// Panics for duplicate names within one kind of read.
    #[must_use]
    pub fn reads(mut self, reads: impl IntoIterator<Item = Read>) -> Self {
        self.records.clear();
        self.lists.clear();
        for read in reads {
            match read {
                Read::Record(record) => assert!(
                    self.records.insert(record.name.clone(), record).is_none(),
                    "duplicate record read"
                ),
                Read::List(list) => assert!(
                    self.lists
                        .insert(list.selection.name.clone(), list)
                        .is_none(),
                    "duplicate list read"
                ),
            }
        }
        self
    }

    /// Looks up a key in the caller's scope. Awaiting returns `None` for missing or denied records.
    pub fn find<'a>(&'a self, access: &'a A, key: M::Key) -> Find<'a, M, A> {
        Find {
            resource: self,
            access,
            key,
            read: None,
        }
    }

    /// Starts a length-aware list read, initially on page one.
    pub fn paginate<'a>(&'a self, access: &'a A) -> Paginate<'a, M, A> {
        Paginate::new(self, access)
    }

    fn scoped(&self, access: &A) -> Builder<M> {
        let query = (self.query)();
        match &self.scope {
            Some(scope) => scope(access, query),
            None => query,
        }
    }

    fn selected(&self, access: &A, read: &RecordRead) -> laravel::Result<Vec<&'static Field<M>>> {
        (self.attributes.0)(access)
            .into_iter()
            .filter(|name| read.only.as_ref().is_none_or(|only| only.contains(name)))
            .map(|name| {
                M::META
                    .columns
                    .iter()
                    .find(|column| column.field == name)
                    .ok_or_else(|| {
                        laravel::Error::msg(format!("unknown resource attribute [{name}]"))
                    })
            })
            .collect()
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
        Self {
            slug: resource.slug.clone(),
            definition: Arc::new(resource),
        }
    }
}

/// A fixed or caller-dependent selection for [`Resource::attributes`].
pub struct Attributes<A>(Select<A>);

impl<A> fmt::Debug for Attributes<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Attributes").finish_non_exhaustive()
    }
}

impl<A, const N: usize> From<[&'static str; N]> for Attributes<A> {
    fn from(names: [&'static str; N]) -> Self {
        Self(Box::new(move |_| names.to_vec()))
    }
}

impl<A> From<Vec<&'static str>> for Attributes<A> {
    fn from(names: Vec<&'static str>) -> Self {
        Self(Box::new(move |_| names.clone()))
    }
}

impl<A, F, I> From<F> for Attributes<A>
where
    F: Fn(&A) -> I + Send + Sync + 'static,
    I: IntoIterator<Item = &'static str>,
{
    fn from(select: F) -> Self {
        Self(Box::new(move |access| select(access).into_iter().collect()))
    }
}

/// One of the reads declared with [`Resource::reads`].
#[derive(Debug)]
pub enum Read {
    /// A lookup by primary key.
    Record(RecordRead),
    /// A paginated list.
    List(ListRead),
}

impl From<RecordRead> for Read {
    fn from(read: RecordRead) -> Self {
        Self::Record(read)
    }
}

impl From<ListRead> for Read {
    fn from(read: ListRead) -> Self {
        Self::List(read)
    }
}

/// A single-record read. Use `RecordRead::default()` for the unnamed read.
#[derive(Debug, Default)]
pub struct RecordRead {
    name: Option<String>,
    only: Option<Vec<&'static str>>,
}

impl RecordRead {
    /// Creates a named read.
    ///
    /// # Panics
    ///
    /// Panics if the name is empty.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        let name = name.into();
        assert!(!name.is_empty(), "a read name cannot be empty");
        Self {
            name: Some(name),
            only: None,
        }
    }

    /// Narrows the resource's readable attributes to this selection.
    #[must_use]
    pub fn only(mut self, names: impl IntoIterator<Item = &'static str>) -> Self {
        self.only = Some(names.into_iter().collect());
        self
    }

    /// Removes the read's selection, keeping the resource's attribute restrictions.
    #[must_use]
    pub fn without_only(mut self) -> Self {
        self.only = None;
        self
    }
}

/// A pending lookup through [`Resource::find`].
#[derive(Debug)]
#[must_use = "the query only runs when awaited"]
pub struct Find<'a, M: Model, A> {
    resource: &'a Resource<M, A>,
    access: &'a A,
    key: M::Key,
    read: Option<String>,
}

impl<M: Model, A> Find<'_, M, A> {
    /// Selects a named record read instead of the unnamed one.
    pub fn read(mut self, name: impl Into<String>) -> Self {
        self.read = Some(name.into());
        self
    }
}

impl<'a, M: Model + Serialize, A: Sync> IntoFuture for Find<'a, M, A> {
    type Output = laravel::Result<Option<Record<M::Key>>>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            let read = self
                .resource
                .records
                .get(&self.read)
                .ok_or_else(|| laravel::Error::msg("unknown record read"))?;
            let Some(model) = self.resource.scoped(self.access).find(self.key).await? else {
                return Ok(None);
            };
            if let Some(authorize) = &self.resource.authorize
                && !authorize(self.access, &model).await?.allowed()
            {
                return Ok(None);
            }

            let attributes = self.resource.selected(self.access, read)?;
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
