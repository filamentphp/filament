//! Committed changes to explicitly tracked model fields.

mod change;
mod record;
mod recovery;

use std::any::{Any, TypeId};
use std::collections::HashMap;
use std::fmt::{self, Write as _};
use std::sync::atomic::Ordering;
use std::sync::{Arc, Mutex};
use std::time::SystemTime;

use jiff::Timestamp;
use laravel::container::{self, Registrar};
use laravel::db::{Connection, values};
use laravel::event::Event;
use laravel::foundation::ServiceProvider;
use laravel::model::{Created, Field, Model, Updated};
use laravel::str::Ulid;
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};
use ulid::Generator;

use crate::collaboration::audience::record_identity;
use crate::resources::{IntoAttributeNames, attribute_value};
use crate::tree::lock;
use crate::{models, realtime};
pub(crate) use change::identify;
pub use change::{Actor, Change};
pub use record::RecordHistory;
pub(crate) use recovery::HistoryAttributes;

/// Creates the history table in an application migration on each writing connection.
///
/// # Errors
/// Returns the database error if the schema change fails.
pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("filament_history", |table| {
            table.ulid("id").primary();
            table.string("subject").length(64);
            table.string("occurred_at").length(27);
            table.long_text("payload");
            table.index(["subject", "occurred_at", "id"]);
        })
        .await
}

type Condition<M> = Box<dyn Fn(&M) -> bool + Send + Sync>;

/// The fields and condition applied at the time a model changes.
pub struct Tracking<M> {
    fields: Vec<&'static str>,
    without_values: Vec<&'static str>,
    condition: Option<Condition<M>>,
}

impl<M: Model> Tracking<M> {
    /// Tracks nothing until fields are named.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Replaces the fields whose changes retain their values.
    #[must_use]
    pub fn fields<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.fields = Self::names(names);
        self
    }

    /// Tracks these fields too, but never stores their values.
    #[must_use]
    pub fn without_values<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.without_values = Self::names(names);
        self
    }

    fn names<Kind>(names: impl IntoAttributeNames<'static, Kind>) -> Vec<&'static str> {
        names
            .into_attribute_names()
            .into_iter()
            .map(|field| {
                field
                    .resolve::<M>()
                    .expect("history columns must belong to the observed model");
                field.name
            })
            .collect()
    }

    /// Restricts tracking to records matching this condition.
    #[must_use]
    pub fn when(mut self, condition: impl Fn(&M) -> bool + Send + Sync + 'static) -> Self {
        self.condition = Some(Box::new(condition));
        self
    }

    /// All tracked fields in declaration order, including fields without values.
    #[must_use]
    pub fn get_fields(&self) -> Vec<&'static str> {
        let mut names = Vec::new();
        for &name in self.fields.iter().chain(&self.without_values) {
            if !names.contains(&name) {
                names.push(name);
            }
        }
        names
    }

    /// Fields whose values must be omitted during both storage and display.
    #[must_use]
    pub fn fields_without_values(&self) -> &[&'static str] {
        &self.without_values
    }

    /// Whether `when()` restricts tracking.
    pub(crate) fn has_condition(&self) -> bool {
        self.condition.is_some()
    }

    /// Whether the current condition permits recording this write.
    #[must_use]
    pub fn should_track(&self, record: &M) -> bool {
        self.condition
            .as_ref()
            .is_none_or(|condition| condition(record))
    }
}

impl<M> Default for Tracking<M> {
    fn default() -> Self {
        Self {
            fields: Vec::new(),
            without_values: Vec::new(),
            condition: None,
        }
    }
}

impl<M> fmt::Debug for Tracking<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Tracking")
            .field("fields", &self.fields)
            .field("without_values", &self.without_values)
            .finish_non_exhaustive()
    }
}

#[derive(Clone)]
struct Registration {
    tracking: Arc<dyn Any + Send + Sync>,
    listen: fn(&mut Registrar),
}

/// A provider that observes model events independently of the panel serving the history.
#[derive(Clone, Default)]
pub struct History {
    models: HashMap<TypeId, Registration>,
}

impl History {
    /// Starts with no observed models.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Observes creates and updates of `M`. Report deletes with [`report_change`].
    ///
    /// # Panics
    ///
    /// Panics if a tracked field isn't a column of `M`.
    #[must_use]
    pub fn observe<M: Model>(mut self, tracking: Tracking<M>) -> Self {
        for name in tracking.get_fields() {
            assert!(
                M::META.columns.iter().any(|column| column.field == name),
                "unknown history field [{name}]"
            );
        }
        self.models.insert(
            TypeId::of::<M>(),
            Registration {
                tracking: Arc::new(tracking),
                listen: |app| {
                    app.events()
                        .listen_at_dispatch(|event: Event<Created<M>>| async move {
                            capture(&event.model, |field| {
                                Ok((None, Some(attribute_value((field.value)(&event.model))?)))
                            })
                            .await
                        });
                    app.events()
                        .listen_at_dispatch(|event: Event<Updated<M>>| async move {
                            capture(&event.model, |field| {
                                let Some(change) = event
                                    .changes
                                    .iter()
                                    .find(|change| change.column == field.name)
                                else {
                                    return Ok((None, None));
                                };
                                Ok((
                                    Some(attribute_value(change.old.clone())?),
                                    Some(attribute_value(change.new.clone())?),
                                ))
                            })
                            .await
                        });
                },
            },
        );
        self
    }

    /// The effective registration for `M`, if any.
    #[must_use]
    pub fn tracking<M: Model>(&self) -> Option<&Tracking<M>> {
        self.models.get(&TypeId::of::<M>())?.tracking.downcast_ref()
    }
}

impl ServiceProvider for History {
    fn register(&self, app: &mut Registrar) {
        for model in self.models.values() {
            (model.listen)(app);
        }
        app.instance(self.clone());
    }
}

impl fmt::Debug for History {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("History")
            .field("models", &self.models.keys())
            .finish()
    }
}

/// Reports a delete or unobserved write. Supply JSON objects keyed by Rust field name.
///
/// # Errors
/// Fails for unobserved models, invalid snapshots or database errors.
pub async fn report_change<M: Model>(
    record: &M,
    before: Value,
    after: Value,
) -> laravel::Result<()> {
    let (Value::Object(before), Value::Object(after)) = (before, after) else {
        return Err(laravel::Error::msg(
            "history snapshots must be JSON objects",
        ));
    };
    capture(record, |field| {
        Ok((
            before.get(field.field).cloned(),
            after.get(field.field).cloned(),
        ))
    })
    .await
}

async fn capture<M: Model>(
    record: &M,
    values: impl Fn(&Field<M>) -> laravel::Result<(Option<Value>, Option<Value>)>,
) -> laravel::Result<()> {
    let history = container::resolve::<History>().await?;
    let tracking = history.tracking::<M>().ok_or_else(|| {
        laravel::Error::msg("register history tracking before reporting a change")
    })?;
    let change = Change::current();
    if let Some(entry) = &change.recovery
        && entry.reports.fetch_add(1, Ordering::Relaxed) != 0
    {
        return Err(laravel::abort(422));
    }
    if !tracking.should_track(record) {
        return Ok(());
    }

    let mut fields = Vec::new();
    for name in tracking.get_fields() {
        let column = M::META
            .columns
            .iter()
            .find(|column| column.field == name)
            .expect("history fields were checked at registration");
        let (before, after) = values(column)?;
        if before == after {
            continue;
        }
        let mut field = Map::from_iter([("name".to_owned(), json!(name))]);
        if !tracking.without_values.contains(&name) {
            if let Some(value) = before {
                field.insert("before".to_owned(), value);
            }
            if let Some(value) = after {
                field.insert("after".to_owned(), value);
            }
        }
        fields.push(field);
    }
    if fields.is_empty() {
        return Ok(());
    }

    let mut data = serde_json::to_value(&change)?;
    data["fields"] = serde_json::to_value(fields)?;
    let payload = serde_json::to_string(&data)?;
    let connection = models::connection(record)?;
    let subject = identity(&connection, record)?;
    let recovery = change.recovery.is_some();
    let (id, occurred_at) = if let Some(entry) = change.recovery {
        if entry.subject != subject || !connection.in_transaction() {
            return Err(laravel::abort(422));
        }
        (entry.id, entry.occurred_at)
    } else {
        // Nested transactions may deliver their callbacks out of write order.
        entry_time()?
    };
    // This is an append to the ledger on the observed model's own writing connection.
    let entries = connection.table("filament_history");
    let append = move || async move {
        entries
            .insert(
                values! { id: id, subject: subject, occurred_at: occurred_at, payload: payload },
            )
            .await?;
        Ok(())
    };
    if recovery {
        append().await?;
    } else {
        models::after_commit(&connection, append).await?;
    }
    // Signal live timelines only once the entry exists. The model's own signal may arrive first.
    realtime::signal_record(record).await
}

fn entry_time() -> laravel::Result<(Ulid, String)> {
    static IDS: Mutex<Generator> = Mutex::new(Generator::new());
    let mut generator = lock(&IDS);
    let now = SystemTime::now();
    let id = generator
        .generate_from_datetime(now)
        .map_err(|_| laravel::Error::msg("history ID overflow"))?;
    let timestamp = Timestamp::try_from(now)?;
    Ok((id.into(), format!("{timestamp:.6}")))
}

/// The hashed shared identity of a record, as history stores its subject.
pub(crate) fn subject<M: Model>(record: &M) -> laravel::Result<String> {
    identity(&models::connection(record)?, record)
}

fn identity<M: Model>(connection: &Connection, record: &M) -> laravel::Result<String> {
    let subject = record_identity(connection, record)?
        .ok_or_else(|| laravel::Error::msg("history requires a primary key"))?;
    let mut digest = String::with_capacity(64);
    for byte in Sha256::digest(serde_json::to_vec(&subject)?) {
        write!(digest, "{byte:02x}").expect("writing to a string");
    }
    Ok(digest)
}
