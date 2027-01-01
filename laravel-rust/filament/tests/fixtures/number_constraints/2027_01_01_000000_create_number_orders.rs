use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("number_orders", |table| {
            table.id();
            table.decimal("total", 10, 3).nullable();
            table.integer("items").nullable();
        })
        .await?;
    connection
        .schema()
        .create("number_order_lines", |table| {
            table.id();
            table.foreign_id("number_order_id");
            table.decimal("amount", 10, 3);
        })
        .await
}
