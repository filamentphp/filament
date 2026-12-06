//! Schemas that change with the form's state: components a callback returns, repeaters, hooks
//! that bubble to the components around a field, and fields that shape what's saved.

mod common;

use std::sync::{Arc, Mutex};

use common::{METHODS, PAGE, Submission, Submitted};
use filament::Context;
use filament::forms::{Repeater, Select, TextInput};
use filament::schema::{Component, Section};
use laravel::testing::prelude::*;
use serde_json::Value;

/// The body of a request that calls `method` on the component at `component` with the form's
/// state `state`.
#[allow(clippy::needless_pass_by_value, reason = "tests pass `json!()` values straight in")]
fn call(component: &str, method: &str, arguments: Value, state: Value) -> Value {
    json!({ "component": component, "method": method, "arguments": arguments, "state": state })
}

fn members() -> Repeater {
    Repeater::make("members").schema([
        TextInput::make("name").required().into(),
        // Reads the discount beside the repeater from inside an item.
        Component::from(
            TextInput::make("role").placeholder_using(|context: Context| async move {
                Ok(format!(
                    "{} at {}",
                    context.get_string("name").unwrap_or_default(),
                    context.get_string("../../discount").unwrap_or_default()
                ))
            }),
        ),
    ])
}

#[laravel::test]
async fn a_repeater_fills_from_a_list_and_nests_its_items_keys_and_state_paths() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async {
                Ok(json!({ "discount": "10%", "members": [{ "name": "Ada" }, { "name": "Grace", "role": "Admiral" }] }))
            })
            .schema([TextInput::make("discount").into(), Component::from(members())]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({
                "discount": "10%",
                "members": ["0", "1"],
                "members.0.name": "Ada",
                "members.0.role": "",
                "members.1.name": "Grace",
                "members.1.role": "Admiral",
            }),
        )
        .equals("page.schema.0.schema.1.type", "repeater")
        .equals("page.schema.0.schema.1.key", "settings.members")
        .equals("page.schema.0.schema.1.props.addLabel", "Add to members")
        .equals("page.schema.0.schema.1.schema.1.type", "repeater-item")
        .equals("page.schema.0.schema.1.schema.1.key", "settings.members.1")
        .equals("page.schema.0.schema.1.schema.1.props.item", "1")
        .equals(
            "page.schema.0.schema.1.schema.1.schema.0.key",
            "settings.members.1.name",
        )
        .equals("page.schema.0.schema.1.schema.1.schema.0.props.name", "members.1.name")
        // `get()` reads the item's own fields, and `../../` the fields beside the repeater.
        .equals(
            "page.schema.0.schema.1.schema.1.schema.1.props.placeholder",
            "Grace at 10%",
        );

    // The submit handler receives the items as a list, in the order the browser holds them.
    app.post(METHODS)
        .json(common::submit(json!({
            "discount": "5%",
            "members": ["1", "0"],
            "members.0.name": "Ada",
            "members.0.role": "",
            "members.1.name": "Grace",
            "members.1.role": "Admiral",
        })))
        .await
        .assert_saved();
    assert_eq!(
        submitted.get(),
        Some(json!({
            "discount": "5%",
            "members": [{ "name": "Grace", "role": "Admiral" }, { "name": "Ada", "role": null }],
        }))
    );

    // Each item's fields validate at their own state paths, and keys that can't be items'
    // are dropped.
    app.post(METHODS)
        .json(common::submit(json!({
            "members": ["0", "a.b"],
            "members.0.name": "",
            "members.a.b.name": "Nope",
        })))
        .await
        .assert_errors(&["members.0.name"]);
}

#[laravel::test]
async fn a_repeaters_methods_add_delete_duplicate_and_reorder_its_items() {
    let app = common::form_app(common::Submitted::default().form().schema([Component::from(members())]));
    let state = json!({
        "members": ["a", "b"],
        "members.a.name": "Ada",
        "members.a.role": "",
        "members.b.name": "Grace",
        "members.b.role": "",
    });

    let response = app
        .post(METHODS)
        .json(call("settings.members", "add", json!({}), state.clone()))
        .await
        .assert_ok()
        .json();
    let keys = response["state"]["members"].as_array().expect("the item keys").clone();
    assert_eq!(&keys[..2], [json!("a"), json!("b")]);
    let added = keys[2].as_str().expect("a key");
    assert_eq!(added.len(), 8);
    // The new item's fields start with their defaults, and only the repeater renders again.
    assert_eq!(response["state"][format!("members.{added}.name")], "");
    assert_eq!(response["state"].as_object().map(serde_json::Map::len), Some(3));
    assert_eq!(
        response["nodes"]["settings.members"]["schema"][2]["schema"][0]["props"]["name"],
        format!("members.{added}.name")
    );
    assert!(response.get("schema").is_none(), "{response}");

    let response = app
        .post(METHODS)
        .json(call(
            "settings.members",
            "delete",
            json!({ "item": "a" }),
            state.clone(),
        ))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "members": ["b"] }))
        .json();
    assert_eq!(
        response["nodes"]["settings.members"]["schema"][0]["key"],
        "settings.members.b"
    );

    let response = app
        .post(METHODS)
        .json(call(
            "settings.members",
            "duplicate",
            json!({ "item": "a" }),
            state.clone(),
        ))
        .await
        .assert_ok()
        .json();
    let keys = response["state"]["members"].as_array().expect("the item keys").clone();
    assert_eq!((keys.len(), &keys[0], &keys[2]), (3, &json!("a"), &json!("b")));
    let copy = keys[1].as_str().expect("a key");
    assert_eq!(response["state"][format!("members.{copy}.name")], "Ada");

    let response = app
        .post(METHODS)
        .json(call(
            "settings.members",
            "reorder",
            json!({ "items": ["b", "a"] }),
            state.clone(),
        ))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "members": ["b", "a"] }))
        .json();
    let items: Vec<_> = response["nodes"]["settings.members"]["schema"]
        .as_array()
        .expect("the items")
        .iter()
        .map(|item| item["props"]["item"].clone())
        .collect();
    assert_eq!(items, [json!("b"), json!("a")], "the repeater renders in its new order");

    // An item's fields are found at their keys.
    app.post(METHODS)
        .json(call("settings.members.a", "add", json!({}), state.clone()))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn a_repeater_action_on_items_that_are_gone_changes_only_what_it_still_can() {
    let app = common::form_app(common::Submitted::default().form().schema([Component::from(members())]));
    let state = json!({
        "members": ["a", "b"],
        "members.a.name": "Ada",
        "members.a.role": "",
        "members.b.name": "Grace",
        "members.b.role": "",
    });

    // An order that names only some items, or items that are gone, puts the ones it names
    // first and keeps the others after them.
    for order in [json!(["b"]), json!(["z", "b"]), json!(["b", "b", "a"])] {
        app.post(METHODS)
            .json(call(
                "settings.members",
                "reorder",
                json!({ "items": order }),
                state.clone(),
            ))
            .await
            .assert_ok()
            .assert_json_path("state", json!({ "members": ["b", "a"] }));
    }

    // An item that's gone, such as one another request deleted, changes nothing.
    for (method, arguments) in [
        ("delete", json!({ "item": "z" })),
        ("duplicate", json!({ "item": "z" })),
        ("reorder", json!({ "items": ["a", "a"] })),
    ] {
        let response = app
            .post(METHODS)
            .json(call("settings.members", method, arguments, state.clone()))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{method}: {response}");
    }
}

#[laravel::test]
async fn a_disabled_repeater_cant_change_and_a_hidden_one_cant_be_called() {
    let app = common::form_app(
        common::Submitted::default()
            .form()
            .fill_using(|_| async { Ok(json!({ "members": [{ "name": "Ada" }] })) })
            .schema([
                Component::from(Select::make("mode").options([
                    ("open", "Open"),
                    ("locked", "Locked"),
                    ("gone", "Gone"),
                ])),
                Component::from(
                    members()
                        .disabled_using(|context: Context| async move {
                            Ok(context.get_string("mode").as_deref() == Some("locked"))
                        })
                        .hidden_using(|context: Context| async move {
                            Ok(context.get_string("mode").as_deref() == Some("gone"))
                        }),
                ),
            ]),
    );
    let state = |mode: &str| json!({ "mode": mode, "members": ["0"], "members.0.name": "Ada", "members.0.role": "" });

    app.post(METHODS)
        .json(call("settings.members", "add", json!({}), state("locked")))
        .await
        .assert_forbidden();
    app.post(METHODS)
        .json(call("settings.members", "add", json!({}), state("gone")))
        .await
        .assert_not_found();

    // The fields inside a disabled repeater are disabled, and inside a hidden one hidden.
    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": state("locked"), "updated": ["mode"] }))
        .await
        .assert_ok()
        .assert_json_path("schema.1.schema.0.schema.0.props.disabled", true);
    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": state("gone"), "updated": ["mode"] }))
        .await
        .assert_ok()
        .assert_json_path("schema.1.hidden", true);
}

#[laravel::test]
async fn hooks_bubble_to_every_component_around_a_field_once_innermost_first() {
    let runs = Arc::new(Mutex::new(Vec::new()));
    let record = |name: &'static str| {
        let runs = Arc::clone(&runs);
        move |context: Context| {
            let runs = Arc::clone(&runs);
            async move {
                runs.lock().expect("lock").push(name);
                // A layout component's hook reads and sets values relative to where it is.
                if name == "section" {
                    let count = context.get("members").as_object().map_or(0, serde_json::Map::len);
                    context.set("summary", format!("{count} members"));
                }
                Ok(())
            }
        }
    };
    let app = common::form_app(
        common::Submitted::default().form().schema([
            Component::from(
                Section::make("Team").schema([Component::from(
                    Repeater::make("members")
                        .schema([
                            Component::from(TextInput::make("name").after_state_updated(record("name"))),
                            TextInput::make("role").into(),
                        ])
                        .after_state_updated(record("repeater")),
                )]),
            )
            .after_state_updated(record("section")),
            TextInput::make("summary").into(),
        ]),
    );
    let state = json!({
        "members": ["a", "b"],
        "members.a.name": "Ada",
        "members.a.role": "",
        "members.b.name": "Grace",
        "members.b.role": "",
        "summary": "",
    });

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": state,
            "updated": ["members.a.name", "members.b.role", "members.b.name"],
        }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "summary": "2 members" }));
    assert_eq!(
        *runs.lock().expect("lock"),
        ["name", "name", "repeater", "section"],
        "each field's own hook runs, then each component around them once"
    );
    runs.lock().expect("lock").clear();

    // A repeater's method runs its own hook and those around it.
    app.post(METHODS)
        .json(call("settings.members", "delete", json!({ "item": "a" }), state))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "members": ["b"], "summary": "1 members" }))
        // Hooks around it may change more than the repeater, so the whole form renders.
        .assert_json_path("schema.0.type", "section");
    assert_eq!(*runs.lock().expect("lock"), ["repeater", "section"]);
}

#[laravel::test]
async fn a_schema_using_callback_changes_the_fields_with_the_forms_state() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "type": "person" })) })
            .schema([
                Component::from(
                    Select::make("type")
                        .options([("person", "Person"), ("company", "Company")])
                        .live(),
                ),
                Component::from(Section::make("Details"))
                    .key("details")
                    .schema_using(|context: Context| async move {
                        Ok(match context.get_string("type").as_deref() {
                            Some("company") => vec![
                                Component::from(TextInput::make("company_name").required()),
                                Component::from(TextInput::make("vat").default("GB")),
                            ],
                            _ => vec![Component::from(TextInput::make("first_name").required())],
                        })
                    }),
            ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({ "type": "person", "first_name": "" }),
        )
        .equals("page.schema.0.schema.1.schema.0.key", "settings.details.first_name");

    // A live change renders the new fields, and the browser gets their defaults.
    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "type": "company", "first_name": "Ada" },
            "updated": ["type"],
        }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "company_name": "", "vat": "GB" }))
        .assert_json_path("schema.1.schema.0.key", "settings.details.company_name")
        .assert_json_path("schema.1.schema.1.props.name", "vat");

    // A field that left the schema isn't validated or submitted.
    app.post(METHODS)
        .json(common::submit(
            json!({ "type": "company", "first_name": "", "company_name": "Acme", "vat": "GB1" }),
        ))
        .await
        .assert_saved();
    assert_eq!(
        submitted.get(),
        Some(json!({ "type": "company", "company_name": "Acme", "vat": "GB1" }))
    );
    app.post(METHODS)
        .json(common::submit(json!({ "type": "company" })))
        .await
        .assert_errors(&["company_name"]);
}

#[laravel::test]
async fn two_components_a_schema_using_callback_returns_with_one_key_fail_the_request() {
    let app = common::form_app(
        common::Submitted::default()
            .form()
            .schema([Component::new("group", json!({}))
                .schema_using(|_| async { Ok(vec![TextInput::make("name"), TextInput::make("name")]) })]),
    );

    app.post(METHODS)
        .json(common::submit(json!({})))
        .await
        .assert_server_error();
}

#[laravel::test]
async fn fields_can_hide_what_users_type_transform_their_value_and_stay_out_of_the_submission() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([
            Component::from(
                TextInput::make("password")
                    .password()
                    .submitted_state_using(|_, value: Value| async move {
                        Ok(json!(format!("hashed:{}", value.as_str().unwrap_or_default())))
                    })
                    // An empty password keeps the current one.
                    .submitted_using(|context: Context| async move { Ok(context.get_string("password").is_some()) }),
            ),
            Component::from(TextInput::make("confirmation").password().required().not_submitted()),
            Component::from(
                Repeater::make("drafts")
                    .not_submitted()
                    .schema([TextInput::make("text")]),
            ),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.type", "password");

    let drafts = json!({ "drafts": ["a"], "drafts.a.text": "Draft" });
    app.post(METHODS)
        .json(common::submit(common::holding(
            drafts.clone(),
            json!({ "password": "secret", "confirmation": "secret" }),
        )))
        .await
        .assert_saved();
    assert_eq!(submitted.get(), Some(json!({ "password": "hashed:secret" })));

    app.post(METHODS)
        .json(common::submit(common::holding(
            drafts,
            json!({ "password": "", "confirmation": "x" }),
        )))
        .await
        .assert_saved();
    assert_eq!(submitted.get(), Some(json!({})));

    // A field that isn't submitted still validates.
    app.post(METHODS)
        .json(common::submit(json!({ "password": "secret", "confirmation": "" })))
        .await
        .assert_errors(&["confirmation"]);
}

#[laravel::test]
async fn disabled_fields_start_with_their_default_and_a_disabled_repeater_keeps_its_items() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "locked": [{ "name": "Ada" }] })) })
            .schema([
                Component::from(Repeater::make("members").schema([
                    TextInput::make("name").into(),
                    Component::from(TextInput::make("role").default("member").disabled()),
                ])),
                Component::from(Repeater::make("locked").disabled().schema([TextInput::make("name")])),
            ]),
    );

    // A new item's disabled field reaches the browser with its default.
    let response = app
        .post(METHODS)
        .json(call(
            "settings.members",
            "add",
            json!({}),
            json!({ "members": [], "locked": ["0"], "locked.0.name": "Ada" }),
        ))
        .await
        .assert_ok()
        .json();
    let added = response["state"]["members"][0].as_str().expect("a key").to_owned();
    assert_eq!(response["state"][format!("members.{added}.role")], "member");

    // On the next request, it keeps its default whatever the browser sends, and items sent
    // for a disabled repeater don't appear.
    app.post(METHODS)
        .json(common::submit(json!({
            "members": [added.clone()],
            format!("members.{added}.name"): "Grace",
            format!("members.{added}.role"): "admin",
            "locked": ["0", "x"],
            "locked.0.name": "Changed",
            "locked.x.name": "Forged",
        })))
        .await
        .assert_saved();
    assert_eq!(
        submitted.get(),
        Some(json!({ "members": [{ "name": "Grace" }] })),
        "disabled fields aren't submitted"
    );

    let response = app
        .post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "members": [], "locked": ["0", "x"], "locked.0.name": "Changed", "locked.x.name": "Forged" },
            "updated": ["members"],
        }))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");
}

#[laravel::test]
async fn a_relative_path_leaves_one_level_per_parent_even_with_dots_in_names() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async { Ok(json!({ "team": { "members": [{ "name": "Ada" }] } })) })
            .schema([
                TextInput::make("discount").into(),
                Component::from(
                    Repeater::make("team.members").schema([Component::from(
                        TextInput::make("name")
                            .placeholder_using(|context: Context| async move {
                                Ok(context.get_string("../../discount").unwrap_or_default())
                            })
                            .live()
                            .renders_only(["../../discount", "/discount"]),
                    )]),
                ),
            ]),
    );
    let state = json!({ "discount": "10%", "team.members": ["0"], "team.members.0.name": "Ada" });

    let response = app
        .post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": state, "updated": ["team.members.0.name"] }))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["nodes"]
            .as_object()
            .map(|nodes| nodes.keys().cloned().collect::<Vec<_>>()),
        Some(vec!["settings.discount".to_owned()])
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.1.schema.0.schema.0.props.placeholder",
        Value::Null,
    );
    app.post(METHODS)
        .json(
            json!({ "component": "settings", "method": "afterStateUpdated", "state": state, "updated": ["discount"] }),
        )
        .await
        .assert_ok()
        .assert_json_path("schema.1.schema.0.schema.0.props.placeholder", "10%");
}

#[laravel::test]
async fn a_bubbled_hook_runs_on_whatever_holds_the_changed_value_after_earlier_hooks() {
    let runs = Arc::new(Mutex::new(Vec::new()));
    let record = |name: &'static str| {
        let runs = Arc::clone(&runs);
        move |_: Context| {
            let runs = Arc::clone(&runs);
            async move {
                runs.lock().expect("lock").push(name);
                Ok(())
            }
        }
    };
    let (company, person) = (record("company"), record("person"));
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(Select::make("type").options([("company", "Company"), ("person", "Person")])),
        Component::from(Section::make("Details").schema_using(move |context: Context| {
            let (company, person) = (company.clone(), person.clone());
            async move {
                Ok(vec![if context.get_string("type").as_deref() == Some("person") {
                    Component::from(
                        Section::make("Person")
                            .schema([TextInput::make("name")])
                            .after_state_updated(person),
                    )
                } else {
                    Component::from(
                        Section::make("Company")
                            .schema([TextInput::make("name")])
                            .after_state_updated(company),
                    )
                }])
            }
        })),
        Component::from(
            TextInput::make("switch").after_state_updated(|context: Context| async move {
                context.set("type", "person");
                Ok(())
            }),
        ),
    ]));

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "type": "company", "name": "Acme", "switch": "x" },
            "updated": ["name", "switch"],
        }))
        .await
        .assert_ok();
    // The switch replaced the company section with the person section, which now holds the
    // changed `name`.
    assert_eq!(*runs.lock().expect("lock"), ["person"]);

    // Nothing inside either section changed.
    runs.lock().expect("lock").clear();
    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "type": "company", "name": "Acme", "switch": "x" },
            "updated": ["switch"],
        }))
        .await
        .assert_ok();
    assert!(runs.lock().expect("lock").is_empty());
}

#[laravel::test]
async fn a_request_fills_the_form_once_however_many_times_it_needs_the_initial_values() {
    let fills = Arc::new(std::sync::atomic::AtomicUsize::new(0));
    let counted = Arc::clone(&fills);
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(move |_| {
                counted.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
                async { Ok(json!({ "locked": "kept" })) }
            })
            .schema([
                Component::from(
                    TextInput::make("title")
                        .live()
                        .after_state_updated(|_| async { Ok(()) }),
                ),
                Component::from(TextInput::make("locked").disabled()),
            ]),
    );

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "title": "Hi", "locked": "changed" },
            "updated": ["title"],
        }))
        .await
        .assert_ok();
    assert_eq!(fills.load(std::sync::atomic::Ordering::SeqCst), 1);
}

#[laravel::test]
async fn a_request_runs_a_repeaters_callbacks_once_for_each_set_of_values_however_many_items_it_has() {
    async fn runs(count: usize) -> usize {
        let runs = Arc::new(std::sync::atomic::AtomicUsize::new(0));
        let counted = Arc::clone(&runs);
        let app = common::form_app(
            Submitted::default().form().schema([
                Component::from(TextInput::make("title").live()),
                Component::from(
                    Repeater::make("members")
                        .disabled_using(move |_| {
                            counted.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
                            async { Ok(false) }
                        })
                        .schema([TextInput::make("name"), TextInput::make("role")]),
                ),
            ]),
        );
        let mut state =
            json!({ "title": "Hi", "members": (0..count).map(|index| index.to_string()).collect::<Vec<_>>() });

        for index in 0..count {
            state[format!("members.{index}.name")] = json!(index.to_string());
            state[format!("members.{index}.role")] = json!("");
        }

        app.post(METHODS)
            .json(
                json!({ "component": "settings", "method": "afterStateUpdated", "state": state, "updated": ["title"] }),
            )
            .await
            .assert_ok();

        runs.load(std::sync::atomic::Ordering::SeqCst)
    }

    assert_eq!(
        runs(1).await,
        runs(10).await,
        "the callback runs once for each set of values"
    );
}

/// The number in the form's `count` field.
fn count(context: &Context) -> usize {
    context
        .get_string("count")
        .and_then(|count| count.parse().ok())
        .unwrap_or(0)
}

/// A hook that adds one to the form's `count` field.
async fn increment(context: Context) -> laravel::Result<()> {
    context.set("count", (count(&context) + 1).to_string());
    Ok(())
}

#[laravel::test]
async fn a_bubbled_hook_runs_once_when_hooks_move_its_component() {
    let runs = Arc::new(std::sync::atomic::AtomicUsize::new(0));
    let counted = Arc::clone(&runs);
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(TextInput::make("count")),
        Component::from(Section::make("Log").schema_using(move |context: Context| {
            let counted = Arc::clone(&counted);
            async move {
                let mut schema: Vec<Component> = (0..count(&context)).map(|_| Section::make("Entry").into()).collect();
                // Adds an entry above its own section each time it runs.
                schema.push(Component::from(
                    Section::make("Inner")
                        .schema([TextInput::make("name")])
                        .after_state_updated(move |context: Context| {
                            counted.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
                            increment(context)
                        }),
                ));
                Ok(schema)
            }
        })),
    ]));

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "count": "0", "name": "Ada" },
            "updated": ["name"],
        }))
        .await
        .assert_ok()
        .assert_json_path("state.count", "1");
    assert_eq!(runs.load(std::sync::atomic::Ordering::SeqCst), 1);
}

#[laravel::test]
async fn bubbled_hooks_that_keep_adding_hooked_components_fail_the_request() {
    // Each hook wraps the field in one more section with the same hook.
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(TextInput::make("count")),
        Component::from(Section::make("Levels").schema_using(|context: Context| async move {
            let mut component = Component::from(TextInput::make("name"));

            for _ in 0..=count(&context) {
                component = Section::make("Level")
                    .schema([component])
                    .after_state_updated(increment)
                    .into();
            }

            Ok(vec![component])
        })),
    ]));

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "count": "0", "name": "Ada" },
            "updated": ["name"],
        }))
        .await
        .assert_status(500);
}

#[laravel::test]
async fn bubbled_hooks_at_one_depth_run_in_the_order_of_each_fields_last_change() {
    let runs = Arc::new(Mutex::new(Vec::new()));
    let record = |name: &'static str| {
        let runs = Arc::clone(&runs);
        move |_: Context| {
            let runs = Arc::clone(&runs);
            async move {
                runs.lock().expect("lock").push(name);
                Ok(())
            }
        }
    };
    let app = common::form_app(
        Submitted::default().form().schema([
            Component::from(
                Section::make("A")
                    .schema([TextInput::make("a")])
                    .after_state_updated(record("a")),
            ),
            Component::from(
                Section::make("B")
                    .schema([TextInput::make("b")])
                    .after_state_updated(record("b")),
            ),
        ]),
    );

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "a": "1", "b": "2" },
            "updated": ["a", "b", "a"],
        }))
        .await
        .assert_ok();
    assert_eq!(*runs.lock().expect("lock"), ["b", "a"]);
}

#[laravel::test]
async fn bubbled_hooks_run_once_each_when_a_hook_adds_or_removes_a_wrapper_without_a_hook() {
    for (from, to) in [("no", "yes"), ("yes", "no")] {
        let runs = Arc::new(Mutex::new(Vec::new()));
        let (inner, outer) = (Arc::clone(&runs), Arc::clone(&runs));
        let app = common::form_app(
            Submitted::default().form().schema([
                Component::from(TextInput::make("wrap")),
                Component::from(
                    Section::make("Outer")
                        .schema([Section::make("Inner")
                            .schema_using(|context: Context| async move {
                                Ok(vec![if context.get_string("wrap").as_deref() == Some("yes") {
                                    Section::make("Grid").schema([TextInput::make("name")]).into()
                                } else {
                                    Component::from(TextInput::make("name"))
                                }])
                            })
                            .after_state_updated(move |context: Context| {
                                let inner = Arc::clone(&inner);
                                async move {
                                    inner.lock().expect("lock").push("inner");
                                    context.set("wrap", to);
                                    Ok(())
                                }
                            })])
                        .after_state_updated(move |_: Context| {
                            let outer = Arc::clone(&outer);
                            async move {
                                outer.lock().expect("lock").push("outer");
                                Ok(())
                            }
                        }),
                ),
            ]),
        );

        app.post(METHODS)
            .json(json!({
                "component": "settings",
                "method": "afterStateUpdated",
                "state": { "wrap": from, "name": "Ada" },
                "updated": ["name"],
            }))
            .await
            .assert_ok();
        assert_eq!(*runs.lock().expect("lock"), ["inner", "outer"], "wrap {from} to {to}");
    }
}

#[laravel::test]
async fn a_hook_that_replaces_its_own_component_with_one_without_a_hook_still_bubbles_outwards() {
    let runs = Arc::new(Mutex::new(Vec::new()));
    let (company, outer) = (Arc::clone(&runs), Arc::clone(&runs));
    let app = common::form_app(
        Submitted::default().form().schema([
            Component::from(Select::make("type").options([("company", "Company"), ("person", "Person")])),
            Component::from(
                Section::make("Outer")
                    .schema([Section::make("Details").schema_using(move |context: Context| {
                        let company = Arc::clone(&company);
                        async move {
                            Ok(vec![if context.get_string("type").as_deref() == Some("company") {
                                Section::make("Company")
                                    .schema([TextInput::make("name")])
                                    .after_state_updated(move |context: Context| {
                                        let company = Arc::clone(&company);
                                        async move {
                                            company.lock().expect("lock").push("company");
                                            context.set("type", "person");
                                            Ok(())
                                        }
                                    })
                                    .into()
                            } else {
                                Component::from(Section::make("Person").schema([TextInput::make("name")]))
                            }])
                        }
                    })])
                    .after_state_updated(move |_: Context| {
                        let outer = Arc::clone(&outer);
                        async move {
                            outer.lock().expect("lock").push("outer");
                            Ok(())
                        }
                    }),
            ),
        ]),
    );

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "type": "company", "name": "Acme" },
            "updated": ["name"],
        }))
        .await
        .assert_ok();
    assert_eq!(*runs.lock().expect("lock"), ["company", "outer"]);
}

#[laravel::test]
async fn a_hook_can_set_a_repeaters_items_as_a_list_or_an_object_of_their_values() {
    let app = common::form_app(
        Submitted::default().form().schema([
            Component::from(
                Select::make("seed")
                    .options([("list", "List"), ("object", "Object")])
                    .after_state_updated(|context: Context| async move {
                        if context.get_string("seed").as_deref() == Some("list") {
                            context.set("members", json!([{ "name": "Ada" }, { "name": "Grace" }]));
                        } else {
                            // A key that can't key an item gets the first unused number.
                            context.set(
                                "members",
                                json!({ "a.b": { "name": "Grace" }, "lead": { "name": "Ada" } }),
                            );
                        }
                        Ok(())
                    }),
            ),
            // Reads the items before the walk reaches the repeater, so it sees them keyed.
            Component::from(Section::make("Summary").schema_using(|context: Context| async move {
                Ok(if context.get("members").is_object() {
                    vec![TextInput::make("notice").default("has members")]
                } else {
                    Vec::new()
                })
            })),
            Component::from(
                Repeater::make("members").schema([TextInput::make("name"), TextInput::make("role").default("member")]),
            ),
        ]),
    );
    let state =
        |seed: &str| json!({ "seed": seed, "members": ["k3f9"], "members.k3f9.name": "Old", "members.k3f9.role": "" });

    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": state("list"), "updated": ["seed"] }))
        .await
        .assert_ok()
        .assert_json_path(
            "state",
            json!({
                "notice": "has members",
                "members": ["0", "1"],
                "members.0.name": "Ada",
                "members.0.role": "member",
                "members.1.name": "Grace",
                "members.1.role": "member",
            }),
        );
    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": state("object"), "updated": ["seed"] }))
        .await
        .assert_ok()
        .assert_json_path(
            "state",
            json!({
                "notice": "has members",
                "members": ["0", "lead"],
                "members.0.name": "Grace",
                "members.0.role": "member",
                "members.lead.name": "Ada",
                "members.lead.role": "member",
            }),
        );
}

#[laravel::test]
async fn a_repeater_filled_with_keys_that_cant_key_items_numbers_them() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async {
                Ok(json!({ "members": {
                    "0": { "name": "Ada" },
                    "a.b": { "name": "Grace" },
                    "../x": { "name": "Linus" },
                }, "tags": ["urgent", "billing"] }))
            })
            .schema([
                Repeater::make("members").schema([TextInput::make("name")]),
                // Items that aren't objects are empty.
                Repeater::make("tags").schema([TextInput::make("label")]),
            ]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({
            "members": ["1", "0", "2"],
            "members.0.name": "Ada",
            "members.1.name": "Linus",
            "members.2.name": "Grace",
            "tags": ["0", "1"],
            "tags.0.label": "",
            "tags.1.label": "",
        }),
    );
}

#[laravel::test]
async fn a_repeater_method_that_changes_nothing_runs_no_hooks() {
    let runs = Arc::new(std::sync::atomic::AtomicUsize::new(0));
    let counted = Arc::clone(&runs);
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([members().after_state_updated(move |_| {
                counted.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
                async { Ok(()) }
            })]),
    );
    let state = json!({ "members": ["a"], "members.a.name": "Ada", "members.a.role": "" });

    let response = app
        .post(METHODS)
        .json(call(
            "settings.members",
            "delete",
            json!({ "item": "gone" }),
            state.clone(),
        ))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");
    assert_eq!(runs.load(std::sync::atomic::Ordering::SeqCst), 0, "an item that's gone");

    app.post(METHODS)
        .json(call("settings.members", "delete", json!({ "item": "a" }), state))
        .await
        .assert_ok();
    assert_eq!(runs.load(std::sync::atomic::Ordering::SeqCst), 1, "a delete");
}

#[laravel::test]
async fn a_submission_leaves_out_what_isnt_submitted_wherever_it_is() {
    let cases: Vec<(&str, Vec<Component>, Value, Value)> = vec![
        (
            // Fields may share a state path, and the value is submitted when any of them submits it.
            "a shared state path that one field submits",
            vec![
                TextInput::make("x").not_submitted().into(),
                TextInput::make("x").key("copy").into(),
            ],
            json!({ "x": "kept" }),
            json!({ "x": "kept" }),
        ),
        (
            "dotted names that aren't submitted",
            vec![
                TextInput::make("title").into(),
                TextInput::make("config.max").disabled().into(),
                TextInput::make("config.moderated").not_submitted().into(),
            ],
            json!({ "title": "Title", "config.max": "50", "config.moderated": "yes", "config": "forged" }),
            json!({ "title": "Title" }),
        ),
        (
            // A section's state path doesn't save an empty object.
            "a section whose fields aren't submitted",
            vec![
                TextInput::make("title").into(),
                Section::make("Config")
                    .state_path("config")
                    .schema([
                        Component::from(TextInput::make("max").disabled()),
                        Component::from(TextInput::make("moderated").hidden()),
                    ])
                    .into(),
            ],
            json!({ "title": "Title", "config.max": "50", "config.moderated": "yes" }),
            json!({ "title": "Title" }),
        ),
        (
            // Inside an item, fields read relative to it, and a field that isn't submitted or is
            // hidden is left out.
            "the fields of a repeater's items",
            vec![
                TextInput::make("title").into(),
                Repeater::make("members")
                    .schema([
                        Component::from(TextInput::make("name").submitted_state_using(
                            |context: Context, _: Value| async move {
                                Ok(json!(format!(
                                    "{} at {}",
                                    context.get_string("name").unwrap_or_default(),
                                    context.get_string("../../title").unwrap_or_default()
                                )))
                            },
                        )),
                        Component::from(TextInput::make("secret").not_submitted()),
                        Component::from(TextInput::make("gone").hidden()),
                    ])
                    .into(),
            ],
            json!({ "title": "Acme", "members": ["a"], "members.a.name": "Ada", "members.a.secret": "s", "members.a.gone": "g" }),
            json!({ "title": "Acme", "members": [{ "name": "Ada at Acme" }] }),
        ),
    ];

    for (name, schema, state, want) in cases {
        let submitted = Submitted::default();
        let app = common::form_app(submitted.form().schema(schema));

        app.post(METHODS).json(common::submit(state)).await.assert_saved();
        assert_eq!(submitted.get(), Some(want), "{name}");
    }
}
