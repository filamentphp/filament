use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    filament::collaboration::migrate_discussions(transaction).await
}
