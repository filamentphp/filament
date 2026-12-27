use filament::forms::{FileUpload, Form};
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
        .accepted_file_types(["application/pdf"])
        .max_size(8 * 1024)
        .get_downloadable_file_url_using(|context, file| async move {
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
            .chunk_size(5 * 1024);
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
        .disk("local")
        .directory(name)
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
        .accepted_file_types(["image/jpeg", "image/png", "image/webp"])
        .max_size(2 * 1024);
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
                .avatar()
                .openable(true)
                .image_editor(true)
                .circle_cropper(true)
                .automatically_resize_images_to_width(256)
                .automatically_resize_images_to_height(256),
            FileUpload::new("gallery")
                .upload(photos)
                .with_file_names(true)
                .multiple(true)
                .max_files(4)
                .reorderable(true)
                .openable(true)
                .image()
                .image_editor(true)
                .editable_svgs(true)
                .image_editor_aspect_ratio_options(["1:1", "4:3", "16:9"])
                .automatically_resize_images_to_width(480),
        ])
        // The form fills these stored paths back, which shows them again in this session only.
        .submit_using(|context, profile: Profile| async move {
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
        .submit_using(|context, attachments: Attachments| async move {
            context.request().session()?.put("documents", attachments);
            Ok(())
        });

    Page::new("file-uploads")
        .title("File uploads")
        .content([
            Section::new("Profile photos")
                .description("Crop your avatar and arrange your gallery. Photos are saved for this browser session.")
                .schema([profile]),
            Section::new("Attachments")
                .description("Keep up to three PDFs with your profile.")
                .schema([documents]),
        ])
}
