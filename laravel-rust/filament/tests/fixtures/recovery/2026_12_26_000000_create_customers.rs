use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("customers", |table| {
            table.id();
            table.string("street");
            table.string("phone").nullable();
            table.string("code");
            table.timestamps();
        })
        .await
}
