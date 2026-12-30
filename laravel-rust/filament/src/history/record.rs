use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Ability, Access, Authenticatable};
use laravel::container;
use laravel::crypt::Encrypter;
use laravel::db::{self, Connection, col};
use laravel::model::Model;
use laravel::str::Ulid;
use laravel_core::crypt::hmac;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::recovery::{Confirmation, RecordAction, Recovery, Review, Target};
use super::{Actor, History, identity};
use crate::Context;
use crate::actions::UiHandler;
use crate::forms::BoxFuture;
use crate::models;
use crate::panel::tenancy::Verified;
use crate::props::Prop;
use crate::realtime::{self, Realtime, Subscription};
use crate::schemas::{Method, TimelineEntry, TimelinePage, TimelineSource};
use crate::tables::Caller;

type Resolve<A> = for<'a> fn(&'a Context) -> BoxFuture<'a, Option<(Caller<'a, A>, Option<Actor>)>>;
type Authorize<M, A> = Arc<dyn for<'a> Fn(&'a A, &'a M) -> BoxFuture<'a, Access> + Send + Sync>;

impl History {
    /// Shows the subject's history through a registered resource using the signed-in user.
    #[must_use]
    pub fn record<M: Model, A: Authenticatable>(slug: impl Into<String>) -> RecordHistory<M, A> {
        RecordHistory {
            slug: slug.into(),
            access: |context| {
                Box::pin(async move {
                    Ok(context.request().user::<A>().await?.map(|user| {
                        let actor = Actor::try_user(&user);
                        (Caller::Owned(user), actor)
                    }))
                })
            },
            authorize: None,
            recovery: None,
            realtime: None,
        }
    }

    /// Uses the resource's access object supplied by request middleware.
    #[must_use]
    pub fn record_from_extension<M: Model, A: Send + Sync + 'static>(
        slug: impl Into<String>,
    ) -> RecordHistory<M, A> {
        RecordHistory {
            slug: slug.into(),
            access: |context| {
                Box::pin(async move {
                    Ok(context.request().extension::<A>().map(|access| {
                        (
                            Caller::Borrowed(access),
                            Actor::signed_in(context.request()),
                        )
                    }))
                })
            },
            authorize: None,
            recovery: None,
            realtime: None,
        }
    }
}

/// A timeline source scoped to the resource and the current subject, read-only by default.
pub struct RecordHistory<M: Model, A> {
    slug: String,
    access: Resolve<A>,
    authorize: Option<Authorize<M, A>>,
    recovery: Option<Arc<Recovery<M, A>>>,
    realtime: Option<Prop<bool>>,
}

struct Ledger<'a, M: Model, A> {
    connection: Connection,
    subject: String,
    scope: String,
    fields: Vec<&'static str>,
    redacted: Vec<&'static str>,
    /// The record's own channel, while the timeline may update live.
    channel: Option<String>,
    review: Option<Review<'a, M, A>>,
}

impl<M: Model + Serialize, A: Send + Sync + 'static> RecordHistory<M, A> {
    /// Lets a signed-in user review and restore previous values through a registered record
    /// action. The handler must authorize, validate and save the edit in this transaction.
    ///
    /// # Panics
    /// Panics unless the action has a fixed schema with one direct field per attribute.
    #[must_use]
    pub fn recovery_action<F, I, R>(mut self, action: &RecordAction<F, A, M, I, R>) -> Self
    where
        I: DeserializeOwned + Send + 'static,
        R: Send + 'static,
        F: for<'a> UiHandler<'a, A, (M,), (I,), I, R> + Send + Sync + 'static,
    {
        self.recovery = Some(Arc::new(Recovery::new(action)));
        self
    }

    /// Restores read-only history and removes the recovery methods.
    #[must_use]
    pub fn without_recovery_action(mut self) -> Self {
        self.recovery = None;
        self
    }

    /// Refreshes the timeline after each committed change to the record or its history. Only
    /// models that [`Realtime::observe`] observes send signals.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn realtime(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "real-time history does not support form expressions"
        );
        self.realtime = (condition.value() != Some(&false)).then_some(condition);
        self
    }

    /// Adds a history policy to the resource and record checks.
    #[must_use]
    pub fn authorize_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.authorize = Some(Arc::new(move |access, record| {
            Box::pin(authorize.check(Some(access), record))
        }));
        self
    }

    /// Returns the additional history policy's decision.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn authorization_response(&self, access: &A, record: &M) -> laravel::Result<Access> {
        match &self.authorize {
            Some(authorize) => authorize(access, record).await,
            None => Ok(Access::allow()),
        }
    }

    async fn load<'a>(
        &'a self,
        context: &'a Context,
        lock: bool,
    ) -> laravel::Result<Option<Ledger<'a, M, A>>> {
        let resource = context.panel.resource::<M, A>(&self.slug)?;
        let Some(subject) = context
            .subject_instance()
            .and_then(|instance| instance.downcast::<M>().ok())
        else {
            return Ok(None);
        };
        let Some((access, actor)) = (self.access)(context).await? else {
            return Ok(None);
        };
        if !resource.can_view_any(&access).await? {
            return Ok(None);
        }

        let key = M::META.key.get(&subject);
        let mut query = resource.scoped(&access, Some(key))?.use_write_connection();
        if lock {
            query = query.lock_for_update();
        }
        let Some(record) = query.find(key.clone()).await? else {
            return Ok(None);
        };
        let connection = models::connection(&record)?;
        if models::connection(&*subject)?.name() != connection.name()
            || M::META.key.get(&record) != key
            || !resource.can_view(&access, &record).await?
            || !self
                .authorization_response(&access, &record)
                .await?
                .allowed()
        {
            return Ok(None);
        }
        let history = container::resolve::<History>().await?;
        let Some(tracking) = history.tracking::<M>() else {
            return Ok(None);
        };
        let readable = resource.history_attributes(&access, &record).await?;
        let mut fields = tracking.get_fields();
        fields.retain(|name| readable.contains_key(name));
        fields.sort_unstable();
        let mut redacted = tracking.fields_without_values().to_vec();
        redacted.sort_unstable();
        let subject = identity(&connection, &record)?;
        let binding = serde_json::to_vec(&(
            "history",
            &context.panel.id,
            &self.slug,
            self.recovery
                .as_ref()
                .map(|recovery| recovery.action.name()),
            &subject,
            Verified::current().map(|tenant| tenant.key),
            context.viewer_key().await?,
            &actor,
            &fields,
            &redacted,
        ))?;
        let encrypter = Encrypter::from_config(&laravel::config().app)?;
        let scope = hmac::sign(encrypter.key(), [binding]);
        let channel = self
            .realtime
            .is_some()
            .then(|| realtime::record_channel(&record))
            .transpose()?;
        let review = match (&self.recovery, actor) {
            (Some(recovery), Some(actor)) if tracking.should_track(&record) => {
                let retained = fields
                    .iter()
                    .copied()
                    .filter(|name| !redacted.contains(name));
                recovery
                    .review(resource, access, actor, record, &readable, retained)
                    .await?
            }
            _ => None,
        };
        Ok(Some(Ledger {
            connection,
            subject,
            scope,
            fields,
            redacted,
            channel,
            review,
        }))
    }

    async fn subscription(
        &self,
        context: &Context,
        ledger: &Ledger<'_, M, A>,
    ) -> laravel::Result<Option<Subscription>> {
        let (Some(condition), Some(channel)) = (&self.realtime, &ledger.channel) else {
            return Ok(None);
        };
        if !condition.resolve(context).await? {
            return Ok(None);
        }
        let realtime = container::resolve::<Realtime>().await?;
        if !realtime.is_observing::<M>() {
            return Err(laravel::Error::msg(
                "real-time history requires `Realtime::observe()` for its model",
            ));
        }
        realtime
            .bind(context, channel, ("history", &self.slug, &ledger.scope))
            .await
            .map(Some)
    }

    async fn compare(
        &self,
        context: &Context,
        target: Target,
        confirmation: Option<Confirmation>,
    ) -> laravel::Result<laravel::Result<Value>> {
        let ledger = self
            .load(context, confirmation.is_some())
            .await?
            .or_abort(404)?;
        if ledger.scope != target.scope {
            return Err(laravel::abort(404));
        }
        let page = ledger.entries(None, Some(&target.id.to_string())).await?;
        let entry = page.entries.first().or_abort(404)?;
        ledger
            .review
            .or_abort(404)?
            .compare(entry, &target, confirmation)
            .await
    }
}

impl<M: Model, A> fmt::Debug for RecordHistory<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RecordHistory")
            .field("slug", &self.slug)
            .finish_non_exhaustive()
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> TimelineSource for RecordHistory<M, A> {
    fn key(&self) -> &'static str {
        "history"
    }

    fn kind(&self) -> &'static str {
        "history"
    }

    fn page<'a>(
        &'a self,
        context: &'a Context,
        cursor: Option<&'a str>,
        focus: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async move {
            let Some(ledger) = self.load(context, false).await? else {
                return Ok(None);
            };
            let approvals = ledger
                .review
                .as_ref()
                .map(Review::approvals)
                .transpose()?
                .flatten();
            // Each stream advances independently. An empty cursor marks an exhausted stream.
            let (history_cursor, approval_cursor) = match (cursor, focus) {
                (Some(cursor), None) if approvals.is_some() => {
                    let (history, approvals) = cursor.split_once('~').unwrap_or((cursor, ""));
                    (Some(history), Some(approvals))
                }
                _ => (cursor, None),
            };
            let mut page = ledger.entries(history_cursor, focus).await?;
            if let Some(review) = &ledger.review {
                for entry in &mut page.entries {
                    if review.can_recover(entry).await? {
                        entry
                            .data
                            .insert("canRecover".to_owned(), Value::Bool(true));
                    }
                }
            }
            if let Some(approvals) = approvals {
                let requests = if approval_cursor == Some("") {
                    TimelinePage::default()
                } else {
                    approvals.page(approval_cursor, focus).await?
                };
                page.entries.extend(requests.entries);
                page.entries
                    .sort_by(|left, right| right.occurred_at.cmp(&left.occurred_at));
                if page.next_cursor.is_some() || requests.next_cursor.is_some() {
                    page.next_cursor = Some(format!(
                        "{}~{}",
                        page.next_cursor.unwrap_or_default(),
                        requests.next_cursor.unwrap_or_default()
                    ));
                }
            }
            if let Some(subscription) = self.subscription(context, &ledger).await? {
                page.props
                    .insert("realtime".to_owned(), serde_json::to_value(subscription)?);
            }
            Ok(Some(page))
        })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        let mut methods = BTreeMap::new();
        if self.realtime.is_none() && self.recovery.is_none() {
            return methods;
        }
        let source = Arc::new(Self {
            slug: self.slug.clone(),
            access: self.access,
            authorize: self.authorize.clone(),
            recovery: self.recovery.clone(),
            realtime: self.realtime.clone(),
        });
        if self.realtime.is_some() {
            let join = Arc::clone(&source);
            let join = Method::new(move |context: Context, arguments: Map<String, Value>| {
                let source = Arc::clone(&join);
                async move {
                    let ledger = source.load(&context, false).await?.or_abort(404)?;
                    let subscription = source
                        .subscription(&context, &ledger)
                        .await?
                        .or_abort(404)?;
                    if arguments.get("scope").and_then(Value::as_str) != Some(&subscription.scope) {
                        return Err(laravel::abort(404));
                    }
                    subscription.authorize(arguments.get("socketId"))
                }
            });
            methods.insert("authorizeRealtime".to_owned(), join);
        }
        if self.recovery.is_none() {
            return methods;
        }
        let preview = Arc::clone(&source);
        let preview = Method::new(move |context, target: Target| {
            let source = Arc::clone(&preview);
            async move { source.compare(&context, target, None).await? }
        });
        let decide = Arc::clone(&source);
        let decide = Method::write(move |context: Context, arguments: Map<String, Value>| {
            let source = Arc::clone(&decide);
            async move {
                let subject = context.subject::<M>()?.or_abort(404)?;
                models::connection(&*subject)?
                    .transaction(async |_| {
                        let ledger = source.load(&context, true).await?.or_abort(404)?;
                        if arguments.get("scope").and_then(Value::as_str) != Some(&ledger.scope) {
                            return Err(laravel::abort(404));
                        }
                        ledger
                            .review
                            .or_abort(404)?
                            .approvals()?
                            .or_abort(404)?
                            .decide(&arguments)
                            .await
                    })
                    .await
            }
        });
        let recover = Method::write(move |context, confirmation: Confirmation| {
            let source = Arc::clone(&source);
            async move {
                let subject = context.subject::<M>()?.or_abort(404)?;
                models::connection(&*subject)?
                    .transaction(async |_| {
                        source
                            .compare(&context, confirmation.target.clone(), Some(confirmation))
                            .await
                    })
                    .await?
            }
        });
        methods.extend([
            ("previewRecovery".to_owned(), preview),
            ("recover".to_owned(), recover),
            ("decide".to_owned(), decide),
        ]);
        methods
    }
}

#[derive(db::FromRow)]
struct Row {
    id: Ulid,
    occurred_at: String,
    payload: String,
}

impl<M: Model, A> Ledger<'_, M, A> {
    async fn entries(
        &self,
        cursor: Option<&str>,
        focus: Option<&str>,
    ) -> laravel::Result<TimelinePage> {
        let mut page = TimelinePage::default();
        page.props.insert("scope".to_owned(), json!(self.scope));
        if self.fields.is_empty() {
            return Ok(page);
        }
        // The subject hash restricts ledger rows to the freshly authorized model on this connection.
        let mut query = self
            .connection
            .table("filament_history")
            .use_write_connection()
            .filter(col("subject").eq(&self.subject))
            .order_by(col("occurred_at").desc())
            .order_by(col("id").asc())
            .limit(100);
        let mut boundary = None;
        if let Some(input) = focus {
            let Ok(id) = input.parse::<Ulid>() else {
                return Ok(page);
            };
            query = query.filter(col("id").eq(id));
        } else if let Some(input) = cursor {
            let Some((time, id)) = input.split_once('|') else {
                return Ok(page);
            };
            let (Ok(timestamp), Ok(id)) = (time.parse::<jiff::Timestamp>(), id.parse::<Ulid>())
            else {
                return Ok(page);
            };
            if time != format!("{timestamp:.6}") {
                return Ok(page);
            }
            boundary = Some((time.to_owned(), id));
        }

        loop {
            let batch = match boundary {
                Some((time, id)) => query.clone().filter(
                    col("occurred_at").lt(time.clone())
                        | (col("occurred_at").eq(time) & col("id").gt(id)),
                ),
                None => query.clone(),
            };
            let rows = batch.get::<Row>().await?;
            let next = rows
                .last()
                .filter(|_| rows.len() == 100)
                .map(|row| (row.occurred_at.clone(), row.id));
            for row in rows {
                let mut data: Map<String, Value> = serde_json::from_str(&row.payload)?;
                let fields = data
                    .get_mut("fields")
                    .and_then(Value::as_array_mut)
                    .ok_or_else(|| laravel::Error::msg("invalid history fields"))?;
                fields.retain_mut(|field| {
                    let Some(name) = field["name"]
                        .as_str()
                        .filter(|name| self.fields.contains(name))
                    else {
                        return false;
                    };
                    if self.redacted.contains(&name) {
                        *field = json!({"name": name});
                    }
                    true
                });
                if fields.is_empty() {
                    continue;
                }
                if page.entries.len() == 50 {
                    page.next_cursor = page
                        .entries
                        .last()
                        .map(|entry| format!("{}|{}", entry.occurred_at, entry.id));
                    return Ok(page);
                }
                page.entries.push(TimelineEntry {
                    id: row.id.to_string(),
                    occurred_at: row.occurred_at,
                    data,
                });
            }
            if next.is_none() {
                return Ok(page);
            }
            boundary = next;
        }
    }
}
