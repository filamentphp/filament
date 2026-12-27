use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("filament_notifications", |table| {
            table.uuid("id").primary();
            table.string("scope").length(64);
            table.string("kind").length(16);
            table.long_text("data");
            table.timestamp("created_at");
            table.timestamp("read_at").nullable();
            table.index(["scope", "kind", "read_at"]);
            table.index(["scope", "created_at", "id"]);
        })
        .await
}
