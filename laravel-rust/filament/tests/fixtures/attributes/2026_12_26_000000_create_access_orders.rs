use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("access_orders", |table| {
            table.id();
            table.string("status");
            table.big_integer("total");
            table.string("note").nullable();
        })
        .await
}
