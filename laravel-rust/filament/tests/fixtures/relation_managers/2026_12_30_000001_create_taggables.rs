use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    for owners in ["posts", "videos", "tags"] {
        connection
            .schema()
            .create(owners, |table| {
                table.id();
                table.string("name");
            })
            .await?;
    }
    connection
        .schema()
        .create("taggables", |table| {
            table.id();
            table.foreign_id("tag_id").constrained();
            table.morphs("taggable");
            table.string("note").nullable();
        })
        .await
}
