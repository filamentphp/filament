use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .alter("products", |table| {
            table.boolean("is_featured").nullable();
        })
        .await
}
