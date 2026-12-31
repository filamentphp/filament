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
        .create("members", |table| {
            table.id();
            table.string("name");
            table.foreign_id("team_id").nullable().references("teams");
        })
        .await?;
    connection
        .schema()
        .create("member_team", |table| {
            table.id();
            table.foreign_id("team_id").references("teams");
            table
                .foreign_id("member_id")
                .references("members")
                .cascade_on_delete();
            table.string("role").nullable();
            table.text("languages").nullable();
        })
        .await
}
