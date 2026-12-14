mod database;

use laravel::config::Env;

pub(crate) fn upload_documents_to_s3() -> bool {
    Env::from_process().get("FILAMENT_DEMO_S3").unwrap_or(false)
}
