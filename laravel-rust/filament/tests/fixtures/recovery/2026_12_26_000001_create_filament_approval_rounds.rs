use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    filament::actions::ApprovalRounds::migrate(transaction).await
}
