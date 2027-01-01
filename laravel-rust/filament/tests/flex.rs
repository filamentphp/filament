//! Native flex shortcuts, growth inheritance and local-item callback boundaries.

use crate::common;

use filament::expression::{state, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{Entry, TextEntry};
use filament::schemas::{Breakpoint, CustomComponent, Flex, Text};
use filament::{Alignment, Page, Panel, Schema, VerticalAlignment};
use laravel::testing::prelude::*;
use serde_json::Value;

#[laravel::test]
async fn flex_rejects_grid_breakpoints_including_in_inactive_expression_branches() {
    for flex in [
        Flex::new(["Details"]).from(Breakpoint::ContainerSm),
        Flex::new(["Details"]).from(|_| async { Ok(Breakpoint::FallbackLg) }),
        Flex::new(["Details"]).from(when(
            state("compact").is_true(),
            Breakpoint::ContainerMd,
            Breakpoint::Md,
        )),
    ] {
        let app = common::form_app(Form::new("settings").schema([flex]));
        app.get(common::PAGE).await.assert_server_error();
    }
}

#[laravel::test]
async fn native_shortcuts_replace_callbacks_and_restore_defaults_without_placeholder_arguments() {
    let empty = || Schema::default();
    let app = common::app([Panel::new("admin").pages([Page::new("home").content([
        Flex::new(empty()).align_start(),
        Flex::new(empty()).align_center(),
        Flex::new(empty()).align_end(),
        Flex::new(empty()).align_between(),
        Flex::new(empty()).align_justify(),
        Flex::new(empty()).align_left(),
        Flex::new(empty()).align_right(),
        Flex::new(empty()).vertically_align_center(),
        Flex::new(empty()).vertically_align_end(),
        Flex::new(empty())
            .from(|_| async { Err(laravel::Error::msg("replaced breakpoint ran")) })
            .without_from()
            .alignment(|_| async { Err(laravel::Error::msg("replaced alignment ran")) })
            .align_start()
            .vertical_alignment(|_| async {
                Err(laravel::Error::msg("replaced vertical alignment ran"))
            })
            .vertically_align_start(),
        Flex::new(empty())
            .align_start()
            .alignment(|_| async { Ok(Alignment::End) })
            .vertically_align_start()
            .vertical_alignment(|_| async { Ok(VerticalAlignment::Center) })
            .without_from()
            .from(|_| async { Ok(Breakpoint::Md) }),
    ])])]);

    let response = app.get("/admin/home").await;
    response.assert_ok();
    let inertia = response.assert_inertia();
    let rows = inertia
        .prop("page.schema")
        .unwrap()
        .as_array()
        .expect("rows");
    for (row, alignment) in rows.iter().zip([
        "start", "center", "end", "between", "justify", "left", "right", "start", "start", "start",
    ]) {
        assert_eq!(row["props"]["alignment"], alignment);
        assert_eq!(row["props"]["from"], "default");
    }
    assert_eq!(rows[7]["props"]["verticalAlignment"], "center");
    assert_eq!(rows[8]["props"]["verticalAlignment"], "end");
    assert_eq!(rows[9]["props"]["verticalAlignment"], "start");
    assert_eq!(
        rows[10]["props"],
        json!({"from": "md", "alignment": "end", "verticalAlignment": "center"})
    );
}

#[laravel::test]
async fn growth_is_shared_by_custom_components_fields_entries_and_forms_and_can_be_cleared() {
    let app = common::app([
        Panel::new("admin").pages([Page::new("home").content([Flex::new((
            CustomComponent::new("custom", ()).grow(false),
            TextInput::new("name").grow(false),
            TextEntry::new("name").grow(false),
            Entry::custom("status", CustomComponent::new("status", ())).grow(false),
            Form::new("profile").grow(false),
            Text::new("Inherited")
                .grow(|_| async { Err(laravel::Error::msg("cleared growth ran")) })
                .without_grow(),
            TextInput::new("other").grow(false).without_grow(),
            TextEntry::new("entry").grow(false).without_grow(),
            Form::new("form").grow(false).without_grow(),
        ))])]),
    ]);

    let response = app.get("/admin/home").await;
    response.assert_ok();
    let inertia = response.assert_inertia();
    let children = inertia
        .prop("page.schema.0.schema")
        .unwrap()
        .as_array()
        .expect("children");
    for child in &children[..5] {
        assert_eq!(child["grow"], false);
        assert!(child.get("growWhen").is_none());
        assert!(child["props"].get("grow").is_none());
    }
    for child in &children[5..] {
        assert!(child.get("grow").is_none());
        assert!(child.get("growWhen").is_none());
    }
}

#[laravel::test]
async fn local_item_templates_allow_expressions_but_do_not_evaluate_growth_callbacks() {
    let app = common::app([
        Panel::new("admin").pages([Page::new("home").content([Form::new("profile").schema((
            Repeater::new("local").default_items(0).schema([Flex::new([
                TextInput::new("name").grow(state("enabled").is_true())
            ])
            .from(when(
                state("enabled").is_true(),
                Breakpoint::Md,
                Breakpoint::Lg,
            ))]),
            Repeater::new("server")
                .default_items(0)
                .schema([Flex::new([TextInput::new("name").grow(|_| async move {
                    Err(laravel::Error::msg(
                        "item templates evaluated a growth callback",
                    ))
                })])]),
        ))])]),
    ]);

    let response = app.get("/admin/home").await;
    response.assert_ok();
    let inertia = response.assert_inertia();
    let local = inertia
        .prop("page.schema.0.props.localItems")
        .expect("local items");
    assert_eq!(local["fields"]["local"]["mode"], "create");
    assert_eq!(local["fields"]["server"]["mode"], "existing");
    let template = &local["schema"][0]["schema"][0]["schema"][0];
    assert!(template["expressions"]["from"].is_object());
    assert!(template["schema"][0]["growWhen"].is_object());
    assert_ne!(local, &Value::Null);
}

#[laravel::test]
async fn forms_in_a_callback_schema_keep_growth_in_their_parent_state_scope() {
    let app = common::app([
        Panel::new("admin").pages([Page::new("home").content([Flex::new(|_| async {
            Ok([Form::new("profile").grow(state("enabled").is_true())])
        })
        .state_path("details")])]),
    ]);

    app.get("/admin/home")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.grow", false)
        .equals(
            "page.schema.0.schema.0.growWhen",
            json!({ "eq": [{ "state": "details.enabled" }, { "value": true }] }),
        );
}
