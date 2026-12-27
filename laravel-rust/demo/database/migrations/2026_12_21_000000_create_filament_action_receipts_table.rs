use filament::actions::ActionReceipts;
use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    ActionReceipts::migrate(transaction).await
}
