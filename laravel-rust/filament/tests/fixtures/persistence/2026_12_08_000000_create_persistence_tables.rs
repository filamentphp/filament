use laravel::db::AnyConnection;

// MySQL and MariaDB commit DDL, so this migration runs before the test transaction.
pub async fn migrate(connection: &AnyConnection) -> laravel::Result<()> {
    connection
        .schema()
        .create("persisted_articles", |table| {
            table.id();
            table.string("title");
            table.string("owner");
        })
        .await?;
    connection
        .schema()
        .create("persisted_details", |table| {
            table.id();
            table.foreign_id("article_id").references("persisted_articles");
            table.string("summary");
            table.string("subtitle").nullable();
        })
        .await?;
    connection
        .schema()
        .create("persisted_notes", |table| {
            table.id();
            table.foreign_id("article_id").references("persisted_articles");
            table.string("body");
            table.integer("position").default(0);
        })
        .await?;
    connection
        .schema()
        .create("persisted_annotations", |table| {
            table.id();
            table.foreign_id("note_id").references("persisted_notes");
            table.string("content");
        })
        .await?;
    connection
        .schema()
        .create("persisted_attachments", |table| {
            table.id();
            table.foreign_id("annotation_id").references("persisted_annotations");
            table.string("name");
        })
        .await
}
