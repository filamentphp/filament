//! Image entry storage URLs, limits, custom components and signing of form state.

use crate::common;

use std::collections::BTreeMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::expression::{state, when};
use filament::forms::{Form, Hidden, TextInput};
use filament::infolists::ImageEntry;
use filament::schemas::CustomComponent;
use filament::{Context, Page, Panel, Schema, Visibility};
use jiff::Timestamp;
use laravel::Application;
use laravel::config::filesystems::LocalDisk;
use laravel::storage;
use laravel::str::Str;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

use common::{METHODS, PAGE};

/// An app at 10:40 whose `public`, `local` and private `photos` disks are fakes with a few
/// files, and whose `archive` disk has no mount, so it can't sign URLs.
async fn app(content: impl Into<Schema>) -> Application {
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content(content)])])
            .with_config(|config, _| {
                config
                    .filesystems
                    .add_disk(
                        "photos",
                        LocalDisk::new("storage/app/photos").mount("/photos"),
                    )
                    .add_disk("archive", LocalDisk::new("storage/app/archive"));
            })
            .create();
    app.travel_to("2027-01-01T10:40:00Z".parse::<Timestamp>().expect("time"));
    app.scope(async || -> laravel::Result<()> {
        let public = storage::fake("public")?;
        let local = storage::fake("local")?;
        let photos = storage::fake("photos")?;
        public.put("avatars/ada.png", "png").await?;
        local.put("documents/ada.png", "png").await?;
        photos.put("offices/london.jpg", "jpg").await?;
        photos.put("offices/paris.jpg", "jpg").await
    })
    .await
    .expect("disks");
    app
}

async fn render(app: &Application) -> Value {
    app.get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["schema"]
        .take()
}

fn sources(entry: &Value) -> Vec<&str> {
    entry["props"]["items"]
        .as_array()
        .expect("items")
        .iter()
        .map(|item| item["src"].as_str().expect("src"))
        .collect()
}

fn path(context: &Context) -> String {
    context.entry_state().as_str().expect("image").to_owned()
}

fn assert_signed(src: &str, path: &str) {
    let expires = "2027-01-01T11:59:59Z"
        .parse::<Timestamp>()
        .expect("time")
        .as_second();
    assert!(
        src.contains(&format!("{path}?expires={expires}&operation=download")),
        "{src}"
    );
    assert!(src.contains("signature="), "{src}");
}

#[laravel::test]
async fn stored_files_show_through_public_urls_or_private_urls_signed_until_the_end_of_the_hour() {
    let app = app(Schema::new((
        ImageEntry::new("avatar").disk("public"),
        ImageEntry::new("photo").disk("photos"),
        ImageEntry::new("document"),
        ImageEntry::new("avatar")
            .key("signed")
            .disk("public")
            .visibility(Visibility::Private),
        ImageEntry::new("photo")
            .key("public")
            .disk("photos")
            .visibility(Visibility::Public),
    ))
    .subject(json!({
        "avatar": "avatars/ada.png",
        "photo": "offices/london.jpg",
        "document": "documents/ada.png",
    })))
    .await;
    let schema = render(&app).await;

    assert!(sources(&schema[0])[0].ends_with("/storage/avatars/ada.png"));
    assert!(!sources(&schema[0])[0].contains('?'));
    assert_signed(sources(&schema[1])[0], "/photos/offices/london.jpg");
    assert_signed(
        sources(&schema[2])[0],
        "/storage/private/local/documents/ada.png",
    );
    assert_signed(sources(&schema[3])[0], "/storage/avatars/ada.png");
    // A private disk has no permanent URL, and a private file never falls back to one.
    assert_eq!(schema[4]["props"]["items"], json!([]));
}

#[laravel::test]
async fn absolute_and_data_image_urls_pass_through_without_reading_the_disk() {
    let images = [
        "https://example.com/a.jpg",
        "HTTP://example.com/b.jpg",
        "data:image/png;base64,AA==",
    ];
    let app = app(Schema::new([ImageEntry::new("photos").disk("missing")])
        .subject(json!({ "photos": images })))
    .await;

    assert_eq!(sources(&render(&app).await[0]), images);
}

#[laravel::test]
async fn missing_and_unsignable_files_show_the_default_image_or_the_placeholder() {
    let app =
        app(Schema::new((
            ImageEntry::new("photos").disk("public").default_image_url(
                |context: Context| async move { Ok(format!("/default?for={}", path(&context))) },
            ),
            ImageEntry::new("unchecked")
                .disk("public")
                .check_file_existence(false),
            ImageEntry::new("archived")
                .disk("archive")
                .check_file_existence(false)
                .placeholder("No photo")
                .empty_tooltip("Upload one")
                .url("/upload"),
            ImageEntry::new("empty")
                .alt("Placeholder")
                .default_image_url("/default.png"),
        ))
        .subject(json!({
            "photos": ["avatars/ada.png", "avatars/ben.png", null, " "],
            "unchecked": "avatars/ben.png",
            "archived": "offices/london.jpg",
        })))
        .await;
    let schema = render(&app).await;

    let photos = sources(&schema[0]);
    assert!(photos[0].ends_with("/storage/avatars/ada.png"));
    assert_eq!(photos[1], "/default?for=avatars/ben.png");
    assert_eq!(photos.len(), 2);
    assert!(sources(&schema[1])[0].ends_with("/storage/avatars/ben.png"));
    let archived = &schema[2]["props"];
    assert_eq!(archived["items"], json!([]));
    assert_eq!(archived["placeholder"], "No photo");
    assert_eq!(archived["emptyTooltip"], "Upload one");
    assert_eq!(archived["url"], "/upload");
    assert_eq!(
        schema[3]["props"]["items"],
        json!([{ "src": "/default.png", "alt": "Placeholder", "tooltip": null, "url": null }])
    );
}

#[laravel::test]
async fn limits_only_resolve_the_shown_images_and_count_the_rest_with_a_tooltip_that_sees_every_image()
 {
    let resolved = Arc::new(AtomicUsize::new(0));
    let alts = Arc::clone(&resolved);
    let entry = ImageEntry::new("colleagues")
        .circular(true)
        .stacked(true)
        .limit(2)
        .limited_remaining_text(true)
        .limited_remaining_text_tooltip(|context: Context| async move {
            let count = context.entry_state().as_array().map_or(0, Vec::len);
            Ok(format!("{count} colleagues"))
        })
        .alt(move |context: Context| {
            alts.fetch_add(1, Ordering::SeqCst);
            async move { Ok(format!("Photo of {}", path(&context))) }
        })
        .tooltip(|context: Context| async move { Ok(path(&context).upper_first()) })
        .url(|context: Context| async move { Ok(format!("/people/{}", path(&context))) })
        .extra_img_attributes(|context: Context| async move {
            Ok(BTreeMap::from([(
                "data-person".to_owned(),
                Value::String(path(&context)),
            )]))
        });
    let people = ["ada", "ben", "cy", "di"].map(|name| format!("https://example.com/{name}"));
    let app = app(Schema::new((
        entry.clone().state(json!(people)),
        entry
            .key("fewer")
            .state(json!(people[..3]))
            .limited_remaining_text(false),
    )))
    .await;
    let schema = render(&app).await;

    let props = &schema[0]["props"];
    assert_eq!(props["state"], Value::Null);
    assert_eq!(props["circular"], true);
    assert_eq!(props["stacked"], true);
    assert_eq!(props["square"], false);
    assert_eq!(props["wrap"], true);
    assert_eq!(props["limitedRemainingCount"], 2);
    assert_eq!(props["limitedRemainingTextTooltip"], "4 colleagues");
    assert_eq!(
        props["items"][1],
        json!({
            "src": "https://example.com/ben",
            "alt": "Photo of https://example.com/ben",
            "tooltip": "Https://example.com/ben",
            "url": "/people/https://example.com/ben",
            "extraImgAttributes": { "data-person": "https://example.com/ben" },
        })
    );
    assert_eq!(props["items"].as_array().map(Vec::len), Some(2));
    assert!(schema[1]["props"].get("limitedRemainingCount").is_none());
    assert_eq!(resolved.load(Ordering::SeqCst), 4);
}

#[laravel::test]
async fn custom_components_reuse_the_image_settings() {
    let app = app(Schema::new([ImageEntry::custom(
        "logo",
        CustomComponent::new("cdn-image-entry", ()),
    )
    .state("https://cdn.example.com/logo.png")
    .alt("Logo")]))
    .await;
    let schema = render(&app).await;

    assert_eq!(schema[0]["type"], "cdn-image-entry");
    assert_eq!(sources(&schema[0]), ["https://cdn.example.com/logo.png"]);
}

#[laravel::test]
async fn form_state_only_signs_the_private_file_the_server_filled_into_the_previewed_field() {
    let form = Form::new("settings")
        .fill_using(|_| async {
            Ok(json!({ "photo": "offices/london.jpg", "notes": "offices/paris.jpg" }))
        })
        .schema(
            Schema::new((
                TextInput::new("photo").live(true),
                TextInput::new("notes"),
                Hidden::new("badge"),
                ImageEntry::new("photo")
                    .disk("photos")
                    .default("offices/paris.jpg"),
                ImageEntry::new("preview")
                    .state(when(
                        state("photo").is("offices/paris.jpg"),
                        "offices/paris.jpg",
                        "",
                    ))
                    .disk("photos"),
                ImageEntry::new("badge").disk("photos"),
            ))
            .from_state(true),
        );
    let app = app([form]).await;

    let schema = render(&app).await;
    assert_signed(
        sources(&schema[0]["schema"][3])[0],
        "/photos/offices/london.jpg",
    );

    let update = |photo: &str, badge: Value| {
        common::update(
            "photo",
            &json!({ "photo": photo, "notes": "offices/paris.jpg", "badge": badge }),
        )
    };
    // `offices/paris.jpg` was only filled into another field, so the preview can't sign it. An
    // expression's result is the developer's own.
    let paris = app
        .post(METHODS)
        .json(update("offices/paris.jpg", Value::Null))
        .await
        .assert_ok()
        .json();
    assert_eq!(paris["schema"][3]["props"]["items"], json!([]));
    assert_signed(sources(&paris["schema"][4])[0], "/photos/offices/paris.jpg");
    let london = app
        .post(METHODS)
        .json(update("offices/london.jpg", Value::Null))
        .await
        .assert_ok()
        .json();
    assert_signed(
        sources(&london["schema"][3])[0],
        "/photos/offices/london.jpg",
    );

    // A cleared field shows the entry's own default.
    let cleared = app
        .post(METHODS)
        .json(update("", Value::Null))
        .await
        .assert_ok()
        .json();
    assert_signed(
        sources(&cleared["schema"][3])[0],
        "/photos/offices/paris.jpg",
    );

    // A value of another type from the browser is no image, rather than an error.
    let number = app
        .post(METHODS)
        .json(update("offices/london.jpg", json!(5)))
        .await
        .assert_ok()
        .json();
    assert_eq!(number["schema"][5]["props"]["items"], json!([]));
}

#[laravel::test]
async fn images_must_be_path_or_url_strings_and_limits_must_be_positive() {
    for (entry, subject) in [
        (ImageEntry::new("photo"), json!({ "photo": 5 })),
        (
            ImageEntry::new("photo"),
            json!({ "photo": ["a.png", { "path": "b.png" }] }),
        ),
        (
            ImageEntry::new("photo").limit(0),
            json!({ "photo": "https://example.com/a.png" }),
        ),
    ] {
        let app = app(Schema::new([entry]).subject(subject)).await;
        app.get(PAGE)
            .header("X-Inertia", "true")
            .await
            .assert_server_error();
    }
}

#[laravel::test]
async fn settings_the_server_resolves_for_each_image_reject_expressions() {
    let named = || state("name").is_filled();
    for (entry, problem) in [
        (
            ImageEntry::new("photo").alt(when(named(), "Named", "Unnamed")),
            "alt(), default_image_url() and extra_img_attributes() take values or closures",
        ),
        (
            ImageEntry::new("photo").disk(when(named(), "public", "local")),
            "disk(), visibility() and check_file_existence() take values or closures",
        ),
        (
            ImageEntry::new("photo").limit(when(named(), 1_usize, 2)),
            "limit settings take values or closures",
        ),
    ] {
        let page = Page::new("settings").content(Schema::new([entry]));
        let error = common::configure([Panel::new("admin").pages([page])])
            .create()
            .boot()
            .await
            .expect_err("booting fails")
            .to_string();
        assert!(error.contains(problem), "{error}");
    }
}
