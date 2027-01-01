//! Radio option resolution, value conversion and validation.

use crate::common;

use std::collections::BTreeMap;

use filament::expression::{case, state, switch, when};
use filament::forms::{Form, Radio, Repeater, Select, SelectOption, SelectOptionLabel, TextInput};
use filament::schemas::Breakpoint;
use filament::{Context, GridDirection, HtmlString};
use laravel::testing::prelude::*;
use serde::Deserialize;

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
async fn boolean_choices_validate_string_keys_and_submit_nullable_booleans() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({"notify": false, "rank": 1})) })
            .schema([
                Radio::new("notify")
                    .options(|_: Context| async { panic!("replaced") })
                    .boolean()
                    .boolean_true_label("Always")
                    .boolean_false_label("Never")
                    .one_of(["0", "1"])
                    .submit_using(|_, value| async move {
                        assert!(value.is_boolean() || value.is_null());
                        Ok(value)
                    }),
                Radio::new("rank").boolean().options([("1", "First")]),
                Radio::new("active").boolean().default(true),
            ]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({"notify": "0", "rank": "1", "active": "1"}),
        )
        .equals(
            "page.schema.0.schema.0.props.options",
            json!([
                {"value": "1", "label": "Always"}, {"value": "0", "label": "Never"}
            ]),
        );

    for (choice, expected) in [
        (json!("0"), json!(false)),
        (json!("1"), json!(true)),
        (json!(null), json!(null)),
        (json!(""), json!(null)),
    ] {
        app.post(METHODS)
            .json(common::submit(
                json!({"notify": choice, "rank": "1", "active": "1"}),
            ))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.get(),
            Some(json!({"notify": expected, "rank": "1", "active": true}))
        );
    }
    for invalid in [json!(true), json!(0), json!("01"), json!(["1"]), json!({})] {
        app.post(METHODS)
            .json(common::submit(json!({"notify": invalid})))
            .await
            .assert_errors(&["notify"]);
    }
}

#[laravel::test]
async fn typed_radios_validate_text_and_submit_the_first_enabled_choice() {
    #[derive(Deserialize)]
    struct Order {
        priority: u8,
        public: Option<bool>,
    }

    let app = common::form_app(
        Form::new("settings")
            .schema([
                Radio::new("priority")
                    .options([
                        SelectOption::new("0", "Legacy"),
                        SelectOption::new(0, "Normal"),
                        SelectOption::new("0", "Other"),
                    ])
                    .disable_option_when(|_, _, label| async move { Ok(label == "Legacy") })
                    .one_of(["0"])
                    .submit_using(|_, value| async move {
                        assert_eq!(value, json!(0));
                        Ok(value)
                    }),
                Radio::new("public")
                    .boolean()
                    .options([(false, "Private"), (true, "Public")])
                    .default(false),
            ])
            .submit_using(|_, order: Order| async move {
                assert_eq!(order.priority, 0);
                assert_eq!(order.public, Some(false));
                Ok(())
            }),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.public", "false");
    app.post(METHODS)
        .json(common::submit(json!({"priority": "0", "public": "false"})))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn radio_options_descriptions_and_layout_follow_expressions() {
    let detailed = state("mode").is("detailed");
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("mode").default("detailed"),
            Radio::new("status")
                .options(when(
                    detailed.clone(),
                    vec![SelectOption::new("01", HtmlString::new("<b>Draft</b>"))],
                    Vec::new(),
                ))
                .descriptions(when(
                    detailed.clone(),
                    BTreeMap::from([(
                        "01".to_owned(),
                        SelectOptionLabel::from(HtmlString::new("<b>Not visible</b>")),
                    )]),
                    BTreeMap::new(),
                ))
                .cards(detailed.clone())
                .inline(true)
                .inline(false)
                .columns([(Breakpoint::Md, 2)])
                .columns(3)
                .grid_direction(when(detailed, GridDirection::Row, GridDirection::Column)),
        )),
    );

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let status = page.prop("page.schema.0.schema.1").unwrap();
    let props = &status["props"];
    assert_eq!(
        props["options"],
        json!([{"value": "01", "label": {"html": "<b>Draft</b>", "plain": "Draft"}}])
    );
    assert_eq!(
        props["descriptions"],
        json!({"01": {"html": "<b>Not visible</b>", "plain": "Not visible"}})
    );
    assert_eq!(
        status["expressions"]["descriptions"]["if"][1]["value"],
        props["descriptions"]
    );
    assert_eq!(props["columns"], json!({"md": 2, "lg": 3}));
    assert_eq!(props["gridDirection"], "row");
    assert_eq!(props["inline"], false);
    assert_eq!(props["cards"], true);
    for name in ["options", "descriptions", "gridDirection", "cards"] {
        assert!(status["expressions"][name].is_object(), "{name}");
    }
}

#[laravel::test]
async fn submitted_values_must_match_current_enabled_options_exactly() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema((
            TextInput::new("plan").default("basic"),
            Radio::new("tier")
                .options(|context: Context| async move {
                    let mut options = vec![
                        SelectOption::new("01", HtmlString::new("<b>Priority</b>")),
                        SelectOption::new("02", "Retired").disabled(true),
                    ];
                    if context.get("plan") == "basic" {
                        options.push(SelectOption::new("03", "Standard"));
                    }
                    Ok(options)
                })
                .disable_option_when(|context: Context, value, label| async move {
                    assert_ne!(value, "02");
                    let disabled = label == "Priority" && context.get("plan") != "pro";
                    context.set("plan", "ignored");
                    Ok(disabled)
                })
                .validation_messages([("in", "Choose an available tier.")]),
        )),
    );
    for (plan, tier) in [("basic", "01"), ("pro", "02"), ("pro", "03"), ("pro", "1")] {
        app.post(METHODS)
            .json(common::submit(json!({"plan": plan, "tier": tier})))
            .await
            .assert_json_path("errors.tier", "Choose an available tier.");
    }
    assert_eq!(submitted.get(), None);
    let values = json!({"plan": "pro", "tier": "01"});
    app.post(METHODS)
        .json(common::submit(values.clone()))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(values));
}

#[laravel::test]
async fn disabled_conditions_merge_in_isolation_and_can_be_cleared() {
    let radio = Radio::new("status")
        .default("draft")
        .options([
            ("draft", "Draft"),
            ("published", "Published"),
            ("archived", "Archived"),
        ])
        .descriptions(|context: Context| async move {
            Ok(BTreeMap::from([(
                context.get_string("status").unwrap(),
                SelectOptionLabel::from(HtmlString::new("<em>Current</em>")),
            )]))
        })
        .disable_option_when(|context: Context, value, _| async move {
            context.set("status", "published");
            Ok(value == "archived")
        })
        .merge_disable_option_when(|context: Context, value: String, _| async move {
            Ok(context.get("status") == value)
        });
    let app = common::form_app(Form::new("settings").schema([radio.clone().helper_text(
        move |context: Context| {
            let radio = radio.clone();
            async move {
                let enabled = radio.enabled_options(&context).await?;
                assert_eq!(
                    enabled,
                    BTreeMap::from([("published".to_owned(), "Published".into())])
                );
                assert!(!radio.has_description("published", &context).await?);
                assert_eq!(
                    radio
                        .disable_option_when(false)
                        .enabled_options(&context)
                        .await?
                        .len(),
                    3
                );
                Ok("Choose a new status".to_owned())
            }
        },
    )]));
    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0.props.descriptions",
        json!({"draft": {"html": "<em>Current</em>", "plain": "Current"}}),
    );
}

#[laravel::test]
async fn invalid_radio_options_are_rejected_at_startup_even_in_inactive_branches() {
    let group = vec![SelectOption::group("Staff", [("admin", "Admin")])];
    for radio in [
        Radio::new("role").options(group.clone()),
        Radio::new("role").options(when(state("staff").is_true(), group.clone(), Vec::new())),
        Radio::new("role").options(switch(state("staff"), Vec::new(), [case(true, group)])),
        Radio::new("role").options([("", "None")]),
        Radio::new("role").options(when(
            state("staff").is_true(),
            vec![SelectOption::new("", "None")],
            Vec::new(),
        )),
    ] {
        let app = common::form_app(Form::new("settings").schema([radio]));
        let error = app
            .boot()
            .await
            .expect_err("invalid radio options")
            .to_string();
        assert!(
            error.contains("radio options cannot contain groups or empty values"),
            "{error}"
        );
    }
}

#[laravel::test]
async fn radio_choices_in_other_repeater_items_can_be_disabled_or_cleared() {
    let seats = when(
        state("role").is_filled(),
        vec![SelectOption::new("front", "Front")],
        Vec::new(),
    );
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("members").schema((
            Radio::new("role")
                .options([("lead", "Lead"), ("editor", "Editor")])
                .disable_options_when_selected_in_sibling_repeater_items(),
            Radio::new("notify").boolean().fix_indistinct_state(true),
            Select::new("seat")
                .options(seats)
                .disable_options_when_selected_in_sibling_repeater_items(),
        ))]),
    );
    let values = json!({
        "members": ["a", "b"], "members.a.role": "lead", "members.b.role": "editor",
        "members.a.notify": "0", "members.b.notify": "0",
        "members.a.seat": null, "members.b.seat": "front"
    });
    let response = app
        .post(METHODS)
        .json(common::update("members.a.notify", &values))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"], json!({"members.b.notify": null}));
    let seat = &response["schema"][0]["schema"][0]["schema"][2];
    assert_eq!(seat["props"]["options"][0]["disabled"], true);
    assert!(seat["expressions"].get("options").is_none());
    assert_eq!(
        response["schema"][0]["schema"][0]["schema"][0]["props"]["options"],
        json!([
            {"value": "lead", "label": "Lead"},
            {"value": "editor", "label": "Editor", "disabled": true}
        ])
    );
    app.post(METHODS)
        .json(common::submit(values))
        .await
        .assert_errors(&["members.a.notify", "members.b.notify"]);
}

#[laravel::test]
async fn fixing_duplicate_choices_keeps_the_last_edit_and_can_be_turned_off() {
    let role = Radio::new("role")
        .options([("lead", "Lead")])
        .fix_indistinct_state(true);
    let values = json!({"members": ["a", "b"], "members.a.role": "lead", "members.b.role": "lead"});
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("members").schema([role.clone()])]),
    );
    let response = app
        .post(METHODS)
        .json(json!({
            "component": "settings", "method": "afterStateUpdated", "state": values,
            "updated": ["members.a.role", "members.b.role"]
        }))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"], json!({"members.a.role": null}));

    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([Repeater::new("members").schema([role.fix_indistinct_state(false)])]),
    );
    app.post(METHODS)
        .json(json!({
            "component": "settings", "method": "submit", "state": values,
            "updated": ["members.a.role"]
        }))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({"members": [{"role": "lead"}, {"role": "lead"}]}))
    );
}
