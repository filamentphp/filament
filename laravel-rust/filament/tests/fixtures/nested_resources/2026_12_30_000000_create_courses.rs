use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    connection
        .schema()
        .create("organizations", |table| {
            table.id();
            table.string("handle").unique();
        })
        .await?;
    connection
        .schema()
        .create("courses", |table| {
            table.id();
            table.foreign_id("organization_id").nullable();
            table.string("name");
            table.boolean("locked").default(false);
        })
        .await?;
    connection
        .schema()
        .create("lessons", |table| {
            table.id();
            table.foreign_id("course_id");
            table.string("title");
        })
        .await?;
    connection
        .schema()
        .create("exercises", |table| {
            table.id();
            table.foreign_id("lesson_id");
            table.string("prompt");
        })
        .await?;
    connection
        .schema()
        .create("instructors", |table| {
            table.id();
            table.string("name");
        })
        .await?;
    connection
        .schema()
        .create("course_instructor", |table| {
            table.foreign_id("course_id");
            table.foreign_id("instructor_id");
        })
        .await
}
