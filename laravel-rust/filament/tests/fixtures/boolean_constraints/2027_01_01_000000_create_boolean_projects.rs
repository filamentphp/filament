use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("boolean_projects", |table| {
            table.id();
            table.boolean("is_archived");
            table.boolean("is_featured").nullable();
            table.boolean("is_internal").nullable();
            table.integer("stock").nullable();
        })
        .await
}
