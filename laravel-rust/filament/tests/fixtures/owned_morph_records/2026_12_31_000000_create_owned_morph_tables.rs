use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    for (table, column) in [("orders", "title"), ("suppliers", "name")] {
        connection
            .schema()
            .create(table, |table| {
                table.id();
                table.string(column);
            })
            .await?;
    }
    connection
        .schema()
        .create("addresses", |table| {
            table.id();
            table.morphs("addressable");
            table.string("street");
        })
        .await?;
    connection
        .schema()
        .create("contacts", |table| {
            table.id();
            table.morphs("contactable");
            table.string("name");
            table.integer("position").default(0);
        })
        .await
}
