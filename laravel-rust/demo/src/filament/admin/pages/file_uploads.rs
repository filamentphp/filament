use std::collections::HashMap;

use filament::forms::{FileUpload, FileUploadImage, FileUploadLayout, Form};
use filament::schemas::Section;
use filament::{Context, Page, Upload, UploadFile};
use laravel::storage;
use laravel::time::ToSpan;
use serde::{Deserialize, Serialize};

#[derive(Deserialize, Serialize)]
struct NamedFile {
    reference: String,
    name: String,
}

#[derive(Default, Deserialize, Serialize)]
struct Profile {
    avatar: Option<NamedFile>,
    gallery: Vec<NamedFile>,
}

#[derive(Default, Deserialize, Serialize)]
struct Attachments {
    documents: Vec<NamedFile>,
}

fn document_policy(upload_documents_to_s3: bool) -> Upload {
    let mut documents = session_upload("documents")
        .accepted_mime_types(["application/pdf"])
        .max_bytes(8 * 1024 * 1024)
        .download_url_using(|context, file| async move {
            // Cross-origin downloads need an attachment header that `temporary_url()` can't set.
            if file.disk == "s3" {
                return Ok(None);
            }
            signed_url(context, file).await
        });
    if upload_documents_to_s3 {
        documents = documents
            .temporary_disk("s3")
            .direct(true)
            .chunk_bytes(5 * 1024 * 1024);
    }

    documents
}

fn session_upload(name: &'static str) -> Upload {
    Upload::new(name)
        .scope_using(move |context| async move {
            Ok(Some(format!(
                "{name}:{}",
                context.request().session()?.id()
            )))
        })
        .directory(name)
        .resolve_existing_using(move |context, reference| async move {
            let paths = context
                .request()
                .session()?
                .get::<HashMap<String, String>>(&format!("{name}-paths"));
            Ok(paths.and_then(|paths| paths.get(&reference).cloned()))
        })
        .preview_url_using(signed_url)
}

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

pub fn page(upload_documents_to_s3: bool) -> Page {
    let photos = session_upload("photos")
        .accepted_mime_types(["image/jpeg", "image/png", "image/webp"])
        .max_bytes(2 * 1024 * 1024);
    let profile = Form::new("profile")
        .submit_action_label("Save photos")
        .fill_using(|context| async move {
            Ok(context
                .request()
                .session()?
                .get::<Profile>("profile")
                .unwrap_or_default())
        })
        .schema([
            FileUpload::new("avatar")
                .upload(photos.clone())
                .with_file_names(true)
                .layout(FileUploadLayout::Avatar)
                .openable(true)
                .image(
                    FileUploadImage::new()
                        .editor(true)
                        .circle(true)
                        .aspect_ratio(1.0)
                        .resize_width(256),
                ),
            FileUpload::new("gallery")
                .upload(photos)
                .with_file_names(true)
                .multiple(true)
                .max_files(4)
                .reorderable(true)
                .openable(true)
                .image(
                    FileUploadImage::new()
                        .editor(true)
                        .import_svg(true)
                        .aspect_ratio(1.0)
                        .aspect_ratio_options([4.0 / 3.0, 16.0 / 9.0])
                        .resize_width(480),
                ),
        ])
        .submit_using(|context, mut profile: Profile| async move {
            let photos = profile
                .avatar
                .iter_mut()
                .map(|file| ("profile.avatar", file))
                .chain(
                    profile
                        .gallery
                        .iter_mut()
                        .map(|file| ("profile.gallery", file)),
                );
            store_files(&context, "photos", photos).await?;
            context.request().session()?.put("profile", profile);
            Ok(())
        });

    let documents = Form::new("documents")
        .submit_action_label("Save documents")
        .fill_using(|context| async move {
            Ok(context
                .request()
                .session()?
                .get::<Attachments>("documents")
                .unwrap_or_default())
        })
        .schema([FileUpload::new("documents")
            .upload(document_policy(upload_documents_to_s3))
            .multiple(true)
            .max_files(3)
            .reorderable(true)
            .with_file_names(true)
            .previewable(false)
            .openable(true)
            .downloadable(true)])
        .submit_using(|context, mut attachments: Attachments| async move {
            let files = attachments
                .documents
                .iter_mut()
                .map(|file| ("documents.documents", file));
            store_files(&context, "documents", files).await?;
            context.request().session()?.put("documents", attachments);
            Ok(())
        });

    Page::new("file-uploads")
        .title("File uploads")
        .schema([
            Section::new("Profile photos")
                .description("Crop your avatar and arrange your gallery. Photos are saved for this browser session.")
                .schema([profile]),
            Section::new("Attachments")
                .description("Keep up to three PDFs with your profile.")
                .schema([documents]),
        ])
}

async fn store_files<'a>(
    context: &Context,
    name: &str,
    files: impl Iterator<Item = (&'static str, &'a mut NamedFile)> + Send,
) -> laravel::Result<()> {
    let mut paths = HashMap::new();
    for (component, file) in files {
        let path = context.upload(component)?.store(&file.reference).await?;
        file.reference = path.rsplit('/').next().unwrap_or_default().to_owned();
        paths.insert(file.reference.clone(), path);
    }
    context
        .request()
        .session()?
        .put(&format!("{name}-paths"), paths);
    Ok(())
}
