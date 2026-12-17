//! Private change signals for read-only components and protected edit forms.

use std::any::TypeId;
use std::collections::HashMap;
use std::fmt;
use std::sync::Arc;

use laravel::config::broadcasting::ConnectionConfig;
#[cfg(feature = "database")]
use laravel::config::database::{Host, Source};
use laravel::container::{self, Registrar};
use laravel::crypt::Encrypter;
#[cfg(feature = "database")]
use laravel::db::{self, AnyConnection};
#[cfg(feature = "database")]
use laravel::event::Event;
use laravel::foundation::ServiceProvider;
#[cfg(feature = "database")]
use laravel::model::{Created, Deleted, Model, Updated};
use laravel::{OrAbort, broadcast};
use laravel_http::broadcast::{grant, validate_socket};
use laravel_http::crypt::hmac;
use laravel_http::http::identity::Identify;
use serde::Serialize;
use serde_json::{Value, json};

use crate::Context;
use crate::forms::CallbackFuture;
use crate::props::Prop;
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
                listen: |app| {
                    app.events()
                        .listen_at_dispatch(|event: Event<Created<M>>| async move {
                            publish(&event.model).await;
                        });
                    app.events()
                        .listen_at_dispatch(|event: Event<Updated<M>>| async move {
                            publish(&event.model).await;
                        });
                    app.events()
                        .listen_at_dispatch(|event: Event<Deleted<M>>| async move {
                            publish(&event.model).await;
                        });
                },
                channel: |subject| {
                    let record = subject.downcast_ref::<M>().ok_or_else(|| {
                        laravel::Error::msg("the bound instance has an invalid type")
                    })?;
                    let (_, channel) = destination(record)?;
                    Ok(channel)
                },
            },
        );
        self
    }

    /// Adds a trusted viewer scope, such as a tenant ID or a guest's session ID.
    /// Returning an empty string denies access. Signed-in viewers remain bound to their identity.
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

    pub(crate) async fn subscription(
        context: &Context,
        key: &str,
        kind: &str,
        subject_key: Option<&Prop<String>>,
    ) -> laravel::Result<Subscription> {
        let subject = context
            .subject_instance()
            .filter(|subject| !subject.downcast_ref::<Value>().is_some_and(Value::is_null))
            .ok_or_else(|| laravel::Error::msg("real-time updates require a resolved subject"))?;
        let realtime = container::resolve::<Self>().await?;
        let channel = if let Some(key) = subject_key {
            key_channel(&key.resolve(context).await?)?
        } else {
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
        let channel = format!("private-{channel}");
        let request = context.request();
        let user = container::resolve::<dyn Identify>()
            .await?
            .user_key(request)
            .await?;
        let scope = match &realtime.scope {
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
            &context.surface_path,
            key,
            kind,
            &channel,
        ))?;
        Ok(Subscription { channel, scope })
    }
}

impl ServiceProvider for Realtime {
    fn register(&self, app: &mut Registrar) {
        for model in self.models.values() {
            (model.listen)(app);
        }
        app.instance(self.clone());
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

#[derive(Serialize)]
pub(crate) struct Subscription {
    channel: String,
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
        let Ok(ConnectionConfig::Reverb(settings)) = broadcasting.connection(&broadcasting.default)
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
    if !container::resolve::<Realtime>()
        .await?
        .models
        .contains_key(&TypeId::of::<M>())
    {
        return Err(laravel::Error::msg(
            "real-time updates require an observed model",
        ));
    }
    after_commit(record).await
}

/// Signals a change to an explicit subject key after the current transaction commits,
/// or immediately outside a transaction.
///
/// # Errors
/// Returns an error for a blank key, invalid configuration or closed transaction.
pub async fn broadcast_change_for_key(key: impl AsRef<str>) -> laravel::Result<()> {
    let channel = key_channel(key.as_ref())?;
    laravel::__database! {
        if callbacks::current().is_some() {
            return callbacks::after_commit(move || send(channel)).await;
        }
    }
    send(channel).await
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
async fn publish<M: Model>(record: &M) {
    if let Err(error) = after_commit(record).await {
        laravel::report(error);
    }
}

#[cfg(feature = "database")]
async fn after_commit<M: Model>(record: &M) -> laravel::Result<()> {
    let (connection, channel) = destination(record)?;
    if callbacks::current().is_none() {
        return send(channel).await;
    }

    // `db::after_commit()` follows the innermost transaction, even on another connection.
    // A savepoint joins the same transaction as the model's write.
    connection
        .transaction(async move |transaction| transaction.after_commit(move || send(channel)).await)
        .await
}

async fn send(channel: String) -> laravel::Result<()> {
    if let Err(error) = broadcast::private(channel)
        .send_now("filament.subject.changed", json!({}))
        .await
    {
        laravel::report(error);
    }
    Ok(())
}

#[cfg(feature = "database")]
fn destination<M: Model>(record: &M) -> laravel::Result<(AnyConnection, String)> {
    let key = serde_json::to_value(M::META.key.get(record))?;
    if key.is_null() || key == "" {
        return Err(laravel::Error::msg(
            "real-time updates require a primary key",
        ));
    }
    let connection = record
        .__connection()
        .name()
        .or(M::META.connection)
        .map_or_else(db::default_connection, db::connection)?;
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
    let channel = channel((
        "model",
        M::META.morph,
        connection.name(),
        source,
        writers,
        M::META.table,
        key,
    ))?;
    Ok((connection, channel))
}

fn channel(identity: impl Serialize) -> laravel::Result<String> {
    Ok(format!("filament.subject.{}", signature(identity)?))
}

fn signature(binding: impl Serialize) -> laravel::Result<String> {
    let encrypter = Encrypter::from_config(&laravel::config().app)?;
    Ok(hmac::sign(encrypter.key(), [serde_json::to_vec(&binding)?]))
}
