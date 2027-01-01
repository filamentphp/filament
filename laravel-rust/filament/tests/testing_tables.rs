//! Table tests through the page test client.

use crate::common;

use std::collections::BTreeMap;
use std::num::NonZeroU64;
use std::sync::{Arc, Mutex};

use filament::actions::{Action, ActionGroup, ActionGroupItem};
use filament::expression::state;
use filament::forms::{Checkbox, Form, TextInput};
use filament::resources::Record;
use filament::resources::filters::{Filter, Indicator};
use filament::schemas::{Method, Modal};
use filament::tables::{Column, HeaderActions, Table, TextColumn, Toolbar, ToolbarActions};
use filament::testing::{TestAction, page};
use filament::{Context, Page, Panel};
use laravel::pagination::Paginator;
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::Value;

use crate::common::PAGE;

#[laravel::test]
async fn header_and_toolbar_actions_refresh_the_filtered_table_without_a_row() {
    let projects = Arc::new(Mutex::new(Vec::new()));
    let creating = Arc::clone(&projects);
    let listed = Arc::clone(&projects);
    let create = Action::new("create")
        .schema([TextInput::new("name").required(true)])
        .access_table_filters(|_: Context| async { Ok(true) })
        .action(Method::write(move |context, data: Value| {
            let projects = Arc::clone(&creating);
            async move {
                assert!(context.subject::<Record<String>>()?.is_none());
                assert_eq!(context.table_filters().unwrap()["active"], true);
                projects.lock().unwrap().push(Record::new(
                    "p7".to_owned(),
                    [("name", data["name"].clone())],
                ));
                Ok(())
            }
        }));
    let clearing = Arc::clone(&projects);
    let clear = Action::new("clear")
        .access_table_filters(true)
        .access_table_filters(false)
        .action(Method::write(move |context, _: IgnoredAny| {
            let projects = Arc::clone(&clearing);
            async move {
                assert!(context.table_filters().is_none());
                projects.lock().unwrap().clear();
                Ok(())
            }
        }));
    let tasks = Table::new()
        .key("tasks")
        .columns([TextColumn::new("name")])
        .records(|_, _| async { Ok(Vec::new()) })
        .header_actions([Action::new("assign")])
        .header((HeaderActions::new(), ToolbarActions::new()));
    let table = Table::new()
        .key("projects")
        .columns([TextColumn::new("name")])
        .filters([Filter::new("active")])
        .records(move |_, options| {
            let projects = Arc::clone(&projects);
            async move {
                if options.filters.get("active") == Some(&Value::Bool(true)) {
                    Ok(projects.lock().unwrap().clone())
                } else {
                    Ok(Vec::new())
                }
            }
        })
        .header_actions([Action::new("removed")])
        .without_header_actions()
        .push_header_actions([Action::new("unplacedHeader")])
        .toolbar_actions([Action::new("unplaced")])
        .header((
            tasks,
            Toolbar::new([ActionGroup::new("tools").actions([create])]),
        ))
        .footer(move |_: Context| {
            let actions = if listed.lock().unwrap().is_empty() {
                vec![]
            } else {
                vec![Toolbar::new([clear.clone()])]
            };
            async move { Ok(actions) }
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    page(&app, PAGE)
        .await
        .table("projects.header.tasks")
        .assert_action_exists(TestAction::new("assign").on_table())
        .table("projects")
        .filter_table("active", true)
        .await
        .assert_action_does_not_exist(TestAction::new("removed").on_table())
        .assert_action_does_not_exist(TestAction::new("unplacedHeader").on_table())
        .assert_action_does_not_exist(TestAction::new("unplaced").on_table())
        .assert_action_does_not_exist(TestAction::new("assign").on_table())
        .assert_action_does_not_exist(TestAction::new("clear").on_table())
        .call_action_with_data(TestAction::new("create").on_table(), json!({"name": "Oak"}))
        .await
        .assert_action_outcome("success")
        .assert_table_column_state_set("name", "Oak", "p7")
        .call_action(
            TestAction::new("clear")
                .on_table()
                .arguments(json!({"tableFilters": {"active": false}})),
        )
        .await
        .assert_action_outcome("success")
        .assert_count_table_records(0);
}

#[laravel::test]
async fn record_actions_target_the_rendered_key_throughout_a_dialog_and_refresh_the_table() {
    let projects = Arc::new(Mutex::new(BTreeMap::from([
        ("p.7".to_owned(), json!("Oak")),
        ("p2".to_owned(), json!("Ash")),
    ])));
    let start = Action::new("start").action(Method::write(|context, _: IgnoredAny| async move {
        context.replace_action("edit", json!({"source":"start"}))
    }));
    let editing = projects.clone();
    let edit = Action::new("edit")
        .schema([TextInput::new("name").required(true)])
        .fill_form(|context: Context| async move {
            Ok(context
                .subject::<Record<String>>()?
                .unwrap()
                .attributes
                .clone())
        })
        .action(Method::write(move |context, data: Value| {
            let projects = editing.clone();
            async move {
                let record = context.subject::<Record<String>>()?.unwrap();
                projects
                    .lock()
                    .unwrap()
                    .insert(record.key.clone(), data["name"].clone());
                Ok(())
            }
        }));
    let archiving = projects.clone();
    let archive = Action::new("archive")
        .requires_confirmation(true)
        .modal(|modal: Modal| modal.close_after_submit(false))
        .hidden(|context: Context| async move {
            Ok(context.subject::<Record<String>>()?.unwrap().key == "p2")
        })
        .action(Method::write(move |context, _: IgnoredAny| {
            let projects = archiving.clone();
            async move {
                let record = context.subject::<Record<String>>()?.unwrap();
                projects.lock().unwrap().remove(&record.key);
                Ok(())
            }
        }));
    let table = Table::new()
        .key("projects")
        .columns([TextColumn::new("name")])
        .records(move |_, _| {
            let projects = projects.clone();
            async move {
                Ok(projects
                    .lock()
                    .unwrap()
                    .iter()
                    .map(|(key, name)| Record::new(key.clone(), [("name", name.clone())]))
                    .collect::<Vec<_>>())
            }
        })
        .record_actions([
            ActionGroupItem::from(start),
            edit.into(),
            ActionGroup::new("more").actions([archive]).into(),
        ]);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let edit = TestAction::new("edit").table("p.7");
    page(&app, PAGE)
        .await
        .assert_action_hidden(TestAction::new("archive").table("p2"))
        .call_action(TestAction::new("start").table("p.7"))
        .await
        .assert_action_mounted(edit.arguments(json!({"source":"start"})))
        .assert_action_not_mounted(TestAction::new("edit").table("p2"))
        .assert_action_not_mounted("edit")
        .assert_schema_state_set(json!({"name":"Oak"}))
        .fill_form(json!({"name":"Pine"}))
        .await
        .call_mounted_action()
        .await
        .assert_action_outcome("success")
        .assert_table_column_state_set("name", "Pine", "p.7")
        .call_action(
            TestAction::new("archive")
                .table("p.7")
                .arguments(json!({"key":"p2"})),
        )
        .await
        .assert_no_action_mounted()
        .assert_can_not_see_table_records(["p.7"])
        .assert_can_see_table_records(["p2"]);
}

fn projects() -> Application {
    let open = Table::new()
        .key("open")
        .columns((
            TextColumn::new("name").format_state_using(|_, value| async move {
                Ok(json!(value.as_str().unwrap().to_uppercase()))
            }),
            TextColumn::new("tags")
                .state(json!(["One", "Skip", "Two"]))
                .format_state_using(|_, value| async move {
                    Ok(if value == "Skip" { json!("") } else { value })
                }),
            Column::custom("status", "status-column")
                .state("open")
                .props(|_, _| async { Ok(json!({"items":[{"state":"closed"}]})) }),
        ))
        .records(|_, _| async {
            Ok([("01", "Launch"), ("0", "Launch"), ("10", "Review")]
                .map(|(key, name)| Record::new(key.to_owned(), [("name", name.into())]))
                .to_vec())
        });
    let closed = Table::new()
        .key("closed")
        .columns([TextColumn::new("name")])
        .records(|_, _| async { Ok(Vec::new()) });
    common::app([Panel::new("admin").pages([Page::new("settings").content([open, closed])])])
}

#[laravel::test]
async fn tables_match_exact_keys_relative_order_and_formatted_cell_values() {
    let app = projects();
    let review = NonZeroU64::new(10).unwrap();
    page(&app, PAGE)
        .await
        .table("closed")
        .assert_count_table_records(0)
        .assert_can_not_see_table_records([review])
        .table("open")
        .assert_table_column_exists_using("name", |props| props["label"] == "Name")
        .assert_table_column_visible("tags")
        .assert_table_column_does_not_exist("budget")
        .assert_table_column_state_set("name", "REVIEW", review)
        .assert_table_column_state_not_set("name", "Review", review)
        .assert_table_column_state_set("tags", ["One", "Two"], "01")
        .assert_table_column_state_set("status", "open", review)
        .assert_can_see_table_records([review])
        .assert_can_see_table_records(["10", "01", "0"])
        .assert_can_see_table_records_in_order(["01", "10"])
        .assert_can_not_see_table_records([1]);
}

#[laravel::test]
#[should_panic(expected = "select a table with table(key)")]
async fn several_visible_tables_need_a_component_key() {
    page(&projects(), PAGE).await.assert_count_table_records(0);
}

#[laravel::test]
#[should_panic(expected = "record [1] not found")]
async fn a_missing_record_cannot_pass_a_negative_state_assertion() {
    page(&projects(), PAGE)
        .await
        .table("open")
        .assert_table_column_state_not_set("name", "Review", 1);
}

#[laravel::test]
#[should_panic(expected = "record [0] is out of order")]
async fn ordered_assertions_reject_a_reversed_pair() {
    page(&projects(), PAGE)
        .await
        .table("open")
        .assert_can_see_table_records_in_order([10, 0]);
}

#[laravel::test]
#[should_panic(expected = "unexpected record [01]")]
async fn a_visible_record_cannot_pass_a_negative_record_assertion() {
    page(&projects(), PAGE)
        .await
        .table("open")
        .assert_can_not_see_table_records(["01"]);
}

fn filtered_projects() -> Application {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([
            Filter::new("active").default(true),
            Filter::new("private").form_component(|name, _| Checkbox::new(name).hidden(true)),
            Filter::new("archived")
                .form_component(|name, _| Checkbox::new(name).hidden(state("active").is(true))),
            Filter::new("required")
                .default(true)
                .indicator(Indicator::new("Required").removable(false)),
            Filter::new("cost").form([
                TextInput::new("from").integer(),
                TextInput::new("until").integer(),
            ]),
        ])
        .records(|context, options| async move {
            let mut rows = Vec::new();
            if options
                .filters
                .get("cost")
                .is_none_or(|cost| cost["from"].is_null())
            {
                let name = context
                    .get_string("title")
                    .unwrap_or_else(|| "Launch".to_owned());
                rows.push(Record::new("1".to_owned(), [("name", name.into())]));
            }
            if !options.filters.contains_key("active") {
                rows.push(Record::new("2".to_owned(), [("name", "Review".into())]));
            }
            Ok(rows)
        });
    common::form_app(Form::new("settings").schema((TextInput::new("title"), table)))
}

#[laravel::test]
async fn removing_filters_and_restoring_defaults_keep_the_form_draft() {
    let app = filtered_projects();
    let projects = page(&app, PAGE)
        .await
        .fill_form(json!({"title":"Draft"}))
        .await
        .assert_table_filter_exists_using("active", |props| props["label"] == "Active")
        .assert_table_filter_exists("private")
        .assert_table_filter_hidden("private")
        .assert_table_filter_hidden("archived")
        .assert_count_table_records(1)
        .filter_table("cost", json!({"from":10,"until":20}))
        .await
        .assert_count_table_records(0)
        .remove_table_filter("active")
        .await
        .assert_table_filter_visible("archived")
        .assert_can_see_table_records([2])
        .remove_table_filter_field("cost", "from")
        .await
        .assert_count_table_records(2)
        .assert_table_column_state_set("name", "Draft", 1);
    projects
        .response
        .assert_json_path("result.appliedFilters.cost", json!({"until":20}));
    let projects = projects
        .filter_table("active", true)
        .await
        .assert_count_table_records(1)
        .remove_table_filters()
        .await
        .assert_count_table_records(2);
    projects
        .response
        .assert_json_path("result.appliedFilters", json!({"required":true}));
    projects
        .assert_schema_state_set(json!({"title":"Draft"}))
        .submit_form()
        .await
        .assert_count_table_records(2)
        .reset_table_filters()
        .await
        .assert_count_table_records(1);
}

#[laravel::test]
async fn only_applying_a_filter_drops_server_hidden_defaults_and_keeps_filter_forms() {
    let table = Table::new()
        .columns([TextColumn::new("name").sortable(true)])
        .filters([
            Filter::new("private")
                .default(true)
                .form_component(|name, _| Checkbox::new(name).hidden(true)),
            Filter::new("cost").form([TextInput::new("from").integer().default("30")]),
            Filter::new("active"),
        ])
        .paginated([1])
        .records(|_, options| async move {
            let record = Record::new(options.page.to_string(), [("name", "Launch".into())]);
            Ok(Paginator::new(
                vec![record],
                2,
                options.per_page,
                options.page,
            ))
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let defaults = json!({"private":true,"cost":{"from":30}});
    let projects = page(&app, PAGE)
        .await
        .assert_table_filter_hidden("private")
        .next_table_page()
        .await
        .assert_can_see_table_records([2]);
    projects
        .response
        .assert_json_path("result.appliedFilters", &defaults);
    let projects = projects.sort_table("name").await;
    projects
        .response
        .assert_json_path("result.appliedFilters", &defaults);
    projects
        .filter_table("active", true)
        .await
        .response
        .assert_json_path(
            "result.appliedFilters",
            json!({"active":true,"cost":{"from":30}}),
        );
}

#[laravel::test]
#[should_panic(expected = "table filter [private] is hidden")]
async fn hidden_table_filters_cannot_be_applied() {
    page(&filtered_projects(), PAGE)
        .await
        .filter_table("private", true)
        .await;
}

#[laravel::test]
#[should_panic(expected = "table filter [required] cannot be removed")]
async fn a_locked_indicator_prevents_removing_its_filter() {
    page(&filtered_projects(), PAGE)
        .await
        .remove_table_filter("required")
        .await;
}

#[laravel::test]
#[should_panic(expected = "the last request failed with HTTP 422")]
async fn a_failed_table_request_exposes_the_response_but_not_stale_records() {
    let app = filtered_projects();
    let projects = page(&app, PAGE)
        .await
        .filter_table("cost", json!({"from":"bad"}))
        .await;
    projects
        .response
        .assert_status(422)
        .assert_invalid(&["arguments.filters.cost.from"]);
    projects.assert_count_table_records(1);
}
