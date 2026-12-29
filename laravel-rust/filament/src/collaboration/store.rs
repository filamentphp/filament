use std::collections::HashSet;

#[cfg(feature = "agents")]
use laravel::OrAbort;
use laravel::db::{self, Builder, Transaction, col, values};
#[cfg(feature = "agents")]
use serde_json::json;

use super::directory;
use crate::Context;
use crate::panel::auth::digest;

pub(super) const AGENT: &str = "agent";

/// Creates the discussion tables in an application migration.
///
/// # Errors
/// Returns any schema creation error.
pub async fn migrate_discussions(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("filament_discussions", |table| {
            table.char("scope").length(64).primary();
            table.boolean("resolved").default(false);
        })
        .await?;
    transaction
        .schema()
        .create("filament_discussion_messages", |table| {
            table.id();
            table.char("scope").length(64);
            table.text("author");
            table.foreign_id("reply_to").nullable();
            table.text("body");
            table.text("mentions");
            table.string("created_at").length(27);
            table.index(["scope", "id"]);
        })
        .await?;
    transaction
        .schema()
        .create("filament_discussion_followers", |table| {
            table.char("scope").length(64);
            table.char("participant").length(64);
            table.text("identity");
            table.primary(["scope", "participant"]);
        })
        .await?;
    transaction
        .schema()
        .create("filament_discussion_reads", |table| {
            table.foreign_id("message_id");
            table.char("participant").length(64);
            table.primary(["message_id", "participant"]);
        })
        .await
}

/// Adds timeline destinations to existing discussion tables in a subsequent migration.
///
/// # Errors
/// Returns any schema creation or alteration error.
pub async fn migrate_discussion_origins(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("filament_discussion_origins", |table| {
            table.char("id").length(64).primary();
            table.char("directory").length(64).index();
            table.char("scope").length(64);
            table.text("location");
        })
        .await?;
    transaction
        .schema()
        .alter("filament_discussion_messages", |table| {
            table.char("origin").length(64).nullable();
        })
        .await
}

#[derive(db::FromRow)]
pub(super) struct Message {
    pub id: i64,
    pub author: String,
    pub reply_to: Option<i64>,
    pub body: String,
    pub mentions: String,
    pub created_at: String,
}

#[derive(Clone)]
pub(super) struct Store {
    scope: String,
    pub(super) identity: String,
    participant: String,
}

impl Store {
    pub fn new(scope: String, identity: String) -> Self {
        Self {
            scope,
            participant: digest(&identity),
            identity,
        }
    }

    #[expect(
        clippy::disallowed_methods,
        reason = "scope binds the verified panel, tenant and discussion target"
    )]
    fn scoped(&self, table: &'static str) -> Builder {
        db::table(table).filter(col("scope").eq(&self.scope))
    }

    fn messages(&self) -> Builder {
        self.scoped("filament_discussion_messages")
    }

    pub async fn has_message(&self, id: i64) -> laravel::Result<bool> {
        self.messages().filter(col("id").eq(id)).exists().await
    }

    #[cfg(feature = "agents")]
    pub async fn prompt(&self, id: i64) -> laravel::Result<String> {
        let (question, reply) = self
            .messages()
            .filter(col("id").eq(id) & col("author").eq(&self.identity))
            .select(["body", "reply_to"])
            .first::<(String, Option<i64>)>()
            .await?
            .or_abort(404)?;
        let Some(reply) = reply else {
            return Ok(question);
        };
        let parent = self
            .messages()
            .filter(col("id").eq(reply))
            .value::<String>("body")
            .await?
            .or_abort(404)?;
        Ok(json!({"replyTo": parent, "question": question}).to_string())
    }

    pub async fn follower_identities(&self) -> laravel::Result<Vec<String>> {
        self.scoped("filament_discussion_followers")
            .pluck("identity")
            .await
    }

    fn followers(&self) -> Builder {
        self.scoped("filament_discussion_followers")
            .filter(col("participant").eq(&self.participant))
    }

    #[expect(
        clippy::disallowed_methods,
        reason = "read receipts use only message IDs from the scoped query or insert"
    )]
    fn reads(&self) -> Builder {
        db::table("filament_discussion_reads").filter(col("participant").eq(&self.participant))
    }

    pub async fn resolved(&self) -> laravel::Result<bool> {
        Ok(self
            .scoped("filament_discussions")
            .value("resolved")
            .await?
            .unwrap_or(false))
    }

    pub async fn resolve(&self, resolved: bool) -> laravel::Result<()> {
        self.scoped("filament_discussions")
            .upsert(
                values! { scope: &self.scope, resolved: resolved },
                ["scope"],
                ["resolved"],
            )
            .await?;
        Ok(())
    }

    pub async fn following(&self) -> laravel::Result<bool> {
        self.followers().exists().await
    }

    pub async fn follow(
        &self,
        context: &Context,
        source: &str,
        following: bool,
    ) -> laravel::Result<()> {
        if following {
            directory::save_origin(context, source, &self.scope).await?;
            self.followers()
                .insert_or_ignore(values! {
                    scope: &self.scope, participant: &self.participant, identity: &self.identity
                })
                .await?;
        } else {
            self.followers().delete().await?;
        }
        Ok(())
    }

    pub async fn post(
        &self,
        context: &Context,
        source: &str,
        body: &str,
        reply: Option<i64>,
        mentions: &[String],
        agent: bool,
    ) -> laravel::Result<i64> {
        db::transaction_with_attempts(3, async |_| {
            let discussion = self.scoped("filament_discussions");
            discussion.insert_or_ignore(values! { scope: &self.scope }).await?;
            if discussion.lock_for_update().value::<bool>("resolved").await? != Some(false) {
                return Err(laravel::abort(409));
            }
            if let Some(id) = reply && !self.has_message(id).await? {
                return Err(laravel::abort(404));
            }

            let origin = directory::save_origin(context, source, &self.scope).await?;
            let author = if agent { AGENT } else { &self.identity };
            let id = self.messages().insert_get_id(values! {
                scope: &self.scope, origin: origin, author: author, body: body, reply_to: reply,
                mentions: serde_json::to_string(mentions)?, created_at: format!("{:.6}", laravel::now().timestamp())
            }, "id").await?;
            if !agent {
                self.reads().insert(values! { message_id: id, participant: &self.participant }).await?;
            }
            Ok(id)
        }).await
    }

    pub async fn mark_read(&self, ids: Vec<i64>) -> laravel::Result<()> {
        let ids = self
            .messages()
            .filter(col("id").is_in(ids))
            .pluck::<i64>("id")
            .await?;
        if !ids.is_empty() {
            let rows = ids
                .into_iter()
                .map(|id| values! { message_id: id, participant: &self.participant })
                .collect::<Vec<_>>();
            self.reads().insert_or_ignore(rows).await?;
        }
        Ok(())
    }

    pub async fn page(
        &self,
        cursor: Option<i64>,
        focus: Option<i64>,
    ) -> laravel::Result<(Vec<Message>, HashSet<i64>)> {
        let mut messages = self.messages();
        if let Some(id) = focus
            && self.has_message(id).await?
        {
            messages = messages.filter(col("id").le(id));
        } else if let Some(id) = cursor {
            messages = messages.filter(col("id").lt(id));
        }
        let messages = messages
            .order_by(col("id").desc())
            .limit(26)
            .get::<Message>()
            .await?;
        let ids = messages.iter().map(|message| message.id);
        let reads = self
            .reads()
            .filter(col("message_id").is_in(ids))
            .pluck::<i64>("message_id")
            .await?;
        Ok((messages, reads.into_iter().collect()))
    }
}
