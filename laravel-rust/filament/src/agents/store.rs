use jiff::Timestamp;
use laravel::OrAbort;
use laravel::db::{self, Builder, Transaction, col, values};
use laravel::str::Uuid;
use laravel::stream::BoxStream;
use serde::Deserialize;
use serde_json::json;

use super::conversations::Thread;
use super::task::Task;

const TABLE: &str = "filament_agent_conversations";

/// Creates Filament's conversation directory alongside the Laravel AI SDK tables.
///
/// # Errors
/// Returns any schema creation error.
pub async fn migrate_agent_conversations(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create(TABLE, |table| {
            table.uuid("id").primary();
            table.char("directory").length(64);
            table.char("owner").length(64);
            table.json("readers");
            table.long_text("context");
            table.integer("revision");
            table.timestamp("updated_at");
            table.index(["directory", "owner", "updated_at"]);
        })
        .await
}

#[derive(db::FromRow)]
pub(super) struct Row {
    pub id: Uuid,
    pub context: String,
    pub revision: i32,
    pub updated_at: Timestamp,
}

#[derive(Deserialize)]
#[serde(untagged)]
pub(super) enum Conversation {
    Task { task: Box<Task> },
    Thread(Thread),
}

impl Row {
    pub fn parse(&self) -> laravel::Result<Conversation> {
        let conversation = serde_json::from_str(&self.context)?;
        if let Conversation::Task { task } = &conversation
            && (task.id != self.id || task.revision != self.revision)
        {
            return Err(laravel::abort(409));
        }
        Ok(conversation)
    }

    pub fn task(&self) -> laravel::Result<Box<Task>> {
        match self.parse()? {
            Conversation::Task { task } => Ok(task),
            Conversation::Thread(_) => Err(laravel::abort(404)),
        }
    }
}

#[derive(Clone)]
pub(super) struct Store {
    pub directory: String,
    pub viewer: String,
}

impl Store {
    #[expect(
        clippy::disallowed_methods,
        reason = "bound to this authenticated user, panel and verified tenant"
    )]
    fn query(&self, include_shared: bool) -> Builder {
        let mut allowed = col("owner").eq(&self.viewer);
        if include_shared {
            allowed |= col("readers").json_contains(&self.viewer);
        }
        db::table(TABLE)
            .filter(col("directory").eq(&self.directory))
            .filter(allowed)
    }

    pub fn list(&self, size: u64) -> BoxStream<'static, laravel::Result<Vec<Row>>> {
        self.query(true)
            .order_by(col("updated_at").desc())
            .order_by(col("id").desc())
            .chunk(size)
    }

    pub async fn find(&self, id: Uuid, open: bool) -> laravel::Result<Row> {
        self.query(open)
            .use_write_connection()
            .filter(col("id").eq(id))
            .first()
            .await?
            .or_abort(404)
    }

    #[expect(
        clippy::disallowed_methods,
        reason = "the SDK does not expose its ownership check separately from prompting"
    )]
    pub async fn owns(sdk: &str, owner: &str) -> laravel::Result<bool> {
        db::table("agent_conversations")
            .use_write_connection()
            .filter(col("id").eq(sdk))
            .filter(col("participant_type").eq("filament"))
            .filter(col("participant_id").eq(owner))
            .exists()
            .await
    }

    pub async fn claim(&self, id: Uuid, revision: i32) -> laravel::Result<()> {
        // The SDK persists the user prompt even on failure. Never resume an unverified turn.
        let claimed = self
            .query(false)
            .filter(col("id").eq(id))
            .filter(col("revision").eq(revision))
            .update(values! { revision: 0 })
            .await?;
        if claimed != 1 {
            return Err(laravel::abort(409));
        }
        Ok(())
    }

    pub async fn save(&self, thread: &Thread, revision: i32) -> laravel::Result<()> {
        self.persist(
            thread.id,
            &thread.readers,
            serde_json::to_string(thread)?,
            revision,
            0,
        )
        .await
    }

    pub async fn save_task(&self, task: &Task) -> laravel::Result<()> {
        self.persist(
            task.id,
            &task.readers,
            json!({"task":task}).to_string(),
            task.revision,
            task.revision - 1,
        )
        .await
    }

    #[expect(
        clippy::disallowed_methods,
        reason = "new rows use only the current directory and authenticated author"
    )]
    async fn persist(
        &self,
        id: Uuid,
        readers: &[String],
        context: String,
        revision: i32,
        previous: i32,
    ) -> laravel::Result<()> {
        let now = laravel::now().timestamp();
        if revision == 1 {
            db::table(TABLE)
                .insert(values! {
                    id: id, directory: &self.directory, owner: &self.viewer,
                    readers: json!(readers), context: context, revision: revision, updated_at: now,
                })
                .await?;
        } else {
            let updated = self
                .query(false)
                .filter(col("id").eq(id))
                .filter(col("revision").eq(previous))
                .update(values! { context: context, revision: revision, updated_at: now })
                .await?;
            if updated != 1 {
                return Err(laravel::abort(409));
            }
        }
        Ok(())
    }
}
