use laravel::auth::Authenticatable;
use laravel::crypt::Encrypter;
use laravel::http::{IntoResponse, Json, Response};
use laravel::str::{Uuid, uuid};
use laravel::time::ToSpan;
use laravel::{OrAbort, cache};
use serde_json::{Value, json};

use super::{Destination, Notification, Recipient, Recipients, token};
use crate::Context;
use crate::panel::MethodRequest;
#[cfg(feature = "database")]
use crate::panel::origin::Origin;
use crate::realtime::{self, Subscription};

pub(crate) const COMPONENT: &str = "filament:broadcastNotifications";

impl Notification {
    /// Signals each recipient's open panel pages to fetch a temporary popup after commit.
    /// Delivery is best effort. Missed popups aren't replayed.
    ///
    /// # Errors
    /// Fails for an invalid destination, missing title, invalid configuration or closed transaction.
    pub async fn broadcast<User: Authenticatable>(
        &self,
        users: &(impl Recipients<User> + ?Sized),
        destination: impl Into<Destination>,
    ) -> laravel::Result<()> {
        let destination = destination.into();
        destination.validate::<User>().await?;
        let popup = self.popup(&Context::current()).await?;
        let encrypter = Encrypter::from_config(&laravel::config().app)?;
        let users = users.recipients();
        let mut tokens = Vec::with_capacity(users.len());
        for user in users {
            let scope = destination.scope(&serde_json::to_value(user.auth_id())?)?;
            tokens.push(token(encrypter.key(), &scope));
        }

        realtime::after_current_commit(move || async move {
            for token in tokens {
                let id = uuid();
                let mut message = popup.clone();
                if message.get("id").is_none() {
                    message["id"] = Value::String(id.to_string());
                }
                let key = cache_key(&token, id);
                if let Err(error) = cache::put(&key, message, 60.seconds()).await {
                    laravel::report(error);
                    continue;
                }
                realtime::send_with_payload(channel(&token), json!({ "popup": id })).await?;
            }
            Ok(())
        })
        .await
    }
}

pub(crate) fn channel(token: &str) -> String {
    format!("filament.notifications.{token}")
}

fn cache_key(token: &str, id: Uuid) -> String {
    format!("{}:{id}", channel(token))
}

pub(crate) async fn subscription(context: &Context) -> laravel::Result<Option<Subscription>> {
    // Account and tenant profiles can use the full layout without being registered panel pages.
    #[cfg(feature = "database")]
    if context.request().extension::<Origin>().is_none() {
        return Ok(None);
    }
    let Some(recipient) = context.request().extension::<Recipient>() else {
        return Ok(None);
    };
    if !context.panel.broadcasting.resolve(context).await? {
        return Ok(None);
    }
    let scope = Destination::from(context).scope(&recipient.0)?;
    let scope = token(context.request().encrypter()?.key(), &scope);
    Ok(Some(Subscription {
        channel: format!("private-{}", channel(&scope)),
        scope,
    }))
}

pub(crate) async fn respond(context: &Context, input: MethodRequest) -> laravel::Result<Response> {
    let subscription = subscription(context).await?.or_abort(404)?;
    let arguments = input.arguments.unwrap_or_default();
    if arguments.get("scope").and_then(Value::as_str) != Some(&subscription.scope) {
        return Err(laravel::abort(404));
    }
    let result = match input.method.as_str() {
        "filament:authorizeRealtime" => subscription.authorize(arguments.get("socketId"))?,
        "getBroadcastNotification" => {
            let id = arguments
                .get("id")
                .and_then(Value::as_str)
                .and_then(|id| id.parse::<Uuid>().ok())
                .or_abort(404)?;
            // Each tab can fetch the same message until it expires.
            cache::get::<Value>(&cache_key(&subscription.scope, id))
                .await?
                .unwrap_or_default()
        }
        _ => return Err(laravel::abort(404)),
    };
    Ok(Json(json!({ "result": result })).into_response())
}
