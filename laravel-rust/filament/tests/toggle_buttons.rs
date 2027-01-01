//! Toggle buttons: option styling, value conversion and validation.

use crate::common;

use std::collections::BTreeMap;

use filament::expression::{state, when};
use filament::forms::{Form, Repeater, SelectOption, TextInput, ToggleButtons};
use filament::schemas::Breakpoint;
use filament::{Color, Context, GridDirection, HasLabel, Heroicon, Page, Panel, Size};
use laravel::Enum as _;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
#[serde(rename_all = "snake_case")]
enum Priority {
    Low,
    High,
    Urgent,
}

impl HasLabel for Priority {
    fn label(&self) -> String {
        match self {
            Self::Urgent => "Urgent!".to_owned(),
            _ => String::new(),
        }
    }

    fn color(&self) -> Option<Color> {
        Some(match self {
            Self::Low => Color::Gray,
            _ => Color::Danger,
        })
    }

    fn icon(&self) -> Option<String> {
        matches!(self, Self::Urgent).then(|| Heroicon::OutlinedFire.into())
    }

    fn description(&self) -> Option<String> {
        Some("Buttons have no room for this.".to_owned())
    }
}

#[laravel::test]
async fn single_and_multiple_choices_submit_false_zero_and_enum_variants_with_their_own_types() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async {
                Ok(json!({"liked": false, "tags": [0, "php", 0], "priorities": [Priority::Low]}))
            })
            .schema(vec![
                ToggleButtons::new("liked").boolean().required(true),
                ToggleButtons::new("level")
                    .options([(0, "Normal"), (1, "High")])
                    .default(0),
                ToggleButtons::new("tags").multiple(true).options([
                    SelectOption::new(0, "None"),
                    SelectOption::new("php", "PHP"),
                    SelectOption::new("go", "Go"),
                ]),
                ToggleButtons::new("priorities")
                    .multiple(true)
                    .options(Priority::VARIANTS),
                ToggleButtons::new("optional")
                    .multiple(true)
                    .options([("a", "A")]),
            ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({
                "liked": "0", "level": "0", "tags": ["0", "php"], "priorities": ["low"],
                "optional": []
            }),
        )
        .equals("page.schema.0.schema.0.props.multiple", false)
        .equals("page.schema.0.schema.2.props.multiple", true);

    app.post(METHODS)
        .json(common::submit(json!({
            "liked": "0", "level": "0", "tags": ["go", "0"], "priorities": ["urgent", "low"],
            "optional": []
        })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({
            "liked": false,
            "level": 0,
            "tags": ["go", 0],
            "priorities": ["urgent", "low"],
            "optional": [],
        }))
    );

    app.post(METHODS)
        .json(common::submit(json!({
            "liked": "1", "level": "", "tags": null, "priorities": null, "optional": null
        })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({
            "liked": true, "level": null, "tags": [], "priorities": [], "optional": []
        }))
    );
}

#[laravel::test]
async fn a_choice_that_stops_being_multiple_keeps_its_first_value() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({"plan": "solo", "tags": ["go", "php"]})) })
            .schema((
                TextInput::new("plan").live(true),
                ToggleButtons::new("tags")
                    .multiple(|context: Context| async move { Ok(context.get("plan") == "team") })
                    .options([("php", "PHP"), ("go", "Go")]),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.tags", "go")
        .equals("page.schema.0.schema.1.props.multiple", false);

    app.post(METHODS)
        .json(common::update(
            "plan",
            &json!({"plan": "team", "tags": "go"}),
        ))
        .await
        .assert_json_path("state.tags", json!(["go"]));
    app.post(METHODS)
        .json(common::update(
            "plan",
            &json!({"plan": "solo", "tags": ["php", "go"]}),
        ))
        .await
        .assert_json_path("state.tags", "php");

    app.post(METHODS)
        .json(common::submit(json!({"plan": "solo", "tags": ["go"]})))
        .await
        .assert_errors(&["tags"]);
    app.post(METHODS)
        .json(common::submit(json!({"plan": "solo", "tags": "go"})))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({"plan": "solo", "tags": "go"})));
}

#[laravel::test]
async fn validation_rejects_values_that_are_not_enabled_options_whatever_their_styling() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("plan").default("free"),
            ToggleButtons::new("status")
                .options(|context: Context| async move {
                    Ok(if context.get("plan") == "free" {
                        vec![SelectOption::new("draft", "Draft")]
                    } else {
                        vec![
                            SelectOption::new("draft", "Draft"),
                            SelectOption::new("published", "Published"),
                            SelectOption::new("archived", "Archived"),
                        ]
                    })
                })
                .disable_option_when(|_, value, _| async move { Ok(value == "archived") })
                .colors([("secret", Color::Danger)])
                .tooltips([("archived", "Archived posts can’t be chosen.")]),
            ToggleButtons::new("tags").multiple(true).options([
                SelectOption::new("php", "PHP"),
                SelectOption::new("go", "Go"),
                SelectOption::new("rust", "Rust").disabled(true),
            ]),
        )),
    );

    for (status, tags) in [
        (json!("published"), json!([])),
        (json!("archived"), json!([])),
        (json!("secret"), json!([])),
        (json!(["draft"]), json!([])),
        (json!(0), json!([])),
        (json!(null), json!(["php", "php"])),
        (json!(null), json!(["rust"])),
        (json!(null), json!("php")),
        (json!(null), json!(["php", "go", "unknown"])),
        (json!(null), json!([0])),
    ] {
        let field = if status.is_null() { "tags" } else { "status" };
        app.post(METHODS)
            .json(common::submit(
                json!({"plan": "free", "status": status, "tags": tags}),
            ))
            .await
            .assert_json_path(
                &format!("errors.{field}"),
                format!("The selected {field} is invalid."),
            );
    }

    app.post(METHODS)
        .json(common::submit(
            json!({"plan": "pro", "status": "published", "tags": ["go", "php"]}),
        ))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn a_required_multiple_choice_may_be_empty_while_editing_but_not_on_submit() {
    let app = common::form_app(
        Form::new("settings").schema([
            ToggleButtons::new("tags")
                .multiple(true)
                .required(true)
                .options([("php", "PHP"), ("go", "Go")])
                .live(true),
            ToggleButtons::new("status")
                .required(true)
                .options([("draft", "Draft")]),
        ]),
    );
    let values = json!({"tags": [], "status": null});

    app.post(METHODS)
        .json(common::update("tags", &values))
        .await
        .assert_ok()
        .assert_no_errors(&["tags"]);

    app.post(METHODS)
        .json(common::submit(values))
        .await
        .assert_json_path("errors.tags", "The tags field is required.")
        .assert_json_path("errors.status", "The status field is required.");
}

#[laravel::test]
async fn nonempty_color_and_icon_maps_replace_those_of_enums_and_boolean() {
    let form = Form::new("settings").schema(vec![
        ToggleButtons::new("priority").options(Priority::VARIANTS),
        ToggleButtons::new("override")
            .options(Priority::VARIANTS)
            .colors([("low", Color::Info)])
            .icons(|_: Context| async {
                Ok(BTreeMap::from([(
                    "high".to_owned(),
                    String::from(Heroicon::OutlinedArrowUp),
                )]))
            }),
        ToggleButtons::new("restored")
            .options(Priority::VARIANTS)
            .colors([("low", Color::Info)])
            .colors(BTreeMap::new()),
        ToggleButtons::new("liked")
            .boolean()
            .boolean_true_label("Absolutely!"),
        ToggleButtons::new("feedback")
            .boolean()
            .colors([("1", Color::Primary)])
            .icons(BTreeMap::new()),
        ToggleButtons::new("reset")
            .colors([("1", Color::Primary)])
            .boolean(),
    ]);
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([form])])]);

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let props = |index: usize| {
        page.prop(&format!("page.schema.0.schema.{index}.props"))
            .unwrap()
    };

    assert_eq!(
        props(0)["options"],
        json!([
            {"value": "low", "label": "Low"},
            {"value": "high", "label": "High"},
            {"value": "urgent", "label": "Urgent!"}
        ])
    );
    assert_eq!(
        props(0)["colors"],
        json!({"low": "gray", "high": "danger", "urgent": "danger"})
    );
    assert_eq!(props(0)["icons"], json!({"urgent": "heroicon-o-fire"}));
    assert_eq!(props(1)["colors"], json!({"low": "info"}));
    assert_eq!(props(1)["icons"], json!({"high": "heroicon-o-arrow-up"}));
    assert_eq!(
        props(3)["options"],
        json!([{"value": "1", "label": "Absolutely!"}, {"value": "0", "label": "No"}])
    );
    assert_eq!(props(3)["colors"], json!({"1": "success", "0": "danger"}));
    assert_eq!(
        props(3)["icons"],
        json!({
            "1": "forms::components.toggle-buttons.boolean.true",
            "0": "forms::components.toggle-buttons.boolean.false"
        })
    );
    assert_eq!(props(4)["colors"], json!({"1": "primary"}));
    assert_eq!(props(4)["icons"], json!({}));
    assert_eq!(props(5)["colors"], json!({"1": "success", "0": "danger"}));
    assert_eq!(
        props(2)["colors"],
        json!({"low": "gray", "high": "danger", "urgent": "danger"})
    );

    let response = app.get(PAGE).header("X-Locale", "ar").await;
    response.assert_inertia().equals(
        "page.schema.0.schema.4.props.options",
        json!([{"value": "1", "label": "نعم"}, {"value": "0", "label": "لا"}]),
    );
}

#[laravel::test]
async fn layout_size_and_tooltip_settings_are_sent_with_their_defaults() {
    let app = common::form_app(
        Form::new("settings").schema([
            ToggleButtons::new("plain").options([("a", "A")]),
            ToggleButtons::new("styled")
                .options([("a", "A"), ("b", "B")])
                .grouped(true)
                .inline(true)
                .full_width(true)
                .hidden_button_labels(true)
                .size(Size::Small)
                .tooltips([("a", ""), ("b", "Second")])
                .columns([(Breakpoint::Md, 2)])
                .grid_direction(GridDirection::Row),
            ToggleButtons::new("reset")
                .options([("a", "A")])
                .size(Size::Large)
                .size(Size::Medium)
                .grouped(true)
                .grouped(false),
        ]),
    );

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let props = |index: usize| {
        page.prop(&format!("page.schema.0.schema.{index}.props"))
            .unwrap()
    };

    let plain = props(0);
    for (name, value) in [
        ("multiple", json!(false)),
        ("inline", json!(false)),
        ("grouped", json!(false)),
        ("fullWidth", json!(false)),
        ("hiddenButtonLabels", json!(false)),
        ("size", json!("md")),
        ("colors", json!({})),
        ("icons", json!({})),
        ("tooltips", json!({})),
    ] {
        assert_eq!(plain[name], value, "{name}");
    }
    assert!(plain.get("columns").is_none() && plain.get("gridDirection").is_none());

    let styled = props(1);
    for (name, value) in [
        ("inline", json!(true)),
        ("grouped", json!(true)),
        ("fullWidth", json!(true)),
        ("hiddenButtonLabels", json!(true)),
        ("size", json!("sm")),
        ("tooltips", json!({"b": "Second"})),
        ("columns", json!({"md": 2})),
        ("gridDirection", json!("row")),
    ] {
        assert_eq!(styled[name], value, "{name}");
    }

    assert_eq!(props(2)["size"], "md");
    assert_eq!(props(2)["grouped"], false);
}

#[laravel::test]
async fn invalid_options_and_expression_styling_are_rejected_at_startup() {
    for (field, problem) in [
        (
            ToggleButtons::new("role")
                .options([SelectOption::group("Staff", [("admin", "Admin")])]),
            "toggle button options cannot contain groups or empty values",
        ),
        (
            ToggleButtons::new("role").options([("", "None")]),
            "toggle button options cannot contain groups or empty values",
        ),
        (
            ToggleButtons::new("role").multiple(state("staff").is_true()),
            "multiple() takes a fixed value or a closure, not an expression",
        ),
        (
            ToggleButtons::new("role").colors(when(
                state("staff").is_true(),
                BTreeMap::from([("admin".to_owned(), Color::Danger)]),
                BTreeMap::new(),
            )),
            "colors() takes a fixed value or a closure, not an expression",
        ),
    ] {
        let app = common::form_app(Form::new("settings").schema([field]));
        let error = app.boot().await.expect_err(problem).to_string();
        assert!(error.contains(problem), "{error}");
    }
}

#[laravel::test]
async fn choices_in_other_repeater_items_can_be_disabled_or_cleared() {
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("members").schema((
            ToggleButtons::new("roles")
                .multiple(true)
                .options([("lead", "Lead"), ("editor", "Editor")])
                .disable_options_when_selected_in_sibling_repeater_items(),
            ToggleButtons::new("seat")
                .options([("front", "Front"), ("back", "Back")])
                .fix_indistinct_state(true),
        ))]),
    );
    let values = json!({
        "members": ["a", "b"], "members.a.roles": ["lead"], "members.b.roles": [],
        "members.a.seat": "front", "members.b.seat": "front"
    });

    let response = app
        .post(METHODS)
        .json(common::update("members.a.seat", &values))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"], json!({"members.b.seat": null}));
    assert_eq!(
        response["schema"][0]["schema"][1]["schema"][0]["props"]["options"],
        json!([
            {"value": "lead", "label": "Lead", "disabled": true},
            {"value": "editor", "label": "Editor"}
        ])
    );
}
