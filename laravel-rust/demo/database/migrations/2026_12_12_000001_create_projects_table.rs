use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("projects", |table| {
            table.id();
            table.string("owner");
            table.string("name");
            table.timestamps();
        })
        .await
}
