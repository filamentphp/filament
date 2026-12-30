use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("organizations", |table| {
            table.id();
            table.string("handle").unique();
        })
        .await?;
    connection
        .schema()
        .create("projects", |table| {
            table.id();
            table.foreign_id("organization_id").nullable();
            table.foreign_id("sponsor_id").nullable();
            table.string("name");
            table.string("status").default("draft");
            table.string("owner").nullable();
        })
        .await?;
    connection
        .schema()
        .create("project_tasks", |table| {
            table.id();
            table.foreign_id("project_id").constrained();
        })
        .await?;
    connection
        .schema()
        .create("reports", |table| {
            table.id();
            table.string("organization_slug");
        })
        .await
}
