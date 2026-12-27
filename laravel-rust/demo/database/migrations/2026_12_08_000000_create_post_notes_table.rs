use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction.schema().create("post_notes", |table| {
        table.id();
        table.foreign_id("post_id").constrained().cascade_on_delete();
        table.text("body");
        table.integer("position").default(0);
    }).await
}
