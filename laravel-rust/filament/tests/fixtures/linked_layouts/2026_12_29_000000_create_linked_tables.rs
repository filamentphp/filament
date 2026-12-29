use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    for table in ["individuals", "organizations"] {
        connection
            .schema()
            .create(table, |table| {
                table.id();
                table.string("name");
            })
            .await?;
    }
    connection
        .schema()
        .create("orders", |table| {
            table.id();
            table.string("title");
            table
                .foreign_id("customer_id")
                .nullable()
                .references("individuals");
            table.string("recipient_name").nullable();
            table.foreign_id("buyer_id").nullable();
            table.string("buyer_type").nullable();
        })
        .await
}
