use laravel::db::{self, Builder, Connection, Transaction, col, values};
use laravel::model::Model;
use serde_json::{Map, Value};

use crate::Context;
use crate::collaboration::audience::record_identity;
use crate::panel::auth::digest;
use crate::panel::tenancy::Verified;

/// Creates the proposal table in an application migration.
///
/// # Errors
/// Returns any schema creation error.
pub async fn migrate_proposals(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("filament_proposals", |table| {
            table.id();
            table.char("scope").length(64);
            table.string("action");
            table.text("proposer");
            table.text("original");
            table.text("changes");
            table.string("status").default("open");
            table.text("decided_by").nullable();
            table.string("decided_at").length(27).nullable();
            table.string("created_at").length(27);
            table.index(["scope", "id"]);
        })
        .await
}

#[derive(db::FromRow)]
pub(super) struct Row {
    pub id: i64,
    pub action: String,
    pub proposer: String,
    pub original: String,
    pub changes: String,
    pub status: String,
    pub decided_by: Option<String>,
    pub created_at: String,
}

impl Row {
    pub fn original(&self) -> laravel::Result<Map<String, Value>> {
        Ok(serde_json::from_str(&self.original)?)
    }

    pub fn changes(&self) -> laravel::Result<Map<String, Value>> {
        Ok(serde_json::from_str(&self.changes)?)
    }

    pub fn is_open(&self) -> bool {
        self.status == "open"
    }
}

pub(super) struct Store {
    pub scope: String,
    connection: Connection,
}

impl Store {
    pub fn for_record<M: Model>(
        context: &Context,
        slug: &str,
        record: &M,
    ) -> laravel::Result<Option<Self>> {
        let Some((connection, _)) = crate::realtime::model_binding(record)? else {
            return Ok(None);
        };
        let Some(identity) = record_identity(&connection, record)? else {
            return Ok(None);
        };
        let tenant = context.request().extension::<Verified>();
        if context.panel.has_tenancy() && tenant.is_none() {
            return Ok(None);
        }
        // Each resource authorizes its own proposals, even for the same record. They're stored
        // beside the record, so applying commits them together.
        let scope = digest(serde_json::to_vec(&(
            &context.panel.id,
            tenant.map(|tenant| &tenant.identity),
            slug,
            identity,
        ))?);
        Ok(Some(Self { scope, connection }))
    }

    /// The scope includes the verified panel, tenant, resource and record.
    fn proposals(&self) -> Builder {
        self.connection
            .table("filament_proposals")
            .filter(col("scope").eq(&self.scope))
    }

    pub async fn create(
        &self,
        action: &str,
        proposer: &str,
        original: &Map<String, Value>,
        changes: &Map<String, Value>,
    ) -> laravel::Result<i64> {
        self.proposals()
            .insert_get_id(
                values! {
                    scope: &self.scope, action: action, proposer: proposer,
                    original: serde_json::to_string(original)?, changes: serde_json::to_string(changes)?,
                    status: "open", created_at: now()
                },
                "id",
            )
            .await
    }

    pub async fn find(&self, id: Option<&Value>) -> laravel::Result<Option<Row>> {
        let Some(id) = id
            .and_then(Value::as_str)
            .and_then(|id| id.parse::<i64>().ok())
        else {
            return Ok(None);
        };
        self.proposals().filter(col("id").eq(id)).first().await
    }

    pub async fn page(
        &self,
        cursor: Option<&str>,
        focus: Option<&str>,
        limit: u64,
    ) -> laravel::Result<Vec<Row>> {
        let mut query = self.proposals().order_by(col("id").desc());
        // A focused proposal loads with everything newer, so it appears in place.
        if let Some(id) = focus.and_then(|id| id.parse::<i64>().ok())
            && self.proposals().filter(col("id").eq(id)).exists().await?
        {
            query = query.filter(col("id").ge(id));
        } else {
            query = query.limit(limit);
            if let Some(id) = cursor.and_then(|id| id.parse::<i64>().ok()) {
                query = query.filter(col("id").lt(id));
            }
        }
        query.get().await
    }

    /// Closes an open proposal once, so concurrent reviewers can't both decide it.
    pub async fn decide(&self, id: i64, status: &str, reviewer: &str) -> laravel::Result<bool> {
        let updated = self
            .proposals()
            .filter(col("id").eq(id) & col("status").eq("open"))
            .update(values! { status: status, decided_by: reviewer, decided_at: now() })
            .await?;
        Ok(updated == 1)
    }
}

fn now() -> String {
    format!("{:.6}", laravel::now().timestamp())
}
