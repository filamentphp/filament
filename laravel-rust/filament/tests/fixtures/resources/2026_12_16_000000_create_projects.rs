use laravel::db::AnyConnection;

pub async fn migrate(connection: &AnyConnection) -> laravel::Result<()> {
    connection
        .schema()
        .create("projects", |table| {
            table.id();
            table.big_integer("organization_id");
            table.boolean("active");
            table.string("name");
            table.string("status");
            table.big_integer("budget");
            table.json("metadata").nullable();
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
