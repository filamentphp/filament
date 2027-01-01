use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("date_orders", |table| {
            table.id();
            table.string("reference").nullable();
            table.date("placed_on").nullable();
            table.timestamp("placed_at").nullable();
            table.date_time("placed_local").nullable();
        })
        .await
}
