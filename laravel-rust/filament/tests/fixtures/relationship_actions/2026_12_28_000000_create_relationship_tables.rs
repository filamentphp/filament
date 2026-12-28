use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("teams", |table| {
            table.id();
            table.string("name");
        })
        .await?;
    connection
        .schema()
        .create("users", |table| {
            table.id();
            table.string("name");
            table.boolean("active");
            table.boolean("allowed");
        })
        .await?;
    connection
        .schema()
        .create("team_user", |table| {
            table.id();
            table.foreign_id("team_id").references("teams");
            table.foreign_id("user_id").references("users");
            table.string("role").default("reader");
        })
        .await?;
    connection
        .schema()
        .create("tasks", |table| {
            table.id();
            table.string("title");
            table.foreign_id("team_id").nullable().references("teams");
            table.foreign_id("parent_id").nullable();
        })
        .await
}
