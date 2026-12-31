use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("projects", |table| {
            table.id();
            table.big_integer("organization_id");
            table.string("code").nullable();
            table.boolean("active");
            table.string("name");
            table.string("status");
            table.big_integer("budget");
            table.json("metadata").nullable();
            table.big_integer("priority").nullable();
        })
        .await?;
    connection
        .schema()
        .create("view_projects", |table| {
            table.id();
            table.big_integer("organization_id");
            table.string("name");
            table.string("notes");
            table.string("cost");
            table.big_integer("owner_id");
        })
        .await?;
    connection
        .schema()
        .create("organizations", |table| {
            table.id();
            table.string("name");
            table.string("email");
            table.big_integer("marker");
        })
        .await?;
    connection
        .schema()
        .create("tasks", |table| {
            table.id();
            table.big_integer("project_id");
            table.string("project_code").nullable();
            table.big_integer("marker");
            table.string("title").nullable();
            table.boolean("open").nullable();
            table.soft_deletes();
        })
        .await?;
    connection
        .schema()
        .create("regions", |table| {
            table.string("code").primary();
            table.string("region_name");
        })
        .await?;
    connection
        .schema()
        .create("invoices", |table| {
            table.uuid("invoice_uuid").primary();
            table.uuid("organization_uuid");
            table.string("reference");
        })
        .await
}
