#[cfg(test)]
mod tests;

use std::collections::HashMap;
use std::slice;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::crypt::Encrypter;
use laravel::db::{self, col, values};
use laravel::http::{IntoResponse, Json, Response};
use laravel::str::{Uuid, uuid7};
use laravel::time::Timestamp;
use laravel_core::crypt::hmac;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use crate::notifications::{Destination, Notification, Recipient, Recipients, broadcast, token};
use crate::panel::MethodRequest;
use crate::panel::origin::{Location, Origin, accessible};
use crate::{Context, models, realtime};

pub(crate) const COMPONENT: &str = "filament:databaseNotifications";

impl Destination {
    async fn store<User: Authenticatable>(
        &self,
        users: &[User],
        kind: &str,
        data: impl Serialize,
        dispatch: bool,
    ) -> laravel::Result<()> {
        self.validate::<User>().await?;
        let encrypter = dispatch
            .then(|| Encrypter::from_config(&laravel::config().app))
            .transpose()?;
        let data = serde_json::to_string(&data)?;
        for batch in users.chunks(100) {
            let mut rows = Vec::with_capacity(batch.len());
            let mut channels = Vec::new();
            for user in batch {
                let scope = self.scope(&serde_json::to_value(user.auth_id())?)?;
                if let Some(encrypter) = &encrypter {
                    channels.push(broadcast::channel(&token(encrypter.key(), &scope)));
                }
                rows.push(values! {
                    id: uuid7(),
                    scope: scope,
                    kind: kind,
                    data: &data,
                    created_at: Timestamp::now(),
                });
            }
            table().insert(rows).await?;
            if dispatch {
                models::after_commit(&db::default_connection()?, move || async move {
                    for channel in channels {
                        realtime::send(channel).await?;
                    }
                    Ok(())
                })
                .await?;
            }
        }
        Ok(())
    }
}

impl Notification {
    /// Stores a separate copy for each recipient, independently of popups.
    ///
    /// # Errors
    /// Fails for an invalid destination, missing title or database error.
    pub async fn send_to_database<User: Authenticatable>(
        &self,
        users: &(impl Recipients<User> + ?Sized),
        destination: impl Into<Destination>,
    ) -> laravel::Result<()> {
        destination
            .into()
            .store(
                users.recipients(),
                "notification",
                self.content(&Context::current()).await?,
                false,
            )
            .await
    }

    /// Stores a copy for each recipient and signals their open pages after commit.
    ///
    /// # Errors
    /// Fails for an invalid destination, missing title, invalid configuration or database error.
    pub async fn send_to_database_and_dispatch<User: Authenticatable>(
        &self,
        users: &(impl Recipients<User> + ?Sized),
        destination: impl Into<Destination>,
    ) -> laravel::Result<()> {
        destination
            .into()
            .store(
                users.recipients(),
                "notification",
                self.content(&Context::current()).await?,
                true,
            )
            .await
    }

    /// Queues a popup for the recipient's next visit to the specified panel and tenant.
    ///
    /// # Errors
    /// Fails for an invalid destination, missing title or database error.
    pub async fn send_on_next_visit(
        &self,
        user: &impl Authenticatable,
        destination: impl Into<Destination>,
    ) -> laravel::Result<()> {
        destination
            .into()
            .store(
                slice::from_ref(user),
                "popup",
                self.popup(&Context::current()).await?,
                false,
            )
            .await
    }
}

#[expect(
    clippy::disallowed_methods,
    reason = "notification rows use an explicit panel, tenant and typed recipient scope, not a model relationship"
)]
fn table() -> db::Builder {
    // A signal can trigger a separate request before replicas catch up.
    db::table("filament_notifications").use_write_connection()
}

#[derive(Serialize, Deserialize)]
struct StoredSource {
    #[serde(flatten)]
    location: Location,
    source: String,
    reference: Value,
}

pub(crate) async fn store_reference(
    context: &Context,
    user: &impl Authenticatable,
    component_key: &str,
    source_key: &str,
    reference: Value,
) -> laravel::Result<()> {
    // Only the recipient's request can evaluate a dynamic panel condition.
    if context.panel.database_notifications.is_none() {
        return Ok(());
    }
    let data = StoredSource {
        location: Location::capture(context, component_key).or_abort(404)?,
        source: source_key.to_owned(),
        reference,
    };
    Destination::from(context)
        .store(slice::from_ref(user), "reference", data, false)
        .await
}

#[derive(db::FromRow)]
struct Payload {
    id: Uuid,
    data: String,
}

#[derive(db::FromRow)]
struct Row {
    id: Uuid,
    created_at: Timestamp,
    read_at: Option<Timestamp>,
    data: String,
}

pub(crate) struct Mailbox<'a> {
    context: &'a Context,
    scope: String,
}

impl<'a> Mailbox<'a> {
    pub(crate) async fn respond(
        context: &Context,
        input: MethodRequest,
    ) -> laravel::Result<Response> {
        let mailbox = Mailbox::current(context).await?.or_abort(404)?;
        let arguments = input.arguments.unwrap_or_default();
        let result = mailbox.handle(&input.method, arguments).await?;
        Ok(Json(json!({ "result": result })).into_response())
    }

    pub(crate) async fn current(context: &'a Context) -> laravel::Result<Option<Self>> {
        let (Some(condition), Some(recipient), Some(_)) = (
            &context.panel.database_notifications,
            context.request().extension::<Recipient>(),
            context.request().extension::<Origin>(),
        ) else {
            return Ok(None);
        };
        if !condition.resolve(context).await? {
            return Ok(None);
        }
        let scope = Destination::from(context).scope(&recipient.0)?;
        Ok(Some(Self { context, scope }))
    }

    fn scoped(&self) -> db::Builder {
        table().filter(col("scope").eq(&self.scope))
    }

    pub(crate) async fn drain(
        &self,
        mut messages: Option<Vec<Value>>,
    ) -> laravel::Result<Option<Vec<Value>>> {
        let queue = self.scoped().filter(col("kind").eq("popup"));
        let pending: Vec<Payload> = queue
            .clone()
            .select(["id", "data"])
            .order_by("id")
            .get()
            .await?;
        for row in pending {
            let mut popup: Value = serde_json::from_str(&row.data)?;
            if popup.get("id").is_none() {
                popup["id"] = Value::String(row.id.to_string());
            }
            // Only the visit that claims the popup should display it.
            if queue.clone().filter(col("id").eq(row.id)).delete().await? == 1 {
                messages.get_or_insert_default().push(popup);
            }
        }
        Ok(messages)
    }

    async fn references(&self, unread: bool) -> laravel::Result<HashMap<Uuid, Notification>> {
        let rows: Vec<Payload> = self
            .scoped()
            .filter(col("kind").eq("reference"))
            .when(unread, |query| query.filter(col("read_at").is_null()))
            .select(["id", "data"])
            .get()
            .await?;
        let mut origins: HashMap<Location, Vec<(Uuid, String, Value)>> = HashMap::new();
        for row in rows {
            let stored: StoredSource = serde_json::from_str(&row.data)?;
            origins.entry(stored.location).or_default().push((
                row.id,
                stored.source,
                stored.reference,
            ));
        }
        let mut visible = HashMap::new();
        for (location, references) in origins {
            // Each origin rebinds under its own parents, which may differ from another origin's.
            crate::resources::with_origin_parents(async {
                let Some(binding) = location.bind(self.context).await? else {
                    return Ok(());
                };
                for (id, key, reference) in references {
                    let Some(source) = binding.source(&key) else {
                        continue;
                    };
                    let result = source
                        .resolve_database_notification(&binding.context, &reference)
                        .await;
                    if let Some(notification) = accessible(result)? {
                        visible.insert(id, notification);
                    }
                }
                Ok::<_, laravel::Error>(())
            })
            .await?;
        }
        Ok(visible)
    }

    async fn unread_count(&self) -> laravel::Result<u64> {
        let unread = self
            .scoped()
            .filter(col("kind").eq("notification") & col("read_at").is_null())
            .count()
            .await?;
        Ok(unread + self.references(true).await?.len() as u64)
    }

    pub(crate) async fn props(&self) -> laravel::Result<Value> {
        let token = token(self.context.request().encrypter()?.key(), &self.scope);
        Ok(json!({ "scope": token, "unreadCount": self.unread_count().await? }))
    }

    pub(crate) async fn handle(
        &self,
        method: &str,
        arguments: Map<String, Value>,
    ) -> laravel::Result<Value> {
        let token = arguments
            .get("scope")
            .and_then(Value::as_str)
            .or_abort(404)?;
        if !hmac::verify(
            self.context.request().encrypter()?.key(),
            [self.scope.as_bytes()],
            token,
        ) {
            return Err(laravel::abort(404));
        }
        if method == "getUnreadCount" {
            return Ok(json!({ "unreadCount": self.unread_count().await? }));
        }
        let page = match arguments.get("page") {
            None => 1,
            Some(page) => page
                .as_u64()
                .filter(|page| (1..=1_000_000).contains(page))
                .or_abort(422)?,
        };
        let id = match method {
            "markNotificationAsRead" | "markNotificationAsUnread" | "removeNotification" => Some(
                arguments
                    .get("id")
                    .and_then(Value::as_str)
                    .and_then(|id| id.parse::<Uuid>().ok())
                    .or_abort(422)?,
            ),
            "getNotifications" | "markAllNotificationsAsRead" | "clearNotifications" => None,
            _ => return Err(laravel::abort(404)),
        };
        let references = self.references(false).await?;
        let visible = self.scoped().filter(
            col("kind").eq("notification")
                | col("id").is_in(references.keys().copied().collect::<Vec<_>>()),
        );
        let selected = visible
            .clone()
            .when_some(id, |query, id| query.filter(col("id").eq(id)));
        match method {
            "markNotificationAsRead" | "markAllNotificationsAsRead" => {
                selected
                    .filter(col("read_at").is_null())
                    .update(values! { read_at: Timestamp::now() })
                    .await?;
            }
            "markNotificationAsUnread" => {
                selected
                    .update(values! { read_at: None::<Timestamp> })
                    .await?;
            }
            "removeNotification" | "clearNotifications" => {
                selected.delete().await?;
            }
            _ => (),
        }
        let rows: Vec<Row> = visible
            .clone()
            .order_by(col("created_at").desc())
            .order_by(col("id").desc())
            .offset((page - 1) * 50)
            .limit(51)
            .get()
            .await?;
        let mut items = Vec::new();
        for row in rows.iter().take(50) {
            let content = match references.get(&row.id) {
                Some(notification) => notification.content(self.context).await?,
                None => serde_json::from_str(&row.data)?,
            };
            items.push(json!({ "id": row.id, "read": row.read_at.is_some(), "createdAt": row.created_at, "content": content }));
        }
        let unread = visible.filter(col("read_at").is_null()).count().await?;
        Ok(json!({ "items": items, "hasMore": rows.len() > 50, "unreadCount": unread }))
    }
}
