#[cfg(test)]
mod tests;

use std::any::TypeId;
use std::collections::HashMap;
use std::collections::hash_map::Entry;
use std::fmt;
use std::slice;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::{self, col, values};
use laravel::http::{IntoResponse, Json, Request, Response};
use laravel::model::Model;
use laravel::str::{Uuid, uuid7};
use laravel::time::Timestamp;
use laravel_core::crypt::hmac;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use crate::forms::CallbackFuture;
use crate::notifications::Notification;
use crate::panel::origin::{self, Origin};
use crate::panel::tenancy::Verified;
use crate::panel::{MethodRequest, PanelIds, PanelTypes, Settings, auth};
use crate::schemas::Inner;
use crate::{Context, Page};

pub(crate) const COMPONENT: &str = "filament:databaseNotifications";

/// The current panel context, a panel ID, or a `(panel_id, &tenant)` pair.
#[derive(Debug)]
pub struct Destination {
    panel: String,
    tenant: Option<(TypeId, String)>,
}

impl Destination {
    fn scope(&self, recipient: &Value) -> laravel::Result<String> {
        Ok(auth::digest(serde_json::to_vec(&(
            &self.panel,
            self.tenant.as_ref().map(|(_, key)| key),
            recipient,
        ))?))
    }

    async fn store<User: Authenticatable>(
        &self,
        users: &[User],
        kind: &str,
        data: impl Serialize,
    ) -> laravel::Result<()> {
        let panels = laravel::container::resolve::<PanelIds>().await?;
        let types = PanelTypes {
            user: TypeId::of::<User>(),
            tenant: self.tenant.as_ref().map(|(model, _)| *model),
        };
        if panels.0.lock().expect("panel IDs lock").get(&self.panel) != Some(&types) {
            return Err(laravel::Error::msg(
                "specify a registered panel and its matching user and tenant types for notifications",
            ));
        }
        let data = serde_json::to_string(&data)?;
        for batch in users.chunks(100) {
            let mut rows = Vec::with_capacity(batch.len());
            for user in batch {
                let scope = self.scope(&serde_json::to_value(user.auth_id())?)?;
                rows.push(values! {
                    id: uuid7(),
                    scope: scope,
                    kind: kind,
                    data: &data,
                    created_at: Timestamp::now(),
                });
            }
            table().insert(rows).await?;
        }
        Ok(())
    }
}

impl From<&Context> for Destination {
    fn from(context: &Context) -> Self {
        Self {
            panel: context.panel.id.clone(),
            tenant: context
                .request()
                .extension::<Verified>()
                .map(|tenant| (tenant.model.as_ref().type_id(), tenant.key.clone())),
        }
    }
}

impl From<&str> for Destination {
    fn from(panel: &str) -> Self {
        Self {
            panel: panel.to_owned(),
            tenant: None,
        }
    }
}

impl<T: Model> From<(&str, &T)> for Destination {
    fn from((panel, tenant): (&str, &T)) -> Self {
        Self {
            panel: panel.to_owned(),
            tenant: Some((TypeId::of::<T>(), T::META.key.get(tenant).to_string())),
        }
    }
}

/// A user or a collection of users receiving the same notification.
pub trait Recipients<User: Authenticatable> {
    /// The individual recipients, in delivery order.
    fn recipients(&self) -> &[User];
}

impl<User: Authenticatable> Recipients<User> for User {
    fn recipients(&self) -> &[User] {
        slice::from_ref(self)
    }
}

impl<User: Authenticatable> Recipients<User> for [User] {
    fn recipients(&self) -> &[User] {
        self
    }
}

impl<User: Authenticatable> Recipients<User> for Vec<User> {
    fn recipients(&self) -> &[User] {
        self
    }
}

impl<User: Authenticatable, const N: usize> Recipients<User> for [User; N] {
    fn recipients(&self) -> &[User] {
        self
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
            .store(users.recipients(), "notification", self)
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
            .store(slice::from_ref(user), "popup", self.popup()?)
            .await
    }
}

#[expect(
    clippy::disallowed_methods,
    reason = "notification rows use an explicit panel, tenant and typed recipient scope, not a model relationship"
)]
fn table() -> db::Builder {
    db::table("filament_notifications")
}

#[derive(Clone)]
struct Recipient(Value);

pub(crate) fn identify(
    request: &mut Request,
    user: &impl Authenticatable,
    panel: &Settings,
) -> laravel::Result<()> {
    if panel.database_notifications.is_some() {
        request
            .extensions_mut()
            .insert(Recipient(serde_json::to_value(user.auth_id())?));
    }
    Ok(())
}

#[derive(Serialize, Deserialize)]
struct StoredSource {
    #[serde(flatten)]
    location: Location,
    source: String,
    reference: Value,
}

#[cfg_attr(
    not(test),
    expect(
        dead_code,
        reason = "internal entry point for components that store references"
    )
)]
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
    let request = context.request();
    let data = StoredSource {
        location: Location {
            page: request.extension::<Origin>().or_abort(404)?.slug.clone(),
            record: request.route("record").map(str::to_owned),
            component: component_key.to_owned(),
        },
        source: source_key.to_owned(),
        reference,
    };
    Destination::from(context)
        .store(slice::from_ref(user), "reference", data)
        .await
}

type Resolve = dyn Fn(Context, String, Value) -> CallbackFuture<Option<Notification>> + Send + Sync;

#[derive(Clone)]
pub(crate) struct Resolver(pub(crate) Arc<Resolve>);

impl fmt::Debug for Resolver {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Resolver").finish_non_exhaustive()
    }
}

#[derive(Serialize, Deserialize, PartialEq, Eq, Hash)]
struct Location {
    page: String,
    record: Option<String>,
    component: String,
}

impl Location {
    async fn bind(&self, context: &Context) -> laravel::Result<Option<(Context, Resolver)>> {
        let page = context
            .panel
            .pages
            .iter()
            .find(|page| page.slug() == self.page)
            .or_abort(404)?;
        let context = origin::rebind(context, page, self.record.as_deref()).await?;
        let tree = page.tree(&context).await?;
        let index = Page::target(&tree, &self.component, None).or_abort(404)?;
        if !tree.usable(index, &context, context.state(), false).await? {
            return Ok(None);
        }
        let entry = &tree.entries[index];
        let at = tree.at(&context, index);
        let (component, at) = if let Some(form) = entry.form() {
            let (bound, state, children) = form
                .resolve_request(&at, entry.key.as_deref().or_abort(404)?, &Map::new())
                .await?;
            let child = children.index_of(&self.component).or_abort(404)?;
            if !children.usable(child, &bound, &state, false).await? {
                return Ok(None);
            }
            (
                children.entries[child].component.clone(),
                children.at(&bound.sharing(&state), child),
            )
        } else {
            (entry.component.clone(), at)
        };
        let Some(Inner::Node(node)) = component.as_ref().map(|component| &*component.0) else {
            return Ok(None);
        };
        Ok(node
            .database_notification
            .clone()
            .map(|resolver| (at, resolver)))
    }
}

fn accessible<T>(result: laravel::Result<Option<T>>) -> laravel::Result<Option<T>> {
    match result {
        // A source may require query input that isn't part of the stored reference.
        Err(error) if matches!(error.status().as_u16(), 400 | 401 | 403 | 404 | 422) => Ok(None),
        result => result,
    }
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
        let mut visible = HashMap::new();
        let mut bindings = HashMap::new();
        for row in rows {
            let stored: StoredSource = serde_json::from_str(&row.data)?;
            let binding = match bindings.entry(stored.location) {
                Entry::Occupied(entry) => entry.into_mut(),
                Entry::Vacant(entry) => {
                    let binding = accessible(entry.key().bind(self.context).await)?;
                    entry.insert(binding)
                }
            };
            let Some((context, resolver)) = binding else {
                continue;
            };
            let result = (resolver.0)(context.clone(), stored.source, stored.reference).await;
            if let Some(notification) = accessible(result)? {
                visible.insert(row.id, notification);
            }
        }
        Ok(visible)
    }

    pub(crate) async fn props(&self) -> laravel::Result<Value> {
        let unread = self
            .scoped()
            .filter(col("kind").eq("notification") & col("read_at").is_null())
            .count()
            .await?;
        let count = unread + self.references(true).await?.len() as u64;
        let token = hmac::sign(
            self.context.request().encrypter()?.key(),
            [self.scope.as_bytes()],
        );
        Ok(json!({ "scope": token, "unreadCount": count }))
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
                Some(notification) => serde_json::to_value(notification)?,
                None => serde_json::from_str(&row.data)?,
            };
            items.push(json!({ "id": row.id, "read": row.read_at.is_some(), "createdAt": row.created_at, "content": content }));
        }
        let unread = visible.filter(col("read_at").is_null()).count().await?;
        Ok(json!({ "items": items, "hasMore": rows.len() > 50, "unreadCount": unread }))
    }
}
