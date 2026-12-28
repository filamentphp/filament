use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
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
            table.boolean("email_authentication").default(false);
            table.string("password");
            table.remember_token();
            table.text("two_factor").nullable();
        })
        .await
}
