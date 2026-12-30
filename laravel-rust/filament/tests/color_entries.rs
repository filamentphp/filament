//! Color entry attributes, custom renderers and expression boundaries.

mod common;

use filament::expression::{state, when};
use filament::infolists::ColorEntry;
use filament::schemas::CustomComponent;
use filament::{Attribute, Attributes, Context, Page, Panel, Schema};
use laravel::Enum;
use laravel::model::model;
use serde::{Deserialize, Serialize};
use serde_json::json;

use common::render_entries as render;

#[model]
struct Brand {
    id: i64,
    #[column("brand_color")]
    color: String,
}

#[derive(Serialize, Deserialize, Enum)]
enum BrandAttribute {
    Color,
}

impl Attributes for BrandAttribute {
    fn attribute(self) -> Attribute {
        Attribute::field("color", |brand: &Brand| &brand.color).label("Brand color")
    }
}

#[laravel::test]
async fn attributes_and_renamed_columns_keep_the_original_color() {
    let schema = render(
        Schema::new([
            ColorEntry::from_attribute(BrandAttribute::Color),
            #[cfg(feature = "database")]
            ColorEntry::new(Brand::color),
        ])
        .subject(json!({"color": "  #ABC  ", "brand_color": "#111"})),
    )
    .await;

    assert_eq!(schema[0]["props"]["label"], "Brand color");
    assert_eq!(schema[0]["props"]["state"], "  #ABC  ");
    #[cfg(feature = "database")]
    assert_eq!(schema[1]["props"]["state"], "  #ABC  ");
}

#[laravel::test]
async fn a_custom_palette_has_one_link_and_only_resolves_copy_settings_for_enabled_swatches() {
    let palette = ColorEntry::custom(
        "palette",
        CustomComponent::new("brand-palette", json!({"compact": true})),
    )
    .state(json!(["#fff", "#111"]))
    .empty_tooltip(|_| async { panic!("unused placeholder") })
    .url(|context: Context| async move {
        assert_eq!(context.entry_state(), &json!(["#fff", "#111"]));
        Ok("/theme".to_owned())
    })
    .copyable(|context: Context| async move { Ok(context.entry_state() == "#111") })
    .copyable_state(|context: Context| async move {
        assert_eq!(context.entry_state(), "#111");
        Ok(String::new())
    })
    .copy_message(|context: Context| async move {
        assert_eq!(context.entry_state(), "#111");
        Ok("Dark copied".to_owned())
    });
    let schema = render([palette.clone(), palette.without_copyable_state()]).await;
    let props = &schema[0]["props"];
    assert_eq!(schema[0]["type"], "brand-palette");
    assert_eq!(props["compact"], true);
    assert_eq!(props["url"], "/theme");
    assert_eq!(props["items"][1]["copyableState"], "");
    assert_eq!(props["items"][1]["copyMessage"], "Dark copied");
    assert!(
        schema[1]["props"]["items"][1]
            .get("copyableState")
            .is_none()
    );
}

#[laravel::test]
async fn a_palette_default_stays_on_the_server_but_an_empty_scalar_preview_keeps_its_expressions() {
    let enabled = state("active").is_true();
    let entry = ColorEntry::new("accent")
        .state(when(enabled.clone(), "#fff", ""))
        .copyable(enabled.clone())
        .copy_message(when(enabled.clone(), "Done", ""))
        .tooltip(when(enabled.clone(), "Light", ""))
        .wrap(enabled);
    let schema = render([entry.clone(), entry.default(json!(["#111"]))]).await;

    assert!(schema[0]["props"]["state"].is_null());
    assert_eq!(schema[0]["props"]["copyMessage"], "Copied");
    for name in ["state", "copyable", "copyMessage", "tooltip"] {
        assert!(schema[0]["expressions"].get(name).is_some());
        assert!(schema[1]["expressions"].get(name).is_none());
    }
    assert!(schema[1]["expressions"].get("wrap").is_some());
    assert_eq!(schema[1]["props"]["items"][0]["state"], "#111");
}

#[laravel::test]
async fn a_separator_keeps_the_palette_on_the_server_until_cleared() {
    let palette = ColorEntry::new("palette")
        .state(when(state("active").is_true(), "#111", "#fff|#fff"))
        .distinct_list(true)
        .separator(|_| async { Ok("|".to_owned()) });
    let schema = render([
        palette.clone(),
        palette.clone().separator(|_| async { Ok(String::new()) }),
        palette.separator(""),
    ])
    .await;

    assert_eq!(schema[0]["props"]["items"][0]["state"], "#fff");
    assert_eq!(schema[0]["props"]["items"][1]["state"], "#fff");
    assert!(schema[0]["expressions"].get("state").is_none());
    assert_eq!(schema[1]["props"]["state"], "#fff|#fff");
    assert!(schema[1]["expressions"].get("state").is_none());
    assert_eq!(schema[2]["props"]["state"], "#fff|#fff");
    assert!(schema[2]["expressions"].get("state").is_some());
}

#[laravel::test]
async fn plain_lists_and_defaults_do_not_resolve_a_relationship_condition() {
    let palette =
        ColorEntry::new("variants.color").distinct_list(|_| async { panic!("not a relationship") });
    let colors = json!(["#fff", "#fff"]);
    let schema = render([
        palette
            .clone()
            .subject(json!({"variants": {"color": colors}})),
        palette.default(colors),
    ])
    .await;

    assert_eq!(schema[0]["props"]["items"][1]["state"], "#fff");
    assert_eq!(schema[1]["props"]["items"][1]["state"], "#fff");
}

#[laravel::test]
async fn server_only_settings_reject_expressions_at_startup_before_running_callbacks() {
    let entry = ColorEntry::new("accent").copyable(|_| async { panic!("unused condition") });
    let expression = when(state("active").is_true(), "Light", "Dark");
    for (entry, setting) in [
        (
            entry.clone().copyable_state(expression.clone()),
            "copyable_state",
        ),
        (
            entry.clone().distinct_list(state("active").is_true()),
            "distinct_list",
        ),
        (entry.separator(expression), "separator"),
    ] {
        let page = Page::new("settings").content([entry]);
        let error = common::app([Panel::new("admin").pages([page])])
            .boot()
            .await
            .expect_err("booting fails");

        assert!(error.to_string().contains(&format!("{setting}() takes")));
    }
}
