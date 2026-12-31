use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("members", |table| {
            table.id();
            table.string("name").default("");
        })
        .await?;
    connection
        .schema()
        .create("roles", |table| {
            table.id();
            table.string("name");
            table.string("description").nullable();
            table.boolean("allowed");
            table.boolean("active");
            table.soft_deletes();
        })
        .await?;
    connection
        .schema()
        .create("member_role", |table| {
            table.id();
            table.foreign_id("member_id").references("members");
            table.foreign_id("role_id").references("roles");
            table.string("source").default("");
        })
        .await
}
