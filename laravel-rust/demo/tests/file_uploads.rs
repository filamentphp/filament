mod common;

use laravel::http::client::Attachment;
use laravel::storage;
use laravel::testing::prelude::*;
use laravel::time::ToSpan;

const PAGE: &str = "/admin/file-uploads";

#[laravel::test]
async fn saved_gallery_photos_belong_to_the_uploading_session(app: Application) {
    let app = common::as_admin(&app).await;
    let _disk = storage::fake("local").expect("local disk");
    let upload = app
        .post(PAGE)
        .header("x-filament-upload", "upload")
        .form([("component", "profile.gallery"), ("state", "{}")])
        .attach("file", Attachment::fake_image("coast.png", 32, 32))
        .await;
    let file = upload.assert_status(201).json();
    app.get(file["previewUrl"].as_str().expect("signed preview"))
        .await
        .assert_ok()
        .assert_header("content-type", "image/png");
    let temporary = &file["reference"];
    let saved = app
        .post("/admin/file-uploads")
        .with_cookies_from(&upload)
        .json(json!({
            "component": "profile", "method": "submit",
            "state": { "avatar": null, "gallery": [{ "reference": temporary, "name": "coast.png" }] }
        }))
        .await;
    let reference = &saved.assert_ok().json()["submitted"]["state"]["gallery"][0]["reference"];
    assert_ne!(reference, temporary);
    app.get("/admin/file-uploads")
        .with_cookies_from(&saved)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.props.image.editableSvgs",
            false,
        )
        .equals(
            "page.schema.0.schema.0.schema.1.props.image.editableSvgs",
            true,
        )
        .equals(
            "page.schema.0.schema.0.props.state.gallery.0.name",
            "coast.png",
        );

    let metadata = json!({"component":"profile.gallery", "reference": reference});
    let response = app
        .post(PAGE)
        .header("x-filament-upload", "metadata")
        .with_cookies_from(&saved)
        .json(&metadata)
        .await;
    assert!(response.assert_ok().json()["previewUrl"].is_string());
    app.post(PAGE)
        .header("x-filament-upload", "metadata")
        .json(metadata)
        .await
        .assert_status(404);
}

#[laravel::test]
async fn saved_documents_have_private_links_and_are_separate_from_profile_photos(
    application: Application,
) {
    application.freeze_second();
    let app = common::as_admin(&application).await;
    let disk = storage::fake("local").expect("local disk");
    let bytes = b"%PDF-1.7\n%%EOF".to_vec();
    let page = app.get("/admin/file-uploads").await;
    let upload = app
        .post(PAGE)
        .header("x-filament-upload", "upload")
        .form([("component", "documents.documents")])
        .with_cookies_from(&page)
        .attach("file", Attachment::from_data(bytes.clone(), "report.pdf"))
        .await;
    let file = upload.assert_status(201).json();
    let preview = file["previewUrl"].as_str().expect("signed preview");
    app.get(preview)
        .await
        .assert_ok()
        .assert_header("content-type", "application/pdf");
    let temporary = &file["reference"];
    let saved = app
        .post("/admin/file-uploads")
        .with_cookies_from(&upload)
        .json(json!({
            "component": "documents", "method": "submit",
            "state": { "documents": [{ "reference": temporary, "name": "report.pdf" }] }
        }))
        .await;
    let reference = saved.assert_ok().json()["submitted"]["state"]["documents"][0]["reference"]
        .as_str()
        .expect("saved document")
        .to_owned();
    assert_ne!(&reference, temporary);
    assert!(reference.starts_with("documents/") && reference.ends_with(".pdf"));
    disk.assert_contents(&reference, bytes).await;
    app.get("/admin/file-uploads")
        .with_cookies_from(&saved)
        .await
        .assert_inertia()
        .equals(
            "page.schema.1.schema.0.props.state.documents.0.name",
            "report.pdf",
        );

    let metadata = json!({"component":"documents.documents", "reference": reference});
    let response = app
        .post(PAGE)
        .header("x-filament-upload", "metadata")
        .with_cookies_from(&saved)
        .json(&metadata)
        .await;
    let file = response.assert_ok().json();
    for link in ["previewUrl", "downloadUrl"] {
        app.get(file[link].as_str().expect("signed link"))
            .await
            .assert_ok();
    }
    app.post(PAGE)
        .header("x-filament-upload", "metadata")
        .with_cookies_from(&saved)
        .json(json!({"component":"profile.gallery", "reference":reference}))
        .await
        .assert_status(404);
    app.post(PAGE)
        .header("x-filament-upload", "metadata")
        .json(&metadata)
        .await
        .assert_not_found();

    application.travel(301.seconds());
    app.get(preview).await.assert_not_found();
    let refreshed = app
        .post(PAGE)
        .header("x-filament-upload", "metadata")
        .with_cookies_from(&saved)
        .json(metadata)
        .await
        .assert_ok()
        .json();
    for link in ["previewUrl", "downloadUrl"] {
        app.get(file[link].as_str().expect("original link"))
            .await
            .assert_not_found();
        app.get(refreshed[link].as_str().expect("renewed link"))
            .await
            .assert_ok()
            .assert_header("content-type", "application/pdf")
            .assert_see("%%EOF");
    }
}
