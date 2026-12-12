use laravel::db::AnyTransaction;

pub async fn migrate(transaction: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("project_briefs", |table| {
            table.id();
            table.foreign_id("project_id").constrained();
            table.unique(["project_id"]);
            table.string("summary");
            table.boolean("is_locked").default(false);
            table.timestamps();
        })
        .await
}
