use laravel::db::Transaction;

mod conversations {
    laravel::ai::tables!();
}

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    conversations::migrate(transaction).await?;
    filament::actions::ApprovalRounds::migrate(transaction).await?;
    filament::actions::ActionReceipts::migrate(transaction).await?;
    filament::agents::migrate_agent_conversations(transaction).await
}
