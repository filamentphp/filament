use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("products", |table| {
            table.id();
            table.big_integer("price");
            table.big_integer("stock");
        })
        .await
}
