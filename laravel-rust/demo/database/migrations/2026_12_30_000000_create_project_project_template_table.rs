use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("project_project_template", |table| {
            table.id();
            table
                .foreign_id("project_id")
                .constrained()
                .cascade_on_delete();
            table
                .foreign_id("project_template_id")
                .constrained()
                .cascade_on_delete();
            table.unique(["project_id", "project_template_id"]);
        })
        .await
}
