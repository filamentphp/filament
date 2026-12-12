use laravel::db::AnyTransaction;

pub async fn migrate(transaction: &mut AnyTransaction<'_>) -> laravel::Result<()> {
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
