use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .alter("projects", |table| {
            table.json("labels").nullable();
        })
        .await
}
