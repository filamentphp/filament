use laravel::db::{self, Transaction};

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .alter("organizations", |table| {
            table.string("name").nullable();
        })
        .await?;
    db::query!("UPDATE organizations SET name = slug")
        .update()
        .await?;
    Ok(())
}
