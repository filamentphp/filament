use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("projects", |table| {
            table.id();
            table.string("name");
        })
        .await?;
    connection
        .schema()
        .create("tasks", |table| {
            table.id();
            table.foreign_id("project_id").constrained();
            table.string("name");
            table.boolean("approved").default(false);
        })
        .await?;
    connection
        .schema()
        .create("links", |table| {
            table.id();
            table.foreign_id("project_id").constrained();
            table.foreign_id("task_id").constrained();
            table.string("role").nullable();
        })
        .await
}
