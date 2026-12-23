use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    filament::history::migrate(connection).await
}
