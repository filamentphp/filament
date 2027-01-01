//! Each panel sends its own brand name, logos and favicon.

use crate::common;

use std::sync::{Arc, Mutex};

use filament::{Context, Panel};
use laravel::testing::prelude::*;
use serde_json::{Map, Value};

#[laravel::test]
async fn each_panel_sends_its_brand_name_logos_and_favicon() {
    let cases: Value =
        serde_json::from_str(include_str!("../../../conformance/branding.json")).unwrap();
    let cases = cases.as_array().unwrap();
    let panels: Vec<Panel> = cases
        .iter()
        .enumerate()
        .map(|(index, case)| {
            let settings = &case["panel"];
            let text = |key: &str| settings[key].as_str().unwrap_or_default().to_owned();
            Panel::new(format!("brand{index}"))
                .brand_name(text("brandName"))
                .brand_logo(text("brandLogo"))
                .dark_mode_brand_logo(text("darkModeBrandLogo"))
                .favicon(text("favicon"))
        })
        .collect();
    let app = common::app(panels);

    for (index, case) in cases.iter().enumerate() {
        let panel = app
            .get(format!("/brand{index}/dashboard"))
            .await
            .assert_ok()
            .assert_inertia()
            .prop("panel")
            .unwrap()
            .clone();
        let branding: Map<String, Value> =
            ["brandName", "brandLogo", "darkModeBrandLogo", "favicon"]
                .into_iter()
                .filter_map(|key| Some((key.to_owned(), panel.get(key)?.clone())))
                .collect();
        assert_eq!(
            Value::Object(branding),
            case["branding"],
            "{}",
            case["name"]
        );
    }
}

#[laravel::test]
async fn branding_callbacks_resolve_during_each_request_and_panels_stay_separate() {
    let brand = Arc::new(Mutex::new("North".to_owned()));
    let name = brand.clone();
    let logo = brand.clone();
    let app = common::app([
        Panel::new("staff")
            .brand_name(move |_: Context| {
                let brand = name.lock().unwrap().clone();
                async move { Ok(format!("{brand} Staff")) }
            })
            .brand_logo(move |_: Context| {
                let brand = logo.lock().unwrap().to_lowercase();
                async move { Ok(format!("/images/{brand}.svg")) }
            })
            .favicon("/images/staff.png"),
        Panel::new("customers")
            .brand_name("Customers")
            .dark_mode_brand_logo("/images/customers-dark.svg"),
    ]);

    app.get("/staff/dashboard")
        .await
        .assert_inertia()
        .equals("panel.brandName", "North Staff")
        .equals("panel.brandLogo", "/images/north.svg")
        .equals("panel.favicon", "/images/staff.png");
    app.get("/customers/dashboard")
        .await
        .assert_inertia()
        .equals("panel.brandName", "Customers")
        .equals("panel.darkModeBrandLogo", "/images/customers-dark.svg")
        .missing("panel.brandLogo")
        .missing("panel.favicon");

    *brand.lock().unwrap() = "South".to_owned();
    app.get("/staff/dashboard")
        .await
        .assert_inertia()
        .equals("panel.brandName", "South Staff")
        .equals("panel.brandLogo", "/images/south.svg");
}

#[laravel::test]
async fn a_blank_brand_name_falls_back_to_the_app_name() {
    let app =
        common::app([Panel::new("staff").brand_name(|_: Context| async { Ok(" ".to_owned()) })]);

    app.get("/staff/dashboard")
        .await
        .assert_inertia()
        .equals("panel.brandName", "Laravel");
}
