mod database;
mod filesystems;

use laravel::config::Env;

pub(crate) fn upload_documents_to_s3() -> bool {
    Env::from_process().get("FILAMENT_DEMO_S3").unwrap_or(false)
}

pub(crate) fn shared_project_id() -> Option<u64> {
    Env::from_process()
        .get("FILAMENT_DEMO_SHARED_PROJECT_ID")
        .filter(|&id| id > 0)
}
