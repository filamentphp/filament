//! Schemas that change with the form's state: components a callback returns, repeaters, hooks
//! that bubble to the components around a field, and fields that shape what's saved.

mod common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::Context;
use filament::forms::{DEFAULT_MAX_ITEMS, Repeater, Select, TextInput};
use filament::schema::{Component, Section};
use laravel::testing::prelude::*;
use serde_json::{Map, Value};

use common::{METHODS, PAGE, Submission, Submitted};

fn members() -> Repeater {
    Repeater::new("members").schema([
        TextInput::new("name").required(true).into(),
        // Reads the discount beside the repeater from inside an item.
        Component::from(TextInput::new("role").placeholder(|context: Context| async move {
            Ok(format!(
                "{} at {}",
                context.get_string("name").unwrap_or_default(),
                context.get_string("../../discount").unwrap_or_default()
            ))
        })),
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
            .schema([TextInput::new("discount").into(), Component::from(members())]),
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
        .assert_submitted();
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
    let app = common::form_app(Submitted::default().form().schema([Component::from(members())]));
    let state = json!({
        "members": ["a", "b"],
        "members.a.name": "Ada",
        "members.a.role": "",
        "members.b.name": "Grace",
        "members.b.role": "",
    });

    let response = app
        .post(METHODS)
        .json(common::call("settings.members", "add", json!({}), state.clone()))
        .await
        .assert_ok()
        .json();
    let keys = response["state"]["members"].as_array().expect("the item keys").clone();
    assert_eq!(&keys[..2], [json!("a"), json!("b")]);
    let added = keys[2].as_str().expect("a key");
    assert_eq!(added.len(), 8);
    // The new item's fields start with their defaults, and only the repeater renders again.
    assert_eq!(response["state"][format!("members.{added}.name")], "");
    assert_eq!(response["state"].as_object().map(Map::len), Some(3));
    assert_eq!(
        response["nodes"]["settings.members"]["schema"][2]["schema"][0]["props"]["name"],
        format!("members.{added}.name")
    );
    assert!(response.get("schema").is_none(), "{response}");

    let response = app
        .post(METHODS)
        .json(common::call(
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
        .json(common::call(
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
        .json(common::call(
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
        .json(common::call("settings.members.a", "add", json!({}), state.clone()))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn a_repeater_action_on_items_that_are_gone_changes_only_what_it_still_can() {
    let app = common::form_app(Submitted::default().form().schema([Component::from(members())]));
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
            .json(common::call(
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
            .json(common::call("settings.members", method, arguments, state.clone()))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{method}: {response}");
    }
}

#[laravel::test]
async fn a_repeater_holds_at_most_its_max_items_and_the_browsers_item_keys_as_a_list() {
    let hooks = Arc::new(Mutex::new(0));
    let counted = Arc::clone(&hooks);
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(TextInput::new("title").after_state_updated(move |_| {
            *counted.lock().expect("lock") += 1;
            async { Ok(()) }
        })),
        Component::from(Repeater::new("members").max_items(2).schema([TextInput::new("name")])),
        Component::from(Repeater::new("notes").schema([TextInput::new("text")])),
    ]));
    let state = |keys: Value| json!({ "title": "", "members": keys, "notes": [] });

    // More items than the repeater holds fail the request, whichever method it calls.
    for method in ["afterStateUpdated", "submit"] {
        app.post(METHODS)
            .json(json!({ "component": "settings", "method": method, "state": state(json!(["a", "b", "c"])) }))
            .await
            .assert_status(422)
            .assert_invalid(&["members"]);
    }

    let keys: Vec<String> = (0..=DEFAULT_MAX_ITEMS).map(|key| format!("k{key}")).collect();
    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": { "title": "", "members": [], "notes": keys } }))
        .await
        .assert_status(422)
        .assert_invalid(&["notes"]);

    // Adding or duplicating at the most changes nothing.
    for (method, arguments) in [("add", json!({})), ("duplicate", json!({ "item": "a" }))] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings.members",
                method,
                arguments,
                common::holding(
                    state(json!(["a", "b"])),
                    json!({ "members.a.name": "", "members.b.name": "" }),
                ),
            ))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{method}: {response}");
    }

    // The browser sends item keys as a list, so anything else holds no items.
    app.post(METHODS)
        .json(common::update("members", &state(json!({ "x": {} }))))
        .await
        .assert_ok()
        .assert_json_path("state.members", json!([]));

    // Changes to the same field run its hook once, and paths that aren't fields run nothing.
    let mut updated = vec![json!("title"); 1000];
    updated.extend((0..1000).map(|path| json!(format!("nope.{path}"))));
    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": state(json!([])), "updated": updated }))
        .await
        .assert_ok();
    assert_eq!(*hooks.lock().expect("lock"), 1);
}

#[laravel::test]
async fn a_disabled_repeater_cant_change_and_a_hidden_one_cant_be_called() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async { Ok(json!({ "members": [{ "name": "Ada" }] })) })
            .schema([
                Component::from(Select::new("mode").options([
                    ("open", "Open"),
                    ("locked", "Locked"),
                    ("gone", "Gone"),
                ])),
                Component::from(
                    TextInput::new("next").after_state_updated(|context: Context| async move {
                        let next = context.get_string("next").unwrap_or_default();
                        context.set("mode", next);
                        Ok(())
                    }),
                ),
                Component::from(
                    members()
                        .disabled(|context: Context| async move {
                            Ok(context.get_string("mode").as_deref() == Some("locked"))
                        })
                        .hidden(
                            |context: Context| async move { Ok(context.get_string("mode").as_deref() == Some("gone")) },
                        ),
                ),
            ]),
    );
    let state = |mode: &str| json!({ "mode": mode, "next": "", "members": ["0"], "members.0.name": "Ada", "members.0.role": "" });

    app.post(METHODS)
        .json(common::call("settings.members", "add", json!({}), state("locked")))
        .await
        .assert_forbidden();
    app.post(METHODS)
        .json(common::call("settings.members", "add", json!({}), state("gone")))
        .await
        .assert_not_found();

    // The same holds when a pending change's hook disables or hides it first.
    for (next, status) in [("locked", 403), ("gone", 404)] {
        let mut body = common::call("settings.members", "add", json!({}), state("open"));
        body["state"]["next"] = json!(next);
        body["updated"] = json!(["next"]);
        app.post(METHODS).json(body).await.assert_status(status);
    }

    // The fields inside a disabled repeater are disabled, and inside a hidden one hidden.
    app.post(METHODS)
        .json(common::update("mode", &state("locked")))
        .await
        .assert_ok()
        .assert_json_path("schema.2.schema.0.schema.0.props.disabled", true);
    app.post(METHODS)
        .json(common::update("mode", &state("gone")))
        .await
        .assert_ok()
        .assert_json_path("schema.2.hidden", true);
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
                    let count = context.get("members").as_object().map_or(0, Map::len);
                    context.set("summary", format!("{count} members"));
                }
                Ok(())
            }
        }
    };
    let app = common::form_app(
        Submitted::default().form().schema([
            Component::from(
                Section::new("Team").schema([Component::from(
                    Repeater::new("members")
                        .schema([
                            Component::from(TextInput::new("name").after_state_updated(record("name"))),
                            TextInput::new("role").into(),
                        ])
                        .after_state_updated(record("repeater")),
                )]),
            )
            .after_state_updated(record("section")),
            TextInput::new("summary").into(),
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
        .json(common::call(
            "settings.members",
            "delete",
            json!({ "item": "a" }),
            state,
        ))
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
                    Select::new("type")
                        .options([("person", "Person"), ("company", "Company")])
                        .live(true),
                ),
                Component::from(Section::new("Details"))
                    .key("details")
                    .schema_using(|context: Context| async move {
                        Ok(match context.get_string("type").as_deref() {
                            Some("company") => vec![
                                Component::from(TextInput::new("company_name").required(true)),
                                Component::from(TextInput::new("vat").default("GB")),
                            ],
                            _ => vec![Component::from(TextInput::new("first_name").required(true))],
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
        .json(common::update(
            "type",
            &json!({ "type": "company", "first_name": "Ada" }),
        ))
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
        .assert_submitted();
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
        Submitted::default().form().schema([Component::new("group", json!({}))
            .schema_using(|_| async { Ok(vec![TextInput::new("name"), TextInput::new("name")]) })]),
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
                TextInput::new("password")
                    .password()
                    .submitted_state_using(|_, value: Value| async move {
                        Ok(json!(format!("hashed:{}", value.as_str().unwrap_or_default())))
                    })
                    // An empty password keeps the current one.
                    .submitted(|context: Context| async move { Ok(context.get_string("password").is_some()) }),
            ),
            Component::from(
                TextInput::new("confirmation")
                    .password()
                    .required(true)
                    .submitted(false),
            ),
            Component::from(
                Repeater::new("drafts")
                    .submitted(false)
                    .schema([TextInput::new("text")]),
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
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "password": "hashed:secret" })));

    app.post(METHODS)
        .json(common::submit(common::holding(
            drafts,
            json!({ "password": "", "confirmation": "x" }),
        )))
        .await
        .assert_submitted();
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
                Component::from(Repeater::new("members").schema([
                    TextInput::new("name").into(),
                    Component::from(TextInput::new("role").default("member").disabled(true)),
                ])),
                Component::from(Repeater::new("locked").disabled(true).schema([TextInput::new("name")])),
            ]),
    );

    // A new item's disabled field reaches the browser with its default.
    let response = app
        .post(METHODS)
        .json(common::call(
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
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "members": [{ "name": "Grace" }] })),
        "disabled fields aren't submitted"
    );

    let response = app
        .post(METHODS)
        .json(common::update(
            "members",
            &json!({ "members": [], "locked": ["0", "x"], "locked.0.name": "Changed", "locked.x.name": "Forged" }),
        ))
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
                TextInput::new("discount").into(),
                Component::from(
                    Repeater::new("team.members").schema([Component::from(
                        TextInput::new("name")
                            .placeholder(|context: Context| async move {
                                Ok(context.get_string("../../discount").unwrap_or_default())
                            })
                            .live(true)
                            .renders_only(["../../discount", "/discount"]),
                    )]),
                ),
            ]),
    );
    let state = json!({ "discount": "10%", "team.members": ["0"], "team.members.0.name": "Ada" });

    let response = app
        .post(METHODS)
        .json(common::update("team.members.0.name", &state))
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
        .json(common::update("discount", &state))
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
        Component::from(Select::new("type").options([("company", "Company"), ("person", "Person")])),
        Component::from(Section::new("Details").schema_using(move |context: Context| {
            let (company, person) = (company.clone(), person.clone());
            async move {
                Ok(vec![if context.get_string("type").as_deref() == Some("person") {
                    Component::from(
                        Section::new("Person")
                            .schema([TextInput::new("name")])
                            .after_state_updated(person),
                    )
                } else {
                    Component::from(
                        Section::new("Company")
                            .schema([TextInput::new("name")])
                            .after_state_updated(company),
                    )
                }])
            }
        })),
        Component::from(
            TextInput::new("switch").after_state_updated(|context: Context| async move {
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
    assert_eq!(*runs.lock().expect("lock"), ["person"]);

    // Nothing inside either section changed.
    runs.lock().expect("lock").clear();
    app.post(METHODS)
        .json(common::update(
            "switch",
            &json!({ "type": "company", "name": "Acme", "switch": "x" }),
        ))
        .await
        .assert_ok();
    assert!(runs.lock().expect("lock").is_empty());
}

#[laravel::test]
async fn a_request_fills_the_form_once_however_many_times_it_needs_the_initial_values() {
    let fills = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&fills);
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(move |_| {
                counted.fetch_add(1, Ordering::SeqCst);
                async { Ok(json!({ "locked": "kept" })) }
            })
            .schema([
                Component::from(
                    TextInput::new("title")
                        .live(true)
                        .after_state_updated(|_| async { Ok(()) }),
                ),
                Component::from(TextInput::new("locked").disabled(true)),
            ]),
    );

    app.post(METHODS)
        .json(common::update("title", &json!({ "title": "Hi", "locked": "changed" })))
        .await
        .assert_ok();
    assert_eq!(fills.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn a_request_runs_a_repeaters_callbacks_once_for_each_set_of_values_however_many_items_it_has() {
    async fn runs(count: usize) -> usize {
        let runs = Arc::new(AtomicUsize::new(0));
        let counted = Arc::clone(&runs);
        let app = common::form_app(
            Submitted::default().form().schema([
                Component::from(TextInput::new("title").live(true)),
                Component::from(
                    Repeater::new("members")
                        .disabled(move |_| {
                            counted.fetch_add(1, Ordering::SeqCst);
                            async { Ok(false) }
                        })
                        .schema([TextInput::new("name"), TextInput::new("role")]),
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
            .json(common::update("title", &state))
            .await
            .assert_ok();

        runs.load(Ordering::SeqCst)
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
    let runs = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&runs);
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(TextInput::new("count")),
        Component::from(Section::new("Log").schema_using(move |context: Context| {
            let counted = Arc::clone(&counted);
            async move {
                let mut schema: Vec<Component> = (0..count(&context)).map(|_| Section::new("Entry").into()).collect();
                // Adds an entry above its own section each time it runs.
                schema.push(Component::from(
                    Section::new("Inner")
                        .schema([TextInput::new("name")])
                        .after_state_updated(move |context: Context| {
                            counted.fetch_add(1, Ordering::SeqCst);
                            increment(context)
                        }),
                ));
                Ok(schema)
            }
        })),
    ]));

    app.post(METHODS)
        .json(common::update("name", &json!({ "count": "0", "name": "Ada" })))
        .await
        .assert_ok()
        .assert_json_path("state.count", "1");
    assert_eq!(runs.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn bubbled_hooks_that_keep_adding_hooked_components_fail_the_request() {
    // Each hook wraps the field in one more section with the same hook.
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(TextInput::new("count")),
        Component::from(Section::new("Levels").schema_using(|context: Context| async move {
            let mut component = Component::from(TextInput::new("name"));

            for _ in 0..=count(&context) {
                component = Section::new("Level")
                    .schema([component])
                    .after_state_updated(increment)
                    .into();
            }

            Ok(vec![component])
        })),
    ]));

    app.post(METHODS)
        .json(common::update("name", &json!({ "count": "0", "name": "Ada" })))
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
                Section::new("A")
                    .schema([TextInput::new("a")])
                    .after_state_updated(record("a")),
            ),
            Component::from(
                Section::new("B")
                    .schema([TextInput::new("b")])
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
                Component::from(TextInput::new("wrap")),
                Component::from(
                    Section::new("Outer")
                        .schema([Section::new("Inner")
                            .schema_using(|context: Context| async move {
                                Ok(vec![if context.get_string("wrap").as_deref() == Some("yes") {
                                    Section::new("Grid").schema([TextInput::new("name")]).into()
                                } else {
                                    Component::from(TextInput::new("name"))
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
            .json(common::update("name", &json!({ "wrap": from, "name": "Ada" })))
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
            Component::from(Select::new("type").options([("company", "Company"), ("person", "Person")])),
            Component::from(
                Section::new("Outer")
                    .schema([Section::new("Details").schema_using(move |context: Context| {
                        let company = Arc::clone(&company);
                        async move {
                            Ok(vec![if context.get_string("type").as_deref() == Some("company") {
                                Section::new("Company")
                                    .schema([TextInput::new("name")])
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
                                Component::from(Section::new("Person").schema([TextInput::new("name")]))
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
        .json(common::update("name", &json!({ "type": "company", "name": "Acme" })))
        .await
        .assert_ok();
    assert_eq!(*runs.lock().expect("lock"), ["company", "outer"]);
}

#[laravel::test]
async fn a_hook_can_set_a_repeaters_items_as_a_list_or_an_object_of_their_values() {
    let app = common::form_app(
        Submitted::default().form().schema([
            Component::from(
                Select::new("seed")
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
            Component::from(Section::new("Summary").schema_using(|context: Context| async move {
                Ok(if context.get("members").is_object() {
                    vec![TextInput::new("notice").default("has members")]
                } else {
                    Vec::new()
                })
            })),
            Component::from(
                Repeater::new("members").schema([TextInput::new("name"), TextInput::new("role").default("member")]),
            ),
        ]),
    );
    let state =
        |seed: &str| json!({ "seed": seed, "members": ["k3f9"], "members.k3f9.name": "Old", "members.k3f9.role": "" });

    app.post(METHODS)
        .json(common::update("seed", &state("list")))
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
        .json(common::update("seed", &state("object")))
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
                Repeater::new("members").schema([TextInput::new("name")]),
                // Items that aren't objects are empty.
                Repeater::new("tags").schema([TextInput::new("label")]),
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
    let runs = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&runs);
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([members().after_state_updated(move |_| {
                counted.fetch_add(1, Ordering::SeqCst);
                async { Ok(()) }
            })]),
    );
    let state = json!({ "members": ["a"], "members.a.name": "Ada", "members.a.role": "" });

    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.members",
            "delete",
            json!({ "item": "gone" }),
            state.clone(),
        ))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");
    assert_eq!(runs.load(Ordering::SeqCst), 0, "an item that's gone");

    app.post(METHODS)
        .json(common::call(
            "settings.members",
            "delete",
            json!({ "item": "a" }),
            state,
        ))
        .await
        .assert_ok();
    assert_eq!(runs.load(Ordering::SeqCst), 1, "a delete");
}

#[laravel::test]
async fn a_submission_leaves_out_what_isnt_submitted_wherever_it_is() {
    let cases: Vec<(&str, Vec<Component>, Value, Value)> = vec![
        (
            // Fields may share a state path, and the value is submitted when any of them submits it.
            "a shared state path that one field submits",
            vec![
                TextInput::new("x").submitted(false).into(),
                TextInput::new("x").key("copy").into(),
            ],
            json!({ "x": "kept" }),
            json!({ "x": "kept" }),
        ),
        (
            "dotted names that aren't submitted",
            vec![
                TextInput::new("title").into(),
                TextInput::new("config.max").disabled(true).into(),
                TextInput::new("config.moderated").submitted(false).into(),
            ],
            json!({ "title": "Title", "config.max": "50", "config.moderated": "yes", "config": "forged" }),
            json!({ "title": "Title" }),
        ),
        (
            // A section's state path doesn't save an empty object.
            "a section whose fields aren't submitted",
            vec![
                TextInput::new("title").into(),
                Section::new("Config")
                    .state_path("config")
                    .schema([
                        Component::from(TextInput::new("max").disabled(true)),
                        Component::from(TextInput::new("moderated").hidden(true)),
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
                TextInput::new("title").into(),
                Repeater::new("members")
                    .schema([
                        Component::from(TextInput::new("name").submitted_state_using(
                            |context: Context, _: Value| async move {
                                Ok(json!(format!(
                                    "{} at {}",
                                    context.get_string("name").unwrap_or_default(),
                                    context.get_string("../../title").unwrap_or_default()
                                )))
                            },
                        )),
                        Component::from(TextInput::new("secret").submitted(false)),
                        Component::from(TextInput::new("gone").hidden(true)),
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

        app.post(METHODS).json(common::submit(state)).await.assert_submitted();
        assert_eq!(submitted.get(), Some(want), "{name}");
    }
}

#[laravel::test]
async fn hidden_or_disabled_fields_that_opt_in_are_submitted() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "locked": "server", "items": [{ "name": "Ada" }] })) })
            .schema([
                // A disabled field submits the server's value, whatever the browser sends.
                Component::from(TextInput::new("locked").disabled(true).submitted_when_disabled(true)),
                // A hidden field submits the browser's value, validated.
                Component::from(
                    TextInput::new("secret")
                        .required(true)
                        .hidden(true)
                        .submitted_when_hidden(true),
                ),
                // One that's both needs both.
                Component::from(
                    TextInput::new("both")
                        .hidden(true)
                        .disabled(true)
                        .submitted_when_hidden(true),
                ),
                // A field with items that opts in covers the fields inside it.
                Component::from(
                    Repeater::new("items")
                        .disabled(true)
                        .submitted_when_disabled(true)
                        .schema([TextInput::new("name")]),
                ),
                Component::from(
                    Repeater::new("notes")
                        .hidden(true)
                        .submitted_when_hidden(|context: Context| async move {
                            Ok(context.get_string("secret").as_deref() != Some("skip"))
                        })
                        .schema([TextInput::new("text")]),
                ),
            ]),
    );

    let state = |secret: &str| {
        json!({
            "locked": "forged",
            "secret": secret,
            "both": "b",
            "items": ["0"],
            "items.0.name": "Forged",
            "notes": ["n"],
            "notes.n.text": "Note",
        })
    };

    app.post(METHODS)
        .json(common::submit(state("s")))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({
            "locked": "server",
            "secret": "s",
            "items": [{ "name": "Ada" }],
            "notes": [{ "text": "Note" }],
        }))
    );

    app.post(METHODS)
        .json(common::submit(state("skip")))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "locked": "server", "secret": "skip", "items": [{ "name": "Ada" }] }))
    );

    app.post(METHODS)
        .json(common::submit(state("")))
        .await
        .assert_errors(&["secret"]);
}

#[laravel::test]
async fn an_opted_in_field_follows_its_repeater_and_validates_a_value_a_shown_field_shares() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "code": "abc" })) })
            .schema([
                // A repeater that isn't submitted doesn't submit its items' fields, even ones
                // that opt in, nor validate them.
                Component::from(
                    Repeater::new("items")
                        .hidden(true)
                        .schema([TextInput::new("name").required(true).submitted_when_hidden(true)]),
                ),
                // The browser holds the value of a path a field that isn't disabled shares, so
                // a disabled field that opts in validates it.
                Component::from(TextInput::new("code").key("a").hidden(true).max_length(3)),
                Component::from(
                    TextInput::new("code")
                        .key("b")
                        .hidden(true)
                        .disabled(true)
                        .max_length(3)
                        .submitted_when_hidden(true)
                        .submitted_when_disabled(true),
                ),
            ]),
    );

    app.post(METHODS)
        .json(common::submit(
            json!({ "items": ["k1"], "items.k1.name": "", "code": "xyz" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "code": "xyz" })));

    app.post(METHODS)
        .json(common::submit(json!({ "items": [], "code": "too-long" })))
        .await
        .assert_errors(&["code"]);
}

#[laravel::test]
async fn a_repeater_without_a_schema_still_holds_items() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([Repeater::new("tags")]));

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.tags", json!([]));
    app.post(METHODS)
        .json(common::submit(json!({ "tags": ["a"] })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "tags": [{}] })));
}

#[laravel::test]
async fn a_hook_that_sets_a_repeaters_item_keys_then_an_items_value_keeps_the_others() {
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(
            TextInput::new("seed").after_state_updated(|context: Context| async move {
                context.set("members", json!(["a", "b"]));
                context.set("members.a.name", "Ada");
                Ok(())
            }),
        ),
        Component::from(Repeater::new("members").schema([TextInput::new("name")])),
    ]));

    app.post(METHODS)
        .json(common::update("seed", &json!({ "seed": "x", "members": [] })))
        .await
        .assert_ok()
        .assert_json_path(
            "state",
            json!({ "members": ["a", "b"], "members.a.name": "Ada", "members.b.name": "" }),
        );
}

#[laravel::test]
async fn a_forms_fields_with_items_hold_at_most_its_max_items_together() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .max_items(12)
            .schema([Repeater::new("outer").schema([Repeater::new("inner").schema([TextInput::new("b")])])]),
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
    let inner = Section::new("Tags").schema_using(|context: Context| async move {
        Ok(if context.get_string("/mode").as_deref() == Some("tags") {
            vec![Repeater::new("inner")]
        } else {
            Vec::new()
        })
    });
    let app = common::form_app(
        Submitted::default()
            .form()
            .max_items(5)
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
    app.post(METHODS).json(update(json!(["n1", "n2"]))).await.assert_ok();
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
            .schema([Repeater::new("members").max_items(2)]),
    )
    .get(PAGE)
    .await
    .assert_status(500);

    // So is a hook that sets them.
    let app = common::form_app(Submitted::default().form().schema([
        Component::from(
            TextInput::new("seed").after_state_updated(|context: Context| async move {
                context.set("members", json!([{}, {}, {}]));
                Ok(())
            }),
        ),
        Component::from(Repeater::new("members").max_items(2)),
    ]));

    app.post(METHODS)
        .json(common::update("seed", &json!({ "seed": "x", "members": [] })))
        .await
        .assert_status(500);
}
