//! File upload fields over the page's POST route.

mod common;

use std::io::Cursor;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::expression::state;
use filament::forms::{
    FileUpload, FileUploadImage, FileUploadLayout, FileUploadResizeMode, Form, TextInput,
};
use filament::schemas::{Action, Component, Method, Section};
use filament::{Context, Page, Panel, Schema, Upload};
use image::{DynamicImage, ImageFormat};
use laravel::config::filesystems::S3Disk;
use laravel::http::client::Attachment;
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::TestRequest;
use laravel::testing::prelude::*;
use serde::Deserialize;
use serde_json::Value;

use common::{METHODS, PAGE, Submission, Submitted};

fn documents() -> Upload {
    Upload::new("documents")
        .scope_using(|_| async { Ok(Some("member".to_owned())) })
        .max_bytes(4096)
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

#[laravel::test]
async fn a_field_uses_the_page_url_and_its_own_policy_and_presentation_settings() {
    let upload = documents().temporary_disk("s3").direct(true);
    let form = Form::new("settings").schema([
        FileUpload::new("portrait")
            .upload(Upload::new("unused"))
            .upload(upload.clone())
            .layout(FileUploadLayout::Avatar)
            .image(FileUploadImage::new())
            .image(None)
            .placeholder(|context: Context| async move {
                Ok(context
                    .request()
                    .header("x-label")
                    .expect("label")
                    .to_owned())
            })
            .removable(state("portrait").is_filled()),
        FileUpload::new("gallery")
            .upload(upload)
            .mime_type_map([("old", "image/png")])
            .mime_type_map([("jfif", "image/jpeg"), ("png8", "image/png")])
            .fetch_file_information(false)
            .max_files(1)
            .multiple(true)
            .max_files(None)
            .image(FileUploadImage::new().editor(true))
            .image(
                FileUploadImage::new()
                    .orient_from_exif(false)
                    .min_width(100)
                    .max_width(200)
                    .min_height(60)
                    .max_height(120)
                    .resize_width(200)
                    .resize_height(120)
                    .resize_mode(FileUploadResizeMode::Cover)
                    .upscale(true)
                    .viewport_width(300)
                    .viewport_height(250)
                    .fill_color("#fff"),
            ),
    ]);
    let app = common::configure([Panel::new("admin")
        .pages([Page::new("settings").schema([form])])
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
        .equals("page.schema.0.schema.0.props.minBytes", json!(1))
        .equals("page.schema.0.schema.0.props.maxBytes", json!(4096))
        .equals("page.schema.0.schema.0.props.chunkBytes", json!(null))
        .equals("page.schema.0.schema.0.props.mimeTypeMap", json!({}))
        .equals(
            "page.schema.0.schema.1.props.mimeTypeMap",
            json!({ "jfif": "image/jpeg", "png8": "image/png" }),
        )
        .equals("page.schema.0.schema.0.props.fetchFileInformation", true)
        .equals("page.schema.0.schema.1.props.fetchFileInformation", false)
        .equals(
            "page.schema.0.schema.0.props.acceptedMimeTypes",
            json!(["image/jpeg", "image/png"]),
        )
        .equals("page.schema.0.schema.0.props.layout", json!("avatar"))
        .equals("page.schema.0.schema.0.props.image", json!(null))
        .equals(
            "page.schema.0.schema.0.props.placeholder",
            json!("Choose an image"),
        )
        .equals(
            "page.schema.0.schema.0.expressions.removable",
            json!({ "filled": { "state": "portrait" } }),
        )
        .equals("page.schema.0.schema.1.props.maxFiles", json!(30));
    response.assert_inertia().equals(
        "page.schema.0.schema.1.props.image",
        json!({
            "validateOnly": false, "orientFromExif": false, "editor": false, "importSvg": false, "cropOnly": false, "circle": false,
            "aspectRatio": null, "aspectRatioOptions": [],
            "resizeWidth": 200, "resizeHeight": 120, "resizeMode": "cover", "upscale": true,
            "viewportWidth": 300, "viewportHeight": 250, "fillColor": "#fff"
        }),
    );
}

#[laravel::test]
async fn the_current_schema_sets_type_size_count_and_image_limits_for_intake_and_submission() {
    let submitted = Submitted::default();
    let attachments = Section::new("Attachments").schema(|context: Context| async move {
        let badge = context.get("kind") == "badge";
        let policy = if badge {
            documents()
                .accepted_mime_types(["image/png"])
                .max_bytes(256)
        } else {
            documents().accepted_mime_types(["image/png", "application/pdf"])
        };
        Ok(Schema::new([FileUpload::new("files")
            .upload(policy)
            .multiple(true)
            .max_files(if badge { 1 } else { 2 })
            .image(
                badge.then(|| FileUploadImage::new().aspect_ratio(1.0)),
            )]))
    });
    let app = common::form_app(submitted.form().schema([
        Component::from(TextInput::new("kind").live(true)),
        attachments.into(),
    ]));
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.1.schema.0.props.maxFiles", 2)
        .equals("page.schema.0.schema.1.schema.0.props.maxBytes", 4096)
        .equals("page.schema.0.schema.1.schema.0.props.image", json!(null));
    let badge = json!({"kind":"badge"});
    let response = app.post(METHODS).json(common::update("kind", &badge)).await;
    let props = &response.assert_ok().json()["schema"][1]["schema"][0]["props"];
    assert_eq!(props["acceptedMimeTypes"], json!(["image/png"]));
    assert_eq!(props["maxFiles"], 1);
    assert_eq!(props["maxBytes"], 256);
    assert_eq!(props["image"]["aspectRatio"], 1.0);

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
    oversized.resize(257, 0);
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
async fn svg_import_and_crop_only_leave_upload_types_and_required_ratios_enforced() {
    let submitted = Submitted::default();
    let upload = documents().accepted_mime_types(["image/png"]);
    let form = submitted.form().schema([
        FileUpload::new("logo")
            .upload(upload.clone())
            .image(FileUploadImage::new().import_svg(true).editor(true)),
        FileUpload::new("cover")
            .upload(upload)
            .image(FileUploadImage::new().crop_only(true).aspect_ratio(1.0)),
    ]);
    let app = common::form_app(form);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.image.importSvg", true)
        .equals("page.schema.0.schema.0.props.image.cropOnly", false)
        .equals(
            "page.schema.0.schema.0.props.acceptedMimeTypes",
            json!(["image/png"]),
        )
        .equals("page.schema.0.schema.1.props.image.cropOnly", true)
        .equals("page.schema.0.schema.1.props.image.editor", false);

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
async fn the_avatar_preset_replaces_multiple_and_image_settings_and_can_be_overridden() {
    let form = Form::new("settings").schema([
        FileUpload::new("portrait")
            .upload(documents())
            .multiple(true)
            .max_files(4)
            .image(FileUploadImage::new().upscale(true).editor(true))
            .avatar(),
        FileUpload::new("thumbnail")
            .upload(documents())
            .avatar()
            .image(
                FileUploadImage::new()
                    .aspect_ratio(1.0)
                    .editor(true)
                    .circle(true),
            ),
    ]);
    let app = common::form_app(form);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.multiple", false)
        .equals("page.schema.0.schema.0.props.maxFiles", 1)
        .equals("page.schema.0.schema.0.props.layout", "avatar")
        .equals("page.schema.0.schema.0.props.image.aspectRatio", 1.0)
        .equals("page.schema.0.schema.0.props.image.resizeWidth", 500)
        .equals("page.schema.0.schema.0.props.image.resizeHeight", 500)
        .equals("page.schema.0.schema.0.props.image.resizeMode", "cover")
        .equals("page.schema.0.schema.0.props.image.upscale", false)
        .equals("page.schema.0.schema.0.props.image.orientFromExif", true)
        .equals("page.schema.0.schema.0.props.image.editor", false)
        .equals("page.schema.0.schema.1.props.image.editor", true)
        .equals("page.schema.0.schema.1.props.image.circle", true)
        .equals(
            "page.schema.0.schema.1.props.image.resizeWidth",
            json!(null),
        );
}

#[laravel::test]
async fn the_panel_checks_the_fields_limits_image_settings_and_policy_at_startup() {
    let form = Form::new("settings").schema([
        FileUpload::new("missing"),
        FileUpload::new("photos")
            .upload(documents())
            .multiple(true)
            .layout(FileUploadLayout::Avatar),
        FileUpload::new("cover")
            .upload(documents().accepted_mime_types(["image/png", "application/pdf"]))
            .max_files(2)
            .min_files(3)
            .max_parallel_uploads(0)
            .image(
                FileUploadImage::new()
                    .aspect_ratio(f64::NAN)
                    .circle(true)
                    .resize_width(0),
            ),
    ]);
    let app = common::form_app(form);
    let error = app
        .boot()
        .await
        .expect_err("invalid upload configuration")
        .to_string();
    for problem in [
        "upload()",
        "avatar layout",
        "max_files()",
        "min_files()",
        "max_parallel_uploads()",
        "aspect_ratio()",
        "circle(true)",
        "dimensions",
        "PNG, JPEG and WebP",
    ] {
        assert!(error.contains(problem), "missing {problem}: {error}");
    }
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
            .upload(documents().accepted_mime_types(["image/png"]))]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("invalid mapping");
        assert!(error.to_string().contains("mime_type_map()"));
    }
}

#[laravel::test]
async fn the_panel_rejects_incompatible_svg_import_and_crop_only_settings() {
    for (image, mime_type, problem) in [
        (
            FileUploadImage::new().import_svg(true).editor(false),
            "image/png",
            "editor(true)",
        ),
        (
            FileUploadImage::new().editor(true).import_svg(true),
            "image/jpeg",
            "image/png",
        ),
        (
            FileUploadImage::new().crop_only(true),
            "image/png",
            "aspect_ratio()",
        ),
        (
            FileUploadImage::new()
                .editor(true)
                .aspect_ratio(1.0)
                .crop_only(true),
            "image/png",
            "editor(false)",
        ),
    ] {
        let form = Form::new("settings").schema([FileUpload::new("cover")
            .upload(documents().accepted_mime_types([mime_type]))
            .image(image)]);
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
async fn validation_only_rejects_browser_transformations_and_ratios_without_a_required_ratio() {
    let original = FileUploadImage::new().validate_only(true).aspect_ratio(1.0);
    for image in [
        original.clone().editor(true),
        original.clone().crop_only(true),
        original.clone().circle(true),
        original.clone().import_svg(true),
        original.clone().resize_width(10),
        original.clone().resize_height(10),
        original.clone().fill_color("#fff"),
        original.aspect_ratio(None).aspect_ratio_options([1.0]),
    ] {
        let form = Form::new("settings")
            .schema([FileUpload::new("cover").upload(documents()).image(image)]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("incompatible validation settings");
        assert!(error.to_string().contains("validate_only(true)"));
    }
}

#[laravel::test]
async fn image_limits_must_be_positive_and_ordered() {
    for (image, problem) in [
        (FileUploadImage::new().min_width(0), "min_width()"),
        (FileUploadImage::new().max_width(0), "max_width()"),
        (FileUploadImage::new().min_height(0), "min_height()"),
        (FileUploadImage::new().max_height(0), "max_height()"),
        (
            FileUploadImage::new().min_width(2).max_width(1),
            "min_width()",
        ),
        (
            FileUploadImage::new().max_height(1).min_height(2),
            "min_height()",
        ),
    ] {
        let form = Form::new("settings")
            .schema([FileUpload::new("cover").upload(documents()).image(image)]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("invalid image limits");
        assert!(error.to_string().contains(problem));
    }
}

#[laravel::test]
async fn extra_crop_ratios_need_a_non_circular_editor_and_positive_finite_values() {
    let editor = FileUploadImage::new().editor(true);
    for image in [
        FileUploadImage::new().aspect_ratio_options([1.0]),
        editor
            .clone()
            .aspect_ratio(1.0)
            .circle(true)
            .aspect_ratio_options([1.5]),
        editor.clone().aspect_ratio_options([1.0, 0.0]),
        editor.aspect_ratio_options([f64::INFINITY]),
    ] {
        let form = Form::new("settings")
            .schema([FileUpload::new("cover").upload(documents()).image(image)]);
        let error = common::form_app(form)
            .boot()
            .await
            .expect_err("invalid crop ratios");
        assert!(error.to_string().contains("aspect_ratio_options()"));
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
                .store_file_using(|_, _| async { panic!("validation must not process files") }),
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
                .file_name_using(|_, _| async { Ok("cover".to_owned()) }),
        )
        .store_file_using(|_, _| async { panic!("replaced processor") })
        .store_files(true);
    let photos = FileUpload::new("photos")
        .upload(policy)
        .multiple(true)
        .with_file_names(true)
        .store_files(true)
        .store_file_using(move |context, reference| {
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
    let app = common::form_app(submitted.form().schema([
        Component::from(cover),
        photos.into(),
        TextInput::new("title").required(true).into(),
        preview.into(),
    ]));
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
        .file_name_using(|_, _| async { Ok("fresh".to_owned()) });
    let app = common::form_app(
        submitted.form().schema([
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
                .store_file_using(|_, _| async { panic!("disabled processor") })
                .store_files(false),
        ]),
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
        values["photos"][0]["reference"] = json!("old/photo.png");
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
        .store_file_using(|context, reference| async move {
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
        .fill_using(|_| async { Ok(json!({ "cover": "unavailable" })) })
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
async fn custom_storage_preserves_a_disabled_fields_authorized_id_but_cannot_process_a_new_file() {
    let submitted = Submitted::default();
    let policy = documents().resolve_existing_using(|context, reference| async move {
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
        .store_file_using(|_, _| async { panic!("a disabled field must never process files") });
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
    submit().await.assert_errors(&["cover"]);
    submit()
        .header("x-saved", &reference)
        .await
        .assert_status(403);
    assert_eq!(submitted.get(), None);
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
        assert_eq!(checked.load(Ordering::SeqCst), 2);
    }
}

#[laravel::test]
async fn the_field_checks_image_headers_and_accepts_only_configured_ratios_with_pixel_rounding() {
    let submitted = Submitted::default();
    let upload = documents().resolve_existing_using(|_, _| async { Ok(Some("cover".to_owned())) });
    let form = submitted.form().schema([FileUpload::new("cover")
        .upload(upload)
        .image(
            FileUploadImage::new()
                .editor(true)
                .aspect_ratio(16.0 / 9.0)
                .aspect_ratio_options([1.0])
                .aspect_ratio_options([4.0 / 3.0]),
        )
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
async fn webp_requires_opt_in_and_validation_only_checks_the_uploaded_header_size_and_ratio() {
    let submitted = Submitted::default();
    let upload = documents().accepted_mime_types(["image/webp"]);
    let form = submitted
        .form()
        .schema([FileUpload::new("cover").upload(upload).image(
            FileUploadImage::new()
                .validate_only(true)
                .aspect_ratio(1.0)
                .aspect_ratio_options([2.0])
                .min_width(12)
                .max_height(16),
        )]);
    let defaults = Form::new("settings").schema([FileUpload::new("cover").upload(documents())]);
    let app = common::app([
        Panel::new("admin").pages([Page::new("settings").schema([form])]),
        Panel::new("other").pages([Page::new("settings").schema([defaults])]),
    ]);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.image.validateOnly", true)
        .equals(
            "page.schema.0.schema.0.props.acceptedMimeTypes",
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
async fn image_limits_also_apply_to_existing_files_with_the_editor_enabled() {
    let submitted = Submitted::default();
    let upload = documents().resolve_existing_using(|_, _| async { Ok(Some("cover".to_owned())) });
    let form = submitted
        .form()
        .schema([FileUpload::new("cover").upload(upload).image(
            FileUploadImage::new()
                .validate_only(true)
                .editor(true)
                .validate_only(false)
                .min_width(12)
                .max_width(12)
                .min_height(8)
                .max_height(10),
        )]);
    let app = common::form_app(form);
    app.scope(async || {
        let disk = storage::fake("local").expect("disk");
        let body = common::submit(json!({ "cover": "current" }));
        for (width, height) in [(11, 8), (13, 10), (12, 7), (12, 11)] {
            disk.put("cover", image(width, height, ImageFormat::Png))
                .await
                .expect("outside limits");
            app.post(METHODS)
                .json(&body)
                .await
                .assert_errors(&["cover"]);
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
async fn free_cropping_allows_other_ratios_but_skipping_metadata_never_skips_byte_limits() {
    let submitted = Submitted::default();
    let bytes = image(5, 10, ImageFormat::Png);
    let upload = documents()
        .min_bytes(bytes.len())
        .resolve_existing_using(|_, _| async { Ok(Some("cover".to_owned())) });
    let form = submitted.form().schema([FileUpload::new("cover")
        .upload(upload)
        .fetch_file_information(false)
        .image(
            FileUploadImage::new()
                .editor(true)
                .aspect_ratio_options([1.5]),
        )]);
    let app = common::form_app(form);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.minBytes", bytes.len())
        .equals("page.schema.0.schema.0.props.chunkBytes", json!(null))
        .equals(
            "page.schema.0.schema.0.props.image.aspectRatioOptions",
            json!([1.5]),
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
