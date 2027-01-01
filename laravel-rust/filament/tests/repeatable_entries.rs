//! Read-only collections and keyed form previews.

use crate::common;

use std::collections::HashSet;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::{Action, ActionGroup};
use filament::expression::{case, state, switch};
use filament::forms::{Form, Repeater, Select, TextInput};
use filament::infolists::{ColorEntry, IconEntry, RepeatableEntry, TextEntry};
use filament::schemas::{
    Breakpoint, Component, CustomComponent, Modal, Section, TableColumn, Text,
};
use filament::{Alignment, Context, Page, Panel, Schema};
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
async fn keyed_subject_items_have_distinct_scopes_and_render_only_selected_values() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counting = Arc::clone(&calls);
    let teams = RepeatableEntry::new("teams")
        .label("   ")
        .grid([(Breakpoint::Md, 2), (Breakpoint::Xl, 4)])
        .gap(true)
        .dense(true)
        .columns(2)
        .schema(move |context: Context| {
            counting.fetch_add(1, Ordering::SeqCst);
            async move {
                let index = context.item_index().expect("position");
                assert_eq!(
                    context.item_key(),
                    Some(["private.key", "private/key"][index])
                );
                let item = context.subject::<Value>()?.expect("team");
                let parent = context.parent_subject::<Value>()?.expect("account");
                assert_eq!(
                    parent["account"]["teams"][context.item_key().expect("item key")],
                    *item
                );
                Ok(Schema::new([TextEntry::new("name").key("name").below_label(
                    |context: Context| async move {
                        let team = context.subject::<Value>()?.expect("team");
                        Ok(team["name"].as_str().expect("name").to_owned())
                    },
                )])
                .columns(3)
                .gap(false))
            }
        });
    let page = Page::new("settings").content(
        Schema::new([Section::new("Account")
            .state_path("account")
            .schema([teams.clone(), teams])])
        .inline_label(true)
        .subject(json!({"account": {"teams": {
            "private.key": {"name": "North", "private": "secret"},
            "private/key": {"name": "South"}
        }}})),
    );
    let app = common::app([Panel::new("admin").pages([page])]);
    let response = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let entries = &response["props"]["page"]["schema"][0]["schema"];
    assert_eq!(calls.load(Ordering::SeqCst), 4);
    assert_eq!(entries[0]["props"]["inlineLabel"], true);
    assert_eq!(entries[0]["props"]["label"], "Teams");
    assert_eq!(
        entries[0]["schemaLayout"],
        json!({"columns": {"md": 2, "xl": 4}})
    );
    let mut keys = HashSet::new();
    for entry in entries.as_array().expect("entries") {
        assert!(entry.get("key").is_none());
        for (index, item) in entry["schema"].as_array().expect("rows").iter().enumerate() {
            assert!(keys.insert(item["key"].as_str().expect("key")));
            assert_eq!(item["schema"][0]["props"]["inlineLabel"], true);
            assert_eq!(
                item["schemaLayout"],
                json!({"columns": {"lg": 2}, "gap": "compact"})
            );
            assert_eq!(
                item["schema"][0]["props"]["state"],
                ["North", "South"][index]
            );
            assert_eq!(
                item["schema"][0]["schema"][0]["schema"][0]["props"]["content"],
                ["North", "South"][index]
            );
        }
    }
    assert_eq!(keys.len(), 4);
    assert!(!response.to_string().contains("private"));
    assert!(!response.to_string().contains("secret"));
}

#[laravel::test]
async fn nested_previews_follow_visible_fields_by_key_without_submitting_display_data() {
    let submitted = Submitted::default();
    let fields = Repeater::new("teams").schema([Repeater::new("members").schema([
        TextInput::new("name"),
        TextInput::new("secret").hidden(true).default("private"),
    ])]);
    let preview = RepeatableEntry::new("teams").schema([RepeatableEntry::new("members").schema([
        TextEntry::new("name"),
        TextEntry::new("secret").default("Withheld"),
        TextEntry::new("extra").default("Undeclared"),
    ])]);
    let app = common::form_app(
        submitted.form().schema(
            Schema::new((
                fields,
                preview,
                RepeatableEntry::new("extra").schema([TextEntry::new("name")]),
            ))
            .from_state(true),
        ),
    );
    let state = json!({
        "teams": ["west"], "teams.west.members": ["first", "second"],
        "teams.west.members.first.name": "Ada", "teams.west.members.second.name": "Bea",
        "teams.west.members.first.secret": "forged", "teams.west.members.first.extra": "forged",
        "extra": ["forged"], "extra.forged.name": "forged"
    });
    let mut previous = Value::Null;
    for order in [["first", "second"], ["second", "first"]] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings.teams.west.members",
                "reorder",
                json!({"items": order}),
                state.clone(),
            ))
            .await
            .assert_ok()
            .json();
        let rows = &response["schema"][1]["schema"][0]["schema"][0]["schema"];
        let ada = &rows[usize::from(order[0] != "first")];
        assert_eq!(ada["schema"][0]["props"]["state"], "Ada");
        assert_eq!(
            ada["schema"][0]["expressions"]["state"],
            json!({"entryState": [
                {"state": "teams.west.members.first.name"}, {"value": null}
            ]})
        );
        assert_eq!(ada["schema"][1]["props"]["state"], "Withheld");
        assert_eq!(ada["schema"][2]["props"]["state"], "Undeclared");
        assert!(response["schema"][2].get("schema").is_none());
        assert!(!response["schema"].to_string().contains("forged"));
        if previous.is_null() {
            previous = ada["key"].clone();
            assert!(previous.is_string());
        } else {
            assert_eq!(ada["key"], previous);
        }
    }
    for (method, arguments, count) in [
        ("add", json!({}), 3),
        ("delete", json!({"item":"first"}), 1),
    ] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings.teams.west.members",
                method,
                arguments,
                state.clone(),
            ))
            .await
            .assert_ok()
            .json();
        let rows = &response["schema"][1]["schema"][0]["schema"][0]["schema"];
        assert_eq!(rows.as_array().expect("preview rows").len(), count);
    }
    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({"teams": [{"members": [{"name": "Ada"}, {"name": "Bea"}]}]}))
    );
}

#[laravel::test]
async fn empty_nested_previews_bind_only_the_template_to_the_example_rows() {
    let members = Repeater::new("members")
        .default_items(0_usize)
        .max_items_for_processing(8)
        .table([TableColumn::new("Member"), TableColumn::new("Role")])
        .schema((
            TextInput::new("name").required(state("role").is("lead")),
            Select::new("role")
                .options([("lead", "Team lead"), ("member", "Member")])
                .default("member"),
        ));
    let preview = RepeatableEntry::new("teams").schema([RepeatableEntry::new("members")
        .table([TableColumn::new("Member"), TableColumn::new("Role")])
        .schema([
            TextEntry::new("name"),
            TextEntry::new("role").state(switch(
                state("role"),
                "Team lead",
                [case("member", "Member")],
            )),
        ])]);
    let app = common::form_app(
        Form::new("settings").max_items_for_processing(25).schema((
            Repeater::new("teams")
                .default_items(0_usize)
                .schema([members]),
            Section::new("Directory").schema(Schema::new([preview]).from_state(true)),
        )),
    );
    let response = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let form = &response["props"]["page"]["schema"][0];
    assert_eq!(form["props"]["state"], json!({"teams": []}));
    let empty = &form["schema"][1]["schema"][0];
    assert!(empty.get("itemsFrom").is_none());
    assert!(empty.get("schema").is_none());

    let local = &form["props"]["localItems"];
    assert_eq!(local["limit"], 25);
    assert_eq!(
        local["fields"],
        json!({
            "teams": {"limit": 100, "mode": "create"},
            "teams.__fi__.members": {"limit": 8, "mode": "create"}
        })
    );
    assert_eq!(
        local["state"],
        json!({
            "teams.__fi__.members": ["__fi__"],
            "teams.__fi__.members.__fi__.name": "",
            "teams.__fi__.members.__fi__.role": "member"
        })
    );
    let fields = &local["schema"][0]["schema"][0]["schema"][0];
    assert_eq!(fields["props"]["table"][0]["label"], "Member");
    let inputs = &fields["schema"][0]["schema"];
    assert_eq!(
        inputs[0]["expressions"]["required"]["eq"][0]["state"],
        "teams.__fi__.members.__fi__.role"
    );
    assert_eq!(inputs[1]["props"]["optionLabels"]["member"], "Member");

    let teams = &local["schema"][1]["schema"][0];
    assert_eq!(teams["itemsFrom"], "teams");
    let members = &teams["schema"][0]["schema"][0];
    assert_eq!(members["itemsFrom"], "teams.__fi__.members");
    let entries = &members["schema"][0]["schema"];
    assert_eq!(
        entries[0]["expressions"]["state"]["entryState"][0]["state"],
        "teams.__fi__.members.__fi__.name"
    );
    assert_eq!(
        entries[1]["expressions"]["state"]["entryState"][0]["switch"]["state"],
        "teams.__fi__.members.__fi__.role"
    );
    assert_eq!(entries[1]["props"]["state"], "Member");
}

#[laravel::test]
async fn local_previews_bind_to_external_scalar_paths_without_copying_their_values() {
    let app = common::form_app(
        Form::new("settings").schema(
            Schema::new((
                TextInput::new("title")
                    .disabled(true)
                    .default("Actual title"),
                Repeater::new("teams"),
                RepeatableEntry::new("teams").schema((
                    TextEntry::new("/title"),
                    IconEntry::new("/title").boolean(true).without_false_icon(),
                    ColorEntry::new("/title").copyable(true),
                )),
            ))
            .from_state(true),
        ),
    );
    let response = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let props = &response["props"]["page"]["schema"][0]["props"];
    assert_eq!(props["state"]["title"], "Actual title");
    let local = &props["localItems"];
    assert!(!local.to_string().contains("Actual title"));
    let entries = &local["schema"][2]["schema"][0]["schema"];
    for index in [0, 1, 2] {
        assert_eq!(
            entries[index]["expressions"]["state"]["entryState"][0]["state"],
            "title"
        );
    }
    assert_eq!(entries[1]["props"]["falseIcon"], false);
    assert_eq!(entries[2]["props"]["copyable"], true);
}

#[laravel::test]
async fn unsupported_previews_keep_structural_edits_on_the_server() {
    for preview in vec![
        RepeatableEntry::new("other"),
        RepeatableEntry::new("teams").schema([TextEntry::new("/undeclared")]),
        RepeatableEntry::new("teams").state(json!([])),
        RepeatableEntry::new("teams").max_items_for_processing(2),
        RepeatableEntry::new("teams").schema([TextEntry::new("name").state(|_: Context| async {
            panic!("a preview callback must not run for a synthetic row")
        })]),
        RepeatableEntry::new("teams").schema([IconEntry::new("name").true_icon(
            |_: Context| async { panic!("an icon callback must not run for a synthetic row") },
        )]),
        RepeatableEntry::new("teams").schema([ColorEntry::new("name").copyable(
            |_: Context| async { panic!("a copy callback must not run for a synthetic row") },
        )]),
        RepeatableEntry::new("teams").schema([ColorEntry::new("name").default(json!(["#fff"]))]),
        RepeatableEntry::new("teams").schema([ColorEntry::custom(
            "name",
            CustomComponent::new("swatch", |_: Context| async {
                Err::<Value, _>(laravel::Error::msg("unexpected custom props callback"))
            }),
        )]),
    ] {
        let app = common::form_app(
            Form::new("settings").schema(
                Schema::new((
                    TextInput::new("title"),
                    Repeater::new("teams")
                        .default_items(0_usize)
                        .schema([TextInput::new("name")]),
                    preview,
                ))
                .from_state(true),
            ),
        );
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .missing("page.schema.0.props.localItems");
    }
}

#[laravel::test]
async fn an_unsupported_branch_must_not_hide_a_preview_of_another_collection() {
    let teams = Repeater::new("teams")
        .record_identity(true)
        .schema([RepeatableEntry::new("/members").schema([TextEntry::new("name")])]);
    let app = common::form_app(
        Form::new("settings").schema(
            Schema::new([
                teams,
                Repeater::new("members").schema([TextInput::new("name")]),
            ])
            .from_state(true),
        ),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .missing("page.schema.0.props.localItems");
}

#[laravel::test]
async fn explicit_collections_and_defaults_replace_the_preview_source_and_reach_label_and_header_callbacks()
 {
    let calls = Arc::new(AtomicUsize::new(0));
    let counting = Arc::clone(&calls);
    let table = RepeatableEntry::new("teams")
        .state(|_: Context| async { Ok(json!([])) })
        .default(json!([{"name": "Fixed"}]))
        .default(|_: Context| async { Ok(json!([{"name": "Fallback"}, {"name": "Next"}])) })
        .label(|context: Context| async move {
            let count = context.entry_state().as_array().map_or(0, Vec::len);
            Ok(format!("Teams ({count})"))
        })
        .inline_label(false)
        .hidden_label(true)
        .table([TableColumn::new(move |context: Context| {
            counting.fetch_add(1, Ordering::SeqCst);
            let first = context.entry_state()[0]["name"].clone();
            async move {
                Ok(format!(
                    "Team, from {}",
                    first.as_str().unwrap_or("nothing")
                ))
            }
        })
        .wrap_header(true)
        .hidden_header_label(true)
        .width("8rem")
        .alignment(Alignment::End)])
        .schema([TextEntry::new("name")]);
    let fixed = RepeatableEntry::new("teams")
        .key("fixed")
        .state(json!([{"name": "Fixed"}]))
        .default(|_: Context| async { Err::<Value, _>(laravel::Error::msg("unused default")) })
        .slot("belowLabel", [Text::new("Directory")])
        .schema([TextEntry::new("name")]);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"teams": [{"name": "Editable"}]})) })
            .schema(
                Schema::new((
                    Repeater::new("teams").schema([TextInput::new("name")]),
                    table,
                    fixed,
                ))
                .from_state(true)
                .inline_label(true),
            ),
    );
    app.get(PAGE).await.assert_ok().assert_inertia()
        .equals("page.schema.0.schema.1.props", json!({
            "label": "Teams (2)", "inlineLabel": false, "hiddenLabel": true, "placeholder": null,
            "contained": true, "table": [{"label":"Team, from Fallback", "wrapHeader":true, "hiddenHeaderLabel":true, "alignment":"end", "verticalAlignment":"start", "width":"8rem"}]
        }))
        .equals("page.schema.0.schema.1.schema.0.schema.0.props.state", "Fallback")
        .missing("page.schema.0.schema.1.schema.0.schema.0.expressions")
        .equals("page.schema.0.schema.2.schema.0.props.slot", "belowLabel")
        .equals("page.schema.0.schema.2.schema.1.schema.0.props.state", "Fixed")
        .missing("page.schema.0.schema.2.schema.2");
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn hidden_entries_and_startup_checks_do_not_load_collections_or_resolve_rows() {
    let entry = RepeatableEntry::new("teams")
        .state(|_: Context| async { Err::<Value, _>(laravel::Error::msg("hidden source")) })
        .schema(|_: Context| async { Err::<Schema, _>(laravel::Error::msg("hidden schema")) });
    let app = common::form_app(
        Form::new("settings").schema((
            entry.clone().hidden(true),
            Section::new("Hidden")
                .hidden(|_: Context| async { Ok(true) })
                .schema([entry]),
        )),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.hidden", true)
        .equals("page.schema.0.schema.1.hidden", true);
}

#[laravel::test]
async fn limits_apply_before_item_resolution_independently_of_other_entries_and_fields() {
    let teams = RepeatableEntry::new("teams").state(vec![json!({}); 101]);
    let calls = Arc::new(AtomicUsize::new(0));
    let counting = Arc::clone(&calls);
    let app = common::form_app(Form::new("settings").schema([teams.clone().schema(
        move |_: Context| {
            counting.fetch_add(1, Ordering::SeqCst);
            async { Ok(Schema::default()) }
        },
    )]));
    app.get(PAGE).await.assert_server_error();
    assert_eq!(calls.load(Ordering::SeqCst), 0);

    let app = common::form_app(
        Form::new("settings").max_items_for_processing(1).schema((
            Repeater::new("teams").max_items_for_processing(1),
            teams.max_items_for_processing(|_: Context| async { Ok(101) }),
            RepeatableEntry::new("teams")
                .max_items_for_processing(1)
                .state([json!({})]),
        )),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.schema.100.type", "repeatable-item");
}

#[laravel::test]
async fn json_sources_reject_scalars_and_scalar_items() {
    for entry in [
        RepeatableEntry::new("items").state(json!(false)),
        RepeatableEntry::new("items").state(json!(["name"])),
        RepeatableEntry::new("items").default(json!({"row":null})),
        RepeatableEntry::new("items").state(vec![json!(42)]),
    ] {
        let app = common::form_app(Form::new("settings").schema([entry]));
        app.get(PAGE).await.assert_server_error();
    }
}

#[laravel::test]
async fn an_empty_display_table_in_a_dynamic_section_checks_its_schema_after_defaults() {
    let section = Section::new("Team").schema(|context: Context| async move {
        let mut entries = vec![TextEntry::new("name")];
        if context.get_string("mode").as_deref() == Some("full") {
            entries.push(TextEntry::new("role"));
        }
        Ok(Schema::new([RepeatableEntry::new("members")
            .schema(Schema::new(entries))
            .table([
                TableColumn::new("Member"),
                TableColumn::new("Role"),
            ])]))
    });
    let app = common::form_app(
        Form::new("settings").schema((TextInput::new("mode").default("full").live(true), section)),
    );
    app.get(PAGE).await.assert_ok().assert_inertia().equals(
        "page.schema.0.schema.1.schema.0.props.table.1.label",
        "Role",
    );
    app.post(METHODS)
        .json(common::update("mode", &json!({"mode":"compact"})))
        .await
        .assert_server_error();
}

#[laravel::test]
async fn fixed_and_dynamic_display_rows_reject_interactive_components_and_mismatched_tables() {
    for (child, error) in [
        (
            Component::from(Section::new("Details").after_header([TextInput::new("name")])),
            "fields or forms",
        ),
        (Form::new("nested").into(), "fields or forms"),
        (Action::new("visit").url("/admin").into(), "actions"),
        (ActionGroup::new("tools").into(), "actions"),
        (
            Section::new("Details")
                .key("details")
                .surface("details", Modal::new())
                .into(),
            "surfaces",
        ),
        (
            RepeatableEntry::new("members")
                .table([TableColumn::new("Member")])
                .into(),
            "one column",
        ),
    ] {
        let page =
            Page::new("settings").content([RepeatableEntry::new("teams").schema([child.clone()])]);
        let problem = common::configure([Panel::new("admin").pages([page])])
            .create()
            .boot()
            .await
            .expect_err("invalid display schema");
        assert!(problem.to_string().contains(error), "{problem}");
        let app = common::form_app(
            Form::new("settings").schema([RepeatableEntry::new("teams")
                .state([json!({})])
                .schema(move |_: Context| {
                    let child = child.clone();
                    async move { Ok(vec![child]) }
                })]),
        );
        app.get(PAGE).await.assert_server_error();
    }
}
