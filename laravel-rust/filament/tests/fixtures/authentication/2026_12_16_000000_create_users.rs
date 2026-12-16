use laravel::db::AnyConnection;

pub async fn migrate(connection: &AnyConnection) -> laravel::Result<()> {
    connection
        .schema()
        .create("users", |table| {
            table.id();
            table.string("name");
            table.string("email").unique();
            table.string("password");
            table.remember_token();
        })
        .await
}
