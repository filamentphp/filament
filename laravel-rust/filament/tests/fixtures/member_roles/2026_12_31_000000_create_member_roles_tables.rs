use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("conformance_members", |table| {
            table.id();
            table.string("name").default("");
            table.string("department").nullable();
        })
        .await?;
    connection
        .schema()
        .create("conformance_roles", |table| {
            table.id();
            table.string("name");
            table.string("description").nullable();
            table.string("department");
            table.boolean("allowed");
            table.boolean("active");
        })
        .await?;
    connection
        .schema()
        .create("conformance_member_role", |table| {
            table.id();
            table
                .foreign_id("member_id")
                .references("conformance_members");
            table.foreign_id("role_id").references("conformance_roles");
            table.string("source").default("");
            table.unique(["member_id", "role_id"]);
        })
        .await
}
