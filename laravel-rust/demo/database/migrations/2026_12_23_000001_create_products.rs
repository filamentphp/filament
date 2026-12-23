use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("products", |table| {
            table.id();
            table.string("name");
            table.decimal("price", 10, 2);
            table.integer("stock");
            table.timestamps();
        })
        .await?;
    transaction
        .schema()
        .alter("users", |table| {
            table.boolean("manages_prices").default(false);
        })
        .await
}
