use laravel::db::AnyConnection;

pub async fn migrate(connection: &AnyConnection) -> laravel::Result<()> {
    connection
        .schema()
        .create("users", |table| {
            table.id();
            table.string("name").unique();
            table.string("email").unique();
            table.timestamp("email_verified_at").nullable();
            table.string("timezone").default("UTC");
            table.string("membership").default("member");
            table.boolean("newsletter").default(true);
            table.string("password");
            table.remember_token();
        })
        .await
}
