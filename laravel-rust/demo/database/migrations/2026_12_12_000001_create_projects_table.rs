use laravel::db::AnyTransaction;

pub async fn migrate(transaction: &mut AnyTransaction<'_>) -> laravel::Result<()> {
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
