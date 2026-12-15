//! Repeaters: their items, keys, state paths and methods.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::expression::{state, when};
use filament::forms::{Form, Repeater, RepeaterAction, Select, TextInput};
use filament::schemas::{Component, CustomComponent, Section, TableColumn, Text, UnorderedList};
use filament::{Alignment, Context, Page, Panel, Schema, Subject};
use laravel::testing::prelude::*;
use serde_json::{Map, Value};

use common::{METHODS, PAGE, Submission, Submitted};

fn members() -> Repeater {
    Repeater::new("members").schema([
        TextInput::new("name").required(true).into(),
        // Reads the discount beside the repeater from inside an item.
        Component::from(
            TextInput::new("role").placeholder(|context: Context| async move {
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
        .missing("page.schema.0.schema.1.props.table")
        .equals(
            "page.schema.0.schema.1.props.addActionLabel",
            "Add to members",
        )
        .equals("page.schema.0.schema.1.schema.1.type", "repeater-item")
        .equals("page.schema.0.schema.1.schema.1.key", "settings.members.1")
        .equals("page.schema.0.schema.1.schema.1.props.item", "1")
        .equals(
            "page.schema.0.schema.1.schema.1.schema.0.key",
            "settings.members.1.name",
        )
        .equals(
            "page.schema.0.schema.1.schema.1.schema.0.props.name",
            "members.1.name",
        )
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
async fn a_table_resolves_headers_once_and_counts_hidden_components_without_changing_validation() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counting = Arc::clone(&calls);
    let table = Repeater::new("members")
        .schema(|_: Context| async {
            Ok(Schema::new([
                TextInput::new("name"),
                TextInput::new("role").hidden(true),
            ]))
        })
        .table(move |_: Context| {
            counting.fetch_add(1, Ordering::SeqCst);
            async {
                Ok(vec![
                    TableColumn::new("Member")
                        .mark_as_required(true)
                        .wrap_header(true),
                    TableColumn::new("Role")
                        .mark_as_required(true)
                        .mark_as_required(false)
                        .hidden_header_label(true)
                        .width("8rem")
                        .alignment(Alignment::End),
                ])
            }
        });
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": [{}, {}]})) })
            .schema([table]),
    );

    app.get(PAGE).await.assert_ok().assert_inertia()
        .equals("page.schema.0.schema.0.props.table", json!([
            {"label":"Member", "hiddenHeaderLabel":false, "wrapHeader":true, "alignment":"start", "width":null, "required":true},
            {"label":"Role", "hiddenHeaderLabel":true, "wrapHeader":false, "alignment":"end", "width":"8rem"}
        ]))
        .equals("page.schema.0.schema.0.schema.0.schema.0.props.required", false)
        .equals("page.schema.0.schema.0.schema.1.schema.1.hidden", true);
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn a_table_rejects_a_fixed_mismatch_at_startup_and_a_dynamic_mismatch_at_render_time() {
    let members = Repeater::new("members").table([TableColumn::new("Member")]);
    let fixed = members
        .clone()
        .schema([TextInput::new("name"), TextInput::new("role").hidden(true)]);
    let page = Page::new("settings").content([Form::new("settings").schema([fixed])]);
    let error = common::configure([Panel::new("admin").pages([page])])
        .create()
        .boot()
        .await
        .expect_err("missing column");
    assert!(error.to_string().contains("one column"), "{error}");

    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": [{}, {}]})) })
            .schema([members.schema(|context: Context| async move {
                let mut fields = vec![Component::from(TextInput::new("name"))];
                if context.item_index() == Some(1) {
                    fields.push(TextInput::new("role").into());
                }
                Ok(fields)
            })]),
    );
    app.get(PAGE).await.assert_server_error();

    let empty = Repeater::new("members")
        .schema([TextInput::new("name")])
        .table(|_: Context| async {
            Ok(vec![TableColumn::new("Member"), TableColumn::new("Role")])
        });
    common::form_app(Form::new("settings").schema([empty]))
        .get(PAGE)
        .await
        .assert_server_error();
}

#[laravel::test]
async fn a_partial_item_refresh_checks_the_current_table_headers_but_a_leaf_refresh_stays_local() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counting = Arc::clone(&calls);
    let members = Repeater::new("members")
        .modify_add_action_using(|_, action| async move { Ok(action.requires_confirmation(true)) })
        .modify_delete_action_using(
            |_, action| async move { Ok(action.requires_confirmation(true)) },
        )
        .table(move |context: Context| {
            counting.fetch_add(1, Ordering::SeqCst);
            async move {
                let mut columns = vec![TableColumn::new("Member")];
                if context.get_string("layout").as_deref() != Some("compact") {
                    columns.push(TableColumn::new("Role"));
                }
                Ok(columns)
            }
        })
        .schema(|context: Context| async move {
            let mut fields = vec![
                TextInput::new("name")
                    .live(true)
                    .partially_render_after_state_updated(true),
            ];
            if context.get_string("/layout").as_deref() == Some("full") {
                fields.push(TextInput::new("role"));
            }
            Ok(Schema::new(fields))
        });
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(
                TextInput::new("layout")
                    .live(true)
                    .partially_render_components_after_state_updated(["/members.a"]),
            ),
            members.into(),
        ]),
    );
    let mut values =
        json!({"layout":"full", "members":["a"], "members.a.name":"Ada", "members.a.role":"Lead"});
    let response = app
        .post(METHODS)
        .json(common::update("members.a.name", &values))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        common::rendered_keys(&response),
        ["settings.members.a.name"]
    );
    assert_eq!(calls.load(Ordering::SeqCst), 0);

    values["layout"] = json!("compact");
    let response = app
        .post(METHODS)
        .json(common::update("layout", &values))
        .await
        .assert_ok()
        .json();
    assert_eq!(common::rendered_keys(&response), ["settings.members"]);
    assert_eq!(
        response["nodes"]["settings.members"]["props"]["table"]
            .as_array()
            .expect("headers")
            .len(),
        1
    );
    assert_eq!(calls.load(Ordering::SeqCst), 1);

    values["layout"] = json!("mismatched");
    app.post(METHODS)
        .json(common::update("layout", &values))
        .await
        .assert_server_error();
    assert_eq!(calls.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn a_dynamic_section_checks_the_settled_table_and_refreshes_it_when_switching_to_cards() {
    let section = Section::new("Team")
        .schema(|context: Context| async move {
            let mode = context.get_string("mode");
            let mut fields = vec![TextInput::new("name")];
            if mode.as_deref() == Some("full") {
                fields.push(TextInput::new("role"));
            }
            let mut members = Repeater::new("members").schema(Schema::new(fields));
            if mode.as_deref() != Some("cards") {
                members = members.table([TableColumn::new("Member"), TableColumn::new("Role")]);
            }
            Ok(Schema::new([members]))
        })
        .after_header([Repeater::new("teams").schema([TextInput::new("name")])]);
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(
                TextInput::new("mode")
                    .default("full")
                    .live(true)
                    .partially_render_components_after_state_updated([
                        "/members.a",
                        "/afterHeader.teams.b",
                    ]),
            ),
            section.into(),
        ]),
    );
    app.get(PAGE).await.assert_ok().assert_inertia().equals(
        "page.schema.0.schema.1.schema.1.props.table.1.label",
        "Role",
    );

    let values = json!({"mode":"cards", "members":["a"], "members.a.name":"Ada", "afterHeader.teams":["b"], "afterHeader.teams.b.name":"Design"});
    let response = app
        .post(METHODS)
        .json(common::update("mode", &values))
        .await
        .assert_ok()
        .json();
    let mut keys = common::rendered_keys(&response);
    keys.sort_unstable();
    assert_eq!(keys, ["settings.afterHeader.teams.b", "settings.members"]);
    assert!(
        response["nodes"]["settings.members"]["props"]
            .get("table")
            .is_none()
    );

    let empty = json!({"mode":"mismatch", "members":[]});
    app.post(METHODS)
        .json(common::update("mode", &empty))
        .await
        .assert_server_error();
}

#[laravel::test]
async fn simple_and_table_replace_each_other_but_an_empty_list_only_clears_headers() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([
            Repeater::new("tags")
                .table(|_: Context| async {
                    Err::<Vec<TableColumn>, _>(laravel::Error::msg("unused table"))
                })
                .simple(TextInput::new("name")),
            Repeater::new("teams")
                .simple(TextInput::new("name"))
                .table([TableColumn::new("Team")]),
            Repeater::new("cities")
                .simple(TextInput::new("name"))
                .table([]),
            Repeater::new("members")
                .simple(TextInput::new("name"))
                .table(|_: Context| async { Ok(Vec::new()) }),
        ]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .missing("page.schema.0.schema.0.props.table")
        .equals("page.schema.0.schema.1.props.table.0.label", "Team")
        .missing("page.schema.0.schema.2.props.table")
        .missing("page.schema.0.schema.3.props.table");
    app.post(METHODS).json(common::submit(json!({
        "tags":["first"], "tags.first.name":"News", "teams":["first"], "teams.first.name":"Design",
        "cities":["first"], "cities.first.name":"Bath", "members":["first"], "members.first.name":"Ada"
    }))).await.assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({
            "tags":["News"], "teams":[{"name":"Design"}], "cities":["Bath"], "members":[{"name":"Ada"}]
        }))
    );
}

#[laravel::test]
async fn mixed_collections_share_limits_and_defer_local_hooks() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&calls);
    let scores = Repeater::new("scores")
        .live(true)
        .max_items_for_processing(3)
        .simple(TextInput::new("score").integer().default("4"));
    let members = Repeater::new("members")
        .max_items_for_processing(7)
        .after_state_updated(move |_| {
            counted.fetch_add(1, Ordering::SeqCst);
            async { Ok(()) }
        })
        .schema([scores]);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({
                    "title": "Existing",
                    "data": {"teams": [{"members": [{"scores": [8]}]}]}
                }))
            })
            .schema([
                Component::from(TextInput::new("title")),
                Section::new("Teams")
                    .state_path("data")
                    .schema([Repeater::new("teams").live(true).schema([members])])
                    .into(),
            ]),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.props.localItems.limit", 500)
        .equals(
            "page.schema.0.props.localItems.fields",
            json!({
                "data.teams": {"limit": 100, "mode": "create"},
                "data.teams.__fi__.members": {"limit": 7, "mode": "create"},
                "data.teams.__fi__.members.__fi__.scores": {"limit": 3, "mode": "create"}
            }),
        )
        .equals(
            "page.schema.0.props.localItems.state",
            json!({
                "data.teams.__fi__.members": ["__fi__"],
                "data.teams.__fi__.members.__fi__.scores": ["__fi__"],
                "data.teams.__fi__.members.__fi__.scores.__fi__.score": 4
            }),
        );
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    let state = json!({
        "data.teams": ["0"], "data.teams.0.members": ["new"], "data.teams.0.members.new.scores": []
    });
    app.post(METHODS)
        .json(common::update("data.teams.0.members", &state))
        .await
        .assert_ok();
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn callback_defaults_leave_a_template_for_duplication_without_running_for_the_example() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&calls);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": [{"name": "Ada"}]})) })
            .schema([
                Repeater::new("members").schema([TextInput::new("name").default(move |_| {
                    counted.fetch_add(1, Ordering::SeqCst);
                    async { Ok("New member".to_owned()) }
                })]),
            ]),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.localItems.fields.members",
            json!({"limit": 100, "mode": "copy"}),
        )
        .equals("page.schema.0.props.localItems.state", json!({}))
        .equals(
            "page.schema.0.props.localItems.schema.0.schema.0.schema.0.props.name",
            "members.__fi__.name",
        );
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    app.post(METHODS)
        .json(common::call(
            "settings.members",
            "add",
            json!({}),
            json!({"members": []}),
        ))
        .await
        .assert_ok();
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn only_the_collection_whose_new_items_need_server_defaults_defers_addition() {
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("teams").schema([
            Component::from(TextInput::new("team").default("New team")),
            Repeater::new("members")
                .schema([
                    Component::from(
                        Section::new("Profile").state_path("data").schema([
                            TextInput::new("name")
                                .default("not transformed")
                                .fill_using(|_, _| async { panic!("no real rows to transform") }),
                            TextInput::new("role").default(when(
                                state("name").is("Ada"),
                                "lead",
                                "member",
                            )),
                        ]),
                    ),
                    Repeater::new("tags")
                        .simple(TextInput::new("tag").default("New"))
                        .into(),
                ])
                .into(),
        ])]),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.localItems.fields",
            json!({
                "teams": {"limit": 100, "mode": "create"},
                "teams.__fi__.members": {"limit": 100, "mode": "copy"},
                "teams.__fi__.members.__fi__.tags": {"limit": 100, "mode": "create"}
            }),
        )
        .equals(
            "page.schema.0.props.localItems.state",
            json!({
                "teams.__fi__.team": "New team",
                "teams.__fi__.members": ["__fi__"],
                "teams.__fi__.members.__fi__.tags": ["__fi__"],
                "teams.__fi__.members.__fi__.tags.__fi__.tag": "New"
            }),
        );
}

#[laravel::test]
async fn a_bound_form_keeps_layout_positions_without_rerendering_unrelated_content() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&calls);
    let subject = Subject::of::<Value>().resolve_using(move |_| {
        counted.fetch_add(1, Ordering::SeqCst);
        async { Ok(json!({"members":[{"name":"private"}]})) }
    });
    let counted = Arc::clone(&calls);
    let notice = CustomComponent::new("notice", move |_: Context| {
        counted.fetch_add(1, Ordering::SeqCst);
        async { Ok(json!({"title":"Read me"})) }
    });
    let counted = Arc::clone(&calls);
    let title = TextInput::new("title")
        .disabled(true)
        .label(move |_: Context| {
            counted.fetch_add(1, Ordering::SeqCst);
            async { Ok("Title".to_owned()) }
        });
    let app = common::form_app(
        Form::new("settings").subject(subject).schema([
            Component::from(title),
            UnorderedList::new().schema([Text::new("One")]).into(),
            Section::new("Data")
                .key("details")
                .state_path("data")
                .after_header([notice])
                .schema([
                    Component::from(Text::new("Names")),
                    Repeater::new("members")
                        .simple(TextInput::new("name"))
                        .into(),
                    Repeater::new("manual")
                        .schema([CustomComponent::new(
                            "server",
                            async |_: Context| -> laravel::Result<Value> { panic!("no real rows") },
                        )])
                        .into(),
                ])
                .into(),
        ]),
    );
    let response = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    assert_eq!(calls.load(Ordering::SeqCst), 3);
    assert!(!response.to_string().contains("private"));
    let local = &response["props"]["page"]["schema"][0]["props"]["localItems"];
    assert_eq!(
        local["fields"],
        json!({
            "data.members": {"limit": 100, "mode": "create"},
            "data.manual": {"limit": 100, "mode": "existing"}
        })
    );
    assert_eq!(local["state"], json!({"data.members.__fi__.name": ""}));
    let schema = &local["schema"];
    assert_eq!(
        schema[2]["props"],
        response["props"]["page"]["schema"][0]["schema"][2]["props"]
    );
    let body = &schema[2]["schema"];
    for (node, kind) in [
        (&schema[0], "text-input"),
        (&schema[1], "unordered-list"),
        (&body[0], "slot"),
        (&body[1], "text"),
        (&body[3], "repeater"),
    ] {
        assert_eq!(*node, json!({"type": kind, "hidden": true, "props": {}}));
    }
    assert_eq!(
        body[2]["schema"][0]["key"],
        "settings.details.members.__fi__"
    );
}

#[laravel::test]
async fn server_controls_block_all_local_edits_only_in_their_own_branch() {
    let app = common::form_app(Form::new("settings").schema(vec![
            Repeater::new("records").record_identity(true),
            Repeater::new("search").schema([Select::new("name")
                .get_search_results_using(|_, _| async { panic!("not searching") })
                .get_option_labels_using(|_, _| async { panic!("no selection") })]),
            Repeater::new("count").addable(|_: Context| async { Ok(false) }),
            Repeater::new("insertion").add_between(|_: Context| async { Ok(true) }),
            Repeater::new("deletion").deletable(|_: Context| async { panic!("no rows") }),
            Repeater::new("copy").duplicable(|_: Context| async { panic!("no rows") }),
            Repeater::new("position").reorderable(|_: Context| async { Ok(true) }),
            Repeater::new("buttons").modify_move_up_action_using(
                async |_, _| -> laravel::Result<Component> { panic!("no real rows") },
            ),
        ]));
    let server = json!({"limit": 100, "mode": "server"});
    app.get(PAGE).await.assert_ok().assert_inertia().equals(
        "page.schema.0.props.localItems",
        json!({
            "limit": 500,
            "fields": {
                "records": {"limit": 100, "mode": "existing"},
                "search": {"limit": 100, "mode": "existing"},
                "count": server,
                "insertion": server,
                "deletion": server,
                "copy": server,
                "position": server,
                "buttons": server
            }
        }),
    );
}

#[laravel::test]
async fn restoring_a_default_button_allows_item_templates_again() {
    let field = Repeater::new("members")
        .modify_delete_action_using(
            |_, action| async move { Ok(action.requires_confirmation(true)) },
        )
        .reset_action(RepeaterAction::Delete);
    common::form_app(Form::new("settings").schema([field]))
        .get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.localItems.fields.members.mode",
            "create",
        );
}

#[laravel::test]
async fn unsupported_item_settings_keep_server_edits_without_probing_empty_rows() {
    for field in vec![
        Repeater::new("members").max_items_for_processing(0),
        Repeater::new("members").addable(|_: Context| async { Ok(false) }),
        Repeater::new("members").schema(|_: Context| async { Ok(Schema::default()) }),
        Repeater::new("members").schema([TextInput::new("secret").hidden(true).default("private")]),
        Repeater::new("members").schema([Section::new("Fields")
            .after_header(async |_: Context| -> laravel::Result<Schema> { panic!("no rows") })]),
        Repeater::new("members")
            .schema([TextInput::new("name"), TextInput::new("name").key("again")]),
        Repeater::new("teams").schema([
            Component::from(Repeater::new("members")),
            TextInput::new("members.name").into(),
        ]),
    ]
    .into_boxed_slice()
    {
        let app = common::form_app(Form::new("settings").schema([field]));
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .missing("page.schema.0.props.localItems");
    }
}

fn members_app() -> (Application, Value) {
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([Component::from(members())]),
    );
    let state = json!({
        "members": ["a", "b"],
        "members.a.name": "Ada",
        "members.a.role": "",
        "members.b.name": "Grace",
        "members.b.role": "",
    });

    (app, state)
}

#[laravel::test]
async fn a_repeaters_methods_add_delete_duplicate_and_reorder_its_items() {
    let (app, state) = members_app();

    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.members",
            "add",
            json!({}),
            state.clone(),
        ))
        .await
        .assert_ok()
        .json();
    let keys = response["state"]["members"]
        .as_array()
        .expect("the item keys")
        .clone();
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
    let keys = response["state"]["members"]
        .as_array()
        .expect("the item keys")
        .clone();
    assert_eq!(
        (keys.len(), &keys[0], &keys[2]),
        (3, &json!("a"), &json!("b"))
    );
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
    assert_eq!(
        items,
        [json!("b"), json!("a")],
        "the repeater renders in its new order"
    );

    // An item's fields are found at their keys.
    app.post(METHODS)
        .json(common::call(
            "settings.members.a",
            "add",
            json!({}),
            state.clone(),
        ))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn a_record_backed_repeater_never_advertises_or_accepts_duplication() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": [{"_record": 1, "name":"Ada"}]})) })
            .schema([members()
                .record_identity(true)
                .duplicable(state("name").is("Ada"))]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.duplicable", false)
        .missing("page.schema.0.schema.0.schema.0.expressions.duplicable");
    app.post(METHODS)
        .json(common::call(
            "settings.members",
            "duplicate",
            json!({"item":"0"}),
            json!({"members":["0"], "members.0._record":1, "members.0.name":"Ada"}),
        ))
        .await
        .assert_forbidden();
}

#[laravel::test]
async fn a_repeater_action_on_items_that_are_gone_changes_only_what_it_still_can() {
    let (app, state) = members_app();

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
            .json(common::call(
                "settings.members",
                method,
                arguments,
                state.clone(),
            ))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{method}: {response}");
    }
}

/// A form whose `members` repeater is disabled while `mode` is `locked` and hidden while it's
/// `gone`, and whose `next` field's hook sets `mode`.
fn moded_members() -> Application {
    common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async { Ok(json!({ "members": [{ "name": "Ada" }] })) })
            .schema([
                Component::from(Select::new("mode").options([
                    ("open", "Open"),
                    ("locked", "Locked"),
                    ("gone", "Gone"),
                ])),
                Component::from(TextInput::new("next").after_state_updated(
                    |context: Context| async move {
                        let next = context.get_string("next").unwrap_or_default();
                        context.set("mode", next);
                        Ok(())
                    },
                )),
                Component::from(
                    members()
                        .disabled(|context: Context| async move {
                            Ok(context.get_string("mode").as_deref() == Some("locked"))
                        })
                        .hidden(|context: Context| async move {
                            Ok(context.get_string("mode").as_deref() == Some("gone"))
                        }),
                ),
            ]),
    )
}

/// The form's state with `mode`.
fn moded_state(mode: &str) -> Value {
    json!({ "mode": mode, "next": "", "members": ["0"], "members.0.name": "Ada", "members.0.role": "" })
}

#[laravel::test]
async fn a_disabled_repeater_cant_change_and_disables_its_fields() {
    let app = moded_members();

    app.post(METHODS)
        .json(common::call(
            "settings.members",
            "add",
            json!({}),
            moded_state("locked"),
        ))
        .await
        .assert_forbidden();

    // The same holds when a pending change's hook disables it first.
    let mut body = common::call("settings.members", "add", json!({}), moded_state("open"));
    body["state"]["next"] = json!("locked");
    body["updated"] = json!(["next"]);
    app.post(METHODS).json(body).await.assert_forbidden();

    app.post(METHODS)
        .json(common::update("mode", &moded_state("locked")))
        .await
        .assert_ok()
        .assert_json_path("schema.2.schema.0.schema.0.props.disabled", true);
}

#[laravel::test]
async fn a_hidden_repeater_cant_be_called_and_hides_its_fields() {
    let app = moded_members();

    app.post(METHODS)
        .json(common::call(
            "settings.members",
            "add",
            json!({}),
            moded_state("gone"),
        ))
        .await
        .assert_not_found();

    // The same holds when a pending change's hook hides it first.
    let mut body = common::call("settings.members", "add", json!({}), moded_state("open"));
    body["state"]["next"] = json!("gone");
    body["updated"] = json!(["next"]);
    app.post(METHODS).json(body).await.assert_not_found();

    app.post(METHODS)
        .json(common::update("mode", &moded_state("gone")))
        .await
        .assert_ok()
        .assert_json_path("schema.2.hidden", true);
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
                            .partially_render_components_after_state_updated([
                                "../../discount",
                                "/discount",
                            ]),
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
async fn a_repeater_with_dots_in_its_name_checks_deletable_inside_the_item_it_renders() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async {
                Ok(json!({ "lock": "yes", "team": { "members": [{ "name": "Ada" }] } }))
            })
            .schema([
                TextInput::new("lock").into(),
                Component::from(
                    Repeater::new("team.members")
                        .deletable(|context: Context| async move {
                            Ok(context.get_string("../../lock").as_deref() != Some("yes"))
                        })
                        .schema([Component::from(TextInput::new("name"))]),
                ),
            ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.1.schema.0.props.deletable", false);
    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.team.members",
            "delete",
            json!({ "item": "0" }),
            json!({ "lock": "yes", "team.members": ["0"], "team.members.0.name": "Ada" }),
        ))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");
}

#[laravel::test]
async fn a_request_runs_a_repeaters_callbacks_once_each_time_the_values_change_not_once_for_each_item()
 {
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
        let mut state = json!({ "title": "Hi", "members": (0..count).map(|index| index.to_string()).collect::<Vec<_>>() });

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
        "the callback runs once each time the values change, not once for each item"
    );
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
            Component::from(
                Section::new("Summary").schema(|context: Context| async move {
                    Ok(if context.get("members").is_object() {
                        vec![TextInput::new("notice").default("has members").into()]
                    } else {
                        Vec::new()
                    })
                }),
            ),
            Component::from(Repeater::new("members").schema([
                TextInput::new("name"),
                TextInput::new("role").default("member"),
            ])),
        ]),
    );
    let state = |seed: &str| json!({ "seed": seed, "members": ["k3f9"], "members.k3f9.name": "Old", "members.k3f9.role": "" });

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
    let app =
        common::form_app(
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
        Component::from(TextInput::new("seed").after_state_updated(
            |context: Context| async move {
                context.set("members", json!(["a", "b"]));
                context.set("members.a.name", "Ada");
                Ok(())
            },
        )),
        Component::from(Repeater::new("members").schema([TextInput::new("name")])),
    ]));

    app.post(METHODS)
        .json(common::update(
            "seed",
            &json!({ "seed": "x", "members": [] }),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "state",
            json!({ "members": ["a", "b"], "members.a.name": "Ada", "members.b.name": "" }),
        );
}

#[laravel::test]
async fn a_repeater_holds_the_items_the_browser_sends_only_as_a_list_of_keys() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([Repeater::new("members").schema([TextInput::new("name")])]),
    );

    app.post(METHODS)
        .json(common::update(
            "members",
            &json!({ "members": { "x": {} } }),
        ))
        .await
        .assert_ok()
        .assert_json_path("state.members", json!([]));
}

#[laravel::test]
async fn a_repeater_keeps_the_order_of_the_item_keys_the_browser_sends() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([
        Component::from(TextInput::new("title").live(true)),
        Component::from(Repeater::new("rows").schema([TextInput::new("name")])),
    ]));
    let state = json!({
        "title": "x",
        "rows": ["0", "n", "m"],
        "rows.0.name": "a",
        "rows.n.name": "b",
        "rows.m.name": "c",
    });

    // The browser holds the keys in its order, so nothing changes, and the items render in it.
    let response = app
        .post(METHODS)
        .json(common::update("title", &state))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");
    let items: Vec<&Value> = response["schema"][1]["schema"]
        .as_array()
        .expect("items")
        .iter()
        .map(|item| &item["props"]["item"])
        .collect();
    assert_eq!(items, [&json!("0"), &json!("n"), &json!("m")]);

    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().expect("submitted")["rows"],
        json!([{ "name": "a" }, { "name": "b" }, { "name": "c" }])
    );
}

#[laravel::test]
async fn components_inside_items_read_their_nearest_parent_repeater_and_item() {
    async fn describe(context: Context) -> laravel::Result<String> {
        Ok([
            context.parent_repeater().unwrap_or("-").to_owned(),
            context
                .parent_repeater_state_path()
                .unwrap_or("-")
                .to_owned(),
            context.parent_repeater_item_key().unwrap_or("-").to_owned(),
            context
                .parent_repeater_item_index()
                .map_or_else(|| "-".to_owned(), |index| index.to_string()),
        ]
        .join("|"))
    }
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async {
                Ok(json!({ "teams": [
                    { "members": [{ "name": "Ada" }] },
                    { "members": [{ "name": "Grace" }, { "name": "Alan" }] },
                ] }))
            })
            .schema([
                TextInput::new("title").helper_text(describe).into(),
                Component::from(Repeater::new("teams").schema([
                    TextInput::new("title").helper_text(describe).into(),
                    Component::from(Repeater::new("members").helper_text(describe).schema([
                        Component::from(Section::new("Member").schema([Component::from(
                            TextInput::new("name").helper_text(describe),
                        )])),
                    ])),
                ])),
            ]),
    );

    let teams = "page.schema.0.schema.1";
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    for (path, expected) in [
        ("page.schema.0.schema.0", "-|-|-|-"),
        (&format!("{teams}.schema.0.schema.0"), "teams|teams|0|0"),
        (&format!("{teams}.schema.0.schema.1"), "teams|teams|0|0"),
        (
            &format!("{teams}.schema.0.schema.1.schema.0.schema.0.schema.0"),
            "members|teams.0.members|0|0",
        ),
        (&format!("{teams}.schema.1.schema.0"), "teams|teams|1|1"),
        (&format!("{teams}.schema.1.schema.1"), "teams|teams|1|1"),
        (
            &format!("{teams}.schema.1.schema.1.schema.0.schema.0.schema.0"),
            "members|teams.1.members|0|0",
        ),
        (
            &format!("{teams}.schema.1.schema.1.schema.1.schema.0.schema.0"),
            "members|teams.1.members|1|1",
        ),
    ] {
        page.equals(&format!("{path}.props.helperText"), expected);
    }
}
