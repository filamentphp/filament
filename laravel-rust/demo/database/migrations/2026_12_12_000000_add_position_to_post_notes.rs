use laravel::db::AnyTransaction;

pub async fn migrate(transaction: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .alter("post_notes", |table| {
            table.integer("position").default(0);
        })
        .await
}
