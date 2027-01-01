//! File upload fields over the page's POST route.

use crate::common;

use std::collections::BTreeMap;
use std::io::Cursor;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::Action;
use filament::expression::state;
use filament::forms::{
    Dimensions, FileUpload, FileUploadPanelLayout, FileUploadResizeMode, Form, Repeater, TextInput,
};
use filament::props::Prop;
use filament::schemas::{Component, Method, Modal, Section};
use filament::{Context, Page, Panel, Schema, Upload};
use image::{DynamicImage, ImageFormat};
use laravel::auth::Authenticatable;
use laravel::config::filesystems::S3Disk;
use laravel::hash::PasswordHash;
use laravel::http::client::Attachment;
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::TestRequest;
use laravel::testing::prelude::*;
use laravel::validation::{InvalidInput, Rule};
use serde::Deserialize;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

fn documents() -> Upload {
    Upload::new("documents")
        .scope_using(|_| async { Ok(Some("member".to_owned())) })
        .max_size(4)
        .directory("uploads")
}

fn image(width: u32, height: u32, format: ImageFormat) -> Vec<u8> {
    let mut bytes = Cursor::new(Vec::new());
    DynamicImage::new_rgb8(width, height)
        .write_to(&mut bytes, format)
        .expect("encoded image");
    bytes.into_inner()
}

fn upload(app: &Application, component: &str) -> TestRequest {
    app.post(METHODS)
        .header("x-filament-upload", "upload")
        .form([("component", component)])
        .attach(
            "file",
            Attachment::from_data(image(4, 4, ImageFormat::Png), "new.png"),
        )
}

type Configure = fn(FileUpload) -> FileUpload;

#[derive(Clone)]
struct User(i64);

impl Authenticatable for User {
    type Id = i64;

    fn auth_id(&self) -> i64 {
        self.0
    }

    fn auth_password(&self) -> Option<&PasswordHash> {
        None
    }

    fn remember_token(&self) -> Option<&str> {
        None
    }
}

#[laravel::test]
async fn a_field_uses_the_page_url_and_its_own_policy_and_presentation_settings() {
    let upload = documents().temporary_disk("s3").direct(true);
    let form = Form::new("settings").schema([
        FileUpload::new("portrait")
            .upload(Upload::new("unused"))
            .upload(upload.clone())
            .placeholder(|context: Context| async move {
                Ok(context
                    .request()
                    .header("x-label")
                    .expect("label")
                    .to_owned())
            })
            .deletable(state("portrait").is_filled()),
        FileUpload::new("gallery")
            .upload(upload)
            .mime_type_map([("old", "image/png")])
            .mime_type_map([("jfif", "image/jpeg"), ("png8", "image/png")])
            .fetch_file_information(false)
            .multiple(true)
            .panel_layout(FileUploadPanelLayout::Grid)
            .image_editor(true)
            .orient_images_from_exif(false)
            .automatically_resize_images_to_width(200)
            .automatically_resize_images_to_height(120)
            .automatically_resize_images_mode(FileUploadResizeMode::Contain)
            .automatically_upscale_images_when_resizing(false)
            .image_editor_empty_fill_color("#fff"),
    ]);
    let app = common::configure([Panel::new("admin")
        .pages([Page::new("settings").content([form])])
        .path("/office/")])
    .with_config(|config, _| {
        config
            .filesystems
            .add_disk("s3", S3Disk::new("private", "us-east-1"));
    })
    .create();
    let response = app
        .get("/office/settings?record=4&lang=fr")
        .header("x-label", "Choose an image")
        .await;
    response
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({ "portrait": null, "gallery": [] }),
        )
        .equals("page.methodsUrl", "/office/settings?record=4&lang=fr")
        .missing("page.schema.0.schema.0.props.uploadUrl")
        .equals("page.schema.0.schema.0.props.direct", json!(true))
        .equals("page.schema.0.schema.0.props.minSize", json!(null))
        .equals("page.schema.0.schema.0.props.maxSize", json!(4))
        .equals("page.schema.0.schema.0.props.chunkSize", json!(null))
        .equals("page.schema.0.schema.0.props.mimeTypeMap", json!({}))
        .equals(
            "page.schema.0.schema.1.props.mimeTypeMap",
            json!({ "jfif": "image/jpeg", "png8": "image/png" }),
        )
        .equals("page.schema.0.schema.0.props.fetchFileInformation", true)
        .equals("page.schema.0.schema.1.props.fetchFileInformation", false)
        .equals(
            "page.schema.0.schema.0.props.acceptedFileTypes",
            json!(["image/jpeg", "image/png"]),
        )
        .equals("page.schema.0.schema.0.props.panelLayout", json!(null))
        .equals("page.schema.0.schema.1.props.panelLayout", json!("grid"))
        .equals("page.schema.0.schema.0.props.avatar", json!(false))
        .equals("page.schema.0.schema.0.props.image", json!(null))
        .equals(
            "page.schema.0.schema.0.props.placeholder",
            json!("Choose an image"),
        )
        .equals(
            "page.schema.0.schema.0.expressions.deletable",
            json!({ "filled": { "state": "portrait" } }),
        )
        .equals("page.schema.0.schema.1.props.maxFiles", json!(30));
    response.assert_inertia().equals(
        "page.schema.0.schema.1.props.image",
        json!({
            "imageEditor": true, "circleCropper": false, "editableSvgs": false, "orientImagesFromExif": false,
            "imageAspectRatio": null, "automaticallyCropImagesToAspectRatio": false,
            "automaticallyOpenImageEditorForAspectRatio": false, "imageEditorAspectRatioOptions": [],
            "automaticallyResizeImagesMode": "contain", "automaticallyResizeImagesToWidth": 200,
            "automaticallyResizeImagesToHeight": 120, "automaticallyUpscaleImagesWhenResizing": false,
            "imageEditorEmptyFillColor": "#fff"
        }),
    );
}

#[laravel::test]
async fn without_a_policy_signed_in_users_upload_to_their_own_scope_and_guests_are_denied() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([FileUpload::new("cover")]));
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.maxSize", 12 * 1024)
        .equals("page.schema.0.schema.0.props.minSize", json!(null))
        .equals(
            "page.schema.0.schema.0.props.acceptedFileTypes",
            json!(["image/jpeg", "image/png"]),
        );

    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        upload(&app, "settings.cover").await.assert_status(403);
        assert!(
            disk.all_files("")
                .try_next()
                .await
                .expect("files")
                .is_none()
        );

        let owner = User(1);
        let reference = upload(&app, "settings.cover")
            .acting_as(&owner)
            .await
            .assert_status(201)
            .json()["reference"]
            .clone();
        let metadata = |user: &User| {
            app.post(METHODS)
                .header("x-filament-upload", "metadata")
                .json(json!({ "component": "settings.cover", "reference": reference }))
                .acting_as(user)
        };
        metadata(&User(2)).await.assert_status(404);
        metadata(&owner).await.assert_ok();

        app.post(METHODS)
            .json(common::submit(json!({ "cover": reference })))
            .acting_as(&User(2))
            .await
            .assert_errors(&["cover"]);
        app.post(METHODS)
            .json(common::submit(json!({ "cover": reference })))
            .acting_as(&owner)
            .await
            .assert_submitted();
        let path = submitted.get().expect("submitted")["cover"]
            .as_str()
            .expect("stored path")
            .to_owned();
        assert!(!path.contains('/'), "stored at the disk's root: {path}");
        disk.assert_contents(&path, &image(4, 4, ImageFormat::Png))
            .await;
    })
    .await;
}

#[laravel::test]
async fn field_storage_type_size_and_naming_settings_replace_the_policys_in_either_order() {
    let submitted = Submitted::default();
    let policy = documents()
        .accepted_file_types(["image/jpeg"])
        .min_size(1)
        .max_size(1)
        .get_uploaded_file_name_for_storage_using(|_, _| async { Ok("policy".to_owned()) });
    let form = submitted.form().schema([
        FileUpload::new("cover")
            .directory("covers")
            .accepted_file_types(["image/png"])
            .max_size(3)
            .min_size(1)
            .upload(policy.clone())
            .get_uploaded_file_name_for_storage_using(|_, _| async { Ok("field".to_owned()) }),
        FileUpload::new("photo").upload(policy).without_min_size(),
    ]);
    let app = common::form_app(form);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.maxSize", 3)
        .equals("page.schema.0.schema.0.props.minSize", 1)
        .equals(
            "page.schema.0.schema.0.props.acceptedFileTypes",
            json!(["image/png"]),
        )
        .equals("page.schema.0.schema.1.props.maxSize", 1)
        .equals("page.schema.0.schema.1.props.minSize", json!(null))
        .equals(
            "page.schema.0.schema.1.props.acceptedFileTypes",
            json!(["image/jpeg"]),
        );

    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let mut bytes = image(4, 4, ImageFormat::Png);
        let receive = |component, bytes: Vec<u8>| {
            app.post(METHODS)
                .header("x-filament-upload", "upload")
                .form([("component", component)])
                .attach("file", Attachment::from_data(bytes, "cover.png"))
        };
        receive("settings.cover", bytes.clone())
            .await
            .assert_status(422);
        receive("settings.photo", bytes.clone())
            .await
            .assert_status(422);
        bytes.resize(2048, 0);
        let reference = &receive("settings.cover", bytes.clone())
            .await
            .assert_status(201)
            .json()["reference"];
        app.post(METHODS)
            .json(common::submit(json!({ "cover": reference })))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.get(),
            Some(json!({ "cover": "covers/field.png", "photo": null }))
        );
        disk.assert_contents("covers/field.png", &bytes).await;
    })
    .await;
}

#[laravel::test]
async fn a_section_save_requires_a_refill_before_storing_a_temporary_upload() {
    let submitted = Submitted::default();
    let form = submitted.form().schema((
        FileUpload::new("cover")
            .upload(documents())
            .move_files(true),
        Action::new("save").save_form_component_only("cover"),
    ));
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let cover = upload(&app, "settings.cover").await;
        let cover = &cover.assert_status(201).json()["reference"];
        let state = json!({"cover":cover});
        app.post(METHODS)
            .json(common::call(
                "settings.save",
                "action",
                json!({}),
                state.clone(),
            ))
            .await
            .assert_status(500);
        assert!(submitted.get().is_none());
        assert_eq!(
            disk.all_files("uploads")
                .try_collect::<Vec<_>>()
                .await
                .expect("files"),
            Vec::<String>::new()
        );
        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_submitted();
    })
    .await;
}

#[cfg(feature = "database")]
#[laravel::test]
async fn a_section_save_moves_uploads_only_after_the_action_commits() {
    let form = Form::new("settings")
        .fill_using(|_| async {
            let path = "uploads/cover.png";
            Ok(json!({"cover": storage::disk("local")?.exists(path).await?.then_some(path)}))
        })
        .schema((
            FileUpload::new("cover")
                .upload(documents())
                .move_files(true)
                .get_uploaded_file_name_for_storage_using(|_, _| async { Ok("cover".to_owned()) }),
            Action::new("save")
                .save_form_component_only("cover")
                .database_transaction(true)
                .after(|context| async move {
                    if context.request().header("x-halt").is_some() {
                        return Err(context.halt());
                    }
                    Ok(())
                }),
        ))
        .submit_using(|_, values: Value| async move {
            assert_eq!(values["cover"], "uploads/cover.png");
            Ok(())
        });
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let cover = upload(&app, "settings.cover").await;
        let cover = &cover.assert_status(201).json()["reference"];
        let request = common::call("settings.save", "action", json!({}), json!({"cover":cover}));
        app.post(METHODS)
            .header("x-halt", "true")
            .json(&request)
            .await
            .assert_ok()
            .assert_json_path("outcome", "halt");
        disk.assert_missing("uploads/cover.png").await;
        let saved = app
            .post(METHODS)
            .json(&request)
            .await
            .assert_ok()
            .assert_json_path("savedPaths", json!(["cover"]))
            .json();
        assert_eq!(saved["state"]["cover"], "uploads/cover.png");
        disk.assert_contents("uploads/cover.png", &image(4, 4, ImageFormat::Png))
            .await;
        app.post(METHODS)
            .json(common::submit(saved["state"].clone()))
            .await
            .assert_submitted();
        app.post(METHODS)
            .json(&request)
            .await
            .assert_errors(&["cover"]);
    })
    .await;
}

#[laravel::test]
async fn moving_files_can_be_retried_when_the_submit_handler_rejects_another_field() {
    let form = Form::new("settings")
        .schema((
            FileUpload::new("cover")
                .upload(documents())
                .move_files(true)
                .get_uploaded_file_name_for_storage_using(|_, _| async { Ok("cover".to_owned()) }),
            TextInput::new("title"),
        ))
        .submit_using(|_, values: Value| async move {
            assert_eq!(values["cover"], "uploads/cover.png");
            if values["title"] == "Taken" {
                return Err(InvalidInput::new().with("title", "Unavailable.").into());
            }
            Ok(())
        });
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let cover = upload(&app, "settings.cover").await;
        let cover = &cover.assert_status(201).json()["reference"];
        let submit = |title: &str| common::submit(json!({"cover": cover, "title": title}));
        app.post(METHODS)
            .json(submit("Taken"))
            .await
            .assert_errors(&["title"]);
        disk.assert_missing("uploads/cover.png").await;
        app.post(METHODS)
            .json(submit("Available"))
            .await
            .assert_submitted();
        disk.assert_contents("uploads/cover.png", &image(4, 4, ImageFormat::Png))
            .await;
        app.post(METHODS)
            .json(submit("Available"))
            .await
            .assert_errors(&["cover"]);
    })
    .await;
}

#[laravel::test]
async fn new_files_are_stored_by_default_and_moving_them_deletes_the_temporary_copy() {
    let submitted = Submitted::default();
    let form =
        submitted.form().schema([
            FileUpload::new("cover").upload(documents()),
            FileUpload::new("photo").upload(documents()).move_files(
                |context: Context| async move { Ok(context.request().header("x-move").is_some()) },
            ),
        ]);
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let temporary_files = async || {
            disk.all_files("filament-uploads")
                .try_collect::<Vec<_>>()
                .await
                .expect("files")
        };
        let cover = upload(&app, "settings.cover").await;
        let cover = &cover.assert_status(201).json()["reference"];
        let photo = upload(&app, "settings.photo").await;
        let photo = &photo.assert_status(201).json()["reference"];
        let body = common::submit(json!({ "cover": cover, "photo": photo }));

        app.post(METHODS).json(&body).await.assert_submitted();
        assert_eq!(temporary_files().await.len(), 2);
        app.post(METHODS)
            .header("x-move", "true")
            .json(&body)
            .await
            .assert_submitted();
        assert_eq!(temporary_files().await.len(), 1);
        let values = submitted.get().expect("submitted");
        for path in [&values["cover"], &values["photo"]] {
            let path = path.as_str().expect("stored path");
            assert!(path.starts_with("uploads/"));
            disk.assert_contents(path, &image(4, 4, ImageFormat::Png))
                .await;
        }
        app.post(METHODS)
            .json(&body)
            .await
            .assert_errors(&["photo"]);
    })
    .await;
}

#[laravel::test]
async fn the_current_schema_sets_type_size_count_and_ratio_limits_for_intake_and_submission() {
    let submitted = Submitted::default();
    let attachments = Section::new("Attachments").schema(|context: Context| async move {
        let badge = context.get("kind") == "badge";
        let policy = if badge {
            documents().accepted_file_types(["image/png"]).max_size(1)
        } else {
            documents().accepted_file_types(["image/png", "application/pdf"])
        };
        let files = FileUpload::new("files")
            .upload(policy)
            .store_files(false)
            .multiple(true)
            .max_files(if badge { 1 } else { 2 });
        Ok(Schema::new([if badge {
            files.image_aspect_ratio("1:1")
        } else {
            files
        }]))
    });
    let app = common::form_app(
        submitted
            .form()
            .schema((TextInput::new("kind").live(true), attachments)),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.1.schema.0.props.maxFiles", 2)
        .equals("page.schema.0.schema.1.schema.0.props.maxSize", 4)
        .equals("page.schema.0.schema.1.schema.0.props.image", json!(null));
    let badge = json!({"kind":"badge"});
    let response = app.post(METHODS).json(common::update("kind", &badge)).await;
    let props = &response.assert_ok().json()["schema"][1]["schema"][0]["props"];
    assert_eq!(props["acceptedFileTypes"], json!(["image/png"]));
    assert_eq!(props["maxFiles"], 1);
    assert_eq!(props["maxSize"], 1);
    // A ratio alone is checked on submission, without cropping in the browser.
    assert_eq!(props["image"], json!(null));

    app.scope(async || storage::fake("local"))
        .await
        .expect("disk");
    let upload = |state: &str, bytes| {
        app.post(METHODS)
            .header("x-filament-upload", "upload")
            .form([
                ("form", "settings"),
                ("component", "settings.files"),
                ("state", state),
            ])
            .attach("file", Attachment::from_data(bytes, "document.png"))
    };
    let submit = |files: Value| {
        app.post(METHODS)
            .json(common::submit(json!({"kind":"badge", "files":files})))
    };
    let square = image(4, 4, ImageFormat::Png);
    let mut oversized = square.clone();
    oversized.resize(1025, 0);
    for bytes in [b"%PDF-1.7".to_vec(), oversized] {
        upload(&badge.to_string(), bytes.clone())
            .await
            .assert_status(422);
        let accepted = upload("{}", bytes).await;
        let reference = &accepted.assert_status(201).json()["reference"];
        submit(json!([reference])).await.assert_errors(&["files"]);
    }
    let wide = upload("{}", image(8, 4, ImageFormat::Png)).await;
    let wide = &wide.assert_status(201).json()["reference"];
    submit(json!([wide])).await.assert_errors(&["files"]);
    let first = upload(&badge.to_string(), square.clone()).await;
    let second = upload("{}", square).await;
    let first = &first.assert_status(201).json()["reference"];
    let second = &second.assert_status(201).json()["reference"];
    submit(json!([first, second]))
        .await
        .assert_errors(&["files"]);
    assert_eq!(submitted.get(), None);
    submit(json!([first])).await.assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({"files":[wide,second]})))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn svg_editing_and_the_crop_prompt_leave_upload_types_and_required_ratios_enforced() {
    let submitted = Submitted::default();
    let upload = documents().accepted_file_types(["image/png"]);
    let form = submitted.form().schema([
        FileUpload::new("logo")
            .upload(upload.clone())
            .editable_svgs(true)
            .image_editor(true),
        FileUpload::new("cover")
            .upload(upload)
            .automatically_open_image_editor_for_aspect_ratio(true)
            .image_aspect_ratio("1:1"),
    ]);
    let app = common::form_app(form);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.image.editableSvgs", true)
        .equals(
            "page.schema.0.schema.0.props.image.automaticallyOpenImageEditorForAspectRatio",
            false,
        )
        .equals(
            "page.schema.0.schema.0.props.acceptedFileTypes",
            json!(["image/png"]),
        )
        .equals(
            "page.schema.0.schema.1.props.image.automaticallyOpenImageEditorForAspectRatio",
            true,
        )
        .equals("page.schema.0.schema.1.props.image.imageAspectRatio", 1.0)
        .equals("page.schema.0.schema.1.props.image.imageEditor", false);

    app.scope(async || {
        let _disk = storage::fake("local").expect("disk");
        app.post(METHODS)
            .header("x-filament-upload", "upload")
            .form([("component", "settings.logo")])
            .attach(
                "file",
                Attachment::from_data("<svg xmlns=\"http://www.w3.org/2000/svg\"/>", "logo.png")
                    .mime("image/png"),
            )
            .await
            .assert_status(422);
        let receive = |component| {
            app.post(METHODS)
                .header("x-filament-upload", "upload")
                .form([("component", component)])
                .attach(
                    "file",
                    Attachment::from_data(image(4, 3, ImageFormat::Png), "logo.png"),
                )
        };
        let response = receive("settings.logo").await;
        let reference = &response.assert_status(201).json()["reference"];
        let cover = receive("settings.cover").await.assert_status(201).json();
        app.post(METHODS)
            .json(common::submit(
                json!({ "logo": reference, "cover": cover["reference"] }),
            ))
            .await
            .assert_errors(&["cover"]);
        app.post(METHODS)
            .json(common::submit(
                json!({ "logo": reference, "cover": reference }),
            ))
            .await
            .assert_errors(&["cover"]);
        app.post(METHODS)
            .json(common::submit(json!({ "logo": reference, "cover": null })))
            .await
            .assert_submitted();
    })
    .await;
}

#[laravel::test]
async fn the_avatar_shortcut_sets_one_square_image_and_later_settings_replace_its_own() {
    let form = Form::new("settings").schema([
        FileUpload::new("portrait")
            .upload(documents())
            .multiple(true)
            .max_files(4)
            .automatically_upscale_images_when_resizing(true)
            .image_editor(true)
            .avatar(),
        FileUpload::new("thumbnail")
            .upload(documents())
            .avatar()
            .image_editor(true)
            .circle_cropper(true)
            .automatically_resize_images_to_width(300),
    ]);
    let app = common::form_app(form);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.multiple", false)
        .equals("page.schema.0.schema.0.props.maxFiles", 1)
        .equals("page.schema.0.schema.0.props.avatar", true)
        .equals("page.schema.0.schema.0.props.panelLayout", json!(null))
        .equals(
            "page.schema.0.schema.0.props.acceptedFileTypes",
            json!(["image/jpeg", "image/png", "image/webp"]),
        )
        .equals("page.schema.0.schema.0.props.image.imageAspectRatio", 1.0)
        .equals(
            "page.schema.0.schema.0.props.image.automaticallyCropImagesToAspectRatio",
            true,
        )
        .equals(
            "page.schema.0.schema.0.props.image.automaticallyResizeImagesToWidth",
            500,
        )
        .equals(
            "page.schema.0.schema.0.props.image.automaticallyResizeImagesToHeight",
            500,
        )
        .equals(
            "page.schema.0.schema.0.props.image.automaticallyResizeImagesMode",
            "cover",
        )
        .equals(
            "page.schema.0.schema.0.props.image.automaticallyUpscaleImagesWhenResizing",
            false,
        )
        .equals(
            "page.schema.0.schema.0.props.image.orientImagesFromExif",
            true,
        )
        .equals("page.schema.0.schema.0.props.image.imageEditor", true)
        .equals("page.schema.0.schema.0.props.image.circleCropper", false)
        .equals("page.schema.0.schema.1.props.image.imageEditor", true)
        .equals("page.schema.0.schema.1.props.image.circleCropper", true)
        .equals(
            "page.schema.0.schema.1.props.image.automaticallyResizeImagesToWidth",
            300,
        );
}

#[laravel::test]
async fn the_panel_checks_the_fields_limits_image_settings_and_policy_at_startup() {
    let form = Form::new("settings").schema([
        FileUpload::new("photos")
            .upload(documents())
            .avatar()
            .multiple(true)
            .max_files(2),
        FileUpload::new("cover")
            .upload(documents().accepted_file_types(["image/png", "application/pdf"]))
            .max_files(2)
            .min_files(3)
            .max_parallel_uploads(0)
            .image_aspect_ratio(["0:1", "1:1"])
            .automatically_crop_images_to_aspect_ratio(true)
            .automatically_resize_images_to_width(0),
    ]);
    let app = common::form_app(form);
    let error = app
        .boot()
        .await
        .expect_err("invalid upload configuration")
        .to_string();
    for problem in [
        "avatar()",
        "max_files()",
        "min_files()",
        "max_parallel_uploads()",
        "\"W:H\"",
        "exactly one image_aspect_ratio()",
        "dimensions must be positive",
        "JPEG, PNG and WebP",
    ] {
        assert!(error.contains(problem), "missing {problem}: {error}");
    }
}

#[laravel::test]
async fn unrelated_callbacks_do_not_defer_fixed_upload_errors_until_rendering() {
    let form = Form::new("settings").schema([FileUpload::new("photos")
        .upload(documents())
        .fetch_file_information(|_| async { Ok(true) })
        .multiple(|_| async { Ok(true) })
        .max_files(2)
        .min_files(3)
        .max_parallel_uploads(0)
        .automatically_resize_images_to_width(0)]);
    let error = common::form_app(form)
        .boot()
        .await
        .expect_err("invalid upload configuration")
        .to_string();

    assert!(error.contains("min_files() must not exceed max_files()"));
    assert!(error.contains("max_parallel_uploads() must be positive"));
    assert!(error.contains("dimensions must be positive"));
    assert!(!error.contains("must be one for a single file"));
}

#[laravel::test]
async fn upload_checks_wait_for_the_callbacks_they_depend_on() {
    let form = Form::new("settings").schema([FileUpload::new("photos")
        .upload(documents())
        .image()
        .multiple(|_| async { Ok(true) })
        .min_files(2)
        .automatically_crop_images_to_aspect_ratio(true)
        .image_aspect_ratio(|_| async { Ok(vec!["1:1".to_owned()]) })
        .automatically_resize_images_to_width(|_| async { Ok(480) })]);
    let app = common::form_app(form);
    app.boot().await.expect("closures are checked later");
    let response = app.get(PAGE).await;
    response.assert_status(200);
    response.assert_inertia().equals(
        "page.schema.0.schema.0.props.image.automaticallyResizeImagesToWidth",
        480,
    );
}

#[laravel::test]
async fn a_closure_setting_is_checked_when_it_is_evaluated() {
    let form = Form::new("settings").schema([FileUpload::new("cover")
        .upload(documents())
        .max_parallel_uploads(|_| async { Ok(0) })]);
    let app = common::form_app(form);
    app.boot().await.expect("closures are checked later");
    app.get(PAGE).await.assert_status(500);
}

#[laravel::test]
async fn a_fill_color_closure_must_return_a_color() {
    let form = Form::new("settings").schema([FileUpload::new("cover")
        .upload(documents())
        .image_editor(true)
        .image_editor_empty_fill_color(|_| async { Ok(String::new()) })]);
    let app = common::form_app(form);
    app.boot().await.expect("closures are checked later");
    app.get(PAGE).await.assert_status(500);
}

#[test]
#[should_panic(expected = "accepted_file_types() needs at least one MIME type")]
fn a_policy_needs_accepted_file_types() {
    let _ = Upload::new("documents").accepted_file_types(Vec::<String>::new());
}

#[test]
#[should_panic(expected = "accepted_file_types() needs at least one MIME type")]
fn a_field_needs_accepted_file_types() {
    let _ = FileUpload::new("cover").accepted_file_types(Vec::<String>::new());
}

#[test]
#[should_panic(expected = "mime_type_map() needs at least one extension")]
fn extension_hints_cannot_be_empty() {
    let _ = FileUpload::new("cover").mime_type_map(Prop::fixed(BTreeMap::new()));
}

#[test]
#[should_panic(expected = "image_aspect_ratio() needs at least one ratio")]
fn image_aspect_ratios_cannot_be_empty() {
    let _ = FileUpload::new("cover").image_aspect_ratio(Vec::<String>::new());
}

#[test]
#[should_panic(expected = "image_editor_aspect_ratio_options() needs at least one ratio")]
fn editor_aspect_ratio_options_cannot_hold_an_empty_ratio() {
    let _ = FileUpload::new("cover").image_editor_aspect_ratio_options(["16:9", ""]);
}

#[test]
#[should_panic(expected = "image_editor_empty_fill_color() needs a color")]
fn the_fill_color_cannot_be_empty() {
    let _ = FileUpload::new("cover").image_editor_empty_fill_color("");
}

#[laravel::test]
async fn extension_hints_must_use_lowercase_ascii_letters_or_digits_and_an_accepted_type() {
    for mapping in [
        ("", "image/png"),
        (".png", "image/png"),
        ("PNG", "image/png"),
        ("pñg", "image/png"),
        ("jpg", "image/jpeg"),
    ] {
        let form = Form::new("settings").schema([FileUpload::new("cover")
            .mime_type_map([mapping])
            .upload(documents().accepted_file_types(["image/png"]))]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("invalid mapping");
        assert!(error.to_string().contains("mime_type_map()"));
    }
}

#[laravel::test]
async fn the_panel_rejects_incompatible_svg_editing_and_automatic_cropping_settings() {
    let cases: [(Configure, &str, &str); 5] = [
        (
            |field| field.editable_svgs(true).image_editor(false),
            "image/png",
            "image_editor(true)",
        ),
        (
            |field| field.image_editor(true).editable_svgs(true),
            "image/jpeg",
            "image/png",
        ),
        (
            |field| field.automatically_open_image_editor_for_aspect_ratio(true),
            "image/png",
            "exactly one image_aspect_ratio()",
        ),
        (
            |field| {
                field
                    .image_aspect_ratio(["1:1", "4:3"])
                    .automatically_crop_images_to_aspect_ratio(true)
            },
            "image/png",
            "exactly one image_aspect_ratio()",
        ),
        (
            |field| field.image_editor(true),
            "application/pdf",
            "JPEG, PNG and WebP",
        ),
    ];
    for (configure, mime_type, problem) in cases {
        let form = Form::new("settings").schema([configure(
            FileUpload::new("cover").upload(documents().accepted_file_types([mime_type])),
        )]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("invalid image settings");
        assert!(
            error.to_string().contains(problem),
            "missing {problem}: {error}"
        );
    }
}

#[laravel::test]
async fn browser_image_dimensions_must_be_positive() {
    let cases: [Configure; 2] = [
        |field| field.automatically_resize_images_to_width(0),
        |field| field.automatically_resize_images_to_height(0),
    ];
    for configure in cases {
        let form =
            Form::new("settings").schema([configure(FileUpload::new("cover").upload(documents()))]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("invalid image dimensions");
        assert!(error.to_string().contains("dimensions must be positive"));
    }
}

#[laravel::test]
async fn every_image_ratio_needs_positive_finite_width_and_height() {
    let cases: [Configure; 5] = [
        |field| field.image_aspect_ratio("16x9"),
        |field| field.image_aspect_ratio("0:1"),
        |field| field.image_aspect_ratio(["1:1", "inf:1"]),
        |field| {
            field
                .image_editor(true)
                .image_editor_aspect_ratio_options(["1:-1"])
        },
        |field| {
            field
                .image_editor(true)
                .image_editor_free_aspect_ratio(true)
                .image_editor_aspect_ratio_options(["NaN:1"])
        },
    ];
    for configure in cases {
        let form =
            Form::new("settings").schema([configure(FileUpload::new("cover").upload(documents()))]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("invalid ratios");
        assert!(error.to_string().contains("\"W:H\""), "{error}");
    }
}

#[derive(Deserialize)]
struct Cover {
    cover: String,
}

#[laravel::test]
async fn only_a_valid_form_can_store_a_checked_file_and_only_moving_deletes_the_temporary_source() {
    let upload = documents()
        .scope_using(|context| async move {
            assert!(context.subject_type().is_some());
            if context.request().header("x-filament-upload").is_none() {
                assert!(context.get("cover").is_string());
            }
            Ok(context.request().header("x-owner").map(str::to_owned))
        })
        .resolve_existing_using(|_, reference| async move {
            Ok((reference == "saved").then(|| "saved.png".to_owned()))
        });
    let form = Form::new("settings")
        .subject(json!({ "id": 42 }))
        .schema([FileUpload::new("cover")
            .upload(upload)
            .store_files(false)
            .required(true)
            .validated(false)])
        .submit_using(|context, input: Cover| async move {
            assert!(context.subject_type().is_some());
            let upload = context.upload("settings.cover")?;
            if context.request().header("x-action") == Some("move") {
                let path = upload.r#move(&input.cover).await?;
                if input.cover == "saved" {
                    assert_eq!(path, "saved.png");
                }
            } else {
                upload.store(&input.cover).await?;
            }
            Ok(())
        });
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let bytes = image(4, 3, ImageFormat::Png);
        let response = app
            .post(METHODS)
            .header("x-filament-upload", "upload")
            .form([("component", "settings.cover")])
            .header("x-owner", "member")
            .attach("file", Attachment::from_data(bytes.clone(), "source.png"))
            .await;
        let reference = &response.assert_status(201).json()["reference"];
        let body = common::submit(json!({ "cover": reference }));
        let temporary = disk
            .all_files("")
            .try_next()
            .await
            .expect("files")
            .expect("temporary file");
        app.post(METHODS)
            .json(&body)
            .await
            .assert_errors(&["cover"]);
        app.post(METHODS)
            .header("x-owner", "other")
            .json(&body)
            .await
            .assert_errors(&["cover"]);
        assert_eq!(
            disk.all_files("")
                .try_collect::<Vec<_>>()
                .await
                .expect("files"),
            [temporary.as_str()]
        );

        let submit = || app.post(METHODS).header("x-owner", "member");
        let move_file = || submit().header("x-action", "move");
        disk.put("uploads", "blocked").await.expect("block writes");
        move_file().json(&body).await.assert_status(500);
        disk.assert_contents(&temporary, &bytes).await;
        disk.delete("uploads").await.expect("allow writes");

        submit().json(&body).await.assert_submitted();
        disk.assert_contents(&temporary, &bytes).await;
        move_file().json(&body).await.assert_submitted();
        disk.assert_missing(&temporary).await;
        submit().json(&body).await.assert_errors(&["cover"]);
        disk.put("saved.png", bytes.clone())
            .await
            .expect("existing file");
        move_file()
            .json(common::submit(json!({ "cover": "saved" })))
            .await
            .assert_submitted();
        disk.assert_contents("saved.png", &bytes).await;
        let copies: Vec<_> = disk
            .all_files("uploads")
            .try_collect()
            .await
            .expect("copies");
        assert_eq!(copies.len(), 2);
        for path in copies {
            disk.assert_contents(&path, &bytes).await;
        }
    })
    .await;
}

#[laravel::test]
async fn a_form_without_a_handler_or_persistence_only_validates_its_files() {
    let app = common::form_app(
        Form::new("settings").schema([
            FileUpload::new("cover")
                .upload(documents())
                .store_files(true),
            FileUpload::new("photo")
                .upload(documents())
                .save_uploaded_file_using(|_, _| async {
                    panic!("validation must not process files")
                }),
        ]),
    );
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let cover = upload(&app, "settings.cover").await;
        let photo = upload(&app, "settings.photo").await;
        let cover = &cover.assert_status(201).json()["reference"];
        let photo = &photo.assert_status(201).json()["reference"];
        app.post(METHODS)
            .json(common::submit(json!({"cover":photo})))
            .await
            .assert_errors(&["cover"]);
        app.post(METHODS)
            .json(common::submit(json!({"cover":cover, "photo":photo})))
            .await
            .assert_submitted();
        assert!(
            disk.all_files("uploads")
                .try_next()
                .await
                .expect("files")
                .is_none()
        );
    })
    .await;
}

#[laravel::test]
async fn only_a_successful_validation_for_submission_stores_paths_and_processes_new_references() {
    let submitted = Submitted::default();
    let calls = Arc::new(AtomicUsize::new(0));
    let processed = Arc::clone(&calls);
    let policy = documents().resolve_existing_using(|_, reference| async move {
        Ok((reference == "saved").then(|| "old/photo.png".to_owned()))
    });
    let cover = FileUpload::new("cover")
        .upload(
            policy
                .clone()
                .get_uploaded_file_name_for_storage_using(|_, _| async { Ok("cover".to_owned()) }),
        )
        .move_files(true)
        .store_files(true);
    let photos = FileUpload::new("photos")
        .upload(policy)
        .multiple(true)
        .with_file_names(true)
        .store_files(true)
        .save_uploaded_file_using(move |context, reference| {
            let count = processed.fetch_add(1, Ordering::SeqCst);
            async move {
                let file = context.current_upload()?.temporary(&reference).await?;
                assert_eq!(file.mime_type, "image/png");
                assert_eq!(context.get("title"), "Draft");
                context.set("title", "isolated");
                Ok(format!("photo-{count}"))
            }
        });
    let preview = Action::new("preview")
        .validate_parent_form(true)
        .action(Method::write(|context, _: Value| async move {
            Ok(context.parent_data().cloned())
        }));
    let app = common::form_app(submitted.form().schema((
        cover,
        photos,
        TextInput::new("title").required(true),
        preview,
    )));
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let bytes = image(4, 4, ImageFormat::Png);
        disk.put("old/photo.png", bytes.clone())
            .await
            .expect("photo");
        let cover = upload(&app, "settings.cover").await;
        let first = upload(&app, "settings.photos").await;
        let second = upload(&app, "settings.photos").await;
        let mut values = json!({
            "cover": cover.assert_status(201).json()["reference"],
            "photos": [
                {"reference": second.assert_status(201).json()["reference"], "name":"second"},
                {"reference":"saved", "name":"old"},
                {"reference": first.assert_status(201).json()["reference"], "name":"first"}
            ]
        });
        app.post(METHODS)
            .json(common::submit(values.clone()))
            .await
            .assert_errors(&["title"]);
        values["title"] = json!("Draft");
        let mut action = common::call("settings.preview", "action", json!({}), values.clone());
        action["form"] = json!("settings");
        app.post(METHODS)
            .json(action)
            .await
            .assert_ok()
            .assert_json_path("result", values.clone());
        assert_eq!(submitted.get(), None);
        assert_eq!(calls.load(Ordering::SeqCst), 0);
        disk.assert_missing("uploads/cover.png").await;
        app.post(METHODS)
            .json(common::submit(values.clone()))
            .await
            .assert_submitted();
        values["cover"] = json!("uploads/cover.png");
        values["photos"][0]["reference"] = json!("photo-0");
        values["photos"][2]["reference"] = json!("photo-1");
        assert_eq!(submitted.get(), Some(values));
        assert_eq!(calls.load(Ordering::SeqCst), 2);
        disk.assert_contents("uploads/cover.png", &bytes).await;
    })
    .await;
}

#[laravel::test]
async fn automatic_storage_preserves_names_order_and_empty_values_and_never_trusts_paths() {
    let submitted = Submitted::default();
    let policy = documents()
        .resolve_existing_using(|_, reference| async move {
            Ok((reference == "saved").then(|| "old/photo.png".to_owned()))
        })
        .get_uploaded_file_name_for_storage_using(|_, _| async { Ok("fresh".to_owned()) });
    let app = common::form_app(
        submitted.form().schema((
            FileUpload::new("photos")
                .upload(policy.clone())
                .store_files(true)
                .multiple(true)
                .with_file_names(true),
            FileUpload::new("cover")
                .upload(documents())
                .store_files(true),
            FileUpload::new("original")
                .upload(policy)
                .save_uploaded_file_using(|_, _| async { panic!("disabled processor") })
                .store_files(false),
        )),
    );
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let bytes = image(4, 4, ImageFormat::Png);
        disk.put("old/photo.png", bytes.clone())
            .await
            .expect("photo");
        let photo = upload(&app, "settings.photos").await;
        let original = upload(&app, "settings.original").await;
        let mut values = json!({
            "photos":[
                {"reference":"saved", "name":"old"},
                {"reference": photo.assert_status(201).json()["reference"], "name":"client.php"}
            ],
            "cover":"old/photo.png",
            "original":original.assert_status(201).json()["reference"]
        });
        app.post(METHODS)
            .json(common::submit(values.clone()))
            .await
            .assert_errors(&["cover"]);
        disk.assert_missing("uploads/fresh.png").await;
        values["cover"] = Value::Null;
        app.post(METHODS)
            .json(common::submit(values.clone()))
            .await
            .assert_submitted();
        values["photos"][1]["reference"] = json!("uploads/fresh.png");
        assert_eq!(submitted.get(), Some(values));
        disk.assert_contents("uploads/fresh.png", &bytes).await;
        app.post(METHODS)
            .json(common::submit(json!({"photos":[]})))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.get(),
            Some(json!({"photos":[], "cover":null, "original":null}))
        );
        disk.assert_contents("old/photo.png", &bytes).await;
    })
    .await;
}

#[laravel::test]
async fn custom_storage_requires_a_durable_id_before_calling_the_form_handler() {
    let submitted = Submitted::default();
    let field = FileUpload::new("cover")
        .upload(documents())
        .save_uploaded_file_using(|context, reference| async move {
            match context.request().header("x-result") {
                Some("temporary") => Ok(reference),
                Some("failure") => Err(laravel::Error::msg("processing failed")),
                Some("blank") => Ok(" ".to_owned()),
                _ => Ok("stage:ticket".to_owned()),
            }
        });
    let app = common::form_app(submitted.form().schema([field]));
    app.scope(async || storage::fake("local"))
        .await
        .expect("disk");
    let cover = upload(&app, "settings.cover").await;
    let body = common::submit(json!({"cover": cover.assert_status(201).json()["reference"]}));
    for result in ["temporary", "failure", "blank", "staging"] {
        app.post(METHODS)
            .header("x-result", result)
            .json(&body)
            .await
            .assert_status(500);
    }
    assert_eq!(submitted.get(), None);
}

#[laravel::test]
async fn filled_files_show_and_submit_without_a_policy_in_any_repeater_item_but_other_paths_are_denied()
 {
    let submitted = Submitted::default();
    let form = submitted
        .form()
        .fill_using(|_| async {
            Ok(json!({
                "cover": "covers/a.png",
                "rows": [{ "photo": "rows/b.png" }, { "photo": "rows/c.png" }],
                "groups": [{ "items": [{ "photo": "groups/d.png" }] }]
            }))
        })
        .schema((
            FileUpload::new("cover").upload(documents()),
            Repeater::new("rows").schema([FileUpload::new("photo").upload(documents())]),
            Repeater::new("groups").schema([
                Repeater::new("items").schema([FileUpload::new("photo").upload(documents())])
            ]),
        ));
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        for path in [
            "covers/a.png",
            "rows/b.png",
            "rows/c.png",
            "groups/d.png",
            "secret.png",
        ] {
            disk.put(path, image(4, 4, ImageFormat::Png))
                .await
                .expect("file");
        }
        let metadata = |component: &str, reference: &str, state: Value| {
            app.post(METHODS)
                .header("x-filament-upload", "metadata")
                .json(json!({ "component": component, "reference": reference, "state": state }))
        };

        let response = metadata("settings.cover", "covers/a.png", json!({})).await;
        assert_eq!(response.assert_ok().json()["mimeType"], json!("image/png"));
        metadata("settings.cover", "secret.png", json!({}))
            .await
            .assert_status(404);
        // Items match in any order: a value filled in one item may move to another.
        metadata(
            "settings.rows.moved.photo",
            "rows/c.png",
            json!({ "rows": ["moved"] }),
        )
        .await
        .assert_ok();
        metadata("settings.cover", "rows/c.png", json!({}))
            .await
            .assert_status(404);
        metadata(
            "settings.groups.outer.items.inner.photo",
            "groups/d.png",
            json!({ "groups": ["outer"], "groups.outer.items": ["inner"] }),
        )
        .await
        .assert_ok();

        let state = json!({
            "cover": "covers/a.png",
            "rows": ["moved", "added"],
            "rows.moved.photo": "rows/c.png",
            "rows.added.photo": "secret.png"
        });
        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_errors(&["rows.added.photo"])
            .assert_no_errors(&["cover", "rows.moved.photo"]);
        assert_eq!(submitted.get(), None);
        let state = json!({
            "cover": "covers/a.png",
            "rows": ["moved"],
            "rows.moved.photo": "rows/c.png",
            "groups": ["outer"],
            "groups.outer.items": ["inner"],
            "groups.outer.items.inner.photo": "groups/d.png"
        });
        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.get(),
            Some(json!({
                "cover": "covers/a.png",
                "rows": [{ "photo": "rows/c.png" }],
                "groups": [{ "items": [{ "photo": "groups/d.png" }] }]
            }))
        );
    })
    .await;
}

#[laravel::test]
async fn a_dialog_form_does_not_trust_files_it_fills_from_browser_arguments() {
    let editor = Form::new("editor")
        .fill_using(|context| async move {
            Ok(json!({ "cover": context.arguments().get("cover").cloned() }))
        })
        // The startup checks reject uploads in dialogs, but don't run schema callbacks.
        .schema([Section::new("Cover").schema(|_| async {
            Ok(vec![Component::from(
                FileUpload::new("cover").upload(documents()),
            )])
        })])
        .submit_using(|_, _: Value| async { Ok(()) });
    let app =
        common::form_app(Form::new("settings").surface("edit", Modal::new().schema([editor])));
    app.scope(async || {
        storage::fake("local")
            .expect("disk")
            .put("secret.png", image(4, 4, ImageFormat::Png))
            .await
            .expect("file");
        let arguments = json!({ "cover": "secret.png" });
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings",
                "surface",
                json!({
                    "surface": "edit", "key": "edit", "mount": arguments,
                    "request": common::call("editor", "submit", arguments, json!({ "cover": "secret.png" }))
                }),
                json!({}),
            ))
            .await;
        let body = response.assert_ok().json();
        assert!(
            body["result"]["errors"].get("cover").is_some(),
            "the copied path was trusted: {body}"
        );
    })
    .await;
}

#[laravel::test]
async fn a_filled_custom_storage_id_is_accepted_without_reading_a_disk_file_of_that_name() {
    let submitted = Submitted::default();
    let form = submitted
        .form()
        .fill_using(|_| async { Ok(json!({ "avatar": "42" })) })
        .schema([FileUpload::new("avatar")
            .upload(documents())
            .save_uploaded_file_using(|_, _| async { Ok("43".to_owned()) })]);
    let app = common::form_app(form);
    app.scope(async || {
        // A readable image named like the ID: previewing it would show the wrong file.
        storage::fake("local")
            .expect("disk")
            .put("42", image(4, 4, ImageFormat::Png))
            .await
            .expect("file");
        app.post(METHODS)
            .header("x-filament-upload", "metadata")
            .json(json!({ "component": "settings.avatar", "reference": "42" }))
            .await
            .assert_status(404);
        app.post(METHODS)
            .json(common::submit(json!({ "avatar": "42" })))
            .await
            .assert_submitted();
        assert_eq!(submitted.get(), Some(json!({ "avatar": "42" })));
        app.post(METHODS)
            .json(common::submit(json!({ "avatar": "41" })))
            .await
            .assert_errors(&["avatar"]);
    })
    .await;
}

#[laravel::test]
async fn a_multiple_upload_checks_every_name_and_reference_before_submitting_the_ordered_list() {
    let submitted = Submitted::default();
    let calls = Arc::new(AtomicUsize::new(0));
    let lookups = Arc::clone(&calls);
    let upload = documents()
        .resolve_existing_using(move |_, reference| {
            lookups.fetch_add(1, Ordering::Relaxed);
            async move {
                Ok(matches!(reference.as_str(), "a" | "b").then(|| format!("{reference}.png")))
            }
        })
        .thumbnail_url_using(|_, _| async { panic!("validation must not generate thumbnails") })
        .preview_url_using(|_, _| async { panic!("validation must not generate links") });
    let form = submitted.form().schema([FileUpload::new("photos")
        .upload(upload)
        .store_files(false)
        .multiple(true)
        .min_files(1)
        .max_files(2)
        .with_file_names(true)]);
    let app = common::form_app(form);
    let first = json!({ "reference": "b", "name": "é".repeat(127) + "!" });
    let second = json!({ "reference": "a", "name": "photo.png" });
    for files in [
        json!(null),
        json!([]),
        first.clone(),
        json!([first, second, { "reference": "c", "name": "c" }]),
        json!([first, { "reference": "b", "name": "duplicate" }]),
        json!([first, "a"]),
        json!([first, { "reference": "a", "name": "a", "extra": true }]),
        json!([first, { "reference": 3, "name": "a" }]),
        json!([first, { "reference": "a" }]),
    ] {
        app.post(METHODS)
            .json(common::submit(json!({ "photos": files })))
            .await
            .assert_errors(&["photos"]);
    }
    for name in [
        "",
        "  ",
        "dir/name",
        "dir\\name",
        "line\nbreak",
        "\u{7f}",
        &"é".repeat(128),
    ] {
        app.post(METHODS)
            .json(common::submit(
                json!({ "photos": [first, { "reference": "a", "name": name }] }),
            ))
            .await
            .assert_errors(&["photos"]);
    }
    assert_eq!(calls.load(Ordering::Relaxed), 0);

    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        for path in ["a.png", "b.png"] {
            disk.put(path, image(2, 2, ImageFormat::Png))
                .await
                .expect("photo");
        }
        app.post(METHODS)
            .json(common::submit(
                json!({ "photos": [first, { "reference": "missing", "name": "a" }] }),
            ))
            .await
            .assert_errors(&["photos"]);
        assert_eq!(submitted.get(), None);
        let values = json!({ "photos": [first, second] });
        app.post(METHODS)
            .json(common::submit(values.clone()))
            .await
            .assert_submitted();
        assert_eq!(submitted.get(), Some(values));
        assert_eq!(calls.load(Ordering::Relaxed), 4);
    })
    .await;
}

#[laravel::test]
async fn a_protected_reference_opted_into_submission_still_needs_authorization() {
    let submitted = Submitted::default();
    let form = submitted
        .form()
        // A filled existing file is trusted, but a filled temporary reference may have expired.
        .fill_using(|_| async { Ok(json!({ "cover": "tmp:unavailable" })) })
        .schema([FileUpload::new("cover")
            .upload(documents())
            .disabled(true)
            .submitted_when_disabled(true)
            .validated(false)]);
    let app = common::form_app(form);
    app.post(METHODS)
        .json(common::submit(json!({ "cover": null })))
        .await
        .assert_errors(&["cover"]);
    assert_eq!(submitted.get(), None);
}

#[laravel::test]
async fn storing_submits_existing_values_unchanged_even_from_a_disabled_field() {
    let submitted = Submitted::default();
    let policy = documents().resolve_existing_using(|_, reference| async move {
        Ok((reference == "saved").then(|| "old/photo.png".to_owned()))
    });
    let form = submitted
        .form()
        .fill_using(|_| async { Ok(json!({ "locked": "saved" })) })
        .schema((
            FileUpload::new("cover").upload(policy.clone()),
            FileUpload::new("photo")
                .upload(policy.clone())
                .move_files(true),
            FileUpload::new("locked")
                .upload(policy)
                .disabled(true)
                .submitted_when_disabled(true),
        ));
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        disk.put("old/photo.png", image(4, 4, ImageFormat::Png))
            .await
            .expect("photo");
        app.post(METHODS)
            .json(common::submit(
                json!({ "cover": "saved", "photo": "saved", "locked": "forged" }),
            ))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.get(),
            Some(json!({ "cover": "saved", "photo": "saved", "locked": "saved" }))
        );
        assert_eq!(
            disk.all_files("")
                .try_collect::<Vec<_>>()
                .await
                .expect("files"),
            ["old/photo.png"]
        );
    })
    .await;
}

#[laravel::test]
async fn image_ratios_must_be_plain_positive_decimals() {
    let cases: [Configure; 7] = [
        |field| field.image_aspect_ratio(" 1:1"),
        |field| field.image_aspect_ratio("+1:1"),
        |field| field.image_aspect_ratio("1e2:1"),
        |field| field.image_aspect_ratio("1.:1"),
        |field| field.image_aspect_ratio(".5:1"),
        |field| field.image_aspect_ratio("0.0:1"),
        |field| field.image_aspect_ratio("1:1:1"),
    ];
    for configure in cases {
        let form =
            Form::new("settings").schema([configure(FileUpload::new("cover").upload(documents()))]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("invalid ratio");
        assert!(error.to_string().contains("\"W:H\""), "{error}");
    }
    let form = Form::new("settings").schema([FileUpload::new("cover")
        .upload(documents())
        .image_aspect_ratio(["1.5:1", "16:9", "007:3"])]);
    common::form_app(form).boot().await.expect("valid ratios");
}

#[laravel::test]
async fn dimension_rules_fail_non_images_and_keep_each_fields_results_apart() {
    let submitted = Submitted::default();
    let upload = documents()
        .accepted_file_types(["image/png", "application/pdf"])
        .resolve_existing_using(|_, reference| async move { Ok(Some(reference)) });
    let form = submitted.form().schema((
        FileUpload::new("wide")
            .upload(upload.clone())
            .rules([Rule::from(Dimensions::new().min_width(8))])
            .validation_messages([("dimensions", "Too narrow.")]),
        FileUpload::new("narrow")
            .upload(upload.clone())
            .rules([Rule::from(Dimensions::new().max_width(4))])
            .validation_messages([("dimensions", "Too wide.")]),
        FileUpload::new("inverted")
            .upload(upload)
            .rules([Rule::from(Dimensions::new().min_height(5).max_height(4))]),
    ));
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        disk.put("small.png", image(4, 4, ImageFormat::Png))
            .await
            .expect("image");
        disk.put("large.png", image(8, 8, ImageFormat::Png))
            .await
            .expect("image");
        disk.put("document.pdf", b"%PDF-1.7".to_vec())
            .await
            .expect("document");
        let submit = |values: Value| app.post(METHODS).json(common::submit(values));
        submit(json!({ "wide": "large.png", "narrow": "small.png" }))
            .await
            .assert_submitted();
        let response = submit(json!({ "wide": "small.png", "narrow": "small.png" })).await;
        assert_eq!(
            response.assert_errors(&["wide"]).json()["errors"],
            json!({ "wide": "Too narrow." })
        );
        submit(json!({ "wide": "large.png", "narrow": "document.pdf" }))
            .await
            .assert_errors(&["narrow"]);
        submit(json!({ "inverted": "small.png" }))
            .await
            .assert_status(500);
    })
    .await;
}

#[laravel::test]
async fn custom_storage_preserves_a_disabled_fields_authorized_id_but_cannot_process_a_new_file() {
    let submitted = Submitted::default();
    let policy = documents().resolve_existing_using(|context, reference| async move {
        assert_eq!(context.upload_scope(), Some("member"));
        Ok(
            (reference == "saved" && context.request().header("x-owner") == Some("member"))
                .then(|| "saved.png".to_owned()),
        )
    });
    let field = FileUpload::new("cover")
        .upload(policy)
        .disabled(|context: Context| async move {
            Ok(context.request().header("x-filament-upload").is_none())
        })
        .submitted_when_disabled(true)
        .save_uploaded_file_using(|_, _| async {
            panic!("a disabled field must never process files")
        });
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|context| async move {
                Ok(json!({"cover":context.request().header("x-saved").unwrap_or("saved")}))
            })
            .schema([field]),
    );
    app.scope(async || {
        storage::fake("local")
            .expect("disk")
            .put("saved.png", image(4, 4, ImageFormat::Png))
            .await
            .expect("photo");
    })
    .await;
    let response = upload(&app, "settings.cover").await;
    let reference = response.assert_status(201).json()["reference"]
        .as_str()
        .expect("reference")
        .to_owned();
    let submit = || {
        app.post(METHODS)
            .json(common::submit(json!({"cover":"forged"})))
    };
    submit()
        .header("x-saved", &reference)
        .await
        .assert_status(403);
    assert_eq!(submitted.get(), None);
    // The filled ID needs no policy to be kept.
    submit().await.assert_submitted();
    submit()
        .header("x-owner", "member")
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({"cover":"saved"})));
}

#[laravel::test]
async fn a_protected_file_validates_but_cannot_be_stored_by_a_field_or_form_handler() {
    for (hidden, status) in [(true, 404), (false, 403)] {
        let checked = Arc::new(AtomicUsize::new(0));
        let reads = Arc::clone(&checked);
        let policy = documents().resolve_existing_using(move |_, reference| {
            assert_eq!(reference, "saved");
            reads.fetch_add(1, Ordering::SeqCst);
            async { Ok(Some("saved.png".to_owned())) }
        });
        let field = FileUpload::new("cover")
            .upload(policy)
            .store_files(false)
            .submitted_when_hidden(true)
            .submitted_when_disabled(true)
            .submit_using(|context, value| async move {
                if context.request().header("x-store") == Some("field") {
                    context
                        .current_upload()?
                        .store(value.as_str().expect("reference"))
                        .await?;
                }
                Ok(value)
            });
        let form = Form::new("settings")
            .fill_using(|_| async { Ok(json!({"cover":"saved"})) })
            .schema([Section::new("Photo")
                .hidden(hidden)
                .disabled(!hidden)
                .schema([field])])
            .submit_using(|context, values: Cover| async move {
                if context.request().header("x-store") == Some("form") {
                    context
                        .upload("settings.cover")?
                        .store(&values.cover)
                        .await?;
                }
                Ok(())
            });
        let app = common::form_app(form);
        app.scope(async || {
            storage::fake("local")
                .expect("disk")
                .put("saved.png", image(1, 1, ImageFormat::Png))
                .await
                .expect("saved image");
        })
        .await;
        for handler in ["field", "form"] {
            app.post(METHODS)
                .header("x-store", handler)
                .json(common::submit(json!({"cover":"forged"})))
                .await
                .assert_status(status);
        }
        // The filled value needs no check, so only the denied stores could have read it.
        assert_eq!(checked.load(Ordering::SeqCst), 0);
    }
}

#[laravel::test]
async fn the_field_checks_image_headers_and_accepts_only_configured_ratios_with_pixel_rounding() {
    let submitted = Submitted::default();
    let upload = documents().resolve_existing_using(|_, _| async { Ok(Some("cover".to_owned())) });
    let form = submitted.form().schema([FileUpload::new("cover")
        .upload(upload)
        .store_files(false)
        .image_editor(true)
        .image_aspect_ratio("1:1")
        .image_aspect_ratio(["16:9", "4:3"])
        .validation_messages([("dimensions", "Choose a wide image.")])]);
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let values = json!({ "cover": "current" });
        let body = common::submit(values.clone());
        for bytes in [
            b"\x89PNG\r\n\x1a\n\0\0\0\rIHDR".to_vec(),
            image(8, 8, ImageFormat::Png),
            image(100, 58, ImageFormat::Jpeg),
        ] {
            disk.put("cover", bytes).await.expect("invalid image");
            let response = app.post(METHODS).json(&body).await;
            assert_eq!(
                response.assert_errors(&["cover"]).json()["errors"]["cover"],
                "Choose a wide image."
            );
        }
        assert_eq!(submitted.get(), None);
        for bytes in [
            image(8, 5, ImageFormat::Png),
            image(100, 56, ImageFormat::Jpeg),
            image(100, 75, ImageFormat::Png),
        ] {
            disk.put("cover", bytes).await.expect("wide image");
            app.post(METHODS).json(&body).await.assert_submitted();
            assert_eq!(submitted.get(), Some(values.clone()));
        }
    })
    .await;
}

#[laravel::test]
async fn webp_requires_opt_in_and_ratios_and_dimension_rules_check_the_uploaded_header() {
    let submitted = Submitted::default();
    let upload = documents().accepted_file_types(["image/webp"]);
    let form = submitted.form().schema([FileUpload::new("cover")
        .upload(upload)
        .image_aspect_ratio(["1:1", "2:1"])
        .rules([Rule::from(Dimensions::new().min_width(12).max_height(16))])]);
    let defaults = Form::new("settings").schema([FileUpload::new("cover").upload(documents())]);
    let app = common::app([
        Panel::new("admin").pages([Page::new("settings").content([form])]),
        Panel::new("other").pages([Page::new("settings").content([defaults])]),
    ]);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.image", json!(null))
        .equals(
            "page.schema.0.schema.0.props.acceptedFileTypes",
            json!(["image/webp"]),
        );

    app.scope(async || {
        let _disk = storage::fake("local").expect("disk");
        app.post("/other/settings")
            .header("x-filament-upload", "upload")
            .form([("component", "settings.cover")])
            .attach(
                "file",
                Attachment::from_data(image(12, 12, ImageFormat::WebP), "cover.webp"),
            )
            .await
            .assert_status(422);

        for (bytes, valid) in [
            (b"RIFF0000WEBP".to_vec(), false),
            (image(11, 11, ImageFormat::WebP), false),
            (image(17, 17, ImageFormat::WebP), false),
            (image(16, 12, ImageFormat::WebP), false),
            (image(12, 12, ImageFormat::WebP), true),
            (image(32, 16, ImageFormat::WebP), true),
        ] {
            let file = app
                .post(METHODS)
                .header("x-filament-upload", "upload")
                .form([("component", "settings.cover")])
                .attach("file", Attachment::from_data(bytes, "cover.webp"))
                .await
                .assert_status(201)
                .json();
            assert_eq!(file["mimeType"], "image/webp");
            let response = app
                .post(METHODS)
                .json(common::submit(json!({ "cover": file["reference"] })))
                .await;
            if valid {
                response.assert_submitted();
            } else {
                response.assert_errors(&["cover"]);
            }
        }
    })
    .await;
}

#[laravel::test]
async fn dimension_rules_apply_to_existing_files_and_pass_on_other_fields() {
    let submitted = Submitted::default();
    let upload = documents().resolve_existing_using(|_, _| async { Ok(Some("cover".to_owned())) });
    let dimensions = Dimensions::new()
        .min_width(12)
        .max_width(12)
        .min_height(8)
        .max_height(10);
    let form = submitted.form().schema((
        FileUpload::new("cover")
            .upload(upload)
            .image_editor(true)
            .rules([Rule::from(dimensions)])
            .validation_messages([("dimensions", "Choose another size.")]),
        TextInput::new("title").rules([Rule::from(Dimensions::new().min_width(1000))]),
    ));
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let body = common::submit(json!({ "cover": "current", "title": "Draft" }));
        for (width, height) in [(11, 8), (13, 10), (12, 7), (12, 11)] {
            disk.put("cover", image(width, height, ImageFormat::Png))
                .await
                .expect("outside limits");
            let response = app.post(METHODS).json(&body).await;
            assert_eq!(
                response.assert_errors(&["cover"]).json()["errors"],
                json!({ "cover": "Choose another size." })
            );
        }
        for height in [8, 10] {
            disk.put("cover", image(12, height, ImageFormat::Png))
                .await
                .expect("at limit");
            app.post(METHODS).json(&body).await.assert_submitted();
        }
    })
    .await;
}

#[laravel::test]
async fn free_cropping_allows_other_ratios_but_skipping_metadata_never_skips_size_limits() {
    let submitted = Submitted::default();
    // Image readers ignore bytes after the end of the image.
    let mut bytes = image(5, 10, ImageFormat::Png);
    bytes.resize(1024, 0);
    let upload = documents()
        .min_size(1)
        .resolve_existing_using(|_, _| async { Ok(Some("cover".to_owned())) });
    let form = submitted.form().schema([FileUpload::new("cover")
        .upload(upload)
        .fetch_file_information(false)
        .image_editor(true)
        .image_editor_aspect_ratio_options(["3:2"])
        .image_editor_free_aspect_ratio(true)]);
    let app = common::form_app(form);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.minSize", 1)
        .equals("page.schema.0.schema.0.props.chunkSize", json!(null))
        .equals(
            "page.schema.0.schema.0.props.image.imageEditorAspectRatioOptions",
            json!([null, 1.5]),
        );
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let body = common::submit(json!({ "cover": "current" }));
        disk.put("cover", bytes[..bytes.len() - 1].to_vec())
            .await
            .expect("undersized image");
        app.post(METHODS)
            .json(&body)
            .await
            .assert_errors(&["cover"]);
        assert_eq!(submitted.get(), None);
        disk.put("cover", bytes).await.expect("portrait");
        app.post(METHODS).json(&body).await.assert_submitted();
    })
    .await;
}
