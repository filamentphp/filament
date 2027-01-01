use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("clients", |table| {
            table.id();
            table.string("name");
        })
        .await?;
    connection
        .schema()
        .create("projects", |table| {
            table.id();
            table.string("name");
            table.string("slug").nullable().unique();
            table.string("status").nullable();
            table.string("completed_at").nullable();
            table
                .foreign_id("client_id")
                .nullable()
                .references("clients");
        })
        .await?;
    connection
        .schema()
        .create("tasks", |table| {
            table.id();
            table
                .foreign_id("project_id")
                .nullable()
                .references("projects");
            table.string("name").nullable();
        })
        .await?;
    connection
        .schema()
        .create("comments", |table| {
            table.id();
            table
                .foreign_id("project_id")
                .nullable()
                .references("projects");
            table.string("body").nullable();
        })
        .await?;
    connection
        .schema()
        .create("tags", |table| {
            table.id();
            table.string("name");
            table.boolean("allowed");
        })
        .await?;
    connection
        .schema()
        .create("project_tag", |table| {
            table.id();
            table.foreign_id("project_id").references("projects");
            table.foreign_id("tag_id").references("tags");
        })
        .await?;
    connection
        .schema()
        .create("addresses", |table| {
            table.id();
            table.morphs("addressable");
            table.string("street");
        })
        .await?;
    connection
        .schema()
        .create("contacts", |table| {
            table.id();
            table.morphs("contactable");
            table.string("name");
        })
        .await
}
