//! Repeaters: their items, keys, state paths and methods.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{
    BoxFuture, Field, FieldBase, Form, Hidden, Repeater, ResolvedField, Select, SelectOptions,
    TextInput,
};
use filament::props::Props;
use filament::schemas::{Component, CustomComponent, Section, TableColumn, Text, UnorderedList};
use filament::{Alignment, Context, Page, Panel, Schema, Subject, VerticalAlignment};
use laravel::testing::prelude::*;
use serde_json::{Map, Value};

use crate::common::{METHODS, PAGE, Submission, Submitted};

fn members() -> Repeater {
    Repeater::new("members").schema((
        TextInput::new("name").required(true),
        // Reads the discount beside the repeater from inside an item.
        TextInput::new("role").placeholder(|context: Context| async move {
            Ok(format!(
                "{} at {}",
                context.get_string("name").unwrap_or_default(),
                context.get_string("../../discount").unwrap_or_default()
            ))
        }),
    ))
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
            .schema((TextInput::new("discount"), members()
                .item_label(when(state("role").is_filled(), "Active", "Inactive"))
                .label_between_items(when(state("discount").is_filled(), "and", "or")))),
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
        .equals("page.schema.0.schema.1.props.labelBetweenItems", "and")
        .equals("page.schema.0.schema.1.schema.0.props.label", "Inactive")
        .equals("page.schema.0.schema.1.schema.1.props.label", "Active")
        .has("page.schema.0.schema.1.schema.1.expressions.label")
        .has("page.schema.0.schema.1.expressions.labelBetweenItems")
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
            {"label":"Member", "hiddenHeaderLabel":false, "wrapHeader":true, "alignment":"start", "verticalAlignment":"start", "width":null, "required":true},
            {"label":"Role", "hiddenHeaderLabel":true, "wrapHeader":false, "alignment":"end", "verticalAlignment":"start", "width":"8rem"}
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
        .add_action(|action: Action| action.requires_confirmation(true))
        .delete_action(|action: Action| action.requires_confirmation(true))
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
        Form::new("settings").schema((
            TextInput::new("layout")
                .live(true)
                .partially_render_components_after_state_updated(["/members.a"]),
            members,
        )),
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
        Form::new("settings").schema((
            TextInput::new("mode")
                .default("full")
                .live(true)
                .partially_render_components_after_state_updated([
                    "/team::section.members.a",
                    "/team::section.afterHeader.teams.b",
                ]),
            section,
        )),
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
    assert_eq!(
        keys,
        [
            "settings.team::section.afterHeader.teams.b",
            "settings.team::section.members"
        ]
    );
    assert!(
        response["nodes"]["settings.team::section.members"]["props"]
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
async fn table_from_schema_builds_headers_from_fixed_fields_without_items_until_replaced() {
    let fields = |name: &str| {
        Repeater::new(name.to_owned()).schema((
            TextInput::new("name").label("Full name").required(true),
            TextInput::new("email_address").mark_as_required(true),
            TextInput::new("role")
                .required(true)
                .mark_as_required(false),
            TextInput::new("secret").hidden(true),
        ))
    };
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": []})) })
            .schema(vec![
                fields("members").table_from_schema(),
                fields("explicit").table_from_schema().table([
                    TableColumn::new("Member"),
                    TableColumn::new("Email"),
                    TableColumn::new("Role"),
                    TableColumn::new("Secret"),
                ]),
                fields("cleared").table_from_schema().table([]),
                fields("simple")
                    .table_from_schema()
                    .simple(TextInput::new("email")),
            ]),
    );

    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let headers = |index: usize| {
        page["props"]["page"]["schema"][0]["schema"][index]["props"]["table"]
            .as_array()
            .map(|columns| {
                columns
                    .iter()
                    .map(|column| (column["label"].clone(), column.get("required").cloned()))
                    .collect::<Vec<_>>()
            })
    };
    assert_eq!(
        headers(0),
        Some(vec![
            (json!("Full name"), Some(json!(true))),
            (json!("Email address"), Some(json!(true))),
            (json!("Role"), None),
            (json!("Secret"), None),
        ])
    );
    assert!(
        page["props"]["page"]["schema"][0]["schema"][0]["schema"]
            .as_array()
            .is_none_or(Vec::is_empty)
    );
    assert_eq!(
        headers(1).map(|columns| columns
            .into_iter()
            .map(|(label, _)| label)
            .collect::<Vec<_>>()),
        Some(vec![
            json!("Member"),
            json!("Email"),
            json!("Role"),
            json!("Secret")
        ])
    );
    assert_eq!(headers(2), None);
    assert_eq!(headers(3), None);
}

#[laravel::test]
async fn customized_item_buttons_start_from_the_built_in_look_and_the_customization_can_replace_it()
{
    fn collect(node: &Value, buttons: &mut Map<String, Value>) {
        if let Some(name) = node["key"]
            .as_str()
            .and_then(|key| key.strip_suffix("Button.button"))
            .and_then(|key| key.rsplit_once('@'))
            .map(|(_, name)| name)
        {
            let props = &node["props"];
            let look: Map<String, Value> = ["label", "color", "trigger", "outlined", "hiddenLabel"]
                .into_iter()
                .filter_map(|prop| {
                    props
                        .get(prop)
                        .map(|value| (prop.to_owned(), value.clone()))
                })
                .collect();
            buttons.insert(name.to_owned(), Value::Object(look));
        }
        for child in node["schema"].as_array().into_iter().flatten() {
            collect(child, buttons);
        }
    }

    let page = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": [{"name": "Ada"}]})) })
            .schema([Repeater::new("members")
                .cloneable(true)
                .reorderable_with_buttons(true)
                .reorder_action(|action: Action| action.label("Drag"))
                .move_up_action(|action: Action| action.label("Raise"))
                .clone_action(|action: Action| action.link().color(filament::Color::Primary))
                .delete_action(|action: Action| action.label("Remove"))
                .schema([TextInput::new("name")])]),
    )
    .get(PAGE)
    .header("X-Inertia", "true")
    .await
    .assert_ok()
    .json();
    let mut buttons = Map::new();
    collect(&page["props"]["page"]["schema"][0], &mut buttons);

    assert_eq!(
        Value::Object(buttons),
        json!({
            "reorder": {"label": "Drag", "color": "gray", "trigger": "button", "outlined": false, "hiddenLabel": true},
            "moveUp": {"label": "Raise", "color": "gray", "trigger": "button", "outlined": true, "hiddenLabel": true},
            "clone": {"label": "Clone", "color": "primary", "trigger": "link"},
            "delete": {"label": "Remove", "color": "danger", "trigger": "button", "outlined": true, "hiddenLabel": true},
        })
    );
}

#[laravel::test]
async fn table_from_schema_rejects_schemas_it_cannot_build_headers_from_at_startup() {
    let cases: Vec<(Repeater, &str)> = vec![
        (
            Repeater::new("members").schema(|_: Context| async {
                Err::<Schema, _>(laravel::Error::msg("schema evaluated"))
            }),
            "a schema() callback",
        ),
        (Repeater::new("members"), "an empty schema()"),
        (
            Repeater::new("members")
                .schema([Section::new("Member").schema([TextInput::new("name")])]),
            "a \"section\" component",
        ),
        (
            Repeater::new("members").schema([TextInput::new("name").label(|_: Context| async {
                Err::<String, _>(laravel::Error::msg("label evaluated"))
            })]),
            "field \"name\" is a closure or expression",
        ),
        (
            Repeater::new("members")
                .schema([TextInput::new("name").required(state("role").is_filled())]),
            "field \"name\" is a closure or expression",
        ),
        (
            Repeater::new("members").schema([TextInput::new("name")
                .required(true)
                .mark_as_required(|_: Context| async { Ok(false) })]),
            "field \"name\" is a closure or expression",
        ),
    ];
    for (repeater, problem) in cases {
        let page = Page::new("settings")
            .content([Form::new("settings").schema([repeater.table_from_schema()])]);
        let error = common::configure([Panel::new("admin").pages([page])])
            .create()
            .boot()
            .await
            .expect_err("an unsupported schema");
        let error = error.to_string();
        assert!(error.contains(problem), "{error}");
        assert!(
            error.contains("pass one TableColumn per component to table() instead"),
            "{error}"
        );
    }
}

#[laravel::test]
async fn simple_and_table_replace_each_other_but_an_empty_list_only_clears_headers() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema(vec![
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
        ]));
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
        .default_items(0_usize)
        .live(true)
        .max_items_for_processing(3)
        .simple(TextInput::new("score").integer().default("4"));
    let members = Repeater::new("members")
        .default_items(0_usize)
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
            .schema((
                TextInput::new("title"),
                Section::new("Teams")
                    .state_path("data")
                    .schema([Repeater::new("teams").live(true).schema([members])]),
            )),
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
        Form::new("settings").schema([Repeater::new("teams").default_items(0_usize).schema((
            TextInput::new("team").default("New team"),
            Hidden::new("source").default(json!("manual")),
            Repeater::new("members").default_items(0_usize).schema((
                Section::new("Profile").state_path("data").schema([
                    TextInput::new("name")
                        .default("not transformed")
                        .fill_using(|_, _| async { panic!("no real rows to transform") }),
                    TextInput::new("role").default(when(state("name").is("Ada"), "lead", "member")),
                ]),
                Repeater::new("tags")
                    .default_items(0_usize)
                    .simple(TextInput::new("tag").default("New")),
            )),
        ))]),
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
                "teams.__fi__.source": "manual",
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
        Form::new("settings").subject(subject).schema((
            title,
            UnorderedList::new(["One"]),
            Section::new("Data")
                .key("details")
                .state_path("data")
                .after_header([notice])
                .schema((
                    Text::new("Names"),
                    Repeater::new("members")
                        .default_items(0_usize)
                        .simple(TextInput::new("name")),
                    Repeater::new("manual")
                        .default_items(0_usize)
                        .schema([CustomComponent::new(
                            "server",
                            async |_: Context| -> laravel::Result<Value> { panic!("no real rows") },
                        )]),
                )),
        )),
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
            Repeater::new("records")
                .default_items(0_usize)
                .record_identity(true),
            Repeater::new("search")
                .default_items(0_usize)
                .schema([Select::new("name")
                    .searchable(true)
                    .options(SelectOptions::remote(|_, search| async move {
                        assert!(search.is_none());
                        Ok(Vec::new())
                    }))
                    .get_option_labels_using(|_, _| async { panic!("no selection") })]),
            Repeater::new("count")
                .default_items(0_usize)
                .addable(|_: Context| async { Ok(false) }),
            Repeater::new("insertion")
                .default_items(0_usize)
                .add_between(|_: Context| async { Ok(true) }),
            Repeater::new("deletion")
                .default_items(0_usize)
                .deletable(|_: Context| async { panic!("no rows") }),
            Repeater::new("copy")
                .default_items(0_usize)
                .cloneable(|_: Context| async { panic!("no rows") }),
            Repeater::new("position")
                .default_items(0_usize)
                .reorderable(|_: Context| async { Ok(true) }),
            Repeater::new("buttons")
                .default_items(0_usize)
                .move_up_action(async |_: Context, _: Action| -> laravel::Result<Component> {
                    panic!("no real rows")
                }),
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
        .delete_action(|action: Action| action.requires_confirmation(true))
        .delete_action(true);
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
        Repeater::new("members")
            .default_items(0_usize)
            .max_items_for_processing(0),
        Repeater::new("members")
            .default_items(0_usize)
            .addable(|_: Context| async { Ok(false) }),
        Repeater::new("members")
            .default_items(0_usize)
            .schema(|_: Context| async { Ok(Schema::default()) }),
        Repeater::new("members")
            .default_items(0_usize)
            .schema([TextInput::new("secret").hidden(true).default("private")]),
        Repeater::new("members")
            .default_items(0_usize)
            .schema([Section::new("Fields").after_header(
                async |_: Context| -> laravel::Result<Schema> { panic!("no rows") },
            )]),
        Repeater::new("members")
            .default_items(0_usize)
            .schema([TextInput::new("name"), TextInput::new("name").key("again")]),
        Repeater::new("teams").default_items(0_usize).schema((
            Repeater::new("members").default_items(0_usize),
            TextInput::new("members.name"),
        )),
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
            .schema([members().cloneable(true)]),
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
            "clone",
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
async fn disabling_cloning_again_keeps_record_backed_items_protected() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": [{"_record": 1, "name":"Ada"}]})) })
            .schema([members()
                .record_identity(true)
                .cloneable(state("name").is("Ada"))
                .cloneable(false)]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.cloneable", false)
        .missing("page.schema.0.schema.0.schema.0.expressions.cloneable");
    app.post(METHODS)
        .json(common::call(
            "settings.members",
            "clone",
            json!({"item":"0"}),
            json!({"members":["0"], "members.0._record":1, "members.0.name":"Ada"}),
        ))
        .await
        .assert_forbidden();
}

#[laravel::test]
async fn cloning_only_clears_declared_record_selectors_and_keeps_plain_data_keys() {
    for tracked in [false, true] {
        let app = common::form_app(
            Form::new("settings").schema([Repeater::new("teams")
                .cloneable(true)
                .record_identity(tracked)
                .schema((
                    Repeater::new("members")
                        .record_identity(true)
                        .schema([TextInput::new("name")]),
                    Repeater::new("tags").schema([TextInput::new("_record")]),
                ))]),
        );
        let state = json!({
            "teams": ["a"], "teams.a._record": 7,
            "teams.a.members": ["b"], "teams.a.members.b._record": 9, "teams.a.members.b.name": "Ada",
            "teams.a.tags": ["c"], "teams.a.tags.c._record": "plain data"
        });
        if tracked {
            app.post(METHODS)
                .json(common::call(
                    "settings.teams",
                    "clone",
                    json!({"item": "a", "identity": 8}),
                    state.clone(),
                ))
                .await
                .assert_status(422)
                .assert_invalid(&["arguments"]);
        }
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings.teams",
                "clone",
                json!({"item": "a"}),
                state,
            ))
            .await
            .assert_ok()
            .json();
        let changes = &response["state"];
        let copy = changes["teams"][1].as_str().expect("copy");
        let member = changes[format!("teams.{copy}.members")][0]
            .as_str()
            .expect("member");
        let tag = changes[format!("teams.{copy}.tags")][0]
            .as_str()
            .expect("tag");
        assert_ne!(member, "b");
        assert_eq!(tag != "c", tracked);
        assert!(changes[format!("teams.{copy}._record")].is_null());
        assert!(changes[format!("teams.{copy}.members.{member}._record")].is_null());
        assert_eq!(
            changes[format!("teams.{copy}.members.{member}.name")],
            "Ada"
        );
        assert_eq!(
            changes[format!("teams.{copy}.tags.{tag}._record")],
            "plain data"
        );
    }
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
        ("clone", json!({ "item": "z" })),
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
            .schema((
                Select::new("mode").options([
                    ("open", "Open"),
                    ("locked", "Locked"),
                    ("gone", "Gone"),
                ]),
                TextInput::new("next").after_state_updated(|context: Context| async move {
                    let next = context.get_string("next").unwrap_or_default();
                    context.set("mode", next);
                    Ok(())
                }),
                members()
                    .disabled(|context: Context| async move {
                        Ok(context.get_string("mode").as_deref() == Some("locked"))
                    })
                    .hidden(|context: Context| async move {
                        Ok(context.get_string("mode").as_deref() == Some("gone"))
                    }),
            )),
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
            .schema((
                TextInput::new("discount"),
                Repeater::new("team.members").schema([TextInput::new("name")
                    .placeholder(|context: Context| async move {
                        Ok(context.get_string("../../discount").unwrap_or_default())
                    })
                    .live(true)
                    .partially_render_components_after_state_updated([
                        "../../discount",
                        "/discount",
                    ])]),
            )),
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
            .schema((
                TextInput::new("lock"),
                Repeater::new("team.members")
                    .deletable(|context: Context| async move {
                        Ok(context.get_string("../../lock").as_deref() != Some("yes"))
                    })
                    .schema([TextInput::new("name")]),
            )),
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
            Submitted::default().form().schema((
                TextInput::new("title").live(true),
                Repeater::new("members")
                    .disabled(move |_| {
                        counted.fetch_add(1, Ordering::SeqCst);
                        async { Ok(false) }
                    })
                    .schema([TextInput::new("name"), TextInput::new("role")]),
            )),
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
        Submitted::default().form().schema((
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
            // Reads the items before the walk reaches the repeater, so it sees them keyed.
            Section::new("Summary").schema(|context: Context| async move {
                Ok(if context.get("members").is_object() {
                    vec![TextInput::new("notice").default("has members")]
                } else {
                    Vec::new()
                })
            }),
            Repeater::new("members").schema([
                TextInput::new("name"),
                TextInput::new("role").default("member"),
            ]),
        )),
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
    let app = common::form_app(
        submitted
            .form()
            .schema([Repeater::new("tags").default_items(0_usize)]),
    );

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
    let app = common::form_app(Submitted::default().form().schema((
        TextInput::new("seed").after_state_updated(|context: Context| async move {
            context.set("members", json!(["a", "b"]));
            context.set("members.a.name", "Ada");
            Ok(())
        }),
        Repeater::new("members").schema([TextInput::new("name")]),
    )));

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
    let app = common::form_app(submitted.form().schema((
        TextInput::new("title").live(true),
        Repeater::new("rows").schema([TextInput::new("name")]),
    )));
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
            .schema((
                TextInput::new("title").helper_text(describe),
                Repeater::new("teams").schema((
                    TextInput::new("title").helper_text(describe),
                    Repeater::new("members")
                        .helper_text(describe)
                        .schema([Section::new("Member")
                            .schema([TextInput::new("name").helper_text(describe)])]),
                )),
            )),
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

#[laravel::test]
async fn a_repeater_starts_with_its_default_items_or_default_only_when_the_form_has_no_value() {
    let form = |fill: Value| {
        let schema = || {
            [
                TextInput::new("name"),
                TextInput::new("role").default("member"),
            ]
        };
        Form::new("settings")
            .fill_using(move |_| {
                let fill = fill.clone();
                async move { Ok(fill) }
            })
            .schema(vec![
                Repeater::new("members").schema(schema()),
                Repeater::new("guests")
                    .default_items(2_usize)
                    .schema(schema()),
                Repeater::new("owners")
                    .default_items(2_usize)
                    .default(json!([{ "name": "Ada" }, { "name": "Grace", "role": "owner" }]))
                    .schema(schema()),
                Repeater::new("admins")
                    .default(json!([{ "name": "Ada" }]))
                    .default_items(0_usize)
                    .schema(schema()),
            ])
    };

    common::form_app(form(json!({})))
        .get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({
                "members": ["0"], "members.0.name": "", "members.0.role": "member",
                "guests": ["0", "1"], "guests.0.name": "", "guests.0.role": "member",
                "guests.1.name": "", "guests.1.role": "member",
                "owners": ["0", "1"], "owners.0.name": "Ada", "owners.0.role": "member",
                "owners.1.name": "Grace", "owners.1.role": "owner",
                "admins": [],
            }),
        );
    common::form_app(form(json!({
        "members": [], "guests": [{ "name": "Alan" }], "owners": [], "admins": [],
    })))
    .get(PAGE)
    .await
    .assert_inertia()
    .equals(
        "page.schema.0.props.state",
        json!({
            "members": [], "guests": ["0"], "guests.0.name": "Alan", "guests.0.role": "member",
            "owners": [], "admins": [],
        }),
    );
}

#[laravel::test]
async fn a_new_item_starts_nested_repeaters_with_their_fixed_default_items() {
    let fields = |members: Repeater| async move {
        common::form_app(
            Form::new("settings").schema([Repeater::new("teams")
                .default_items(0_usize)
                .schema([members.schema([TextInput::new("name")])])]),
        )
        .get(PAGE)
        .await
        .assert_inertia()
        .prop("page.schema.0.props.localItems.fields")
        .map(|fields| serde_json::to_value(fields).unwrap())
    };
    let create = json!({"limit": 100, "mode": "create"});
    let existing = json!({"limit": 100, "mode": "existing"});

    assert_eq!(
        fields(Repeater::new("members").default_items(2_usize)).await,
        Some(
            json!({"teams": create, "teams.__fi__.members": {"limit": 100, "mode": "create", "defaultItems": 2}})
        ),
    );
    assert_eq!(
        fields(Repeater::new("members").default_items(0_usize)).await,
        Some(json!({"teams": create, "teams.__fi__.members": create})),
    );
    assert_eq!(
        fields(Repeater::new("members").default_items(|_: Context| async { Ok(2) })).await,
        Some(json!({"teams": existing, "teams.__fi__.members": existing})),
    );
}

#[laravel::test]
async fn add_action_label_applies_before_the_customizer_and_defaults_to_the_label_not_the_validation_attribute()
 {
    let app = common::form_app(Form::new("settings").schema(vec![
        Repeater::new("keys")
            .label("API keys")
            .validation_attribute("credentials")
            .add_action(|action: Action| action.requires_confirmation(true)),
        Repeater::new("tokens")
            .add_action_label(|_: Context| async { Ok("Add token".to_owned()) })
            .add_action(|action: Action| action.requires_confirmation(true)),
        Repeater::new("secrets")
            .add_action(|action: Action| action.label("New secret"))
            .add_action_label("Add secret"),
    ]));

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.addActionLabel",
            "Add to API keys",
        )
        .equals(
            "page.schema.0.schema.0.props.addBetweenActionLabel",
            "Insert between",
        )
        .equals("page.schema.0.schema.0.props.addActionAlignment", "center")
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.props.label",
            "Add to API keys",
        )
        .equals("page.schema.0.schema.1.props.addActionLabel", "Add token")
        .equals(
            "page.schema.0.schema.1.schema.0.schema.0.props.label",
            "Add token",
        )
        .equals(
            "page.schema.0.schema.2.schema.0.schema.0.props.label",
            "New secret",
        );
}

#[laravel::test]
async fn a_collapse_action_runs_in_the_browser_so_it_cant_open_a_modal() {
    let form = |members: Repeater| {
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "members": [{ "name": "Ada" }] })) })
            .schema([members.collapsible(true).schema([TextInput::new("name")])])
    };

    common::form_app(form(
        Repeater::new("members")
            .collapse_action(|action: Action| action.requires_confirmation(true)),
    ))
    .get(PAGE)
    .await
    .assert_server_error();
    let response = common::form_app(form(
        Repeater::new("members").collapse_action(|action: Action| action.label("Fold")),
    ))
    .get(PAGE)
    .header("X-Inertia", "true")
    .await
    .assert_ok()
    .json();
    let mut nodes = vec![&response["props"]["page"]];
    let mut labels = Vec::new();
    while let Some(node) = nodes.pop() {
        if node["props"]["action"]["repeaterOperation"] == "collapse" {
            labels.push(node["props"]["label"].clone());
        }
        nodes.extend(node["schema"].as_array().into_iter().flatten());
    }
    assert_eq!(labels, [json!("Fold")]);
}

#[laravel::test]
async fn collapsed_makes_items_collapsible_unless_collapsible_is_called() {
    let response = common::form_app(Form::new("settings").schema(vec![
        Repeater::new("a").collapsible(false).collapsed(true),
        Repeater::new("b").collapsed(true).collapsible(false),
        Repeater::new("c").collapsed(true),
        Repeater::new("d").collapsed(false),
        Repeater::new("e"),
    ]))
    .get(PAGE)
    .header("X-Inertia", "true")
    .await
    .assert_ok()
    .json();
    let settings: Vec<_> = response["props"]["page"]["schema"][0]["schema"]
        .as_array()
        .expect("the repeaters")
        .iter()
        .map(|repeater| {
            json!([
                repeater["props"]["collapsible"],
                repeater["props"]["collapsed"]
            ])
        })
        .collect();
    assert_eq!(
        settings,
        [
            json!([false, true]),
            json!([false, true]),
            json!([true, true]),
            json!([true, false]),
            json!([false, false]),
        ]
    );
}

#[laravel::test]
async fn add_and_clone_stop_at_max_items_and_submitting_checks_the_item_count() {
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("members")
            .default_items(0_usize)
            .cloneable(true)
            .min_items(1)
            .max_items(1)
            .validation_messages([("max", "Keep :max member.")])
            .schema([TextInput::new("name")])]),
    );
    let state = json!({ "members": ["a"], "members.a.name": "Ada" });

    for (method, arguments) in [("add", json!({})), ("clone", json!({ "item": "a" }))] {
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
    let response = app
        .post(METHODS)
        .json(common::submit(json!({ "members": [] })))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["errors"]["members"],
        "The members field must have at least 1 items."
    );
    let response = app
        .post(METHODS)
        .json(common::submit(json!({
            "members": ["a", "b"], "members.a.name": "Ada", "members.b.name": "Grace",
        })))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["errors"]["members"], "Keep 1 member.");
}

#[derive(Clone, Debug)]
struct MemberName(FieldBase);

filament::field_builders!(MemberName);

impl MemberName {
    fn new(cleanups: Arc<AtomicUsize>) -> Self {
        Self(FieldBase::new("memberName", "name"))
            .strip_characters(move |context: Context| {
                cleanups.fetch_add(1, Ordering::SeqCst);
                async move {
                    let separator = if context.parent_repeater_item_key() == Some("ada") {
                        "#"
                    } else {
                        "-"
                    };
                    Ok(vec![separator.to_owned()])
                }
            })
            .trim(true)
            .distinct()
            .submit_using(|_, value| async move {
                Ok(Value::from(format!(
                    "{}!",
                    value.as_str().unwrap_or_default()
                )))
            })
    }
}

impl Field for MemberName {
    fn base(&self) -> &FieldBase {
        &self.0
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.0
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(Value::from(
                value.as_str().unwrap_or_default().to_uppercase(),
            ))
        })
    }
}

#[laravel::test]
async fn parent_repeater_item_state_validates_only_the_actions_item_and_its_snapshot_skips_validation()
 {
    let cleanups = Arc::new(AtomicUsize::new(0));
    let captured = Arc::new(std::sync::Mutex::new(Vec::<Map<String, Value>>::new()));
    let action = |name: &'static str, validate: bool| {
        let captured = Arc::clone(&captured);
        Action::new(name).action(filament::schemas::Method::write(
            move |context: Context, _: Map<String, Value>| {
                let captured = Arc::clone(&captured);
                async move {
                    let item = if validate {
                        context.parent_repeater_item_state().await?
                    } else {
                        context.parent_repeater_item_state_snapshot().await?
                    };
                    captured.lock().expect("captured").push(item);
                    Ok(())
                }
            },
        ))
    };
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({ "members": {
                    "ada": { "name": "Ada", "email": "" },
                    "grace": { "name": "Grace", "email": "grace@example.com" },
                } }))
            })
            .schema([
                Component::from(
                    TextInput::new("team")
                        .required(true)
                        .trim(|_: Context| async {
                            Err(laravel::Error::msg("unrelated field cleanup ran"))
                        }),
                ),
                Repeater::new("members")
                    .extra_item_actions(vec![action("validated", true), action("snapshot", false)])
                    .schema((
                        MemberName::new(Arc::clone(&cleanups)),
                        TextInput::new("email").required(true),
                        TextInput::new("rank").integer().trim(true).distinct(),
                    ))
                    .into(),
            ]),
    );
    let state = json!({
        "team": "", "members": ["ada", "grace"],
        "members.ada.name": "# Ada #", "members.ada.email": "",
        "members.grace.name": "Grace", "members.grace.email": "grace@example.com",
        "members.ada.rank": "1.5", "members.grace.rank": "1",
    });
    let call = |item: &str, action: &str| {
        common::call(
            &format!("settings.members.{item}.@extraItemActions.{action}"),
            "action",
            json!({}),
            state.clone(),
        )
    };

    app.post(METHODS)
        .json(call("grace", "validated"))
        .await
        .assert_ok();
    let invalid = app.post(METHODS).json(call("ada", "validated")).await;
    let errors = invalid.assert_ok().json()["errors"].clone();
    assert!(errors["members.ada.email"].is_string(), "{errors}");
    assert!(errors.get("team").is_none() && errors.get("members.grace.email").is_none());
    let mut duplicate = call("grace", "validated");
    duplicate["state"]["members.grace.name"] = json!(" a-da ");
    let invalid = app.post(METHODS).json(duplicate).await;
    let errors = invalid.assert_ok().json()["errors"].clone();
    assert_eq!(errors.as_object().unwrap().len(), 1);
    assert!(errors["members.grace.name"].is_string(), "{errors}");

    let before = cleanups.load(Ordering::SeqCst);
    app.post(METHODS)
        .json(call("ada", "snapshot"))
        .await
        .assert_ok();
    assert_eq!(cleanups.load(Ordering::SeqCst), before + 1);

    let captured = captured.lock().expect("captured").clone();
    assert_eq!(captured.len(), 2);
    assert_eq!(
        Value::Object(captured[0].clone()),
        json!({ "name": "GRACE!", "email": "grace@example.com", "rank": 1 })
    );
    assert_eq!(captured[1]["name"], "ADA!");
    assert_eq!(captured[1]["rank"], "1.5");
}

#[laravel::test]
async fn table_column_alignment_shortcuts_set_the_alignment_and_the_last_alignment_wins() {
    let items = |minimum: usize| {
        move |context: Context| async move {
            let members = context.get("members");
            let count = members
                .as_array()
                .map(Vec::len)
                .or_else(|| members.as_object().map(serde_json::Map::len))
                .unwrap_or_default();
            Ok(if count > minimum {
                Alignment::Center
            } else {
                Alignment::Start
            })
        }
    };
    let columns = [
        TableColumn::new("A").align_right().width(200),
        TableColumn::new("B")
            .alignment(items(1))
            .vertically_align_end(),
        TableColumn::new("C")
            .alignment(items(5))
            .vertically_align_center()
            .vertically_align_start(),
        TableColumn::new("D")
            .align_between()
            .alignment(Alignment::End)
            .vertical_alignment(VerticalAlignment::Center),
        TableColumn::new("E")
            .align_end()
            .align_start()
            .vertically_align_center(),
    ];
    let response = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "members": [{ "a": "1" }, { "a": "2" }] })) })
            .schema([Repeater::new("members")
                .table(columns)
                .schema(["a", "b", "c", "d", "e"].map(TextInput::new))]),
    )
    .get(PAGE)
    .header("X-Inertia", "true")
    .await
    .assert_ok()
    .json();
    let table: Vec<_> = response["props"]["page"]["schema"][0]["schema"][0]["props"]["table"]
        .as_array()
        .expect("the table")
        .iter()
        .map(|column| {
            json!([
                column["alignment"],
                column["verticalAlignment"],
                column["width"]
            ])
        })
        .collect();
    assert_eq!(
        table,
        [
            json!(["right", "start", "200px"]),
            json!(["center", "end", null]),
            json!(["start", "start", null]),
            json!(["end", "center", null]),
            json!(["start", "center", null]),
        ]
    );
}
