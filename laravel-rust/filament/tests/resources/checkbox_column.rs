use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::{Action, BulkAction};
use filament::resources::filters::TextFilter;
use filament::resources::{Record, Resource};
use filament::schemas::Breakpoint;
use filament::tables::{CheckboxColumn, Panel as TablePanel, Stack, Table, TextColumn};
use filament::{Attribute, Attributes, Context, Page, Panel};
use laravel::auth::Access;
use laravel::config::database::ConnectionConfig;
use laravel::db;
use laravel::testing::prelude::*;
use laravel::validation::{InvalidInput, Rule};
use laravel::{Enum, OrAbort};
use serde::{Deserialize, Serialize};

use super::{Project, User, archive_project, common, editor, member, scoped_projects, table_app};

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ProjectAttribute {
    Active,
    Hidden,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> Attribute {
        if matches!(self, Self::Hidden) {
            return Attribute::new(Project::active).authorize_view(|context: Context| async move {
                Ok(Access::from(context.subject_type().is_some()))
            });
        }
        Attribute::new(Project::active)
            .label("Manager approval")
            .rules([Rule::accepted()])
            .authorize_view(|context: Context| async move {
                Ok(Access::from(
                    context
                        .subject::<Project>()?
                        .is_none_or(|project| project.status != "private"),
                ))
            })
            .authorize_update(|context: Context| async move {
                let project = context.subject::<Project>()?.or_abort(404)?;
                Ok(Access::from(project.budget > 0))
            })
    }
}

fn approvals(log: Arc<Mutex<Vec<(bool, bool)>>>) -> Resource<Project, User> {
    scoped_projects()
        .authorize_edit_using(|user: &User, project: &Project| {
            user.editor && project.status != "closed"
        })
        .table(move |table| {
            let log = || {
                let events = Arc::clone(&log);
                move |context: Context, state: bool| {
                    let events = Arc::clone(&events);
                    async move {
                        let project = context.subject::<Project>()?.or_abort(404)?;
                        events.lock().unwrap().push((project.active, state));
                        Ok(())
                    }
                }
            };
            table
                .columns((
                    TextColumn::new(Project::name),
                    CheckboxColumn::from_attribute(ProjectAttribute::Active)
                        .rules(|context: Context| async move {
                            let project = context.subject::<Project>()?.or_abort(404)?;
                            Ok(if project.status == "draft" {
                                vec![Rule::declined().message("Finish the project first.")]
                            } else {
                                vec![]
                            })
                        })
                        .before_state_updated(log())
                        .after_state_updated(log()),
                ))
                .record_actions([Action::new("archive").url("/archive").disabled(
                    |context: Context| async move {
                        Ok(!context.subject::<Project>()?.or_abort(404)?.active)
                    },
                )])
        })
}

#[laravel::test]
async fn edits_recheck_the_resource_and_attribute_and_refresh_actions_on_the_saved_row()
-> laravel::Result<()> {
    let events = Arc::new(Mutex::new(Vec::new()));
    let projects = approvals(Arc::clone(&events));
    let table = projects.get_table();
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([Page::new("settings").content([table])]),
    );
    let mut project = app
        .scope(async || {
            Project::create()
                .name("Oak")
                .status("open")
                .organization_id(7)
                .active(false)
                .budget(30)
                .await
        })
        .await?;
    let key = project.id.to_string();
    let edit = |user: &User, input: bool| {
        app.post(common::PAGE).acting_as(user).json(common::call(
            "projects",
            "updateTableColumnState",
            json!({"key":key, "column":"active", "input":input}),
            json!({}),
        ))
    };
    let read = || {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("projects", "getRecords", json!({}), json!({})))
    };
    read()
        .await
        .assert_ok()
        .assert_json_path("result.columns.1.label", "Manager approval")
        .assert_json_path("result.records.0.cells.1.props.disabled", false)
        .assert_json_path("result.records.0.recordActions.0.props.disabled", true);
    edit(&member(2, 9), true).await.assert_not_found();
    edit(&member(2, 7), true).await.assert_forbidden();
    app.scope(async || {
        for (status, budget) in [("closed", 30), ("open", 0)] {
            project.update().status(status).budget(budget).await?;
            read()
                .await
                .assert_ok()
                .assert_json_path("result.records.0.cells.1.props.disabled", true);
            edit(&editor(), true).await.assert_forbidden();
        }
        project.update().status("private").budget(30).await?;
        read()
            .await
            .assert_ok()
            .assert_json_path("result.records.0.cells.1.type", "checkbox-column")
            .assert_json_path("result.records.0.cells.1.hidden", true)
            .assert_json_path("result.records.0.cells.1.props", json!({}));
        edit(&editor(), true).await.assert_not_found();
        project.update().status("draft").await?;
        edit(&editor(), true)
            .await
            .assert_status(422)
            .assert_see("Finish the project first.");
        project.update().status("open").await?;
        edit(&editor(), false).await.assert_status(422);
        assert!(events.lock().unwrap().is_empty());
        let saved = edit(&editor(), true)
            .await
            .assert_ok()
            .assert_json_path("result.record.cells.1.props.state", true)
            .assert_json_path("result.record.recordActions.0.props.label", "Archive")
            .json();
        assert_ne!(
            saved["result"]["record"]["recordActions"][0]["props"]["disabled"],
            true
        );
        assert_eq!(*events.lock().unwrap(), [(false, true), (true, true)]);
        assert!(Project::find_or_fail(project.id).await?.active);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn table_layout_rechecks_edits_and_refreshes_with_only_the_authorized_projection()
-> laravel::Result<()> {
    let projects = scoped_projects().authorize_edit_using(|user: &User, _: &Project| user.editor);
    let table = projects.get_table().columns((
        Stack::new((
            TextColumn::new(Project::name),
            TextColumn::new("summary")
                .requires([Project::budget])
                .state(|_, record: Record<String>| async move {
                    Ok(record.attributes["budget"].clone())
                }),
        )),
        TablePanel::new([CheckboxColumn::new(Project::active)
            .sortable(true)
            .searchable(true)
            .searchable_is_individual(true)
            .visible(|_, record: Option<Record<String>>| async move {
                Ok(record.is_some_and(|record| record.attributes["active"] == true))
            })])
        .collapsed(|_, record: Record<String>| async move {
            assert!(!record.attributes.contains_key("budget"));
            Ok(record.attributes["name"] == "Oak")
        }),
    ));
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([Page::new("settings").content([table])]),
    );
    app.scope(super::seed).await?;
    let read = |arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("projects", "getRecords", arguments, json!({})))
    };
    read(json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.records.0.layout.1.collapsed", true)
        .assert_json_path("result.records.0.cells.1.props.state", 60)
        .assert_json_path("result.columns.2.sortable", false)
        .assert_json_path("result.records.1.cells.2.hidden", true);
    read(json!({"sort":"active"})).await.assert_status(422);
    read(json!({"columnSearches":{"active":"true"}}))
        .await
        .assert_status(422);
    let save = |user: &User, key| {
        app.post(common::PAGE).acting_as(user).json(common::call(
            "projects",
            "updateTableColumnState",
            json!({"key":key,"column":"active","input":false}),
            json!({}),
        ))
    };
    save(&editor(), "2").await.assert_not_found();
    save(&editor(), "3").await.assert_not_found();
    save(&member(2, 7), "1").await.assert_forbidden();
    save(&editor(), "1")
        .await
        .assert_ok()
        .assert_json_path("result.columns", json!(["name", "summary", "active"]))
        .assert_json_path(
            "result.record.cells.2",
            json!({"type":"checkbox-column","hidden":true,"props":{}}),
        )
        .assert_json_path(
            "result.record.layout",
            json!([{"type":"stack","children":[{"name":"name"},{"name":"summary"}]}]),
        );
    save(&editor(), "1").await.assert_not_found();
    Ok(())
}

#[laravel::test]
async fn table_layout_resolves_ordinary_cell_bounds_from_authorized_hidden_bindings()
-> laravel::Result<()> {
    let projects = scoped_projects();
    let table = projects.get_table().columns([
        TextColumn::new(Project::name)
            .visible_from(Breakpoint::Sm)
            .hidden_from(
                |context: Context, record: Option<Record<String>>| async move {
                    assert_eq!(context.table_key(), Some("projects"));
                    assert!(!context.has_columns_layout());
                    let Some(record) = record else {
                        return Ok(Some(Breakpoint::Lg));
                    };
                    assert_ne!(record.attributes["status"], "closed");
                    Ok((record.attributes["active"] == true).then_some(Breakpoint::Xl))
                },
            )
            .hidden(|_, record: Option<Record<String>>| async move {
                Ok(record.is_some_and(|record| record.attributes["status"] == "closed"))
            }),
        TextColumn::new(Project::status).hidden(true),
        TextColumn::new(Project::active)
            .toggleable(true)
            .toggled_hidden_by_default(true),
    ]);
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([Page::new("settings").content([table])]),
    );
    app.scope(super::seed).await?;
    let response = app
        .post(common::PAGE)
        .acting_as(&editor())
        .json(common::call("projects", "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .assert_json_path("result.columns.0.hiddenFrom", "lg")
        .json();
    let rows = &response["result"]["records"];
    assert_eq!(
        rows[0]["columnVisibility"],
        json!({"name":{"visibleFrom":"sm","hiddenFrom":"xl"}})
    );
    assert_eq!(
        rows[1]["columnVisibility"],
        json!({"name":{"visibleFrom":"sm"}})
    );
    assert_eq!(rows[2]["cells"][0]["hidden"], true);
    assert!(rows[2].get("columnVisibility").is_none());
    Ok(())
}

#[laravel::test]
async fn a_denied_column_stays_hidden_even_if_the_attribute_allows_every_record()
-> laravel::Result<()> {
    let hidden = || {
        CheckboxColumn::from_attribute(ProjectAttribute::Hidden)
            .before_state_updated(|_, _| async { panic!("hidden column") })
            .update_state_using(|_, _| async { panic!("hidden column") })
    };
    let custom = Table::new()
        .key("custom")
        .columns((TextColumn::new("name"), hidden()))
        .records(|_, _| async {
            Ok(vec![Record::new(
                "1".to_owned(),
                [("name", json!("Oak")), ("active", json!(true))],
            )])
        });
    let computed = Table::new()
        .key("computed")
        .query(Project::query())
        .columns((
            TextColumn::new(Project::name),
            hidden().state(true).sortable([Project::name]),
        ))
        .default_sort(Project::active);
    let app =
        table_app(Panel::new("admin").pages([Page::new("settings").content([custom, computed])]));
    app.scope(super::seed).await?;
    for table in ["custom", "computed"] {
        let call = |method, arguments| {
            app.post(common::PAGE)
                .json(common::call(table, method, arguments, json!({})))
        };
        let page = call("getRecords", json!({})).await.assert_ok().json();
        assert_eq!(page["result"]["columns"].as_array().unwrap().len(), 1);
        assert_eq!(page["result"]["columns"][0]["name"], "name");
        assert_eq!(page["result"]["records"][0]["key"], "1");
        assert_eq!(
            page["result"]["records"][0]["cells"]
                .as_array()
                .unwrap()
                .len(),
            1
        );
        call("getRecords", json!({"sort":"active"}))
            .await
            .assert_status(422);
        call(
            "updateTableColumnState",
            json!({"key":"1","column":"active","input":false}),
        )
        .await
        .assert_not_found();
    }
    Ok(())
}

#[laravel::test]
async fn checkbox_edits_respect_the_current_columns_without_applying_new_preferences()
-> laravel::Result<()> {
    static CHECKED: AtomicBool = AtomicBool::new(false);
    let projects = scoped_projects().authorize_edit_using(|_: &User, _: &Project| {
        CHECKED.store(true, Ordering::Relaxed);
        true
    });
    let table = projects
        .get_table()
        .columns((
            TextColumn::new("summary").requires([Project::name]).state(
                |_, record: Record<String>| async move { Ok(record.attributes["name"].clone()) },
            ),
            CheckboxColumn::new(Project::active).toggleable(true),
            TextColumn::new(Project::budget)
                .toggleable(true)
                .toggled_hidden_by_default(true)
                .requires(|_: Context| async {
                    Err::<[&str; 1], _>(laravel::Error::msg("hidden column input"))
                }),
        ))
        .reorderable_columns(true)
        .persist_columns_in_session(|context: Context| async move {
            Ok(context.request().header("x-temporary").is_none())
        });
    let page = Page::new("settings").content([table]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(super::seed).await?;
    let hidden = json!({"reordered":false,"columns":[{"name":"active","visible":false}]});
    let shown = json!({"reordered":true,"columns":[{"name":"active","visible":true}]});
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("projects", method, arguments, json!({})))
    };
    let session = call("getRecords", json!({"columnManager":hidden})).await;
    session
        .assert_ok()
        .assert_json_path("result.columnManager.persists", true);
    assert!(!CHECKED.load(Ordering::Relaxed));
    let edit = |preferences| {
        call(
            "updateTableColumnState",
            json!({
                "key":"1", "column":"active", "input":false,
                "columnState":shown, "columnManager":preferences,
            }),
        )
    };
    edit(&shown)
        .with_cookies_from(&session)
        .await
        .assert_not_found();
    assert!(
        app.scope(async || Project::find_or_fail(1).await)
            .await?
            .active
    );

    CHECKED.store(false, Ordering::Relaxed);
    call("getRecords", json!({"columnState":shown}))
        .header("x-temporary", "1")
        .await
        .assert_ok()
        .assert_json_path("result.columns.0.name", "active")
        .assert_json_path("result.records.0.cells.0.props.state", true);
    assert!(CHECKED.load(Ordering::Relaxed));
    edit(&hidden)
        .header("x-temporary", "1")
        .await
        .assert_ok()
        .assert_json_path("result.columns", json!(["active", "summary"]))
        .assert_json_path("result.record.cells.0.props.state", false)
        .assert_json_path("result.record.cells.1.props.state", "Oak");
    Ok(())
}

async fn save_active(context: Context, active: bool) -> laravel::Result<()> {
    let mut project = (*context.subject::<Project>()?.or_abort(404)?).clone();
    project.update().active(active).await?;
    Ok(())
}

#[laravel::test]
async fn an_alternate_connection_requires_a_custom_save_before_hooks_can_run() -> laravel::Result<()>
{
    let table = |name: &str, column| {
        Table::new()
            .key(name)
            .query(Project::query().connection("organization"))
            .columns([column])
    };
    let automatic = CheckboxColumn::new(Project::active)
        .before_state_updated(|_, _| async { panic!("unsupported write") });
    let custom = CheckboxColumn::new(Project::active).update_state_using(save_active);
    let page =
        Page::new("settings").content([table("automatic", automatic), table("custom", custom)]);
    let app = common::without_test_transaction([Panel::new("admin").pages([page])])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| {
            config.database.connections.insert(
                "organization".to_owned(),
                ConnectionConfig::new("sqlite::memory:"),
            );
        })
        .with_migrations(super::migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        super::seed().await?;
        super::seed_organization().await?;
        let save = |table| {
            app.post(common::PAGE).json(common::call(
                table,
                "updateTableColumnState",
                json!({"key":"1","column":"active","input":false}),
                json!({}),
            ))
        };
        let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
        assert_eq!(
            page.prop("page.schema.0.props.records.0.cells.0.props.disabled")
                .unwrap(),
            true
        );
        assert_eq!(
            page.prop("page.schema.1.props.records.0.cells.0.props.disabled")
                .unwrap(),
            false
        );
        save("automatic").await.assert_forbidden();
        save("custom")
            .await
            .assert_ok()
            .assert_json_path("result.record.cells.0.props.state", false);
        assert!(Project::find_or_fail(1).await?.active);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn failure_after_a_successful_write_is_not_a_validation_error() -> laravel::Result<()> {
    let column = || {
        CheckboxColumn::new(Project::active).after_state_updated(|_, _| async {
            Err(InvalidInput::new().with("active", "Already saved.").into())
        })
    };
    let page = Page::new("settings").content([
        Table::new()
            .key("automatic")
            .query(Project::query())
            .columns([column()]),
        Table::new()
            .key("custom")
            .query(Project::query())
            .columns([column().update_state_using(save_active)]),
    ]);
    let app = table_app(Panel::new("admin").pages([page]));
    app.scope(async || {
        super::seed().await?;
        for (table, active) in [("automatic", false), ("custom", true)] {
            app.post(common::PAGE)
                .json(common::call(
                    table,
                    "updateTableColumnState",
                    json!({"key":"1","column":"active","input":active}),
                    json!({}),
                ))
                .await
                .assert_status(500);
            assert_eq!(Project::find_or_fail(1).await?.active, active);
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn edits_recheck_only_the_changed_rows_selectability_without_accepting_a_bulk_selection()
-> laravel::Result<()> {
    let archive = Action::new("archive").record_handler(archive_project);
    let checks = Arc::new(Mutex::new(Vec::new()));
    let log = Arc::clone(&checks);
    let projects = scoped_projects().actions([&archive]).table(move |table| {
        let log = Arc::clone(&log);
        table
            .columns((
                CheckboxColumn::new(Project::active),
                TextColumn::new(Project::status),
            ))
            .filters([TextFilter::new(Project::status)])
            .toolbar_actions([BulkAction::new(&archive)])
            .check_if_record_is_selectable_using(move |_, record| {
                log.lock().unwrap().push(record.key);
                async move { Ok(record.attributes["active"] == true) }
            })
    });
    let page = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(super::seed).await?;
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("projects", method, arguments, json!({})))
    };
    let selected = call(
        "getRecords",
        json!({"filters":{"status":"open"}, "select":["1"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.records.0.selectable", true)
    .assert_json_path("result.records.0.selected", true)
    .json();
    checks.lock().unwrap().clear();
    let mut edit =
        json!({"filters":{"status":"open"}, "key":"1", "column":"active", "input":false});
    let mut forged = edit.clone();
    forged["selection"] = selected["result"]["recordSelection"]["token"].clone();
    assert!(forged["selection"].is_string());
    call("updateTableColumnState", forged)
        .await
        .assert_not_found();
    edit["key"] = json!("4");
    call("updateTableColumnState", edit.clone())
        .await
        .assert_not_found();
    edit["key"] = json!("1");
    let saved = call("updateTableColumnState", edit)
        .await
        .assert_ok()
        .assert_json_path("result.columns", json!(["active", "status"]))
        .assert_json_path("result.record.selectable", false)
        .assert_json_path("result.record.cells.0.props.state", false)
        .json();
    assert!(saved["result"]["record"].get("selected").is_none());
    assert!(saved["result"].get("recordSelection").is_none());
    assert_eq!(*checks.lock().unwrap(), ["1"]);
    Ok(())
}

#[laravel::test]
async fn a_typed_column_saves_only_selected_rows_and_removes_rows_that_leave_the_query()
-> laravel::Result<()> {
    let table = Table::new()
        .query(Project::query().filter(Project::active.eq(true)))
        .columns([
            CheckboxColumn::new(Project::active)
                .update_state_using(|_, _| async { panic!("replaced save") })
                .without_update_state_using()
                .validation_attribute("project status")
                .validation_messages([("boolean", "Check the :attribute.")]),
            CheckboxColumn::new(Project::id),
            CheckboxColumn::new(Project::budget).state(true),
        ]);
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(super::seed).await?;
    let save = |column, input, page| {
        app.post(common::PAGE).json(common::call(
            "table",
            "updateTableColumnState",
            json!({"key":"1", "column":column, "input":input, "page":page}),
            json!({}),
        ))
    };
    save("active", json!(false), 99).await.assert_not_found();
    for name in ["id", "budget"] {
        save(name, json!(false), 1).await.assert_forbidden();
    }
    save("active", json!("invalid"), 1)
        .await
        .assert_status(422)
        .assert_see("Check the project status.");
    let saved = save("active", json!(false), 1).await.assert_ok().json();
    assert_eq!(saved["result"], json!({"record": null}));
    save("active", json!(true), 1).await.assert_not_found();
    app.scope(async || {
        let project = Project::find_or_fail(1).await?;
        assert!(!project.active);
        assert_eq!(project.budget, 60);
        Ok(())
    })
    .await
}
