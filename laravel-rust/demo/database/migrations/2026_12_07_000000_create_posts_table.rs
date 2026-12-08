use laravel::db::AnyTransaction;

pub async fn migrate(transaction: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("posts", |table| {
            table.id();
            table.foreign_id("user_id").constrained().cascade_on_delete();
            table.string("title");
            table.text("body").nullable();
            table.timestamps();
        })
        .await
}
