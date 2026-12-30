//! Private change signals for read-only components and protected edit forms.

use std::any::TypeId;
use std::collections::HashMap;
use std::fmt;
use std::sync::Arc;
#[cfg(feature = "database")]
use std::sync::Mutex;

use laravel::config::broadcasting::ConnectionConfig;
#[cfg(feature = "database")]
use laravel::config::database::{Host, Source};
use laravel::container::{self, Registrar};
use laravel::crypt::Encrypter;
#[cfg(feature = "database")]
use laravel::db::{self, Connection};
#[cfg(feature = "database")]
use laravel::event::Event;
use laravel::foundation::ServiceProvider;
#[cfg(feature = "database")]
use laravel::model::{Changes, Created, Deleted, Model, Updated};
use laravel::{OrAbort, broadcast};
use laravel_http::broadcast::{connection, grant, validate_socket};
use laravel_http::crypt::hmac;
use serde::Serialize;
use serde_json::{Value, json};

use crate::Context;
use crate::forms::CallbackFuture;
#[cfg(feature = "database")]
use crate::models;
#[cfg(feature = "database")]
use crate::panel::tenancy::Verified;
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::resources::attribute_value;
use crate::subject::Instance;

// The host may use Laravel transactions without enabling Filament's model support.
laravel::__database! {
    use laravel_http::db::callbacks;
}

type Scope = Arc<dyn Fn(Context) -> CallbackFuture<String> + Send + Sync>;

#[derive(Clone)]
struct Registration {
    listen: fn(&mut Registrar),
    channel: fn(&Instance) -> laravel::Result<String>,
    #[cfg(feature = "database")]
    lists: Arc<Mutex<Vec<ListRoute>>>,
}

#[cfg(feature = "database")]
struct ListRoute {
    panel: String,
    slug: String,
    column: Option<&'static str>,
}

#[cfg(feature = "database")]
#[derive(Debug)]
pub(crate) struct ListSubscription {
    pub(crate) authorize: Prop<()>,
    pub(crate) channel: Prop<String>,
}

/// A service provider for real-time updates to read-only components and protected forms.
#[derive(Clone, Default)]
pub struct Realtime {
    models: HashMap<TypeId, Registration>,
    scope: Option<Scope>,
}

impl Realtime {
    /// Starts with no subscriptions. By default only signed-in viewers can receive updates.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Broadcasts a signal when a create, update or delete of `M` commits.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn observe<M: Model>(mut self) -> Self {
        self.models.insert(
            TypeId::of::<M>(),
            Registration {
                lists: Arc::default(),
                listen: |app| {
                    app.events()
                        .listen_at_dispatch(|event: Event<Created<M>>| async move {
                            publish(&event.model, None).await;
                        });
                    app.events()
                        .listen_at_dispatch(|event: Event<Updated<M>>| async move {
                            publish(&event.model, Some(&event.changes)).await;
                        });
                    app.events()
                        .listen_at_dispatch(|event: Event<Deleted<M>>| async move {
                            publish(&event.model, None).await;
                        });
                },
                channel: |subject| {
                    let record = subject.downcast_ref::<M>().ok_or_else(|| {
                        laravel::Error::msg("the bound instance has an invalid type")
                    })?;
                    record_channel(record)
                },
            },
        );
        self
    }

    /// Whether writes of `M` broadcast a signal.
    #[cfg(feature = "database")]
    pub(crate) fn is_observing<M: Model>(&self) -> bool {
        self.models.contains_key(&TypeId::of::<M>())
    }

    /// Adds a trusted viewer scope, such as a guest's session ID.
    /// Returning an empty string denies access. The signed-in account and verified panel
    /// tenant remain part of the viewer's identity.
    #[must_use]
    pub fn scope_using<F, Fut>(mut self, scope: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.scope = Some(Arc::new(move |context| Box::pin(scope(context))));
        self
    }

    /// Removes the application scope and requires a signed-in viewer.
    #[must_use]
    pub fn without_scope(mut self) -> Self {
        self.scope = None;
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn register_list<M: Model>(
        &self,
        panel: &str,
        slug: &str,
        column: Option<&'static str>,
    ) {
        if let Some(model) = self.models.get(&TypeId::of::<M>()) {
            model.lists.lock().expect("list routes").push(ListRoute {
                panel: panel.to_owned(),
                slug: slug.to_owned(),
                column,
            });
        }
    }

    #[cfg(feature = "database")]
    pub(crate) async fn list_channel<M: Model>(
        context: &Context,
        slug: &str,
    ) -> laravel::Result<String> {
        let realtime = container::resolve::<Self>().await?;
        let model = realtime.models.get(&TypeId::of::<M>()).ok_or_else(|| {
            laravel::Error::msg(
                "real-time lists require an observed model or an explicit subject key",
            )
        })?;
        let column = model.lists.lock().expect("list routes").iter()
            .find(|route| route.panel == context.panel.id && route.slug == slug)
            .ok_or_else(|| laravel::Error::msg("automatic list updates require a direct tenant relationship to its primary key; use an explicit subject key instead"))?.column;
        let owner = if column.is_some() {
            let verified = context.request().extension::<Verified>().or_abort(403)?;
            (verified.scope::<M>().or_abort(403)?.list_owner)(verified)?
        } else {
            Value::Null
        };
        let connection = M::META
            .connection
            .map_or_else(db::default_connection, db::connection)?;
        model_channel::<M>(&connection, "list", json!([column, owner]))
    }

    pub(crate) async fn subscription(
        context: &Context,
        key: &str,
        kind: &str,
        subject_key: Option<&Prop<String>>,
        list_channel: Option<String>,
    ) -> laravel::Result<Subscription> {
        let realtime = container::resolve::<Self>().await?;
        let channel = if let Some(channel) = list_channel {
            channel
        } else if let Some(key) = subject_key {
            key_channel(&key.resolve(context).await?)?
        } else {
            let subject = context
                .subject_instance()
                .filter(|subject| !subject.downcast_ref::<Value>().is_some_and(Value::is_null))
                .ok_or_else(|| {
                    laravel::Error::msg("real-time updates require a resolved subject")
                })?;
            let model = realtime
                .models
                .get(&subject.as_ref().type_id())
                .ok_or_else(|| {
                    laravel::Error::msg(
                        "real-time updates require an observed model or an explicit subject key",
                    )
                })?;
            (model.channel)(&subject)?
        };
        realtime
            .bind(context, &channel, (&*context.surface_path, key, kind))
            .await
    }

    /// Binds a private channel to the viewer, page and target, so the browser can only join it
    /// through the same read.
    pub(crate) async fn bind(
        &self,
        context: &Context,
        channel: &str,
        target: impl Serialize,
    ) -> laravel::Result<Subscription> {
        let channel = format!("private-{channel}");
        let request = context.request();
        let user = context.viewer_key().await?;
        let scope = match &self.scope {
            Some(resolve) => {
                let scope = resolve(context.with_state(context.state().snapshot())).await?;
                if scope.trim().is_empty() {
                    return Err(laravel::abort(403));
                }
                Some(scope)
            }
            None if user.is_none() => return Err(laravel::abort(403)),
            None => None,
        };
        let scope = signature((
            "viewer",
            user,
            scope,
            &context.panel.id,
            request.full_url(),
            target,
            &channel,
        ))?;
        Ok(Subscription { channel, scope })
    }
}

impl ServiceProvider for Realtime {
    fn register(&self, app: &mut Registrar) {
        let mut realtime = self.clone();
        for model in realtime.models.values_mut() {
            (model.listen)(app);
            #[cfg(feature = "database")]
            {
                model.lists = Arc::default();
            }
        }
        app.instance(realtime);
    }
}

impl fmt::Debug for Realtime {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Realtime")
            .field("models", &self.models.keys())
            .finish_non_exhaustive()
    }
}

/// Resource list builders shared by read-only components.
#[doc(hidden)]
#[cfg(feature = "database")]
#[macro_export]
macro_rules! __realtime_list_builders {
    ([$($generics:tt)*] $type:ty) => {
        impl<$($generics)*> $type {
            /// Refreshes this keyed, read-only page component after a committed change to any
            /// record of the resource with this slug, without `realtime()`. Viewers who can't
            /// view the resource's records don't receive its changes.
            #[must_use]
            pub fn realtime_list(mut self, resource: impl Into<String>) -> Self {
                self.component = self.component.realtime_list(resource);
                self
            }

            /// Stops refreshing this component after changes to a resource's records.
            #[must_use]
            pub fn without_realtime_list(mut self) -> Self {
                self.component = self.component.without_realtime_list();
                self
            }
        }
    };
}

/// No resource lists for data-only installations.
#[doc(hidden)]
#[cfg(not(feature = "database"))]
#[macro_export]
macro_rules! __realtime_list_builders {
    ([$($generics:tt)*] $type:ty) => {};
}

#[derive(Serialize)]
pub(crate) struct Subscription {
    pub(crate) channel: String,
    pub(crate) scope: String,
}

impl Subscription {
    pub(crate) fn authorize(&self, socket: Option<&Value>) -> laravel::Result<Value> {
        let socket = socket
            .and_then(Value::as_str)
            .filter(|socket| socket.len() <= 128 && validate_socket(socket).is_ok())
            .or_abort(403)?;
        let config = laravel::config();
        let broadcasting = &config.broadcasting;
        let Ok(ConnectionConfig::Reverb(settings)) =
            connection(broadcasting, &broadcasting.default)
        else {
            return Err(laravel::abort(403));
        };
        Ok(grant(settings, socket, &self.channel, None))
    }
}

/// Signals a change to an observed model after its writing transaction commits.
/// Delivery errors are reported separately and never turn a commit into a failed save.
///
/// # Errors
/// Returns an error for an unobserved model, invalid configuration or closed transaction.
#[cfg(feature = "database")]
pub async fn broadcast_change<M: Model>(record: &M) -> laravel::Result<()> {
    after_commit(record, None).await
}

/// Signals a change to an explicit subject key after the current transaction commits,
/// or immediately outside a transaction.
///
/// # Errors
/// Returns an error for a blank key, invalid configuration or closed transaction.
pub async fn broadcast_change_for_key(key: impl AsRef<str>) -> laravel::Result<()> {
    let channel = key_channel(key.as_ref())?;
    after_current_commit(move || send(channel)).await
}

pub(crate) async fn after_current_commit<F, Fut>(publish: F) -> laravel::Result<()>
where
    F: FnOnce() -> Fut + Send + 'static,
    Fut: Future<Output = laravel::Result<()>> + Send + 'static,
{
    laravel::__database! {
        if callbacks::current().is_some() {
            return callbacks::after_commit(publish).await;
        }
    }
    publish().await
}

fn key_channel(key: &str) -> laravel::Result<String> {
    if key.trim().is_empty() {
        return Err(laravel::Error::msg(
            "a subject key must be a nonempty string",
        ));
    }
    channel(("key", key))
}

#[cfg(feature = "database")]
async fn publish<M: Model>(record: &M, changes: Option<&Changes<M>>) {
    if let Err(error) = after_commit(record, changes).await {
        laravel::report(error);
    }
}

#[cfg(feature = "database")]
async fn after_commit<M: Model>(record: &M, changes: Option<&Changes<M>>) -> laravel::Result<()> {
    let realtime = container::resolve::<Realtime>().await?;
    let model = realtime
        .models
        .get(&TypeId::of::<M>())
        .ok_or_else(|| laravel::Error::msg("real-time updates require an observed model"))?;
    let (connection, channel) = destination(record)?;
    let mut channels = vec![channel];
    for route in model.lists.lock().expect("list routes").iter() {
        let column = route.column;
        let mut add = |owner: Value| -> laravel::Result<()> {
            if column.is_some() && owner.is_null() {
                return Ok(());
            }
            let channel = model_channel::<M>(&connection, "list", json!([column, owner]))?;
            if !channels.contains(&channel) {
                channels.push(channel);
            }
            Ok(())
        };
        if let Some(name) = column {
            if let Some(field) = M::META.columns.iter().find(|field| field.name == name) {
                add(attribute_value((field.value)(record))?)?;
            }
            if let Some(change) =
                changes.and_then(|changes| changes.iter().find(|change| change.column == name))
            {
                add(attribute_value(change.old.clone())?)?;
            }
        } else {
            add(Value::Null)?;
        }
    }
    let publish = move || async move {
        for channel in channels {
            send(channel).await?;
        }
        Ok(())
    };
    models::after_commit(&connection, publish).await
}

/// Signals only the record's own channel after the current transaction commits, such as after
/// its history changes, when writes of `M` broadcast signals.
#[cfg(feature = "database")]
pub(crate) async fn signal_record<M: Model>(record: &M) -> laravel::Result<()> {
    if !container::resolve::<Realtime>()
        .await
        .is_ok_and(|realtime| realtime.is_observing::<M>())
    {
        return Ok(());
    }
    let (connection, channel) = destination(record)?;
    models::after_commit(&connection, move || send(channel)).await
}

/// The record's own channel, which its observed writes and history entries signal.
#[cfg(feature = "database")]
pub(crate) fn record_channel<M: Model>(record: &M) -> laravel::Result<String> {
    destination(record).map(|(_, channel)| channel)
}

pub(crate) async fn send(channel: String) -> laravel::Result<()> {
    send_with_payload(channel, json!({})).await
}

pub(crate) async fn send_with_payload(channel: String, payload: Value) -> laravel::Result<()> {
    if let Err(error) = broadcast::private(channel)
        .send_now("filament.subject.changed", payload)
        .await
    {
        laravel::report(error);
    }
    Ok(())
}

#[cfg(feature = "database")]
fn destination<M: Model>(record: &M) -> laravel::Result<(Connection, String)> {
    let (connection, key) = model_binding(record)?
        .ok_or_else(|| laravel::Error::msg("real-time updates require a primary key"))?;
    let channel = model_channel::<M>(&connection, "model", key)?;
    Ok((connection, channel))
}

#[cfg(feature = "database")]
fn model_channel<M: Model>(
    connection: &Connection,
    kind: &str,
    key: Value,
) -> laravel::Result<String> {
    let config = connection.configuration();
    // Typed SQLx options are driver-specific. Distinct sources must have distinct names.
    let source = match &config.source {
        Source::Url(url) => Some(url),
        _ => None,
    };
    let writers = config
        .write
        .iter()
        .flat_map(|endpoint| &endpoint.hosts)
        .map(|host| match host {
            Host::Address(address) | Host::Url(address) => address,
        })
        .collect::<Vec<_>>();
    channel((
        kind,
        M::META.morph,
        connection.name(),
        source,
        writers,
        M::META.table,
        key,
    ))
}

#[cfg(feature = "database")]
pub(crate) fn model_binding<M: Model>(record: &M) -> laravel::Result<Option<(Connection, Value)>> {
    let key = serde_json::to_value(M::META.key.get(record))?;
    if key.is_null() || key == "" {
        return Ok(None);
    }
    Ok(Some((models::connection(record)?, key)))
}

fn channel(identity: impl Serialize) -> laravel::Result<String> {
    Ok(format!("filament.subject.{}", signature(identity)?))
}

pub(crate) fn signature(binding: impl Serialize) -> laravel::Result<String> {
    let encrypter = Encrypter::from_config(&laravel::config().app)?;
    Ok(hmac::sign(encrypter.key(), [serde_json::to_vec(&binding)?]))
}
