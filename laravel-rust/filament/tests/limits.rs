//! The most items a form's fields with items hold.

mod common;

use filament::Context;
use filament::forms::{DEFAULT_MAX_ITEMS_FOR_PROCESSING, Repeater, TextInput};
use filament::schemas::{Component, Section};
use laravel::testing::prelude::*;
use serde_json::Value;

use common::{METHODS, PAGE, Submission, Submitted};

fn limited() -> Application {
    common::form_app(
        Submitted::default().form().schema([
            Component::from(TextInput::new("title")),
            Component::from(
                Repeater::new("members")
                    .max_items_for_processing(2)
                    .schema([TextInput::new("name")]),
            ),
            Component::from(Repeater::new("notes").schema([TextInput::new("text")])),
        ]),
    )
}

fn limited_state(members: &Value) -> Value {
    json!({ "title": "", "members": members, "notes": [] })
}

#[laravel::test]
async fn more_items_than_a_repeater_holds_fail_the_request_whichever_method_sends_them() {
    let app = limited();

    for method in ["afterStateUpdated", "submit"] {
        app.post(METHODS)
            .json(json!({ "component": "settings", "method": method, "state": limited_state(&json!(["a", "b", "c"])) }))
            .await
            .assert_status(422)
            .assert_invalid(&["members"]);
    }
}

#[laravel::test]
async fn a_repeater_without_max_items_for_processing_holds_at_most_the_default() {
    let keys: Vec<String> = (0..=DEFAULT_MAX_ITEMS_FOR_PROCESSING)
        .map(|key| format!("k{key}"))
        .collect();

    limited()
        .post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": { "title": "", "members": [], "notes": keys } }))
        .await
        .assert_status(422)
        .assert_invalid(&["notes"]);
}

#[laravel::test]
async fn adding_or_duplicating_an_item_at_a_repeaters_max_items_for_processing_changes_nothing() {
    let app = limited();

    for (method, arguments) in [("add", json!({})), ("duplicate", json!({ "item": "a" }))] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings.members",
                method,
                arguments,
                common::holding(
                    limited_state(&json!(["a", "b"])),
                    json!({ "members.a.name": "", "members.b.name": "" }),
                ),
            ))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{method}: {response}");
    }
}

#[laravel::test]
async fn repeaters_sharing_a_path_enforce_the_lower_limit_in_either_order() {
    for strict_first in [true, false] {
        let mut fields = [
            Repeater::new("members")
                .key("wide")
                .max_items_for_processing(4),
            Repeater::new("members")
                .key("narrow")
                .max_items_for_processing(2),
        ];
        if strict_first {
            fields.reverse();
        }
        let submitted = Submitted::default();
        let app = common::form_app(submitted.form().schema(fields.clone()));
        for (method, arguments) in [("add", json!({})), ("duplicate", json!({"item":"a"}))] {
            let response = app
                .post(METHODS)
                .json(common::call(
                    "settings.wide",
                    method,
                    arguments.clone(),
                    json!({"members":["a"]}),
                ))
                .await
                .assert_ok()
                .json();
            assert_eq!(
                response["state"]["members"].as_array().map(Vec::len),
                Some(2)
            );
            let response = app
                .post(METHODS)
                .json(common::call(
                    "settings.wide",
                    method,
                    arguments,
                    json!({"members":["a","b"]}),
                ))
                .await
                .assert_ok()
                .json();
            assert!(response.get("state").is_none(), "{method}: {response}");
        }

        app.post(METHODS)
            .json(common::submit(json!({"members":["a","b","c"]})))
            .await
            .assert_status(422)
            .assert_invalid(&["members"]);
        assert!(submitted.get().is_none());

        common::form_app(
            submitted
                .form()
                .fill_using(|_| async { Ok(json!({"members":[{}, {}, {}]})) })
                .schema(fields),
        )
        .get(PAGE)
        .await
        .assert_status(500);
    }
}

#[laravel::test]
async fn submitting_a_mode_that_adds_a_stricter_repeater_limits_the_shared_rows() {
    let submitted = Submitted::default();
    let strict = Section::new("Limits").schema(|context: Context| async move {
        Ok(if context.get_string("mode").as_deref() == Some("strict") {
            vec![
                Repeater::new("members")
                    .key("strict")
                    .max_items_for_processing(2)
                    .into(),
            ]
        } else {
            Vec::new()
        })
    });
    let app = common::form_app(
        submitted.form().schema([
            Component::from(TextInput::new("mode")),
            Repeater::new("members")
                .key("wide")
                .max_items_for_processing(4)
                .into(),
            strict.into(),
        ]),
    );
    let submit = |mode: &str| common::submit(json!({ "mode": mode, "members": ["a", "b", "c"] }));

    app.post(METHODS)
        .json(submit("wide"))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(submit("strict"))
        .await
        .assert_status(422)
        .assert_invalid(&["members"]);
    assert_eq!(
        submitted.get(),
        Some(json!({ "mode": "wide", "members": [{}, {}, {}] }))
    );
}

#[laravel::test]
async fn adding_or_duplicating_an_item_at_the_forms_max_items_for_processing_changes_nothing() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .max_items_for_processing(4)
            .schema([
                Component::from(Repeater::new("a").schema([TextInput::new("x")])),
                Component::from(Repeater::new("b").schema([TextInput::new("x")])),
            ]),
    );
    let state = json!({
        "a": ["a1", "a2"],
        "b": ["b1", "b2"],
        "a.a1.x": "",
        "a.a2.x": "",
        "b.b1.x": "",
        "b.b2.x": "",
    });

    for (component, method, arguments) in [
        ("settings.a", "add", json!({})),
        ("settings.b", "duplicate", json!({ "item": "b1" })),
    ] {
        let response = app
            .post(METHODS)
            .json(common::call(component, method, arguments, state.clone()))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{method}: {response}");
    }
}

#[laravel::test]
async fn a_max_items_for_processing_closure_reads_no_form_state_so_the_browser_cant_raise_it() {
    // The plan comes from the browser, so it can't raise the limit: the closure sees no state.
    let plan_limit = |context: Context| async move {
        Ok(if context.get_string("plan").as_deref() == Some("pro") {
            10
        } else {
            2
        })
    };
    let app = common::form_app(
        Submitted::default()
            .form()
            .max_items_for_processing(plan_limit)
            .schema([
                Component::from(TextInput::new("plan")),
                Component::from(
                    Repeater::new("members")
                        .max_items_for_processing(plan_limit)
                        .schema([TextInput::new("name")]),
                ),
            ]),
    );

    app.post(METHODS)
        .json(common::update(
            "plan",
            &json!({ "plan": "pro", "members": ["a", "b", "c"] }),
        ))
        .await
        .assert_status(422)
        .assert_invalid(&["members"]);

    for (method, arguments) in [("add", json!({})), ("duplicate", json!({ "item": "a" }))] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings.members",
                method,
                arguments,
                json!({ "plan": "pro", "members": ["a", "b"], "members.a.name": "", "members.b.name": "" }),
            ))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{method}: {response}");
    }
}

#[laravel::test]
async fn a_forms_fields_with_items_hold_at_most_its_max_items_for_processing_together() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .max_items_for_processing(12)
            .schema([Repeater::new("outer")
                .schema([Repeater::new("inner").schema([TextInput::new("b")])])]),
    );
    let mut state = json!({ "outer": ["o1", "o2", "o3"] });

    for outer in ["o1", "o2", "o3"] {
        state[format!("outer.{outer}.inner")] = json!(["a", "b", "c"]);
    }

    // Every item counts, the outer ones too, so 3 and 3 × 3 fit, but not 2 more.
    app.post(METHODS)
        .json(common::update("outer", &state))
        .await
        .assert_ok();

    state["outer.o3.inner"] = json!(["a", "b", "c", "d", "e"]);
    app.post(METHODS)
        .json(common::update("outer", &state))
        .await
        .assert_status(422)
        .assert_invalid(&["state"]);

    // The items count across the passes that reset a disabled repeater to the server's items,
    // which then get the browser's values for the fields that appear in them for the browser's
    // values.
    let inner = Section::new("Tags").schema(|context: Context| async move {
        Ok(if context.get_string("/mode").as_deref() == Some("tags") {
            vec![Repeater::new("inner").into()]
        } else {
            Vec::new()
        })
    });
    let app = common::form_app(
        Submitted::default()
            .form()
            .max_items_for_processing(5)
            .fill_using(|_| async { Ok(json!({ "outer": [{}] })) })
            .schema([
                Component::from(TextInput::new("mode")),
                Repeater::new("notes").into(),
                Repeater::new("outer").disabled(true).schema([inner]).into(),
            ]),
    );
    let update = |notes: Value| {
        common::update(
            "notes",
            &json!({ "mode": "tags", "notes": notes, "outer": [], "outer.0.inner": ["a", "b"] }),
        )
    };
    app.post(METHODS)
        .json(update(json!(["n1", "n2"])))
        .await
        .assert_ok();
    app.post(METHODS)
        .json(update(json!(["n1", "n2", "n3", "n4"])))
        .await
        .assert_status(422)
        .assert_invalid(&["state"]);
}

#[laravel::test]
async fn too_many_items_from_the_server_fail_with_an_error_naming_the_field() {
    // A fill with more items than the repeater holds is the app's mistake.
    common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async { Ok(json!({ "members": [{}, {}, {}] })) })
            .schema([Repeater::new("members").max_items_for_processing(2)]),
    )
    .get(PAGE)
    .await
    .assert_status(500);

    // So is a hook that sets them.
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(TextInput::new("seed").after_state_updated(
            |context: Context| async move {
                context.set("members", json!([{}, {}, {}]));
                Ok(())
            },
        )),
        Component::from(Repeater::new("members").max_items_for_processing(2)),
    ]));

    app.post(METHODS)
        .json(common::update(
            "seed",
            &json!({ "seed": "x", "members": [] }),
        ))
        .await
        .assert_status(500);
}

#[laravel::test]
async fn a_locked_repeaters_server_items_count_towards_the_forms_max_items_for_processing() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .max_items_for_processing(4)
            .fill_using(|_| async { Ok(json!({ "locked": [{}, {}, {}] })) })
            .schema([
                Component::from(Repeater::new("notes")),
                Component::from(Repeater::new("locked").disabled(true)),
            ]),
    );
    // The browser can't change the locked items, whatever it sends for them.
    let state = |notes: Value| json!({ "notes": notes, "locked": [] });

    app.post(METHODS)
        .json(common::update("notes", &state(json!(["n1"]))))
        .await
        .assert_ok();
    app.post(METHODS)
        .json(common::update("notes", &state(json!(["n1", "n2"]))))
        .await
        .assert_status(422)
        .assert_invalid(&["state"]);
}
