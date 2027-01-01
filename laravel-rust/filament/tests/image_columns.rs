//! Image column storage URLs, signing, default images, callbacks and attributes.

use crate::common;

use filament::resources::Record;
use filament::tables::{ImageColumn, IntoColumns, Table, TextColumn};
use filament::{Attribute, Attributes, Context, Page, Panel};
use jiff::Timestamp;
use laravel::Enum;
use laravel::config::filesystems::LocalDisk;
use laravel::storage;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use common::PAGE;

struct Member {
    avatar: Option<String>,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum MemberAttribute {
    Avatar,
}

impl Attributes for MemberAttribute {
    fn attribute(self) -> Attribute {
        Attribute::field("avatar", |member: &Member| &member.avatar).label("Profile photo")
    }
}

/// The table of Ada, whose avatar is stored on the `public` and private `photos` disks, and
/// Ben, whose avatar file is missing, at 10:40.
async fn table<Kind>(columns: impl IntoColumns<Context, Kind>) -> Value {
    let table = Table::new().columns(columns).records(|_, _| async {
        Ok(vec![
            Record::new(
                "ada".to_owned(),
                [("name", json!("Ada")), ("avatar", json!("avatars/ada.png"))],
            ),
            Record::new(
                "ben".to_owned(),
                [("name", json!("Ben")), ("avatar", json!("avatars/ben.png"))],
            ),
        ])
    });
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([table])])])
            .with_config(|config, _| {
                config.filesystems.add_disk(
                    "photos",
                    LocalDisk::new("storage/app/photos").mount("/photos"),
                );
            })
            .create();
    app.travel_to("2027-01-01T10:40:00Z".parse::<Timestamp>().expect("time"));
    app.scope(async || -> laravel::Result<()> {
        storage::fake("public")?
            .put("avatars/ada.png", "png")
            .await?;
        storage::fake("photos")?.put("avatars/ada.png", "png").await
    })
    .await
    .expect("disks");
    app.get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["schema"][0]["props"]
        .take()
}

/// The props of the first cell of each record.
fn cells(table: &Value) -> Vec<&Value> {
    table["records"]
        .as_array()
        .expect("records")
        .iter()
        .map(|record| &record["cells"][0]["props"])
        .collect()
}

fn source(cell: &Value) -> &str {
    cell["items"][0]["src"].as_str().expect("src")
}

#[laravel::test]
async fn stored_files_show_through_public_urls_or_private_urls_signed_until_the_end_of_the_hour() {
    let public = table([ImageColumn::new("avatar")
        .disk("public")
        .default_image_url("/images/default-avatar.svg")])
    .await;
    let public = cells(&public);

    assert!(source(public[0]).ends_with("/storage/avatars/ada.png"));
    assert!(!source(public[0]).contains('?'));
    assert_eq!(public[0]["items"][0]["alt"], "");
    // Ben's file is missing, so the column shows the default image.
    assert_eq!(
        *public[1],
        json!({"items": [{"src": "/images/default-avatar.svg", "alt": ""}]})
    );

    let private = table([ImageColumn::new("avatar")
        .disk("photos")
        .placeholder("No photo")
        .empty_tooltip("Upload a photo")])
    .await;
    let private = cells(&private);
    let expires = "2027-01-01T11:59:59Z"
        .parse::<Timestamp>()
        .expect("time")
        .as_second();

    assert!(
        source(private[0]).contains(&format!(
            "/photos/avatars/ada.png?expires={expires}&operation=download"
        )),
        "{}",
        source(private[0])
    );
    assert!(source(private[0]).contains("signature="));
    assert_eq!(
        *private[1],
        json!({"items": [], "placeholder": "No photo", "emptyTooltip": "Upload a photo"})
    );
}

#[laravel::test]
async fn per_image_callbacks_read_the_record_and_each_image_path() {
    let name = |context: &Context| {
        context.column_record().expect("the row").attributes["name"]
            .as_str()
            .expect("name")
            .to_owned()
    };
    let table = table((
        ImageColumn::new("avatar")
            .disk("public")
            .check_file_existence(false)
            .circular(move |context: Context| async move { Ok(name(&context) == "Ada") })
            .alt(move |context: Context| async move {
                let path = context.column_state().as_str().expect("path").to_owned();
                Ok(format!("{} ({path})", name(&context)))
            })
            .tooltip(move |context: Context| async move { Ok(name(&context)) }),
        TextColumn::new("name"),
    ))
    .await;
    let cells = cells(&table);

    assert_eq!(cells[0]["circular"], true);
    assert_eq!(cells[0]["items"][0]["alt"], "Ada (avatars/ada.png)");
    assert_eq!(cells[0]["items"][0]["tooltip"], "Ada");
    assert!(cells[1].get("circular").is_none());
    assert_eq!(cells[1]["items"][0]["alt"], "Ben (avatars/ben.png)");
    assert_eq!(cells[1]["items"][0]["tooltip"], "Ben");
    assert!(source(cells[1]).ends_with("/storage/avatars/ben.png"));
}

#[laravel::test]
async fn a_column_built_from_an_attribute_takes_its_label() {
    let column = ImageColumn::from_attribute(MemberAttribute::Avatar)
        .disk("public")
        .circular(true);
    assert!(column.attribute_case().is_some());

    let table = table([column]).await;

    assert_eq!(table["columns"][0]["label"], "Profile photo");
    assert_eq!(table["records"][0]["cells"][0]["type"], "image-column");
    assert!(source(cells(&table)[0]).ends_with("/storage/avatars/ada.png"));
    assert_eq!(cells(&table)[0]["circular"], true);
}
