use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    filament::proposals::migrate_proposals(transaction).await
}
