use std::fmt;

use laravel::auth::{Ability, Access, Authenticatable};
use laravel::container;
use laravel::crypt::Encrypter;
use laravel::db::{self, Connection, col};
use laravel::model::Model;
use laravel::str::Ulid;
use laravel_core::crypt::hmac;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{History, identity};
use crate::Context;
use crate::forms::BoxFuture;
use crate::models;
use crate::panel::tenancy::Verified;
use crate::schemas::{TimelineEntry, TimelinePage, TimelineSource};
use crate::tables::Caller;

type Resolve<A> = for<'a> fn(&'a Context) -> BoxFuture<'a, Option<Caller<'a, A>>>;
type Authorize<M, A> = Box<dyn for<'a> Fn(&'a A, &'a M) -> BoxFuture<'a, Access> + Send + Sync>;

impl History {
    /// Shows the subject's history through a registered resource using the signed-in user.
    #[must_use]
    pub fn record<M: Model, A: Authenticatable>(slug: impl Into<String>) -> RecordHistory<M, A> {
        RecordHistory {
            slug: slug.into(),
            access: |context| {
                Box::pin(async move { Ok(context.request().user::<A>().await?.map(Caller::Owned)) })
            },
            authorize: None,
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
                Box::pin(
                    async move { Ok(context.request().extension::<A>().map(Caller::Borrowed)) },
                )
            },
            authorize: None,
        }
    }
}

/// A read-only timeline source scoped to the resource and the current subject.
pub struct RecordHistory<M, A> {
    slug: String,
    access: Resolve<A>,
    authorize: Option<Authorize<M, A>>,
}

impl<M: Model + Serialize, A: Send + Sync + 'static> RecordHistory<M, A> {
    /// Adds a history policy to the resource and record checks.
    #[must_use]
    pub fn authorize_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.authorize = Some(Box::new(move |access, record| {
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

    async fn load(
        &self,
        context: &Context,
        cursor: Option<&str>,
        focus: Option<&str>,
    ) -> laravel::Result<Option<TimelinePage>> {
        let resource = context.panel.resource::<M, A>(&self.slug)?;
        let Some(subject) = context
            .subject_instance()
            .and_then(|instance| instance.downcast::<M>().ok())
        else {
            return Ok(None);
        };
        let Some(access) = (self.access)(context).await? else {
            return Ok(None);
        };
        if !resource.can_view_any(&access).await? {
            return Ok(None);
        }

        let key = M::META.key.get(&subject);
        let Some(record) = resource
            .scoped(&access, Some(key))?
            .use_write_connection()
            .find(key.clone())
            .await?
        else {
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
        let readable = resource.readable_names(&access, &record)?;
        let mut fields = tracking.get_fields();
        fields.retain(|name| readable.iter().any(|field| field == name));
        let redacted = tracking.fields_without_values();
        let subject = identity(&connection, &record)?;
        let binding = serde_json::to_vec(&(
            "history",
            &context.panel.id,
            &self.slug,
            &subject,
            Verified::current().map(|tenant| tenant.key),
            context.viewer_key().await?,
            &fields,
            redacted,
        ))?;
        let encrypter = Encrypter::from_config(&laravel::config().app)?;
        let scope = hmac::sign(encrypter.key(), [binding]);
        let mut page = TimelinePage::default();
        page.props.insert("scope".to_owned(), json!(scope));
        if !fields.is_empty() {
            entries(
                &mut page,
                &connection,
                subject,
                &fields,
                redacted,
                cursor,
                focus,
            )
            .await?;
        }
        Ok(Some(page))
    }
}

impl<M, A> fmt::Debug for RecordHistory<M, A> {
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
        Box::pin(self.load(context, cursor, focus))
    }
}

#[derive(db::FromRow)]
struct Row {
    id: Ulid,
    occurred_at: String,
    payload: String,
}

async fn entries(
    page: &mut TimelinePage,
    connection: &Connection,
    subject: String,
    readable: &[&str],
    redacted: &[&str],
    cursor: Option<&str>,
    focus: Option<&str>,
) -> laravel::Result<()> {
    // The subject hash restricts ledger rows to the freshly authorized model on this connection.
    let mut query = connection
        .table("filament_history")
        .use_write_connection()
        .filter(col("subject").eq(subject))
        .order_by(col("occurred_at").desc())
        .order_by(col("id").asc())
        .limit(100);
    let mut boundary = None;
    if let Some(input) = focus {
        let Ok(id) = input.parse::<Ulid>() else {
            return Ok(());
        };
        query = query.filter(col("id").eq(id));
    } else if let Some(input) = cursor {
        let Some((time, id)) = input.split_once('|') else {
            return Ok(());
        };
        let (Ok(timestamp), Ok(id)) = (time.parse::<jiff::Timestamp>(), id.parse::<Ulid>()) else {
            return Ok(());
        };
        if time != format!("{timestamp:.6}") {
            return Ok(());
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
                    .filter(|name| readable.contains(name))
                else {
                    return false;
                };
                if redacted.contains(&name) {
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
                return Ok(());
            }
            page.entries.push(TimelineEntry {
                id: row.id.to_string(),
                occurred_at: row.occurred_at,
                data,
            });
        }
        if next.is_none() {
            return Ok(());
        }
        boundary = next;
    }
}
