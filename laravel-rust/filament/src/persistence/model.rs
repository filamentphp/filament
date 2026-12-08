//! Opt-in persistence of a form's root record and its owned relationship tree.

use std::collections::HashSet;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::db::{self, Builder, IntoExpr};
use laravel::model::{Column, CreateBuilder, Model, Relation, UpdateBuilder};
use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use super::PersistentForm;
use crate::forms::{CallbackFuture, Prop, get_path, set_path};
use crate::{Binding, Context};

type Authorize = Arc<dyn Fn(Context, Operation) -> CallbackFuture<()> + Send + Sync>;
type Resolve<M> = Arc<dyn Fn(Context) -> CallbackFuture<M> + Send + Sync>;
type AfterSave = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;
type Save<M> = Arc<dyn Fn(Context, Value) -> CallbackFuture<M> + Send + Sync>;
type LoadRelated<M> = Arc<dyn Fn(Context, M) -> CallbackFuture<Value> + Send + Sync>;
type SaveRelated<M> = Arc<dyn Fn(Context, M, Value) -> CallbackFuture<()> + Send + Sync>;
type RemoveRelated<M> = Arc<dyn Fn(Context, M) -> CallbackFuture<()> + Send + Sync>;
type Check = Arc<dyn Fn() -> laravel::Result<()> + Send + Sync>;

/// An operation which the application must explicitly authorize.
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

/// The mapping and access rules for one model in a form's persistence tree.
/// Only configured attributes are loaded or written. Every form owns its own
/// root; configuring persistence never makes a sibling form save with it.
pub struct Persistence<M: Model> {
    resolve: Option<Resolve<M>>,
    authorize: Option<Authorize>,
    attributes: Vec<Arc<dyn Attribute<M>>>,
    related: Vec<Related<M>>,
    save: Option<Save<M>>,
    after_save: Option<AfterSave>,
}

impl<M: Model> Persistence<M> {
    /// Configures a new root record, or the mapping of an owned related model.
    /// Writes and reads of existing records fail closed until `authorize_using()`
    /// supplies the application's access rules.
    #[must_use]
    pub fn new() -> Self {
        Self {
            resolve: None,
            authorize: None,
            attributes: Vec::new(),
            related: Vec::new(),
            save: None,
            after_save: None,
        }
    }

    /// Selects an existing root record through an application-scoped lookup.
    /// Lookup errors retain their status and never become creation requests.
    #[must_use]
    pub fn record_using<F, Fut>(mut self, resolve: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        self.resolve = Some(Arc::new(move |context| Box::pin(resolve(context))));
        self
    }

    /// Authorizes each operation with its existing record, if any, in `record()`.
    /// For related models, `parent_record()` supplies the immediate owner.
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

    /// Maps a form state path to a typed column in both directions. Primary
    /// keys cannot be mapped as writable attributes.
    #[must_use]
    pub fn attribute<T>(mut self, path: impl Into<String>, column: Column<M, T>) -> Self
    where
        T: Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync + 'static,
    {
        self.attributes.push(Arc::new(MappedColumn {
            path: Some(path.into()),
            column,
            value: None,
        }));
        self
    }

    /// Supplies a server-controlled column value without exposing it as form
    /// state. It replaces a mapped value of the same column, if any.
    #[must_use]
    pub fn value<T>(mut self, column: Column<M, T>, value: impl Into<Prop<T>>) -> Self
    where
        T: Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync + 'static,
    {
        self.attributes.push(Arc::new(MappedColumn {
            path: None,
            column,
            value: Some(value.into()),
        }));
        self
    }

    /// Loads and saves an owned singular relationship at `path`. A submitted
    /// object creates or updates it; explicit `null` deletes it after authorization.
    /// An absent path leaves it unchanged.
    #[must_use]
    pub fn has_one<N: Model>(
        mut self,
        path: impl Into<String>,
        relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
        mapping: Persistence<N>,
    ) -> Self {
        let mapping = Arc::new(mapping);
        let load = Arc::clone(&mapping);
        let check = Arc::clone(&mapping);
        let remove = Arc::clone(&mapping);
        self.related.push(Related {
            path: path.into(),
            connection: N::META.connection,
            check: Arc::new(move || {
                check.check_child()?;
                let native = relation.__relation();
                if !native.holds_one() || native.parent_setter().is_some() || native.join_table().is_some() {
                    return Err(laravel::Error::msg(
                        "has_one persistence requires an owned singular relationship",
                    ));
                }
                Ok(())
            }),
            load: Arc::new(move |context, parent| {
                let mapping = Arc::clone(&load);
                Box::pin(async move {
                    let record = relation(&parent).first().await?;
                    match record {
                        Some(record) => mapping.load(context, record).await.map(Value::Object),
                        None => Ok(Value::Null),
                    }
                })
            }),
            save: Arc::new(move |context, parent, value| {
                let mapping = Arc::clone(&mapping);
                Box::pin(async move {
                    let query = relation(&parent);
                    let record = query.first().await?;
                    match value {
                        Value::Null => {
                            if let Some(record) = record {
                                mapping.delete(context, record).await?;
                            }
                        }
                        Value::Object(values) => {
                            let saved = mapping.write(context, record, values, query.create().into()).await?;
                            relation(&parent).find_or_fail(N::META.key.get(&saved).clone()).await?;
                        }
                        _ => {
                            return Err(laravel::Error::msg(
                                "a singular relationship requires an object or null",
                            ));
                        }
                    }
                    Ok(())
                })
            }),
            remove: Arc::new(move |context, parent| {
                let mapping = Arc::clone(&remove);
                Box::pin(async move {
                    if let Some(record) = relation(&parent).first().await? {
                        mapping.delete(context, record).await?;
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
    pub fn has_many<N: Model>(
        mut self,
        path: impl Into<String>,
        relation: impl Fn(&M) -> Builder<N> + Copy + Send + Sync + 'static,
        mapping: Persistence<N>,
    ) -> Self {
        let mapping = Arc::new(mapping);
        let load = Arc::clone(&mapping);
        let check = Arc::clone(&mapping);
        let remove = Arc::clone(&mapping);
        self.related.push(Related {
            path: path.into(),
            connection: N::META.connection,
            check: Arc::new(move || {
                check.check_child()?;
                let native = relation.__relation();
                if native.holds_one() || native.parent_setter().is_some() || native.join_table().is_some() {
                    return Err(laravel::Error::msg(
                        "has_many persistence requires an owned collection relationship",
                    ));
                }
                Ok(())
            }),
            load: Arc::new(move |context, parent| {
                let mapping = Arc::clone(&load);
                Box::pin(async move {
                    let mut values = Vec::new();
                    for record in relation(&parent).order_by(N::META.key.asc()).get().await? {
                        let key = serde_json::to_value(N::META.key.get(&record))?;
                        let mut attributes = mapping.load(context.clone(), record).await?;
                        attributes.insert("_record".to_owned(), key);
                        values.push(Value::Object(attributes));
                    }
                    Ok(Value::Array(values))
                })
            }),
            save: Arc::new(move |context, parent, value| {
                let mapping = Arc::clone(&mapping);
                Box::pin(async move {
                    let Value::Array(items) = value else {
                        return Err(laravel::Error::msg("a collection relationship requires a list"));
                    };
                    let mut retained = HashSet::new();
                    for value in items {
                        let Value::Object(mut values) = value else {
                            return Err(laravel::Error::msg("a related item requires an object"));
                        };
                        let record = match values.remove("_record").filter(|value| !value.is_null()) {
                            Some(value) => {
                                let key = record_key::<N>(&value)?;
                                if !retained.insert(key.clone()) {
                                    return Err(InvalidInput::new()
                                        .with("_record", "A record may only appear once.")
                                        .into());
                                }
                                Some(relation(&parent).find_or_fail(key).await?)
                            }
                            None => None,
                        };
                        let record = mapping
                            .write(context.clone(), record, values, relation(&parent).create().into())
                            .await?;
                        relation(&parent).find_or_fail(N::META.key.get(&record).clone()).await?;
                        retained.insert(N::META.key.get(&record).clone());
                    }
                    for record in relation(&parent).get().await? {
                        if !retained.contains(N::META.key.get(&record)) {
                            mapping.delete(context.clone(), record).await?;
                        }
                    }
                    Ok(())
                })
            }),
            remove: Arc::new(move |context, parent| {
                let mapping = Arc::clone(&remove);
                Box::pin(async move {
                    for record in relation(&parent).get().await? {
                        mapping.delete(context.clone(), record).await?;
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
    pub fn save<T, F, Fut>(mut self, save: F) -> Self
    where
        T: DeserializeOwned,
        F: Fn(Context, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        self.save = Some(Arc::new(move |context, value| match serde_json::from_value(value) {
            Ok(input) => Box::pin(save(context, input)),
            Err(error) => Box::pin(async move {
                Err(laravel::Error::msg(format!(
                    "the persistence input doesn't fit its handler: {error}"
                )))
            }),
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

    pub(crate) fn into_form(self) -> PersistentForm {
        let mapping = Arc::new(self);
        let mut binding = Binding::model::<M>();
        if let Some(resolve) = mapping.resolve.clone() {
            let authorize = mapping.authorize.clone();
            binding = binding.record_using(move |context: Context| {
                let resolve = Arc::clone(&resolve);
                let authorize = authorize.clone();
                async move {
                    let record = resolve(context.clone()).await?;
                    check_record_connection(&record)?;
                    authorize_record(
                        authorize.as_ref(),
                        context.with_binding(None).for_record(Some(record.clone())),
                        Operation::Read,
                    )
                    .await?;
                    Ok(record)
                }
            });
        }
        let load = Arc::clone(&mapping);
        let check = Arc::clone(&mapping);
        PersistentForm {
            binding,
            check: Arc::new(move || check.check()),
            load: Arc::new(move |context| {
                let mapping = Arc::clone(&load);
                Box::pin(async move {
                    mapping.check()?;
                    match context.record::<M>()? {
                        Some(record) => mapping
                            .load(context.with_binding(None), (*record).clone())
                            .await
                            .map(Value::Object),
                        None => Ok(Value::Null),
                    }
                })
            }),
            save: Arc::new(move |context| {
                let mapping = Arc::clone(&mapping);
                Box::pin(async move {
                    mapping.check()?;
                    let record = context.record::<M>()?.map(|record| (*record).clone());
                    let connection = match M::META.connection {
                        Some(name) => db::connection(name)?,
                        None => db::default_connection()?,
                    };
                    let record = connection
                        .transaction(async |transaction| {
                            let saved = mapping
                                .write(
                                    context.with_binding(None),
                                    record,
                                    (*context.state().snapshot()).clone(),
                                    CreateBuilder::new(),
                                )
                                .await?;
                            if let Some(after_save) = &mapping.after_save {
                                let after_save = Arc::clone(after_save);
                                let context = context.with_binding(None).for_record(Some(saved.clone()));
                                transaction.after_commit(move || after_save(context)).await?;
                            }
                            Ok(saved)
                        })
                        .await?;
                    context.rebind(record)?;
                    Ok(())
                })
            }),
        }
    }

    fn check(&self) -> laravel::Result<()> {
        if self.authorize.is_none() {
            return Err(laravel::Error::msg("persistence requires explicit authorization"));
        }
        for attribute in &self.attributes {
            if attribute.column() == M::META.key.name() {
                return Err(laravel::Error::msg(
                    "a primary key cannot be a writable persistence attribute",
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
        if self.resolve.is_some() || self.after_save.is_some() {
            return Err(laravel::Error::msg(
                "related persistence cannot configure a root resolver or after_save hook",
            ));
        }
        self.check()
    }

    fn load(self: &Arc<Self>, parent: Context, record: M) -> CallbackFuture<Map<String, Value>> {
        let mapping = Arc::clone(self);
        Box::pin(async move {
            mapping.check()?;
            check_record_connection(&record)?;
            let context = parent.for_record(Some(record.clone()));
            authorize_record(mapping.authorize.as_ref(), context.clone(), Operation::Read).await?;
            let mut values = Map::new();
            for attribute in &mapping.attributes {
                if let Some((path, value)) = attribute.read(&record)? {
                    set_path(&mut values, path, value);
                }
            }
            for relation in &mapping.related {
                let value = (relation.load)(context.clone(), record.clone()).await?;
                set_path(&mut values, &relation.path, value);
            }
            Ok(values)
        })
    }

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
            let context = parent.with_state(values.clone()).for_record(record.clone());
            authorize_record(mapping.authorize.as_ref(), context.clone(), operation).await?;
            let record = if let Some(save) = &mapping.save {
                save(context.clone(), Value::Object(values.clone())).await?
            } else {
                let mut existing = record;
                let mut write = match &mut existing {
                    Some(record) => Write::Update(UpdateBuilder::new(record)),
                    None => Write::Create(create),
                };
                // Trusted values run last, so browser input cannot replace them.
                for server_only in [false, true] {
                    for attribute in &mapping.attributes {
                        if attribute.server_only() == server_only
                            && let Some(value) = attribute.source(context.clone()).await?
                        {
                            write = attribute.apply(write, value)?;
                        }
                    }
                }
                match write {
                    Write::Create(create) => create.await?,
                    Write::Update(update) => {
                        update.await?;
                        existing.expect("an update has a record")
                    }
                }
            };
            check_record_connection(&record)?;
            let context = parent.with_state(values.clone()).for_record(Some(record.clone()));
            for relation in &mapping.related {
                if let Some(value) = get_path(&values, &relation.path) {
                    (relation.save)(context.clone(), record.clone(), value.clone()).await?;
                }
            }
            // Keep the returned model native; loading related values is a separate read.
            Ok(record)
        })
    }

    fn delete(self: &Arc<Self>, parent: Context, record: M) -> CallbackFuture<()> {
        let mapping = Arc::clone(self);
        Box::pin(async move {
            mapping.check()?;
            check_record_connection(&record)?;
            let context = parent.for_record(Some(record.clone()));
            authorize_record(mapping.authorize.as_ref(), context.clone(), Operation::Delete).await?;
            for relation in &mapping.related {
                (relation.remove)(context.clone(), record.clone()).await?;
            }
            laravel::model::__delete(record).await
        })
    }
}

impl<M: Model> Default for Persistence<M> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model> fmt::Debug for Persistence<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Persistence")
            .field("model", &M::META.name)
            .finish_non_exhaustive()
    }
}

struct Related<M> {
    path: String,
    connection: Option<&'static str>,
    check: Check,
    load: LoadRelated<M>,
    save: SaveRelated<M>,
    remove: RemoveRelated<M>,
}

enum Write<'a, M: Model> {
    Create(CreateBuilder<M>),
    Update(UpdateBuilder<'a, M>),
}

trait Attribute<M: Model>: Send + Sync {
    fn column(&self) -> &str;
    fn server_only(&self) -> bool;
    fn read<'a>(&'a self, record: &M) -> laravel::Result<Option<(&'a str, Value)>>;
    fn source(&self, context: Context) -> CallbackFuture<Option<Value>>;
    fn apply<'a>(&self, write: Write<'a, M>, value: Value) -> laravel::Result<Write<'a, M>>;
}

struct MappedColumn<M, T> {
    path: Option<String>,
    column: Column<M, T>,
    value: Option<Prop<T>>,
}

impl<M: Model, T: Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync + 'static> Attribute<M>
    for MappedColumn<M, T>
{
    fn column(&self) -> &str {
        self.column.name()
    }
    fn server_only(&self) -> bool {
        self.path.is_none()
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
                None => Ok(path.and_then(|path| get_path(&context.state().snapshot(), &path).cloned())),
            }
        })
    }
    fn apply<'a>(&self, write: Write<'a, M>, value: Value) -> laravel::Result<Write<'a, M>> {
        let value = serde_json::from_value::<T>(value).map_err(|_| {
            InvalidInput::new().with(
                self.path.as_deref().unwrap_or(self.column.name()),
                "The value has an invalid type.",
            )
        })?;
        Ok(match write {
            Write::Create(create) => Write::Create(create.set(self.column, value)),
            Write::Update(update) => Write::Update(update.set(self.column, value)),
        })
    }
}

async fn authorize_record(
    authorize: Option<&Authorize>,
    context: Context,
    operation: Operation,
) -> laravel::Result<()> {
    let authorize = authorize.ok_or_else(|| laravel::Error::msg("persistence requires explicit authorization"))?;
    authorize(context, operation).await
}

fn check_record_connection<M: Model>(record: &M) -> laravel::Result<()> {
    if let Some(connection) = record.__connection().name() {
        let matches = match M::META.connection {
            Some(expected) => connection == expected,
            None => connection == db::manager().default_connection_name(),
        };
        if !matches {
            return Err(laravel::Error::msg(
                "a persisted record must use its model's configured database connection",
            ));
        }
    }
    Ok(())
}

fn record_key<M: Model>(value: &Value) -> laravel::Result<M::Key> {
    serde_json::from_value(value.clone())
        .or_else(|error| value.as_str().map_or(Err(error), serde_json::from_str))
        .map_err(|_| {
            InvalidInput::new()
                .with("_record", "The record identifier is invalid.")
                .into()
        })
}
