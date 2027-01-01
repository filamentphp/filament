use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("categories", |table| {
            table.id();
            table.boolean("is_featured").nullable();
        })
        .await?;
    connection
        .schema()
        .create("products", |table| {
            table.id();
            table.big_integer("category_id");
            table.boolean("is_featured").nullable();
            table.timestamp("verified_at").nullable();
        })
        .await
}
