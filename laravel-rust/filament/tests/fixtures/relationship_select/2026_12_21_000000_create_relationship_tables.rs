use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("users", |table| {
            // PostgreSQL doesn't advance the sequence for explicit fixture IDs 1–3.
            table.id().starting_value(4);
            table.string("name");
            table.string("email").default("");
            table.boolean("allowed").default(true);
        })
        .await?;
    connection
        .schema()
        .create("tags", |table| {
            table.id();
            table.string("name");
            table.boolean("active");
            table.boolean("allowed");
        })
        .await?;
    connection
        .schema()
        .create("posts", |table| {
            table.id();
            table.string("title").default("Original");
            table.foreign_id("parent_id").nullable();
            table.foreign_id("author_id").nullable().references("users");
        })
        .await?;
    connection
        .schema()
        .create("post_tag", |table| {
            table.id();
            table.foreign_id("post_id").references("posts");
            table.foreign_id("tag_id").references("tags");
            table.string("role");
            table.timestamp("updated_at").nullable();
        })
        .await
}
