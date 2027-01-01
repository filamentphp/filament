use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("agents", |table| {
            table.id();
            table.string("name");
            table.string("team");
            table.boolean("active");
        })
        .await?;
    connection
        .schema()
        .create("tickets", |table| {
            table.id();
            table.string("subject");
            table.string("status");
            table.string("team");
            table.string("agent").nullable();
            table.big_integer("assignee_id").nullable();
            table.boolean("locked");
        })
        .await
}
