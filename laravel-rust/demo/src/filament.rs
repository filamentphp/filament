//! The app's Filament code. With several panels, each has its own module here.

pub mod account;
pub mod admin;
pub mod app;
pub mod rating;
pub mod workspace;

use filament::{Context, UploadFile};
use laravel::storage;
use laravel::time::ToSpan;

async fn signed_url(context: Context, file: UploadFile) -> laravel::Result<Option<String>> {
    let disk = storage::disk(&file.disk)?;
    let url = disk.temporary_url(&file.path, 5.minutes()).await?;
    Ok(Some(
        url.strip_prefix(&context.request().origin())
            .filter(|path| path.starts_with('/'))
            .unwrap_or(&url)
            .to_owned(),
    ))
}
