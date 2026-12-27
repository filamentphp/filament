use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("organizations", |table| {
            table.id();
            table.foreign_id("user_id").constrained();
            table.string("slug").unique();
            table.timestamps();
        })
        .await?;
    transaction
        .schema()
        .alter("projects", |table| {
            table.foreign_id("organization_id").nullable().constrained();
        })
        .await?;
    transaction
        .schema()
        .create("project_templates", |table| {
            table.id();
            table.string("name").unique();
            table.timestamps();
        })
        .await
}
