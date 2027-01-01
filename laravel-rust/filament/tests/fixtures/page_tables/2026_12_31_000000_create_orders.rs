use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("orders", |table| {
            table.id();
            table.string("number");
            table.string("status");
            table.big_integer("total");
            table.boolean("hidden");
        })
        .await
}
