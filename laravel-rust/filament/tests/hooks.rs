//! `after_state_updated()` hooks, and how they bubble to the components around a changed field.

use crate::common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::forms::{MAX_HOOKED_CHANGES, Repeater, Select, TextInput};
use filament::schemas::{Component, Section};
use filament::{Context, Subject};
use laravel::testing::prelude::*;
use serde_json::Map;

use crate::common::{METHODS, Submission, Submitted};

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
        Submitted::default().form().schema((
            Section::new("Team")
                .schema([Repeater::new("members")
                    .schema((
                        TextInput::new("name").after_state_updated(record("name")),
                        TextInput::new("role"),
                    ))
                    .after_state_updated(record("repeater"))])
                .after_state_updated(record("section")),
            TextInput::new("summary"),
        )),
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
async fn a_bubbled_hook_reads_the_subject_resolved_for_the_new_item_order() {
    let app = common::form_app(
        Submitted::default().form().schema((
            Section::new("Members")
                .subject(
                    Subject::of::<String>().resolve_using(|context: Context| async move {
                        let members = context.get("members");
                        Ok(members
                            .as_object()
                            .and_then(|items| items.keys().next())
                            .cloned()
                            .unwrap_or_default())
                    }),
                )
                .schema([Repeater::new("members")])
                .after_state_updated(|context: Context| async move {
                    let first = context.subject::<String>()?.expect("first member");
                    context.set("first", first.as_str());
                    Ok(())
                }),
            TextInput::new("first"),
        )),
    );

    app.post(METHODS)
        .json(common::call(
            "settings.members",
            "reorder",
            json!({ "items": ["b", "a"] }),
            json!({ "members": ["a", "b"], "first": "" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("state.members", json!(["b", "a"]))
        .assert_json_path("state.first", "b");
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
    let app = common::form_app(Submitted::default().form().schema((
        Select::new("type").options([("company", "Company"), ("person", "Person")]),
        Section::new("Details").schema(move |context: Context| {
            let (company, person) = (company.clone(), person.clone());
            async move {
                Ok(vec![
                    if context.get_string("type").as_deref() == Some("person") {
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
                    },
                ])
            }
        }),
        TextInput::new("switch").after_state_updated(|context: Context| async move {
            context.set("type", "person");
            Ok(())
        }),
    )));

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
async fn a_slot_edit_bubbles_to_an_owner_skipped_until_a_later_hook_enabled_it() {
    let app = common::form_app(Submitted::default().form().schema(vec![
            TextInput::new("name")
                .disabled(|context: Context| async move { Ok(context.get("enabled") != "yes") })
                .after_state_updated(increment)
                .below_content(TextInput::new("alias")),
            TextInput::new("unlock").after_state_updated(|context: Context| async move {
                context.set("enabled", "yes");
                Ok(())
            }),
            TextInput::new("enabled"),
            TextInput::new("count"),
        ]));
    app.post(METHODS)
        .json(json!({
            "component": "settings", "method": "afterStateUpdated",
            "state": {"name": "Ada", "unlock": "1", "enabled": "no", "alias": "A", "count": "0"},
            "updated": ["name", "unlock", "alias"]
        }))
        .await
        .assert_ok()
        .assert_json_path("state.count", "1");
}

#[laravel::test]
async fn a_slot_edit_does_not_repeat_the_direct_hook_after_its_owner_moves() {
    let app = common::form_app(Submitted::default().form().schema((
        TextInput::new("count"),
        Section::new("Profile").schema(|context: Context| async move {
            let mut fields = Vec::new();
            if count(&context) > 0 {
                fields.push(Component::from(TextInput::new("title")));
            }
            fields.push(Component::from(
                TextInput::new("name")
                    .after_state_updated(increment)
                    .below_content(TextInput::new("alias")),
            ));
            Ok(fields)
        }),
    )));
    app.post(METHODS)
        .json(json!({
            "component": "settings", "method": "afterStateUpdated",
            "state": {"name": "Ada", "alias": "A", "count": "0"},
            "updated": ["name", "alias"]
        }))
        .await
        .assert_ok()
        .assert_json_path("state.count", "1");
}

#[laravel::test]
async fn a_bubbled_hook_runs_once_when_hooks_move_its_component() {
    let runs = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&runs);
    let app = common::form_app(Submitted::default().form().schema((
        TextInput::new("count"),
        Section::new("Log").schema(move |context: Context| {
            let counted = Arc::clone(&counted);
            async move {
                let mut schema: Vec<Component> = (0..count(&context))
                    .map(|_| Section::new("Entry").into())
                    .collect();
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
        }),
    )));

    app.post(METHODS)
        .json(common::update(
            "name",
            &json!({ "count": "0", "name": "Ada" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("state.count", "1");
    assert_eq!(runs.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn bubbled_hooks_that_keep_adding_hooked_components_fail_the_request() {
    // Each hook wraps the field in one more section with the same hook.
    let app = common::form_app(Submitted::default().form().schema((
        TextInput::new("count"),
        Section::new("Levels").schema(|context: Context| async move {
            let mut component = Component::from(TextInput::new("name"));

            for _ in 0..=count(&context) {
                component = Section::new("Level")
                    .schema([component])
                    .after_state_updated(increment)
                    .into();
            }

            Ok(vec![component])
        }),
    )));

    app.post(METHODS)
        .json(common::update(
            "name",
            &json!({ "count": "0", "name": "Ada" }),
        ))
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
        Submitted::default().form().schema((
            Section::new("A")
                .schema([TextInput::new("a")])
                .after_state_updated(record("a")),
            Section::new("B")
                .schema([TextInput::new("b")])
                .after_state_updated(record("b")),
        )),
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
            Submitted::default().form().schema((
                TextInput::new("wrap"),
                Section::new("Outer")
                    .schema([Section::new("Inner")
                        .schema(|context: Context| async move {
                            Ok(vec![
                                if context.get_string("wrap").as_deref() == Some("yes") {
                                    Section::new("Grid").schema([TextInput::new("name")]).into()
                                } else {
                                    Component::from(TextInput::new("name"))
                                },
                            ])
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
            )),
        );

        app.post(METHODS)
            .json(common::update(
                "name",
                &json!({ "wrap": from, "name": "Ada" }),
            ))
            .await
            .assert_ok();
        assert_eq!(
            *runs.lock().expect("lock"),
            ["inner", "outer"],
            "wrap {from} to {to}"
        );
    }
}

#[laravel::test]
async fn a_hook_that_replaces_its_own_component_with_one_without_a_hook_still_bubbles_outwards() {
    let runs = Arc::new(Mutex::new(Vec::new()));
    let (company, outer) = (Arc::clone(&runs), Arc::clone(&runs));
    let app = common::form_app(
        Submitted::default().form().schema((
            Select::new("type").options([("company", "Company"), ("person", "Person")]),
            Section::new("Outer")
                .schema([Section::new("Details").schema(move |context: Context| {
                    let company = Arc::clone(&company);
                    async move {
                        Ok(vec![
                            if context.get_string("type").as_deref() == Some("company") {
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
                                Component::from(
                                    Section::new("Person").schema([TextInput::new("name")]),
                                )
                            },
                        ])
                    }
                })])
                .after_state_updated(move |_: Context| {
                    let outer = Arc::clone(&outer);
                    async move {
                        outer.lock().expect("lock").push("outer");
                        Ok(())
                    }
                }),
        )),
    );

    app.post(METHODS)
        .json(common::update(
            "name",
            &json!({ "type": "company", "name": "Acme" }),
        ))
        .await
        .assert_ok();
    assert_eq!(*runs.lock().expect("lock"), ["company", "outer"]);
}

#[laravel::test]
async fn changes_to_one_field_run_its_hook_once_and_paths_that_arent_fields_run_nothing() {
    let hooks = Arc::new(Mutex::new(0));
    let counted = Arc::clone(&hooks);
    let app = common::form_app(Submitted::default().form().schema([
        TextInput::new("title").after_state_updated(move |_| {
            *counted.lock().expect("lock") += 1;
            async { Ok(()) }
        }),
    ]));
    let mut updated = vec![json!("title"); 500];
    updated.extend((0..400).map(|path| json!(format!("nope.{path}"))));

    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": { "title": "" }, "updated": updated }))
        .await
        .assert_ok();
    assert_eq!(*hooks.lock().expect("lock"), 1);
}

#[laravel::test]
async fn changes_to_fields_without_hooks_or_that_are_disabled_run_no_hook_and_keep_the_servers_values()
 {
    let submitted = Submitted::default();
    let panics = |_: Context| async { panic!("the hook of a disabled field ran") };
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "locked": "kept", "inner": "kept" })) })
            .schema((
                TextInput::new("plain"),
                TextInput::new("locked")
                    .disabled(true)
                    .submitted_when_disabled(true)
                    .after_state_updated(panics),
                Section::new("Locked")
                    .disabled(true)
                    .schema([TextInput::new("inner")
                        .submitted_when_disabled(true)
                        .after_state_updated(panics)]),
            )),
    );
    let forged = json!({ "plain": "typed", "locked": "forged", "inner": "forged" });

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": forged,
            "updated": ["plain", "locked", "inner"],
        }))
        .await
        .assert_ok();

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "submit",
            "state": forged,
            "updated": ["plain", "locked", "inner"],
        }))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "plain": "typed", "locked": "kept", "inner": "kept" }))
    );
}

#[laravel::test]
async fn a_request_runs_the_hooks_of_at_most_max_hooked_changes_fields() {
    let hooks = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&hooks);
    let app = common::form_app(
        Submitted::default().form().schema([Repeater::new("items")
            .max_items_for_processing(200)
            .schema([TextInput::new("name").after_state_updated(move |_| {
                counted.fetch_add(1, Ordering::SeqCst);
                async { Ok(()) }
            })])]),
    );
    let request = |count: usize| {
        let items: Vec<String> = (0..count).map(|item| format!("i{item}")).collect();
        let updated: Vec<String> = items
            .iter()
            .map(|item| format!("items.{item}.name"))
            .collect();
        let mut state = Map::new();
        state.insert("items".to_owned(), json!(items));

        for path in &updated {
            state.insert(path.clone(), json!("x"));
        }

        json!({ "component": "settings", "method": "afterStateUpdated", "state": state, "updated": updated })
    };

    app.post(METHODS)
        .json(request(MAX_HOOKED_CHANGES))
        .await
        .assert_ok();
    assert_eq!(hooks.load(Ordering::SeqCst), MAX_HOOKED_CHANGES);

    hooks.store(0, Ordering::SeqCst);
    app.post(METHODS)
        .json(request(MAX_HOOKED_CHANGES + 1))
        .await
        .assert_status(422)
        .assert_json_path("errors.updated.0", "Too many fields changed at once.");
    assert_eq!(hooks.load(Ordering::SeqCst), 0);
}

#[laravel::test]
async fn a_value_a_hook_sets_validates_as_the_browser_holds_it_in_the_same_request() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema((
        TextInput::new("seed").after_state_updated(|context: Context| async move {
            context.set("qty", 5);
            Ok(())
        }),
        TextInput::new("qty"),
    )));

    let response = app
        .post(METHODS)
        .json(json!({ "component": "settings", "method": "submit", "state": { "seed": "x", "qty": "" }, "updated": ["seed"] }))
        .await
        .assert_submitted()
        .json();
    assert_eq!(submitted.get(), Some(json!({ "seed": "x", "qty": "5" })));
    assert!(response.get("errors").is_none(), "{response}");
}
