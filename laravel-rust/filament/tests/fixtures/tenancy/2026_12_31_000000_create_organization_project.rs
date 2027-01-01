use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("organization_project", |table| {
            table.id();
            table.foreign_id("project_id").references("projects");
            table
                .foreign_id("organization_id")
                .references("organizations");
        })
        .await
}
