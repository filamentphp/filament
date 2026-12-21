use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("tasks", |table| {
            table.id();
            table.foreign_id("project_id").constrained();
            table.string("name");
            table.integer("position").default(0);
            table.timestamps();
        })
        .await
}
