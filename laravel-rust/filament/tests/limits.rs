//! The most items a form's fields with items hold.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{
    DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING, DEFAULT_MAX_ITEMS_FOR_PROCESSING, Repeater, Select,
    TextInput,
};
use filament::schemas::{Component, Method, Section};
use filament::{Context, Schema};
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

fn limited() -> Application {
    common::form_app(
        Submitted::default().form().schema((
            TextInput::new("title"),
            Repeater::new("members")
                .max_items_for_processing(2)
                .schema([TextInput::new("name")]),
            Repeater::new("notes").schema([TextInput::new("text")]),
        )),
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

    for (method, arguments) in [("add", json!({})), ("clone", json!({ "item": "a" }))] {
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
                .cloneable(true)
                .max_items_for_processing(4),
            Repeater::new("members")
                .key("narrow")
                .cloneable(true)
                .max_items_for_processing(2),
        ];
        if strict_first {
            fields.reverse();
        }
        let submitted = Submitted::default();
        let app = common::form_app(submitted.form().schema(fields.clone()));
        for (method, arguments) in [("add", json!({})), ("clone", json!({"item":"a"}))] {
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
#[expect(
    clippy::large_stack_arrays,
    reason = "the test builds each repeater once"
)]
async fn default_items_obey_the_strictest_limit_before_allocation_or_fill() {
    for members in [
        Repeater::new("members").default_items(|_: Context| async { Ok(usize::MAX) }),
        Repeater::new("members").default_items(3),
        Repeater::new("members").default(json!([{}, {}, {}])),
        Repeater::new("members")
            .default(|_: Context| async { Ok(json!({"a": {}, "b": {}, "c": {}})) }),
    ] {
        let submitted = Submitted::default();
        let saved = submitted.clone();
        let app = common::form_app(
            submitted
                .form()
                .fill_using(move |_| {
                    let values = saved.get();
                    async move { Ok(values.unwrap_or(Value::Null)) }
                })
                .schema([
                    members.key("wide").fill_using(|_, value| async move {
                        assert_eq!(value, json!([]));
                        Ok(value)
                    }),
                    Repeater::new("members")
                        .key("narrow")
                        .max_items_for_processing(2),
                ]),
        );
        app.get(PAGE).await.assert_status(500);
        app.post(METHODS)
            .json(common::submit(json!({})))
            .await
            .assert_status(422)
            .assert_invalid(&["members"]);
        app.post(METHODS)
            .json(common::submit(json!({"members": []})))
            .await
            .assert_submitted();
        assert_eq!(submitted.get(), Some(json!({"members": []})));
    }
}

#[laravel::test]
async fn nested_defaults_share_the_remaining_form_budget_with_siblings_in_the_same_pass() {
    for members in [
        Repeater::new("members").default_items(|_: Context| async { Ok(2) }),
        Repeater::new("members").default(|_: Context| async { Ok(json!([{}, {}])) }),
    ] {
        let calls = Arc::new(AtomicUsize::new(0));
        let fills = Arc::clone(&calls);
        let app = common::form_app(
            Submitted::default()
                .form()
                .max_items_for_processing(5)
                .schema([Repeater::new("teams")
                    .default_items(2)
                    .schema([members.fill_using(move |_, value| {
                        fills.fetch_add(1, Ordering::SeqCst);
                        async move { Ok(value) }
                    })])]),
        );
        app.get(PAGE).await.assert_status(500);
        assert_eq!(calls.swap(0, Ordering::SeqCst), 1);
        app.post(METHODS)
            .json(common::submit(json!({"teams": ["a", "b"]})))
            .await
            .assert_status(422)
            .assert_invalid(&["state"]);
        assert_eq!(calls.load(Ordering::SeqCst), 1);
    }
}

#[laravel::test]
async fn a_slot_collection_leaves_only_the_remaining_budget_for_local_nested_defaults() {
    for limit in [2, 3] {
        let app = common::form_app(
            Submitted::default()
                .form()
                .max_items_for_processing(limit)
                .schema((
                    TextInput::new("title").below_content(Repeater::new("references")),
                    Repeater::new("orders")
                        .default_items(0)
                        .schema([Repeater::new("lines")]),
                )),
        );
        app.get(PAGE)
            .await
            .assert_inertia()
            .equals(
                "page.schema.0.props.state",
                json!({"title": "", "references": ["0"], "orders": []}),
            )
            .equals("page.schema.0.props.localItems.limit", limit)
            .equals(
                "page.schema.0.props.localItems.fields",
                json!({
                    "references": {"limit": 100, "mode": "existing"},
                    "orders": {"limit": 100, "mode": "create"},
                    "orders.__fi__.lines": {"limit": 100, "mode": "create", "defaultItems": 1}
                }),
            )
            .equals(
                "page.schema.0.props.localItems.state",
                json!({"orders.__fi__.lines": ["__fi__"]}),
            );

        let response = app
            .post(METHODS)
            .json(common::update(
                "orders",
                &json!({"title": "", "references": ["0"], "orders": ["new"]}),
            ))
            .await;
        if limit == 2 {
            response.assert_status(422).assert_invalid(&["state"]);
        } else {
            response.assert_ok();
        }
    }
}

#[laravel::test]
async fn collection_and_item_slots_count_at_their_enclosing_state_paths() {
    let app = common::form_app(
        Submitted::default().form().schema((
            Section::new("Details")
                .state_path("data")
                .schema([Repeater::new("groups")
                    .below_content(Repeater::new("references"))
                    .schema([TextInput::new("name").below_content(Repeater::new("tags"))])]),
            Repeater::new("orders").default_items(0),
        )),
    );
    let existing = json!({"limit": 100, "mode": "existing"});
    app.get(PAGE).await.assert_inertia()
        .equals("page.schema.0.props.state", json!({
            "data.groups": ["0"], "data.references": ["0"],
            "data.groups.0.name": "", "data.groups.0.tags": ["0"], "orders": []
        }))
        .equals("page.schema.0.props.localItems.fields", json!({
            "data.groups": existing, "data.references": existing, "data.groups.__fi__.tags": existing,
            "orders": {"limit": 100, "mode": "create"}
        }));
}

#[laravel::test]
async fn unknown_or_withheld_slot_collections_defer_local_edits_without_probing_empty_items() {
    for owner in [
        Component::from(
            TextInput::new("title")
                .hidden(true)
                .below_content(Repeater::new("references")),
        ),
        TextInput::new("title")
            .below_content(|_: Context| async { Ok(Schema::new([Repeater::new("references")])) })
            .into(),
        Repeater::new("groups")
            .default_items(0)
            .schema([TextInput::new("name").below_content(
                async |_: Context| -> laravel::Result<Schema> { panic!("no real rows") },
            )])
            .into(),
    ] {
        common::form_app(
            Submitted::default()
                .form()
                .schema((owner, Repeater::new("orders").default_items(0))),
        )
        .get(PAGE)
        .await
        .assert_inertia()
        .missing("page.schema.0.props.localItems");
    }
}

#[laravel::test]
async fn supplied_siblings_reserve_their_rows_before_defaults_in_either_order() {
    for nested in [false, true] {
        for supplied_first in [false, true] {
            let calls = Arc::new(AtomicUsize::new(0));
            let fills = Arc::clone(&calls);
            let members = if nested {
                Repeater::new("members").default(json!([{}, {}]))
            } else {
                Repeater::new("members").default_items(2)
            };
            let mut fields = [
                members.fill_using(move |_, value| {
                    fills.fetch_add(1, Ordering::SeqCst);
                    async move { Ok(value) }
                }),
                Repeater::new("guests"),
            ];
            if supplied_first {
                fields.reverse();
            }
            let form = Submitted::default().form().max_items_for_processing(3);
            let (form, input) = if nested {
                (
                    form.fill_using(|_| async {
                        Ok(json!({"teams": [{"guests": {"a": {}, "b": {}}}]}))
                    })
                    .schema([Repeater::new("teams").schema(fields)]),
                    json!({"teams": ["t"], "teams.t.guests": ["a", "b"]}),
                )
            } else {
                (
                    form.fill_using(|_| async { Ok(json!({"guests": [{}, {}]})) })
                        .schema(fields),
                    json!({"guests": ["a", "b"]}),
                )
            };
            let app = common::form_app(form);
            app.get(PAGE).await.assert_status(500);
            app.post(METHODS)
                .json(common::submit(input))
                .await
                .assert_status(422)
                .assert_invalid(&["state"]);
            assert_eq!(calls.load(Ordering::SeqCst), 0);
        }
    }
}

#[laravel::test]
async fn supplied_rows_count_after_fill_even_when_an_earlier_sibling_has_already_filled() {
    for (guests_first, supplied_members) in [(true, false), (true, true), (false, true)] {
        let mut fields = [
            Repeater::new("guests").fill_using(|_, _| async { Ok(json!([{}])) }),
            Repeater::new("members").default_items(when(state("guests").is_filled(), 2_usize, 0)),
        ];
        if !guests_first {
            fields.reverse();
        }
        common::form_app(
            Submitted::default()
                .form()
                .max_items_for_processing(3)
                .fill_using(move |_| async move {
                    let mut values = json!({"guests": [{}, {}]});
                    if supplied_members {
                        values["members"] = json!([{}, {}]);
                    }
                    Ok(values)
                })
                .schema(fields),
        )
        .get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({"guests": ["0"], "members": ["0", "1"]}),
        );
    }
}

#[laravel::test]
async fn a_helper_sharing_a_repeaters_path_preserves_the_submitted_children_and_limit() {
    for first in [true, false] {
        let helper: Component = Section::new("Helper")
            .schema(|_: Context| async {
                Ok([filament::forms::Hidden::new("members")
                    .key("helper")
                    .submitted(false)])
            })
            .into();
        let rows: Component = Section::new("Rows")
            .schema(|_: Context| async {
                Ok([Repeater::new("members")
                    .key("rows")
                    .max_items_for_processing(1)
                    .schema([TextInput::new("name").required(true)])])
            })
            .into();
        let submitted = Submitted::default();
        let notes = Repeater::new("notes")
            .default_items(0)
            .submitted(false)
            .into();
        let app = common::form_app(submitted.form().schema(if first {
            [helper, rows, notes]
        } else {
            [rows, helper, notes]
        }));
        let mut state = json!({"members":["a"], "members.a.name":"Ada", "notes":[]});
        app.post(METHODS)
            .json(common::submit(state.clone()))
            .await
            .assert_submitted();
        assert_eq!(submitted.get(), Some(json!({"members":[{"name":"Ada"}]})));
        state["members"] = json!(["a", "b"]);
        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_status(422)
            .assert_invalid(&["members"]);
    }
}

fn delayed_tags(use_select: fn(&Context) -> bool) -> Schema {
    Schema::new((
        TextInput::new("kind"),
        Section::new("Format").schema(|context: Context| async move {
            Ok(
                (context.get("kind") == "post" && context.get_string("notes.0.text").is_some())
                    .then(|| TextInput::new("format"))
                    .into_iter()
                    .collect::<Vec<_>>(),
            )
        }),
        Section::new("Post").schema(move |context: Context| async move {
            let tags: Component = if use_select(&context) {
                Select::new("tags")
                    .options([("one", "One"), ("two", "Two")])
                    .multiple(true)
                    .into()
            } else {
                Repeater::new("tags")
                    .max_items_for_processing(DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING)
                    .default_items(0)
                    .simple(
                        TextInput::new("tag")
                            .hidden(|_: Context| async { panic!("over-budget row expanded") }),
                    )
                    .into()
            };
            Ok([tags])
        }),
        Repeater::new("notes")
            .default_items(1)
            .schema([TextInput::new("text").default("Draft")]),
    ))
}

#[laravel::test]
async fn only_the_settled_repeater_spends_the_form_budget_for_supplied_and_default_rows() {
    for schema in [
        delayed_tags(|context| context.get("format") == "select"),
        delayed_tags(|context| context.get("format") != "rows"),
        delayed_tags(|context| context.get("kind") == "post" && context.get("format") != "rows"),
    ] {
        let submitted = Submitted::default();
        let app = common::form_app(submitted.form().max_items_for_processing(2).schema(schema));

        for format in ["rows", "select"] {
            for supplied in [true, false] {
                let mut state = json!({"kind":"post", "format":format, "tags":["two", "one"]});
                if supplied {
                    state["notes"] = json!(["0"]);
                    state["notes.0.text"] = json!("Draft");
                }
                let update = app.post(METHODS).json(common::update("kind", &state)).await;
                let response = app.post(METHODS).json(common::submit(state)).await;
                if format == "rows" {
                    update.assert_status(422).assert_invalid(&["state"]);
                    response.assert_status(422).assert_invalid(&["state"]);
                    assert!(submitted.get().is_none());
                } else {
                    update.assert_ok();
                    response.assert_submitted();
                    assert_eq!(
                        submitted.get(),
                        Some(
                            json!({"kind":"post", "format":"select", "tags":["two", "one"], "notes":[{"text":"Draft"}]})
                        )
                    );
                }
            }
        }
    }
}

#[laravel::test]
async fn an_opening_argument_resolves_fixed_rows_before_spending_the_form_budget() {
    let action = Action::new("edit")
        .fill_form_from_argument("config")
        .schema(delayed_tags(|context| context.get("format") == "select"))
        .action(Method::write(|_, data: Value| async move { Ok(data) }));
    let app = common::form_app(Submitted::default().form().schema([action]));
    for format in ["rows", "select"] {
        for supplied in [true, false] {
            let mut config = json!({"kind":"post", "format":format, "tags":vec!["one"; DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING]});
            if supplied {
                config["notes"] = json!([{"text":"Draft"}]);
            }
            let response = app
                .post(METHODS)
                .json(common::call(
                    "settings.edit",
                    "prepareSurface",
                    json!({"surface":"modal", "mount":{"config":config}}),
                    json!({}),
                ))
                .await;
            if format == "rows" {
                response.assert_status(422).assert_invalid(&["state"]);
            } else {
                let state = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
                assert_eq!(state["tags"][0], "one");
                assert_eq!(state["notes.0.text"], "Draft");
            }
        }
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
                    .max_items_for_processing(2),
            ]
        } else {
            Vec::new()
        })
    });
    let app = common::form_app(
        submitted.form().schema((
            TextInput::new("mode"),
            Repeater::new("members")
                .key("wide")
                .max_items_for_processing(4),
            strict,
        )),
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
            .schema((
                Repeater::new("a").schema([TextInput::new("x")]),
                Repeater::new("b").schema([TextInput::new("x")]),
            )),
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
        ("settings.b", "clone", json!({ "item": "b1" })),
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
            .schema((
                TextInput::new("plan"),
                Repeater::new("members")
                    .max_items_for_processing(plan_limit)
                    .schema([TextInput::new("name")]),
            )),
    );

    app.post(METHODS)
        .json(common::update(
            "plan",
            &json!({ "plan": "pro", "members": ["a", "b", "c"] }),
        ))
        .await
        .assert_status(422)
        .assert_invalid(&["members"]);

    for (method, arguments) in [("add", json!({})), ("clone", json!({ "item": "a" }))] {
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
            vec![Repeater::new("inner")]
        } else {
            Vec::new()
        })
    });
    let app = common::form_app(
        Submitted::default()
            .form()
            .max_items_for_processing(5)
            .fill_using(|_| async { Ok(json!({ "outer": [{}] })) })
            .schema((
                TextInput::new("mode"),
                Repeater::new("notes"),
                Repeater::new("outer").disabled(true).schema([inner]),
            )),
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
    let app = common::form_app(Submitted::default().form().schema((
        TextInput::new("seed").after_state_updated(|context: Context| async move {
            context.set("members", json!([{}, {}, {}]));
            Ok(())
        }),
        Repeater::new("members").max_items_for_processing(2),
    )));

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
            .schema((
                Repeater::new("notes"),
                Repeater::new("locked").disabled(true),
            )),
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
