use laravel::db::AnyConnection;

pub async fn migrate(connection: &AnyConnection) -> laravel::Result<()> {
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
