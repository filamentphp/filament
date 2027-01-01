//! Application-supplied tables work without model or database integration.

use crate::common;

use std::collections::BTreeMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use filament::actions::{Action, ActionGroup};
use filament::expression::{state, when};
use filament::forms::{Checkbox, Form, Hidden, Repeater, TextInput};
use filament::query_builder::{
    Constraint, EqualsOperator, Operator, OperatorContext, TextConstraint,
};
use filament::resources::Record;
use filament::resources::filters::{Filter, Indicator, QueryBuilder, SelectFilter, TextFilter};
use filament::schemas::{Breakpoint, EmptyState, HeadingLevel, Method, Modal, Section, Span, Text};
use filament::tables::{
    CheckboxColumn, ColorColumn, Column, ColumnGroup, ColumnManager, Direction, FilterIndicators,
    Filters, FiltersLayout, Grid, Grouping, HeaderActionsPosition, IconColumn, IntoColumns, Layout,
    RecordActionsPosition, Search, SelectionIndicator, Sorting, Split, Stack, Table, TextColumn,
    Toolbar,
};
use filament::testing::page;
use filament::{
    Alignment, Attribute, Attributes, Color, Context, HasLabel, HtmlString, Page, Panel, Schema,
    Subject, VerticalAlignment,
};
use laravel::Enum;
use laravel::auth::Access;
use laravel::pagination::Paginator;
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize, de::IgnoredAny};
use serde_json::Value;

#[test]
#[should_panic(expected = "a table needs unique columns")]
fn table_layout_rejects_duplicate_names_across_nested_groups() {
    let _ = Table::new().columns((
        TextColumn::new("name"),
        Split::new([Stack::new([TextColumn::new("name")]).hidden(true)]),
    ));
}

#[test]
#[should_panic(expected = "an editable column cannot open a URL; its control keeps its own click")]
fn an_editable_column_converted_to_a_column_rejects_a_url() {
    let _ = Column::<Context>::from(CheckboxColumn::new("approved")).url("/reports");
}

#[test]
#[should_panic(
    expected = "an editable column cannot run an action; its control keeps its own click"
)]
fn an_editable_column_converted_to_a_column_rejects_an_action() {
    let _ = Column::<Context>::from(CheckboxColumn::new("approved")).action(Action::new("review"));
}

#[test]
#[should_panic(expected = "an editable column cannot open a URL; its control keeps its own click")]
fn an_editable_column_converted_to_a_column_rejects_a_new_tab() {
    let _ = Column::<Context>::from(CheckboxColumn::new("approved")).open_url_in_new_tab(true);
}

#[test]
#[should_panic(expected = "an editable column cannot disable its click")]
fn an_editable_column_converted_to_a_column_rejects_a_disabled_click() {
    let _ = Column::<Context>::from(CheckboxColumn::new("approved")).disabled_click(true);
}

#[laravel::test]
async fn a_cell_action_named_like_a_record_action_is_reported_at_startup() {
    let table = Table::new()
        .columns([TextColumn::new("status").action(Action::new("edit"))])
        .records(|_, _| async {
            Ok(vec![Record::new(
                "o1".to_owned(),
                [("status", "Open".into())],
            )])
        })
        .record_actions([Action::new("edit")]);
    let error =
        common::configure([Panel::new("admin").pages([Page::new("overview").content([table])])])
            .create()
            .boot()
            .await
            .expect_err("booting fails")
            .to_string();

    assert!(
        error.contains(
            r#"more than one component has the key "table.recordActions-*.edit", so give one of them another key()"#
        ),
        "{error}"
    );
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the nested cells and the controls they hide share one table"
)]
async fn table_layout_resolves_nested_custom_cells_without_exposing_row_only_controls() {
    let table = Table::new()
        .columns((
            TextColumn::new("name").sortable(true),
            Split::new([TextColumn::new("replaced")])
                .components([Grid::default()
                    .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 4)])
                    .without_columns(Breakpoint::Lg)
                    .schema((
                        Stack::new([Column::custom("summary", "summary-column")
                            .sortable(true)
                            .searchable(true)
                            .searchable_is_individual(true)
                            .grow(false)
                            .without_grow()
                            .column_span_full()
                            .column_span([(Breakpoint::Md, Span::Count(2))])
                            .visible_from(Breakpoint::Sm)
                            .without_visible_from()
                            .hidden_from(Breakpoint::Xl)
                            .without_hidden_from()
                            .format_state_using(|_, state| async move {
                                assert_eq!(state, "shown");
                                Ok(state)
                            })])
                        .space(1)
                        .without_space()
                        .space(|_: Context| async { Ok("my-gap") })
                        .align_between()
                        .without_alignment()
                        .alignment(|context: Context, record: Record<String>| async move {
                            assert_eq!(record.key, "a");
                            let position = context.row_loop().unwrap();
                            assert!(position.is_last() && position.is_even());
                            assert_eq!(position.depth(), 2);
                            assert!(position.parent.as_ref().unwrap().is_first());
                            Ok(Alignment::Center)
                        })
                        .collapsed(false)
                        .collapsible(false),
                        TextColumn::new("secret").visible(false),
                    ))])
                .from(Breakpoint::Xl)
                .without_from()
                .from(|_: Context| async { Ok(Breakpoint::Md) })
                .extra_attributes([("title", "replaced")])
                .extra_attributes([("class", "first")])
                .merge_extra_attributes(|_, record: Record<String>| async move {
                    Ok(BTreeMap::from([("class".to_owned(), json!(record.key))]))
                })
                .visible(|_, record: Option<Record<String>>| async move {
                    Ok(record.is_some_and(|record| record.key == "a"))
                })
                .collapsible(true),
        ))
        .stacked_on_mobile(|_: Context| async { panic!("explicit layout") })
        .column_manager(|_: Context| async { panic!("explicit layout") })
        .records(|_, options| async move {
            assert_eq!(options.search_columns, Vec::<&str>::new());
            Ok(vec![
                Record::new("a".to_owned(), [("summary", json!("shown"))]),
                Record::new("b".to_owned(), [("summary", json!("hidden"))]),
            ])
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let read = |arguments| {
        app.post(common::PAGE)
            .json(common::call("table", "getRecords", arguments, json!({})))
    };
    let response = read(json!({"columnManager":"ignored"}))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["result"]["columns"],
        json!([
            {"name":"name","label":"Name","sortable":true},
            {"name":"summary","label":"Summary","sortable":false}
        ])
    );
    let rows = &response["result"]["records"];
    assert_eq!(
        rows[0]["layout"][1],
        json!({
            "type":"split", "from":"md", "extraAttributes":{"class":"first a"}, "collapsed":true,
            "children":[{"type":"grid", "columns":{"md":2,"xl":4}, "children":[
                {"type":"stack", "space":"my-gap", "alignment":"center", "children":[
                    {"name":"summary", "columnSpan":{"default":"full","md":2}}
                ]}
            ]}]
        })
    );
    assert_eq!(rows[0]["cells"][1]["props"]["state"], "shown");
    assert_eq!(rows[1]["layout"], json!([{"name":"name"}]));
    assert_eq!(
        rows[1]["cells"][1],
        json!({"type":"summary-column","hidden":true,"props":{}})
    );
    read(json!({"sort":"summary"})).await.assert_status(422);
    read(json!({"columnSearches":{"summary":"Oak"}}))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn replacing_a_table_layout_restores_plain_column_visibility_and_preferences() {
    let table = Table::new()
        .columns([Stack::new([TextColumn::new("old")])])
        .columns([
            TextColumn::new("name")
                .visible_from(Breakpoint::Sm)
                .toggleable(true),
            TextColumn::new("owner")
                .visible(|_, record: Option<Record<String>>| async move { Ok(record.is_some()) }),
        ])
        .stacked_on_mobile(true)
        .stacked_on_mobile(false)
        .records(|_, _| async { Ok(vec![Record::new("1".to_owned(), [("name", json!("Oak"))])]) });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
    let table = page.prop("page.schema.0.props").unwrap();
    assert!(table.get("stackedOnMobile").is_none());
    assert!(table.get("hasColumnsLayout").is_none());
    assert!(table["records"][0].get("layout").is_none());
    assert!(table["records"][0].get("columnVisibility").is_none());
    assert_eq!(
        table["columns"],
        json!([{"name":"name","label":"Name","sortable":false,"visibleFrom":"sm"}])
    );
    assert_eq!(table["columnManager"]["columns"][0]["toggleable"], true);
}

#[laravel::test]
async fn table_layout_hides_controls_but_keeps_authorized_bindings_and_the_server_order() {
    let columns: Vec<Layout<Column>> = [Split::new([
        TextColumn::new("name").searchable("rank"),
        TextColumn::new("rank")
            .sortable(true)
            .searchable(true)
            .hidden(true),
    ])
    .from(|context: Context, record: Record<String>| async move {
        assert_eq!(context.table_key(), Some("scores"));
        assert!(context.has_columns_layout());
        Ok((record.attributes["rank"] == 1).then_some(Breakpoint::Lg))
    })]
    .into_columns();
    let table = Table::new()
        .key("scores")
        .columns(columns)
        .default_sort("rank")
        .records(|_, options| async move {
            assert_eq!(options.sort.as_deref(), Some("rank"));
            assert_eq!(options.search_columns, ["rank"]);
            Ok([1, 2]
                .map(|rank| {
                    Record::new(
                        rank.to_string(),
                        [("name", json!("Ada")), ("rank", json!(rank))],
                    )
                })
                .to_vec())
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let read = |arguments| {
        app.post(common::PAGE)
            .json(common::call("scores", "getRecords", arguments, json!({})))
    };
    let response = read(json!({"search":"one"})).await.assert_ok().json();
    let rows = &response["result"]["records"];
    assert_eq!(rows[0]["layout"][0]["from"], "lg");
    assert_eq!(
        rows[1]["layout"],
        json!([{"type":"split","children":[{"name":"name"}]}])
    );
    read(json!({"sort":"rank"})).await.assert_status(422);
}

#[laravel::test]
async fn checkbox_columns_require_custom_saves_and_honor_ancestor_and_column_access() {
    let table = || {
        Table::new()
            .columns([
                CheckboxColumn::new("approved")
                    .disabled(true)
                    .disabled(false)
                    .authorize(false)
                    .without_authorize()
                    .tooltip(|context: Context| async move {
                        Ok(format!("Approved: {}", context.column_state()))
                    })
                    .extra_attributes([("class", "one")])
                    .merge_extra_attributes([("class", "two")])
                    .extra_input_attributes([("title", "replaced")])
                    .merge_extra_input_attributes([("title", "final")])
                    .before_state_updated(|_, _| async { panic!("replaced before hook") })
                    .without_before_state_updated()
                    .update_state_using(|_, _| async {
                        Err(InvalidInput::new()
                            .with("approved", "Missing receipt.")
                            .into())
                    })
                    .after_state_updated(|_, _| async { panic!("rejected write") }),
                CheckboxColumn::new("active"),
                CheckboxColumn::new("locked")
                    .state(true)
                    .authorize(|_: Context| async { Ok(Access::deny_as_not_found()) })
                    .update_state_using(|_, _| async { panic!("unauthorized write") }),
            ])
            .records(|_, _| async {
                Ok(vec![Record::new(
                    "a".to_owned(),
                    [("approved", json!(0)), ("active", json!(true))],
                )])
            })
    };
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
        table(),
        Section::new("Locked")
            .key("locked")
            .disabled(true)
            .schema([table()]),
    ))])]);
    let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
    let cells = page.prop("page.schema.0.props.records.0.cells").unwrap();
    assert_eq!(
        cells[0]["props"],
        json!({"state":false,"disabled":false,"tooltip":"Approved: false","extraAttributes":{"class":"one two"},"extraInputAttributes":{"title":"final"}})
    );
    assert_eq!(cells[1]["props"]["disabled"], true);
    assert_eq!(cells[2]["props"]["disabled"], true);
    assert_eq!(
        page.prop("page.schema.1.schema.0.props.records.0.cells.0.props.disabled")
            .unwrap(),
        true
    );
    let save = |table, column| {
        app.post(common::PAGE).json(common::call(
            table,
            "updateTableColumnState",
            json!({"key":"a", "column":column,"input":true}),
            json!({}),
        ))
    };
    save("locked.table", "approved").await.assert_forbidden();
    save("table", "active").await.assert_forbidden();
    save("table", "locked").await.assert_not_found();
    save("table", "approved")
        .await
        .assert_status(422)
        .assert_see("Missing receipt.");
}

#[laravel::test]
async fn checkbox_column_access_uses_the_current_formatted_boolean_not_the_submitted_value() {
    let presentations = Arc::new(AtomicUsize::new(0));
    let tooltip = Arc::clone(&presentations);
    let attributes = Arc::clone(&presentations);
    let table = Table::new()
        .columns([CheckboxColumn::new("approved")
            .state("pending")
            .format_state_using(|_, state| async move { Ok(json!(u8::from(state != "pending"))) })
            .disabled(|context: Context| async move { Ok(context.column_state() != false) })
            .authorize(|context: Context| async move {
                Ok(if context.column_state() == false {
                    Access::deny_as_not_found()
                } else {
                    Access::allow()
                })
            })
            .tooltip(move |_: Context| {
                tooltip.fetch_add(1, Ordering::Relaxed);
                async { Ok("Review".to_owned()) }
            })
            .extra_input_attributes(move |_: Context| {
                attributes.fetch_add(1, Ordering::Relaxed);
                async { Ok(BTreeMap::new()) }
            })
            .update_state_using(|_, _| async { panic!("denied update") })])
        .records(|_, _| async {
            Ok(vec![Record::new(
                "a".to_owned(),
                [("approved", json!(true))],
            )])
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let call = |method, arguments| {
        app.post(common::PAGE)
            .json(common::call("table", method, arguments, json!({})))
    };
    call("getRecords", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.records.0.cells.0.props.state", false)
        .assert_json_path("result.records.0.cells.0.props.disabled", true);
    call(
        "updateTableColumnState",
        json!({"key":"a","column":"approved","input":true}),
    )
    .await
    .assert_not_found();
    assert_eq!(presentations.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn checkbox_columns_keep_applied_filters_and_searches_for_the_post_save_provider_read() {
    let reads = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&reads);
    let table = Table::new()
        .columns((
            CheckboxColumn::new("approved").update_state_using(|_, _| async { Ok(()) }),
            TextColumn::new("status")
                .searchable(true)
                .searchable_is_individual(true),
        ))
        .filters([SelectFilter::new("status").options([("open", "Open")])])
        .records(move |_, options| {
            assert_eq!(options.filters["status"], "open");
            assert_eq!(options.search.as_deref(), Some("op"));
            assert_eq!(options.column_searches["status"], "pen");
            let approved = counter.fetch_add(1, Ordering::Relaxed) > 0;
            async move {
                Ok(vec![Record::new(
                    "a".to_owned(),
                    [("approved", json!(approved)), ("status", json!("open"))],
                )])
            }
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    app.post(common::PAGE)
        .json(common::call(
            "table",
            "updateTableColumnState",
            json!({
                "filters":{"status":"open"}, "search":"op", "columnSearches":{"status":"pen"},
                "key":"a", "column":"approved", "input":true
            }),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.record.cells.0.props.state", true);
    assert_eq!(reads.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn checkbox_column_refresh_failures_do_not_invite_a_second_save() {
    for fail_on_read in [true, false] {
        let writes = Arc::new(AtomicUsize::new(0));
        let save = Arc::clone(&writes);
        let read = Arc::clone(&writes);
        let table = Table::new()
            .columns([CheckboxColumn::new("approved")
                .update_state_using(move |_, _| {
                    save.fetch_add(1, Ordering::Relaxed);
                    async { Ok(()) }
                })
                .tooltip(|_: Context| async {
                    Err(InvalidInput::new()
                        .with("approved", "Render failed.")
                        .into())
                })])
            .records(move |_, _| {
                let approved = read.load(Ordering::Relaxed) > 0;
                async move {
                    if approved && fail_on_read {
                        return Err(InvalidInput::new().with("approved", "Read failed.").into());
                    }
                    Ok(vec![Record::new(
                        "a".to_owned(),
                        [("approved", json!(approved))],
                    )])
                }
            });
        let app =
            common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
        app.post(common::PAGE)
            .json(common::call(
                "table",
                "updateTableColumnState",
                json!({"key":"a", "column":"approved", "input":true}),
                json!({}),
            ))
            .await
            .assert_status(500);
        assert_eq!(writes.load(Ordering::Relaxed), 1);
    }
}

#[laravel::test]
async fn header_settings_follow_the_form_and_reset_independently_of_the_actions() {
    let table = |key| {
        Table::new()
            .key(key)
            .columns([TextColumn::new("name")])
            .records(|_, _| async { Ok(Vec::new()) })
            .heading(when(state("active").is_true(), "Active", "All"))
            .description(|_: Context| async { Ok(HtmlString::new("<b>Projects</b>")) })
            .heading_level(when(
                state("active").is_true(),
                HeadingLevel::H3,
                HeadingLevel::H2,
            ))
            .header_actions_position(|_: Context| async { Ok(HeaderActionsPosition::Bottom) })
            .header_actions([Action::new("create")])
            .push_header_actions([Action::new("invite")])
            .header("Discarded")
            .header([
                Toolbar::new((
                    Search::new(),
                    Sorting::new(),
                    Grouping::new(),
                    ColumnManager::new().grow(false),
                ))
                .align_end(),
                Toolbar::new((FilterIndicators::new(), SelectionIndicator::new())),
            ])
            .footer(Schema::default())
            .toolbar_actions([Action::new("discarded")])
            .toolbar_actions([Action::new("refresh")])
    };
    let app = common::form_app(
        Form::new("settings").schema((
            Checkbox::new("active").default(true),
            table("projects"),
            table("removed")
                .without_heading()
                .without_description()
                .heading_level(HeadingLevel::H2)
                .without_header_actions_position()
                .without_header_actions()
                .without_header()
                .without_footer()
                .without_toolbar_actions(),
        )),
    );
    let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
    let projects = page.prop("page.schema.0.schema.1").unwrap();
    assert_eq!(projects["props"]["heading"], "Active");
    assert_eq!(projects["props"]["description"]["plain"], "Projects");
    assert_eq!(projects["props"]["headingLevel"], "h3");
    assert!(projects["expressions"]["heading"].is_object());
    assert!(projects["expressions"]["headingLevel"].is_object());
    assert_eq!(projects["props"]["headerActionsPosition"], "bottom");
    assert_eq!(projects["schema"][0]["props"]["slot"], "emptyState");
    assert_eq!(
        projects["schema"][1]["schema"][1]["key"],
        "settings.projects.headerActions.invite"
    );
    assert_eq!(
        projects["schema"][2]["schema"][0]["key"],
        "settings.projects.toolbarActions.refresh"
    );
    let rows = &projects["schema"][3]["schema"];
    assert_eq!(rows[0]["props"]["alignment"], "end");
    assert_eq!(rows[0]["schema"][3]["type"], "table-column-manager");
    assert_eq!(rows[1]["schema"][1]["type"], "table-selection-indicator");
    assert_eq!(projects["schema"][4]["props"]["slot"], "footer");
    let removed = page.prop("page.schema.0.schema.2").unwrap();
    assert_eq!(removed["schema"].as_array().unwrap().len(), 1);
    for name in [
        "heading",
        "description",
        "headingLevel",
        "headerActionsPosition",
    ] {
        assert!(removed["props"].get(name).is_none());
    }
    app.post(common::PAGE)
        .json(common::call(
            "settings.projects",
            "getRecords",
            json!({}),
            json!({"active": false}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.heading", "All")
        .assert_json_path("result.headingLevel", "h2");
}

#[laravel::test]
async fn header_actions_only_validate_filters_on_opt_in_and_never_load_rows() {
    let action = |name| {
        Action::new(name).action(Method::write(|context, _: IgnoredAny| async move {
            Ok(context.table_filters().cloned())
        }))
    };
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([Filter::new("cost").form([TextInput::new("from").integer()])])
        .records(|_, _| async {
            Err::<Vec<Record<String>>, _>(laravel::Error::msg("unexpected records provider call"))
        })
        .header_actions([
            action("refresh").access_table_filters(true),
            action("clear"),
        ]);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let call = |name: &str, table: Value| {
        app.post(common::PAGE).json(json!({
            "component": format!("table.headerActions.{name}"), "method": "action", "table": table,
            "arguments": {"tableFilters": {"cost": {"from": 10}}}
        }))
    };
    call(
        "refresh",
        json!({"component":"table", "filters":{"cost":{"from":"20"}}}),
    )
    .await
    .assert_ok()
    .assert_json_path("result", json!({"cost":{"from":20}}));
    call(
        "clear",
        json!({"component":"table", "filters":{"cost":{"from":"invalid"}}}),
    )
    .await
    .assert_ok()
    .assert_json_path("result", Value::Null);
    call(
        "refresh",
        json!({"component":"table", "selection":"forged"}),
    )
    .await
    .assert_not_found();
}

#[laravel::test]
async fn record_actions_customize_only_new_ungrouped_actions_and_reset_settings_independently() {
    let table = |key| {
        Table::new()
            .key(key)
            .columns([TextColumn::new("name")])
            .records(|_, _| async {
                Ok(vec![Record::new(
                    "é.1".to_owned(),
                    [("name", "Oak".into())],
                )])
            })
            .record_actions_position(|_: Context| async { Ok(RecordActionsPosition::BeforeCells) })
            .record_actions_alignment(Alignment::Center)
            .record_actions_column_label(HtmlString::new("<b>Tools</b>"))
            .record_actions([Action::new("discarded")])
            .modify_ungrouped_record_actions_using(|action| action.color(Color::Danger))
            .record_actions([Action::new("edit").button()])
            .push_record_actions([
                ActionGroup::new("more").actions([Action::new("view").url("/view")])
            ])
            .without_modify_ungrouped_record_actions_using()
            .push_record_actions([Action::new("export").url("/export")])
            .record_url("/projects")
            .record_action("view")
    };
    let app = common::app([
        Panel::new("admin").pages([Page::new("settings").content(vec![
            table("projects").without_record_url(),
            table("linked").record_action(|_: Context| async { panic!("URL wins") }),
            table("reset")
                .without_record_url()
                .without_record_action()
                .without_record_actions_position()
                .without_record_actions_alignment()
                .without_record_actions_column_label(),
            table("removed").without_record_actions(),
        ])]),
    ]);
    let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
    let projects = page.prop("page.schema.0.props").unwrap();
    assert_eq!(projects["recordActionsPosition"], "before_cells");
    assert_eq!(projects["recordActionsAlignment"], "center");
    assert_eq!(projects["recordActionsColumnLabel"]["plain"], "Tools");
    let row = &projects["records"][0];
    assert_eq!(
        row["recordAction"],
        "projects.recordActions-c3a92e31.more.view"
    );
    let actions = &row["recordActions"];
    assert_eq!(actions.as_array().unwrap().len(), 3);
    assert_eq!(actions[0]["props"]["trigger"], "button");
    assert_eq!(actions[0]["props"]["color"], "danger");
    assert_ne!(actions[1]["schema"][0]["props"]["color"], "danger");
    assert_eq!(actions[2]["props"]["trigger"], "link");
    assert_ne!(actions[2]["props"]["color"], "danger");
    assert!(
        page.prop("page.schema.1.props.records.0.recordAction")
            .is_none()
    );
    let reset = page.prop("page.schema.2.props").unwrap();
    assert_eq!(reset["recordActionsPosition"], "after_columns");
    assert!(reset.get("recordActionsAlignment").is_none());
    assert!(reset.get("recordActionsColumnLabel").is_none());
    assert!(reset["records"][0].get("recordAction").is_none());
    assert!(
        page.prop("page.schema.3.props.records.0.recordActions")
            .is_none()
    );
}

#[laravel::test]
async fn record_actions_recheck_the_group_and_custom_provider_before_applying_a_modal() {
    let state = Arc::new(AtomicUsize::new(0));
    let current = Arc::clone(&state);
    let edit = Action::new("edit")
        .schema([TextInput::new("name")])
        .action(Method::write(|context, _: IgnoredAny| async move {
            Ok(context.subject::<Record<String>>()?.unwrap().attributes["version"].clone())
        }));
    let group = ActionGroup::new("tools")
        .visible(|context: Context| async move {
            Ok(context.subject::<Record<String>>()?.unwrap().attributes["version"] != 1)
        })
        .disabled(|context: Context| async move {
            Ok(context.subject::<Record<String>>()?.unwrap().attributes["version"] == 2)
        })
        .actions([edit]);
    let table = Table::new()
        .columns([
            TextColumn::new("name"),
            TextColumn::new("version")
                .toggleable(true)
                .toggled_hidden_by_default(true),
        ])
        .records(move |_, _| {
            let version = current.load(Ordering::Relaxed);
            async move {
                Ok(if version == 3 {
                    vec![]
                } else {
                    vec![Record::new("a".to_owned(), [("version", json!(version))])]
                })
            }
        })
        .record_actions([group]);
    let app = common::form_app(Form::new("settings").schema([table]));
    let invoke = |method| {
        app.post(common::PAGE).json(json!({
            "component":"settings.table.recordActions-61.tools.edit", "method":method,
            "form":"settings", "state":{}, "table":{"component":"settings.table","key":"a"},
            "arguments":{"surface":"modal","key":"modal", "request":{
                "component":"form","method":"submit","arguments":{},"state":{"name":"Pine"}
            }}
        }))
    };
    invoke("prepareSurface").await.assert_ok();
    state.store(1, Ordering::Relaxed);
    invoke("applySurface").await.assert_not_found();
    state.store(2, Ordering::Relaxed);
    invoke("prepareSurface").await.assert_forbidden();
    invoke("applySurface").await.assert_forbidden();
    state.store(3, Ordering::Relaxed);
    invoke("applySurface").await.assert_not_found();
    state.store(4, Ordering::Relaxed);
    invoke("applySurface")
        .await
        .assert_ok()
        .assert_json_path("result.result", 4);
}

#[laravel::test]
async fn record_actions_can_remove_their_own_row_while_rebuilding_a_form() {
    let remaining = Arc::new(AtomicUsize::new(1));
    let current = Arc::clone(&remaining);
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(move |_, _| {
            let count = current.load(Ordering::Relaxed);
            async move {
                Ok(vec![
                    Record::new("a".to_owned(), [("name", "Oak".into())]);
                    count
                ])
            }
        })
        .record_actions([Action::new("archive").action(Method::write(
            move |context, _: IgnoredAny| {
                let remaining = Arc::clone(&remaining);
                async move {
                    let record = context.subject::<Record<String>>()?.unwrap();
                    remaining.store(0, Ordering::Relaxed);
                    Ok(record.key.clone())
                }
            },
        ))]);
    let app = common::form_app(Form::new("settings").schema([table]));
    app.post(common::PAGE)
        .json(json!({
            "component": "settings.table", "method": "getRecords", "form": "settings",
            "state": {}, "table": {"component": "settings.table"}
        }))
        .await
        .assert_ok()
        .assert_json_path("result.records.0.key", "a");
    app.post(common::PAGE)
        .json(json!({
            "component": "settings.table.recordActions-61.archive", "method": "action",
            "form": "settings", "state": {}, "arguments": {"key": "a"}
        }))
        .await
        .assert_not_found();
    let archive = || {
        app.post(common::PAGE).json(json!({
            "component": "settings.table.recordActions-61.archive", "method": "action",
            "form": "settings", "state": {}, "table": {"component": "settings.table", "key": "a"}
        }))
    };
    archive().await.assert_ok().assert_json_path("result", "a");
    archive().await.assert_not_found();
}

#[laravel::test]
async fn record_actions_inherit_disabled_ancestors_on_initial_render_refresh_and_dispatch() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(|_, _| async { Ok(vec![Record::new("a".to_owned(), [("name", "Oak".into())])]) })
        .record_actions([Action::new("edit")
            .schema([TextInput::new("name")])
            .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }))])
        .record_action("edit");
    let section = Section::new("Projects")
        .key("projects")
        .disabled(true)
        .schema([table]);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([section])])]);
    let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
    let initial = page.prop("page.schema.0.schema.0.props.records.0").unwrap();
    let records = app
        .post(common::PAGE)
        .json(common::call(
            "projects.table",
            "getRecords",
            json!({}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    for row in [initial, &records["result"]["records"][0]] {
        assert!(row.get("recordAction").is_none());
        assert_eq!(row["recordActions"][0]["props"]["disabled"], true);
    }
    app.post(common::PAGE)
        .json(json!({
            "component": "projects.table.recordActions-61.edit", "method": "prepareSurface",
            "table": {"component": "projects.table", "key": "a"},
            "arguments": {"surface": "modal", "key": "modal"}
        }))
        .await
        .assert_forbidden();
}

#[laravel::test]
async fn record_actions_keep_click_targets_only_for_conditions_the_browser_can_reverse() {
    let group = ActionGroup::new("tools")
        .hidden(state("mode").is("hideGroup"))
        .disabled(state("mode").is("lockGroup"))
        .actions([
            Action::new("inspect")
                .disabled(state("mode").is("locked"))
                .hidden(state("mode").is("hidden"))
                .action(Method::new(|context, _: IgnoredAny| async move {
                    Ok(context.get("mode"))
                })),
            Action::new("disabled").disabled(true),
            Action::new("private").hidden(true),
            Action::new("denied").authorize(false),
        ]);
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(|_, _| async {
            Ok(["inspect", "disabled", "private", "denied"]
                .map(|name| Record::new(name.to_owned(), [("name", json!(name))]))
                .to_vec())
        })
        .record_actions([group])
        .record_action(|context: Context| async move {
            Ok(Some(
                context.subject::<Record<String>>()?.unwrap().key.clone(),
            ))
        });
    let app = common::form_app(
        Form::new("settings").schema([Section::new("Projects")
            .key("projects")
            .state_path("details")
            .schema((TextInput::new("mode").default("locked"), table))]),
    );
    let component = "settings.projects.table";
    let key = common::record_action_component(component, "inspect", "tools.inspect");
    let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
    let initial = page
        .prop("page.schema.0.schema.0.schema.1.props.records.0")
        .unwrap();
    assert_eq!(initial["recordAction"], key);
    assert_eq!(
        initial["recordActions"][0]["schema"][0]["props"]["disabled"],
        true
    );
    for (mode, status) in [
        ("hidden", 404),
        ("hideGroup", 404),
        ("locked", 403),
        ("lockGroup", 403),
        ("open", 200),
    ] {
        let draft = json!({"details.mode":mode});
        let response = app
            .post(common::PAGE)
            .json(json!({
                "component":component, "method":"getRecords", "form":"settings", "state":draft
            }))
            .await
            .assert_ok()
            .json();
        let rows = response["result"]["records"].as_array().unwrap();
        assert_eq!(rows[0]["recordAction"], key);
        let action = &rows[0]["recordActions"][0]["schema"][0];
        assert_eq!(
            action["props"]["disabled"],
            matches!(mode, "locked" | "lockGroup")
        );
        assert!(action["expressions"]["disabled"].is_object());
        assert!(action["hiddenWhen"].is_object());
        for row in &rows[1..] {
            assert!(row.get("recordAction").is_none());
        }
        app.post(common::PAGE)
            .json(json!({
                "component":key, "method":"action", "form":"settings", "state":draft,
                "table":{"component":component,"key":"inspect"}
            }))
            .await
            .assert_status(status);
    }
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum EmployeeAttribute {
    Salary,
}

impl Attributes for EmployeeAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("salary").authorize_view(Access::deny_as_not_found())
    }
}

#[laravel::test]
async fn standalone_searches_exclude_denied_bound_attributes_even_through_another_column() {
    let table = Table::new()
        .columns([
            TextColumn::from_attribute(EmployeeAttribute::Salary).toggleable(true),
            TextColumn::new("amount")
                .state(|_: Context, record: Record<String>| async move {
                    Ok(record.attributes.get("salary").cloned().unwrap_or_default())
                })
                .searchable("salary")
                .searchable_is_individual(true),
            TextColumn::new("name")
                .toggleable(true)
                .searchable(["salary", "first_name"]),
        ])
        .searchable(["salary", "team"])
        .records(|_, options| async move {
            assert_eq!(options.search_columns, ["first_name", "team"]);
            Ok(vec![Record::new(
                "a".to_owned(),
                [("salary", json!(53124)), ("name", json!("Paris"))],
            )])
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    let read = |arguments| {
        app.post(common::PAGE).json(common::call(
            "settings.table",
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    read(json!({"columnSearches":{"amount":"500"}}))
        .await
        .assert_status(422);
    read(json!({
        "search":"Paris",
        "columnManager":{"reordered":false,"columns":[{"name":"salary","visible":true}]}
    }))
    .await
    .assert_ok()
    .assert_dont_see("53124")
    .assert_dont_see("salary")
    .assert_json_path("result.columnManager.columns.0.name", "amount")
    .assert_json_path("result.records.0.cells.1.props.state", "Paris");
}

#[laravel::test]
async fn record_actions_keep_nested_state_and_refresh_targets_in_the_enclosing_page() {
    let protected = |key: &'static str| {
        Form::new(key)
            .protect_against_conflicts(true)
            .subject(Subject::of::<Value>().resolve_using(|_| async { Ok(json!({"id": 1})) }))
            .subject_key(key)
            .fill_using(|_| async { Ok(json!({"details": {"name": "Oak"}})) })
            .submit_using(|_, _: Value| async { Ok(()) })
    };
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(|_, _| async { Ok(vec![Record::new("a".to_owned(), [("name", "Oak".into())])]) })
        .record_actions([
            Action::new("inspect")
                .label(|context: Context| async move {
                    Ok(context.get_string("name").unwrap_or_default())
                })
                .action(Method::new(|context, _: IgnoredAny| async move {
                    Ok(context.get("name"))
                })),
            Action::new("reload").refresh(),
            Action::new("update").refresh_form("sibling"),
        ]);
    let form = protected("settings").schema([Section::new("Projects")
        .key("projects")
        .state_path("details")
        .schema((TextInput::new("name"), table))]);
    let sibling = protected("sibling").schema([TextInput::new("name")]);
    let app =
        common::app([Panel::new("admin").pages([Page::new("settings").content((form, sibling))])]);
    let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
    let actions = page
        .prop("page.schema.0.schema.0.schema.1.props.records.0.recordActions")
        .unwrap();
    assert_eq!(actions[0]["props"]["label"], "Oak");
    assert_eq!(actions[1]["props"]["refreshForm"], json!({"form":true}));
    assert_eq!(
        actions[2]["props"]["refreshForm"],
        json!({"form":"sibling"})
    );
    let state = json!({"details.name":"Pine"});
    app.post(common::PAGE).json(json!({
        "component": "settings.projects.table", "method":"getRecords", "form":"settings", "state": state
    })).await.assert_ok().assert_json_path("result.records.0.recordActions.0.props.label", "Pine");
    app.post(common::PAGE).json(json!({
        "component": "settings.projects.table.recordActions-61.inspect", "method":"action", "form":"settings", "state": state,
        "table":{"component":"settings.projects.table", "key":"a"}
    })).await.assert_ok().assert_json_path("result", "Pine");
}

#[laravel::test]
async fn search_inputs_restore_their_defaults_and_accept_only_whole_milliseconds() {
    let table = || {
        Table::new()
            .columns([TextColumn::new("name").searchable(true)])
            .records(|_, _| async { Ok(Vec::new()) })
    };
    let read = async |table| {
        let app = common::form_app(Form::new("settings").schema([table]));
        app.post(common::PAGE)
            .json(common::call(
                "settings.table",
                "getRecords",
                json!({}),
                json!({}),
            ))
            .await
    };
    read(
        table()
            .search_placeholder("Find orders")
            .without_search_placeholder()
            .search_debounce(Duration::ZERO)
            .without_search_debounce(),
    )
    .await
    .assert_ok()
    .assert_json_path("result.searchPlaceholder", "Search")
    .assert_json_path("result.searchDebounce", 500);
    read(table().search_debounce(Duration::ZERO))
        .await
        .assert_ok()
        .assert_json_path("result.searchDebounce", 0);
    read(table().search_debounce(Duration::from_micros(1500)))
        .await
        .assert_status(500);
    read(table().search_placeholder(when(state("mode").is("open"), "Orders", "Projects")))
        .await
        .assert_status(500);
}

#[laravel::test]
async fn records_receive_only_validated_searches_and_independently_split_terms() {
    let table = Table::new()
        .columns([
            TextColumn::new("name")
                .searchable(|_: &Context| true)
                .searchable_is_individual(true)
                .searchable_is_global(false)
                .split_individual_search_terms(|_: &Context| true),
            TextColumn::new("label")
                .state("Title")
                .searchable_is_individual(true)
                .searchable(["first_name", "last_name"]),
            TextColumn::new("secret").searchable(|_: &Context| false),
        ])
        .searchable(["ignored"])
        .searchable(false)
        .searchable(["team"])
        .searchable(true)
        .sort("team_then_name")
        .split_search_terms(|_: &Context| false)
        .search_placeholder(|_: Context| async { Ok("Search people".to_owned()) })
        .search_debounce(|_: Context| async { Ok(Duration::from_millis(750)) })
        .search_on_blur(|_: &Context| true)
        .records(|_, options| async move {
            assert_eq!(options.sort.as_deref(), Some("team_then_name"));
            assert_eq!(options.search.as_deref(), Some("Oak tree"));
            assert_eq!(options.search_words, ["Oak tree"]);
            assert_eq!(options.column_searches["name"], "0 \"New York\"");
            assert_eq!(options.column_search_words["name"], ["0", "New York"]);
            assert_eq!(options.search_columns, ["first_name", "last_name", "team"]);
            Ok(Vec::new())
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    let read = |arguments| {
        app.post(common::PAGE).json(common::call(
            "settings.table",
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    for invalid in [
        json!({"columnSearches":{"label":"x"}}),
        json!({"columnSearches":{"name":null}}),
        json!({"search":"x".repeat(1001)}),
    ] {
        read(invalid).await.assert_status(422);
    }
    read(json!({"search":"  Oak tree  ","columnSearches":{"name":" 0 \"New York\" "},"sort":"team_then_name"}))
        .await
        .assert_ok()
        .assert_json_path("result.sorts.0.name", "team_then_name")
        .assert_json_path("result.search", "Oak tree")
        .assert_json_path("result.columnSearches.name", "0 \"New York\"")
        .assert_json_path("result.columns.0.individuallySearchable", true)
        .assert_json_path("result.searchPlaceholder", "Search people")
        .assert_json_path("result.searchDebounce", 750)
        .assert_json_path("result.searchOnBlur", true);
}

#[laravel::test]
async fn query_builder_validates_each_rule_before_passing_resolved_attributes_to_records() {
    let calls = Arc::new(AtomicUsize::new(0));
    let reads = calls.clone();
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([QueryBuilder::new()
            .max_rules(|_: &Context| 4)
            .max_nesting_depth(1)
            .without_max_nesting_depth()
            .constraints([
                TextConstraint::new("name").group("Details").nullable(true),
                TextConstraint::new("secret"),
            ])
            .constraints([
                TextConstraint::new("name")
                    .group("Project")
                    .nullable(true)
                    .nullable(false)
                    .unshift_operators([EqualsOperator::new()])
                    .push_operators([Operator::new("ignored").hidden(true).visible(true)]),
                Constraint::new("title").attribute("name").operators([
                    Operator::new("longerThan")
                        .form([TextInput::new("length").required(true).integer().default("2")])
                        .summary(|_: &Context, rule: &OperatorContext| format!("Longer than {}", rule.settings["length"])),
                ]),
            ])])
        .records(move |_, options| {
            reads.fetch_add(1, Ordering::SeqCst);
            assert_eq!(options.filters["queryBuilder"], json!({"boolean":"or","rules":[
                {"boolean":"and","rules":[{"constraint":"title","attribute":"name","operator":"longerThan","settings":{"length":4}}]}
            ]}));
            async { Ok(Vec::new()) }
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    let call = |rule| {
        common::call(
            "settings.table",
            "getRecords",
            json!({"filters":{"queryBuilder":{
                "boolean":"or", "rules":[{"boolean":"and","rules":[rule]}]
            }}}),
            json!({}),
        )
    };
    let rule =
        |length| json!({"constraint":"title","operator":"longerThan","settings":{"length":length}});
    app.post(common::PAGE)
        .json(call(rule("bad")))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.filters.queryBuilder.rules.0.rules.0.settings.length"]);
    for invalid in [
        json!({"constraint":"name","operator":"ignored.inverse"}),
        json!({"constraint":"name","operator":"isFilled"}),
        json!({"constraint":"secret","operator":"equals","settings":{"text":"test"}}),
        json!({"constraint":"title","operator":"longerThan","settings":{"length":4,"unknown":true}}),
    ] {
        app.post(common::PAGE)
            .json(call(invalid))
            .await
            .assert_status(422);
    }
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    let result = &app
        .post(common::PAGE)
        .json(call(rule("4")))
        .await
        .assert_ok()
        .json()["result"];
    assert_eq!(calls.load(Ordering::SeqCst), 1);
    assert_eq!(
        result["appliedFilters"]["queryBuilder"]["rules"][0]["rules"][0],
        rule("4")
    );
    assert_eq!(result["filterIndicators"][0]["label"], "(Longer than 4)");
    let field = &result["filters"][0];
    assert_eq!(field["type"], "rule-builder");
    assert_eq!(field["props"]["maxRules"], 4);
    assert_eq!(field["props"]["maxNestingDepth"], 5);
    let constraints = field["props"]["constraints"].as_array().unwrap();
    assert_eq!(constraints.len(), 2);
    assert_eq!(constraints[0]["name"], "title");
    assert_eq!(constraints[0]["operators"][0]["defaults"]["length"], 2);
    assert_eq!(
        constraints[0]["operators"][0]["schema"][0]["type"],
        "text-input"
    );
    assert_eq!(constraints[1]["group"], "Project");
    assert_eq!(constraints[1]["icon"], "query-builder::constraints.text");
    assert_eq!(constraints[1]["operators"][0]["name"], "equals");
    assert_eq!(constraints[1]["operators"].as_array().unwrap().len(), 4);
}

#[laravel::test]
async fn query_builder_checks_the_escaped_pattern_byte_limit_before_reading_records() {
    let reads = Arc::new(AtomicUsize::new(0));
    let calls = reads.clone();
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([QueryBuilder::new().constraints([TextConstraint::new("name")])])
        .records(move |_, _| {
            calls.fetch_add(1, Ordering::SeqCst);
            async { Ok(Vec::new()) }
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    for (operator, text, status) in [
        ("equals", "Ash\0Elm".to_owned(), 422),
        ("contains.inverse", "_".repeat(25_000), 422),
        ("startsWith", "é".repeat(25_000), 422),
        ("endsWith", "\\".repeat(25_000), 422),
        ("equals", "%".repeat(25_000), 200),
        ("contains", "_".repeat(24_999), 200),
    ] {
        let group = json!({"boolean":"and","rules":[
            {"constraint":"name","operator":operator,"settings":{"text":text}}
        ]});
        app.post(common::PAGE)
            .json(common::call(
                "settings.table",
                "getRecords",
                json!({"filters":{"queryBuilder":group}}),
                json!({}),
            ))
            .await
            .assert_status(status);
    }
    assert_eq!(reads.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn query_builder_attribute_labels_follow_each_applied_rule_not_the_picker() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([QueryBuilder::new().constraints([
            TextConstraint::new("name")
                .label("Project")
                .attribute_label(|_: &Context, rule: &OperatorContext| {
                    assert_eq!(rule.settings["text"], "Ash");
                    if rule.is_inverse {
                        "Excluded"
                    } else {
                        "Included"
                    }
                    .to_owned()
                }),
            TextConstraint::new("title")
                .attribute("name")
                .attribute_label("Other")
                .without_attribute_label()
                .operators([EqualsOperator::new().summary("Override").without_summary()]),
        ])])
        .records(|_, _| async { Ok(Vec::new()) });
    let app = common::form_app(Form::new("settings").schema([table]));
    let group = json!({"boolean":"or","rules":[
        {"constraint":"name","operator":"equals","settings":{"text":" Ash "}},
        {"constraint":"name","operator":"contains.inverse","settings":{"text":"Ash"}},
        {"constraint":"title","operator":"equals","settings":{"text":"Elm"}}
    ]});
    app.post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({"filters":{"queryBuilder":group}}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.filters.0.props.constraints.0.label", "Project")
        .assert_json_path(
            "result.filterIndicators.0.label",
            "Included equals Ash or Excluded does not contain Ash or Title equals Elm",
        );
}

#[laravel::test]
async fn filter_placements_distinguish_named_controls_from_the_remainder() {
    let placements = [
        Filters::new().names(["status"]).names(["queryBuilder"]),
        Filters::new()
            .dropdown()
            .modal()
            .columns([(Breakpoint::Md, 2), (Breakpoint::Lg, 3)])
            .columns(1),
        Filters::new()
            .modal()
            .dropdown()
            .names(["status", "country"]),
        Filters::new()
            .modal()
            .without_layout()
            .columns(2)
            .without_columns(),
    ];
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content(placements)])]);
    app.get(common::PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.type", "table-filters")
        .equals("page.schema.0.props", json!({"names":["queryBuilder"]}))
        .equals(
            "page.schema.1.props",
            json!({"layout":"modal","columns":{"md":2,"lg":1}}),
        )
        .equals(
            "page.schema.2.props",
            json!({"layout":"dropdown","names":["status","country"]}),
        )
        .equals("page.schema.3.props", json!({}));
}

#[laravel::test]
async fn filter_panels_customize_the_table_trigger_on_initial_and_refreshed_layouts() {
    let table = Table::new()
        .columns([
            TextColumn::new("status"),
            TextColumn::new("category"),
            TextColumn::new("name"),
        ])
        .filters([
            TextFilter::new("status"),
            TextFilter::new("category"),
            TextFilter::new("name"),
        ])
        .filters_trigger_action(|action| action.button().label("Refine"))
        .header((
            Filters::new()
                .names(["status"])
                .columns(1)
                .trigger_action(|_| panic!("inline")),
            Toolbar::new([
                Filters::new()
                    .names(["category"])
                    .dropdown()
                    .trigger_action(|_| panic!("replaced"))
                    .trigger_action(|action| action.label("Categories")),
                Filters::new().modal().trigger_action(|action| {
                    action
                        .label(|context: Context| async move {
                            Ok(context.state().get_string("caption").unwrap())
                        })
                        .url(|_: Context| async { panic!("presentation only") })
                        .modal(Modal::new().slide_over(true))
                }),
            ]),
        ))
        .records(|_, _| async { Ok(Vec::new()) });
    let app = common::form_app(
        Form::new("settings").schema((TextInput::new("caption").default("More"), table)),
    );
    let check = |header: &Value, caption: &str| {
        assert_eq!(
            header["schema"][0]["props"],
            json!({"names":["status"],"columns":{"lg":1}})
        );
        let toolbar = &header["schema"][1]["schema"];
        let dropdown = &toolbar[0]["props"]["triggerAction"];
        assert_eq!(dropdown["props"]["trigger"], "button");
        assert_eq!(dropdown["props"]["label"], "Categories");
        assert!(dropdown.get("modal").is_none());
        let modal = &toolbar[1]["props"]["triggerAction"];
        assert_eq!(modal["props"]["trigger"], "button");
        assert_eq!(modal["props"]["label"], caption);
        assert_eq!(modal["modal"]["props"]["slideOver"], true);
        assert!(modal["props"].get("url").is_none());
    };
    let page = app.get(common::PAGE).await.assert_ok().assert_inertia();
    check(
        page.prop("page.schema.0.schema.1.schema.1").unwrap(),
        "More",
    );
    let response = app
        .post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({}),
            json!({"caption":"Other filters"}),
        ))
        .await;
    response
        .assert_ok()
        .assert_json_path("result.filtersTriggerAction.props.label", "Refine");
    check(
        &response.json()["result"]["layoutSlots"][0],
        "Other filters",
    );
}

#[laravel::test]
async fn filter_triggers_customize_the_button_and_modal_without_replacing_the_filters() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([TextFilter::new("name")])
        .filters_layout(FiltersLayout::Modal)
        .filters_trigger_action(|_| panic!("replaced trigger"))
        .filters_trigger_action(|action| {
            action
                .button()
                .label("Refine")
                .url(|_: Context| async { panic!("the table owns the operation") })
                .extra_attributes([("class", "refine")])
                .disabled(state("mode").is("locked"))
                .modal(
                    Modal::new()
                        .slide_over(true)
                        .sticky_header(state("mode").is("compact")),
                )
        })
        .records(|_, _| async { Ok(Vec::new()) });
    let app = common::form_app(Form::new("settings").schema((TextInput::new("mode"), table)));
    let response = app
        .post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({}),
            json!({"mode":"compact"}),
        ))
        .await;
    response
        .assert_ok()
        .assert_json_path("result.filters.0.props.name", "name");
    let trigger = &response.json()["result"]["filtersTriggerAction"];
    assert_eq!(
        trigger["props"],
        json!({
            "label":"Refine", "trigger":"button", "icon":"tables::actions.filter", "color":"gray",
            "disabled":false, "extraAttributes":{"class":"refine"}
        })
    );
    assert!(trigger["expressions"]["disabled"].is_object());
    assert_eq!(trigger["modal"]["props"]["heading"], "Refine");
    assert_eq!(trigger["modal"]["props"]["slideOver"], true);
    assert_eq!(trigger["modal"]["props"]["stickyHeader"], true);
    assert!(trigger["modal"]["expressions"]["stickyHeader"].is_object());
    assert!(trigger["modal"].get("content").is_none());
}

#[laravel::test]
async fn filter_triggers_start_with_the_default_icon_button_and_skip_unused_callbacks() {
    let table = || {
        Table::new()
            .columns([TextColumn::new("name")])
            .filters_trigger_action(|_| panic!("unused trigger"))
            .records(|_, _| async { Ok(Vec::new()) })
    };
    let filtered = || table().filters([TextFilter::new("name")]);
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content(vec![
            filtered()
                .key("custom")
                .filters_trigger_action(|action| action),
            filtered().key("default").without_filters_trigger_action(),
            table().key("unfiltered"),
        ])])]);
    app.get(common::PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.filtersTriggerAction",
            json!({"props":{
                "label":"Filters", "trigger":"iconButton", "icon":"tables::actions.filter",
                "color":"gray", "disabled":false
            }}),
        )
        .missing("page.schema.1.props.filtersTriggerAction")
        .missing("page.schema.2.props.filtersTriggerAction");
    app.get(common::PAGE)
        .header("X-Locale", "ar")
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.filtersTriggerAction.props.label",
            "عوامل التصفية",
        );
}

#[laravel::test]
async fn filter_settings_resolve_for_each_read_and_count_hidden_indicators() {
    let compact =
        |context: &Context| context.state().get_string("mode").as_deref() == Some("compact");
    let table = Table::new()
        .columns([TextColumn::new("status"), TextColumn::new("name")])
        .filters_layout(FiltersLayout::Modal)
        .filters_layout(move |context: Context| async move {
            Ok(compact(&context).then_some(FiltersLayout::AboveContent))
        })
        .filters_form_columns(3)
        .filters_form_columns(move |context: Context| async move {
            Ok(compact(&context).then(|| [(Breakpoint::Md, 2), (Breakpoint::Xl, 3)].into()))
        })
        .defer_filters(move |context: Context| async move { Ok(!compact(&context)) })
        .hidden_filter_indicators(move |context: Context| async move { Ok(compact(&context)) })
        .filters((
            SelectFilter::new("status")
                .options([(0, "Open"), (1, "Closed")])
                .default(1)
                .default(|_: &Context| 0),
            TextFilter::new("name").default("Oak").without_default(),
            Filter::new("featured")
                .default(true)
                .indicate_using(|_, _| ["Featured", "Recommended"]),
        ))
        .records(|_, options| async move {
            assert_eq!(json!(options.filters), json!({"status":0,"featured":true}));
            Ok(Vec::new())
        });
    let app = common::form_app(Form::new("settings").schema((TextInput::new("mode"), table)));
    let read = |mode| {
        common::call(
            "settings.table",
            "getRecords",
            json!({}),
            json!({"mode":mode}),
        )
    };
    app.post(common::PAGE)
        .json(read("compact"))
        .await
        .assert_ok()
        .assert_json_path("result.filtersLayout", "above_content")
        .assert_json_path("result.filtersFormColumns", json!({"md":2,"xl":3}))
        .assert_json_path("result.deferredFilters", false)
        .assert_json_path("result.hiddenFilterIndicators", true)
        .assert_json_path("result.filterIndicatorCounts.featured", 2)
        .assert_json_path(
            "result.appliedFilters",
            json!({"status":"0","featured":true}),
        )
        .assert_dont_see("filterIndicators");
    app.post(common::PAGE)
        .json(read("regular"))
        .await
        .assert_ok()
        .assert_json_path("result.filterIndicators.0.label", "Featured")
        .assert_dont_see("filtersLayout")
        .assert_dont_see("filtersFormColumns")
        .assert_dont_see("deferredFilters")
        .assert_dont_see("hiddenFilterIndicators");
}

#[laravel::test]
async fn clearing_filter_settings_restores_the_layout_defaults() {
    let table = || {
        Table::new()
            .columns([TextColumn::new("status")])
            .filters([SelectFilter::new("status")
                .default("closed")
                .without_default()])
            .filters_layout(FiltersLayout::AboveContentCollapsible)
            .filters_form_columns(3)
            .defer_filters(false)
            .defer_filters(true)
            .hidden_filter_indicators(true)
            .hidden_filter_indicators(false)
            .records(|_, _| async { Ok(Vec::new()) })
    };
    let app = common::form_app(Form::new("settings").schema(vec![
            table().key("above").without_filters_form_columns(),
            table().key("dropdown").without_filters_layout(),
            table()
                .key("responsive")
                .filters_form_columns([(Breakpoint::Md, 2)]),
            table().key("single").filters_form_columns(1),
        ]));
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.filtersLayout",
            "above_content_collapsible",
        )
        .missing("page.schema.0.schema.0.props.filtersFormColumns")
        .equals(
            "page.schema.0.schema.1.props.filtersFormColumns",
            json!({"lg":3}),
        )
        .missing("page.schema.0.schema.1.props.filtersLayout")
        .missing("page.schema.0.schema.1.props.deferredFilters")
        .missing("page.schema.0.schema.1.props.hiddenFilterIndicators")
        .equals(
            "page.schema.0.schema.2.props.filtersFormColumns",
            json!({"md":2}),
        )
        .equals(
            "page.schema.0.schema.3.props.filtersFormColumns",
            json!({"lg":1}),
        );
}

#[test]
#[should_panic(expected = "filter timing does not support form expressions")]
fn filter_timing_rejects_form_expressions() {
    let _ = Table::new().defer_filters(state("mode").is("compact"));
}

#[test]
#[should_panic(expected = "filter indicators do not support form expressions")]
fn filter_indicators_reject_form_expressions() {
    let _ = Table::new().hidden_filter_indicators(state("mode").is("compact"));
}

#[laravel::test]
async fn filter_settings_reject_invalid_callback_results() {
    let table = || {
        Table::new()
            .columns([TextColumn::new("name")])
            .filters([TextFilter::new("name")])
            .records(|_, _| async { Ok(Vec::new()) })
    };
    for table in [
        table().filters_form_columns(|_: Context| async { Ok(Some(0.into())) }),
        table().filters_layout(|_: Context| async { Err(laravel::Error::msg("no layout")) }),
    ] {
        let app = common::form_app(Form::new("settings").schema([table]));
        app.get(common::PAGE).await.assert_status(500);
    }
}

#[laravel::test]
async fn unavailable_select_filter_defaults_are_ignored_but_submitted_keys_are_validated() {
    let table = Table::new()
        .columns([TextColumn::new("status")])
        .filters([SelectFilter::new("status")
            .options(|_: &Context| [("open", "Open")])
            .default("closed")])
        .records(|_, options| async move {
            assert!(options.filters.is_empty());
            Ok(Vec::new())
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    app.get(common::PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.appliedFilters", json!({}));
    let read = |arguments| common::call("settings.table", "getRecords", arguments, json!({}));
    app.post(common::PAGE)
        .json(read(json!({})))
        .await
        .assert_ok()
        .assert_json_path("result.appliedFilters", json!({}));
    app.post(common::PAGE)
        .json(read(json!({"filters":{"status":"closed"}})))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.filters.status"]);
}

#[laravel::test]
async fn select_filter_defaults_do_not_hide_option_callback_errors() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&calls);
    let table = Table::new()
        .columns([TextColumn::new("status")])
        .filters([SelectFilter::new("status")
            .options(|_: &Context| [(true, "Open")])
            .default("open")])
        .records(move |_, _| {
            counter.fetch_add(1, Ordering::Relaxed);
            async { Ok(Vec::new()) }
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    app.get(common::PAGE).await.assert_status(500);
    assert_eq!(calls.load(Ordering::Relaxed), 0);
}

#[laravel::test]
async fn records_receive_validated_filter_data_but_the_browser_keeps_only_active_input() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([
            Filter::new("activeOnly")
                .toggle()
                .checkbox()
                .default(|_: &Context| true)
                .indicator(Indicator::new("Active").color(Color::Success)),
            Filter::new("cost")
                .form(|_: Context| async {
                    Ok([Section::new("Cost")
                        .schema([TextInput::new("from").integer().default("30")])])
                })
                .indicate_using(|_, data| [Indicator::new(format!("From {}", data["from"]))])
                .indicator("Cost"),
            Filter::new("flags").form([Checkbox::new("archived")]),
        ])
        .records(|_, options| async move {
            if !options.filters.is_empty() {
                assert!(options.filters["cost"]["from"].is_i64());
            }
            Ok(Vec::new())
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.filters.0.type", "checkbox")
        .equals(
            "page.schema.0.schema.0.props.filters.0.props.label",
            "Active only",
        )
        .equals(
            "page.schema.0.schema.0.props.filterForms.cost.0.type",
            "section",
        )
        .equals(
            "page.schema.0.schema.0.props.appliedFilters",
            json!({"activeOnly":true, "cost":{"from":30}}),
        )
        .equals(
            "page.schema.0.schema.0.props.filterIndicators.0.color",
            "success",
        );
    let call = |input| {
        common::call(
            "settings.table",
            "getRecords",
            json!({"filters": input}),
            json!({}),
        )
    };
    app.post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "result.appliedFilters",
            json!({"activeOnly":true, "cost":{"from":30}}),
        );
    for filters in [
        json!({}),
        json!({"cost":{}}),
        json!({"activeOnly":false, "cost":{"from":null}}),
        json!({"flags":{"archived":false}}),
    ] {
        app.post(common::PAGE)
            .json(call(filters))
            .await
            .assert_ok()
            .assert_json_path("result.appliedFilters", json!({}));
    }
    app.post(common::PAGE)
        .json(call(json!({"cost":{"from":"0"}})))
        .await
        .assert_ok()
        .assert_json_path("result.appliedFilters.cost.from", "0")
        .assert_json_path("result.filterIndicators.0.label", "From 0");
    app.post(common::PAGE)
        .json(call(json!({"cost":{"from":"bad"}})))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.filters.cost.from"]);
}

#[laravel::test]
async fn resetting_named_filters_discards_their_input_and_keeps_other_applied_values() {
    let table = Table::new()
        .columns([TextColumn::new("name"), TextColumn::new("status")])
        .filters((
            TextFilter::new("name").default("Oak"),
            SelectFilter::new("status")
                .options([("open", "Open"), ("closed", "Closed")])
                .default("open"),
            Filter::new("featured").default(true),
            Filter::new("cost").form([TextInput::new("from").integer().default("30")]),
            Filter::new("archived"),
        ))
        .records(|_, options| async move {
            assert_eq!(
                json!(options.filters),
                json!({"status":"closed", "featured":true, "cost":{"from":30}})
            );
            Ok(Vec::new())
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    let read = |reset| {
        common::call(
            "settings.table",
            "getRecords",
            json!({
                "filters":{"status":"closed", "featured":false, "cost":{"from":"bad"}, "archived":true},
                "resetFilters":reset,
            }),
            json!({}),
        )
    };
    app.post(common::PAGE)
        .json(read(json!(["featured", "cost", "archived"])))
        .await
        .assert_ok()
        .assert_json_path(
            "result.appliedFilters",
            json!({"status":"closed", "featured":true, "cost":{"from":30}}),
        );
    app.post(common::PAGE)
        .json(read(json!(["status"])))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.filters.cost.from"]);
    for reset in [
        json!("status"),
        json!({"status":true}),
        json!(["status", 1]),
    ] {
        app.post(common::PAGE)
            .json(read(reset))
            .await
            .assert_status(422)
            .assert_invalid(&["arguments.resetFilters"]);
    }
}

#[laravel::test]
async fn incomplete_filter_defaults_are_only_a_draft_until_the_user_supplies_required_fields() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([Filter::new("cost").form([
            TextInput::new("from").integer().required(true),
            TextInput::new("until").integer().default("30"),
        ])])
        .records(|_, options| async move {
            assert!(options.filters.is_empty());
            Ok(Vec::new())
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.appliedFilters", json!({}))
        .equals(
            "page.schema.0.schema.0.props.filterDrafts",
            json!({"cost":{"until":30}}),
        );
    app.post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({"filters":{"cost":{"until":30}}}),
            json!({}),
        ))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.filters.cost.from"]);
}

#[laravel::test]
async fn filter_forms_require_direct_submit_components() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .filters([
            Filter::new("cost").form([Repeater::new("items").schema([TextInput::new("name")])])
        ])
        .records(|_, _| async { Ok(Vec::new()) });
    let app = common::form_app(Form::new("settings").schema([table]));
    app.get(common::PAGE).await.assert_status(500);
}

#[laravel::test]
async fn the_default_empty_state_resolves_a_heading_callback_with_the_draft() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(|_, _| async { Ok(Vec::new()) })
        .empty_state_heading(|context: Context| async move {
            Ok(format!(
                "No {} projects",
                context.get_string("status").unwrap_or_default()
            ))
        });
    let app = common::form_app(
        Form::new("settings").schema((TextInput::new("status").default("active"), table)),
    );
    app.get(common::PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.1.schema.0.schema.0.props.heading",
        "No active projects",
    );
    app.post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({}),
            json!({"status":"archived"}),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "result.emptyState.0.schema.0.props.heading",
            "No archived projects",
        );
}

#[laravel::test]
async fn the_table_empty_state_refreshes_with_the_draft_and_its_action_has_its_own_form() {
    let loads = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&loads);
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(move |_, _| {
            counter.fetch_add(1, Ordering::Relaxed);
            async { Ok(Vec::new()) }
        })
        .empty_state(|_, empty_state: EmptyState| async move {
            Ok(empty_state.footer(
                Action::new("create")
                    .schema([TextInput::new("name").default("Oak")])
                    .action(Method::write(|_, _: IgnoredAny| async { Ok(()) })),
            ))
        })
        .empty_state_heading(|context: Context| async move {
            Ok(format!(
                "No {} projects",
                context.get_string("status").unwrap_or_default()
            ))
        });
    let app = common::form_app(
        Form::new("settings").schema((TextInput::new("status").default("active"), table)),
    );
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .missing("page.schema.0.schema.1.props.emptyState")
        .equals(
            "page.schema.0.schema.1.schema.0.schema.0.props.heading",
            "No active projects",
        );
    app.post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({}),
            json!({"status":"archived"}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.emptyState.0.type", "slot")
        .assert_json_path("result.emptyState.0.key", "settings.table.emptyState")
        .assert_json_path("result.emptyState.0.props.slot", "emptyState")
        .assert_json_path(
            "result.emptyState.0.schema.0.props.heading",
            "No archived projects",
        )
        .assert_json_path(
            "result.emptyState.0.schema.0.schema.0.schema.0.key",
            "settings.table.emptyState.footer.create",
        );
    app.post(common::PAGE)
        .json(common::call(
            "settings.table.emptyState.footer.create",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({"status":"archived"}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.props.state.name", "Oak");
    assert_eq!(loads.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn a_dynamic_table_empty_state_cannot_bind_nested_fields_to_the_surrounding_form() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(|_, _| async { Ok(Vec::new()) })
        .empty_state(|_, empty_state: EmptyState| async move {
            Ok(empty_state.footer(Section::new("Details").schema([Hidden::new("note")])))
        });
    let app = common::form_app(Form::new("settings").schema([table]));
    app.get(common::PAGE).await.assert_status(500);
}

#[laravel::test]
async fn a_dynamic_table_empty_state_allows_an_inline_form_only_outside_another_form() {
    let table = || {
        Table::new()
            .columns([TextColumn::new("name")])
            .records(|_, _| async { Ok(Vec::new()) })
            .empty_state(|_, _: EmptyState| async {
                Ok(Form::new("create").schema([TextInput::new("name").default("Oak")]))
            })
    };
    let app = common::app([Panel::new("admin").pages([
        Page::new("projects").content([table()]),
        Page::new("settings").content([Form::new("settings").schema([table()])]),
    ])]);
    app.get("/admin/projects")
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.state.name", "Oak");
    app.get(common::PAGE).await.assert_status(500);
}

#[laravel::test]
async fn replacing_the_table_empty_state_skips_the_default_heading_and_the_previous_setting() {
    let table = || {
        Table::new()
            .columns([TextColumn::new("name")])
            .records(|_, _| async { Ok(Vec::new()) })
            .empty_state_heading(|_: Context| async { Err(laravel::Error::msg("unused heading")) })
    };
    let tables = [
        table()
            .empty_state(|_, _: EmptyState| async { Ok(Text::new("Old")) })
            .empty_state(Text::new("Fixed")),
        table()
            .key("custom")
            .empty_state(Text::new("Old"))
            .empty_state(|_, _: EmptyState| async { Ok(Text::new("Dynamic")) }),
    ];
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content(tables)])]);
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.content", "Fixed")
        .equals("page.schema.1.schema.0.schema.0.props.content", "Dynamic");
}

#[laravel::test]
async fn records_receive_the_effective_named_sort_and_only_unmatched_sorts_get_a_control() {
    let table = Table::new()
        .columns([
            TextColumn::new("name").sortable(["last_name", "first_name"]),
            TextColumn::new("priority").state("Normal"),
            TextColumn::new("disabled").state("Hidden").sortable(false),
            TextColumn::new("conditional").sortable(|_: &Context| false),
        ])
        .sort("priority")
        .sort("disabled")
        .sort("conditional")
        .sort("urgentFirst")
        .default_sort("urgentFirst")
        .default_sort_direction(Direction::Desc)
        .records(|_, options| async move {
            let order = format!("{}:{:?}", options.sort.unwrap(), options.direction);
            Ok(vec![Record::new("7".to_owned(), [("name", order.into())])])
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let read = |arguments| {
        app.post(common::PAGE)
            .json(common::call("table", "getRecords", arguments, json!({})))
    };
    for (arguments, order) in [
        (json!({}), "urgentFirst:Desc"),
        (json!({"sort":"priority"}), "priority:Asc"),
        (json!({"sort":"name"}), "name:Asc"),
        (json!({"sort":"urgentFirst"}), "urgentFirst:Asc"),
    ] {
        read(arguments)
            .await
            .assert_ok()
            .assert_json_path("result.records.0.cells.0.props.state", order)
            .assert_json_path("result.columns.1.sortable", true)
            .assert_json_path("result.columns.2.sortable", false)
            .assert_json_path("result.columns.3.sortable", false)
            .assert_json_path(
                "result.sorts",
                json!([{"name":"urgentFirst", "label":"Urgent first"}]),
            );
    }
    for sort in ["disabled", "conditional", "last_name"] {
        read(json!({"sort":sort})).await.assert_status(422);
    }
}

#[laravel::test]
async fn a_standalone_table_supplies_the_validated_selection_and_keeps_its_local_filter_state() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&calls);
    let table = Table::new()
        .columns((
            TextColumn::new("name").label("Project").sortable(true),
            Column::custom("status", "status-column")
                .format_state_using(|_, state| async move { Ok(json!(state == "open")) })
                .props(|_, state| async move { Ok(json!({"active":state})) }),
            TextColumn::new("caption").state(|_: Context, record: Record<String>| async move {
                Ok(json!(format!("Project {}", record.key)))
            }),
        ))
        .filters([SelectFilter::new("status").options(move |_: &Context| {
            counter.fetch_add(1, Ordering::Relaxed);
            [("open", "Open"), ("closed", "Closed")]
        })])
        .default_sort("name")
        .default_sort_direction(Direction::Desc)
        .paginated([2, 5])
        .records(|context, options| async move {
            assert_eq!(
                context.state().get_string("status").as_deref(),
                Some("draft")
            );
            assert_eq!(options.filters["status"], "open");
            assert_eq!(options.sort.as_deref(), Some("name"));
            assert!(matches!(options.direction, Direction::Desc));
            assert_eq!((options.page, options.per_page), (2, 2));
            let record = Record::new(
                "9007199254740993".to_owned(),
                [
                    ("name", "Oak".into()),
                    ("status", "open".into()),
                    ("private", "not a cell".into()),
                ],
            );
            Ok(Paginator::new(
                vec![record],
                3,
                options.per_page,
                options.page,
            ))
        });
    let app = common::form_app(Form::new("settings").schema((TextInput::new("status"), table)));
    app.post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({"page":2, "filters":{"status":"open"}}),
            json!({"status":"draft"}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.total", 3)
        .assert_dont_see("emptyState")
        .assert_json_path("result.records.0.key", "9007199254740993")
        .assert_json_path(
            "result.records.0.cells.1.props",
            json!({"state":true, "active":true}),
        )
        .assert_json_path(
            "result.records.0.cells.2.props.state",
            "Project 9007199254740993",
        )
        .assert_dont_see("not a cell");
    assert_eq!(calls.load(Ordering::Relaxed), 1);
    app.post(common::PAGE)
        .json(common::call(
            "settings.table",
            "getRecords",
            json!({"filters":{"status":"invalid"}}),
            json!({}),
        ))
        .await
        .assert_status(422);
    assert_eq!(calls.load(Ordering::Relaxed), 2);
}

#[laravel::test]
async fn only_final_cell_values_outside_the_safe_integer_range_are_sent_as_text() {
    let table = Table::new()
        .columns((
            TextColumn::new("amount").format_state_using(|_, state| async move {
                assert_eq!(state.as_u64(), Some(u64::MAX));
                Ok(json!(i64::MIN))
            }),
            Column::custom("count", "counter").state(u64::MAX),
            TextColumn::new("boundary").state(-9_007_199_254_740_991_i64),
        ))
        .records(|_, _| async {
            Ok(vec![Record::new(
                "invoice".to_owned(),
                [("amount", u64::MAX.into())],
            )])
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.records.0.cells.0.props.state",
            i64::MIN.to_string(),
        )
        .equals(
            "page.schema.0.props.records.0.cells.1.props.state",
            u64::MAX.to_string(),
        )
        .equals(
            "page.schema.0.props.records.0.cells.2.props.state",
            -9_007_199_254_740_991_i64,
        );
}

#[laravel::test]
async fn text_column_callbacks_read_the_row_and_each_description_position_is_replaced_separately() {
    let table = Table::new()
        .columns([
            TextColumn::new("customer")
                .requires(["company", "email"])
                .default(|_: Context, record: Record<String>| async move {
                    Ok(record.attributes["company"].clone())
                })
                .placeholder(|context: Context| async move {
                    Ok(format!(
                        "No customer for {}",
                        context.column_record().unwrap().key
                    ))
                })
                .description(|context: Context| async move {
                    let email = context.column_record().unwrap().attributes["email"].clone();
                    Ok(HtmlString::new(format!(
                        "<em>{}</em>",
                        email.as_str().unwrap()
                    )))
                }),
            TextColumn::new("notes")
                .default("Nothing yet")
                .limit(4)
                .without_limit()
                .description_above("Draft")
                .description("Pending")
                .description_above("Internal")
                .description(""),
        ])
        .records(|_, _| async {
            Ok(["a", "b", "c"]
                .into_iter()
                .zip([
                    (json!("Ada"), json!("Acme")),
                    (Value::Null, json!("Initech")),
                    (json!(""), Value::Null),
                ])
                .map(|(key, (customer, company))| {
                    Record::new(
                        key.to_owned(),
                        [
                            ("customer", customer),
                            ("company", company),
                            ("email", json!(format!("{key}@example.test"))),
                            ("notes", Value::Null),
                        ],
                    )
                })
                .collect::<Vec<_>>())
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let response = app
        .get(common::PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let records = &response["props"]["page"]["schema"][0]["props"]["records"];
    let cell = |record: usize, column: usize| records[record]["cells"][column]["props"].clone();
    assert_eq!(
        cell(0, 0),
        json!({"state": "Ada", "descriptionBelow": {"html": "<em>a@example.test</em>", "plain": "a@example.test"}})
    );
    assert_eq!(cell(1, 0)["state"], "Initech");
    assert_eq!(cell(1, 0)["descriptionBelow"]["plain"], "b@example.test");
    assert_eq!(
        cell(2, 0),
        json!({"state": null, "placeholder": "No customer for c"})
    );
    assert_eq!(
        cell(0, 1),
        json!({"state": "Nothing yet", "descriptionAbove": "Internal"})
    );
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
enum PaymentStatus {
    Paid,
    Pending,
}

impl HasLabel for PaymentStatus {
    fn label(&self) -> String {
        match self {
            Self::Paid => "Settled",
            Self::Pending => "Awaiting payment",
        }
        .to_owned()
    }

    fn color(&self) -> Option<Color> {
        matches!(self, Self::Paid).then_some(Color::Success)
    }

    fn icon(&self) -> Option<String> {
        matches!(self, Self::Paid).then(|| "heroicon-check".to_owned())
    }
}

#[derive(Serialize)]
struct Payment {
    status: PaymentStatus,
    paid: bool,
    paid_at_checkout: u8,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum PaymentAttribute {
    Status,
}

impl Attributes for PaymentAttribute {
    fn attribute(self) -> Attribute {
        Attribute::field("status", |payment: &Payment| &payment.status)
    }
}

#[derive(Clone, Copy, Serialize)]
enum Brand {
    #[serde(rename = "#ef4444")]
    Red,
    #[serde(rename = "oklch(70% 0.1 200)")]
    Teal,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum LabelAttribute {
    Color,
}

impl Attributes for LabelAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("color").label("Label color").sortable(true)
    }
}

#[laravel::test]
async fn icon_columns_show_enum_icons_and_the_check_or_cross_only_for_boolean_values() {
    let table = Table::new()
        .columns((
            IconColumn::from_attribute(PaymentAttribute::Status),
            IconColumn::new("paid"),
            IconColumn::new("paid_at_checkout"),
        ))
        .records(|_, _| async {
            let payments = [
                ("a", PaymentStatus::Paid, true, 1),
                ("b", PaymentStatus::Pending, false, 0),
            ];
            let mut records = Vec::new();
            for (key, status, paid, paid_at_checkout) in payments {
                let payment = Payment {
                    status,
                    paid,
                    paid_at_checkout,
                };
                let Value::Object(attributes) = serde_json::to_value(payment)? else {
                    unreachable!("a payment serializes as an object");
                };
                records.push(Record::new(key.to_owned(), attributes));
            }
            Ok(records)
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let response = app
        .get(common::PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let cells: Vec<_> = response["props"]["page"]["schema"][0]["props"]["records"]
        .as_array()
        .unwrap()
        .iter()
        .flat_map(|record| record["cells"].as_array().unwrap())
        .map(|cell| &cell["props"])
        .collect();
    assert_eq!(
        cells,
        [
            &json!({"items": [{"state": "Settled", "icon": "heroicon-check", "color": "success"}]}),
            &json!({"items": [{"state": true, "boolean": true}]}),
            &json!({"items": []}),
            &json!({"items": []}),
            &json!({"items": [{"state": false, "boolean": true}]}),
            &json!({"items": []}),
        ]
    );
}

#[laravel::test]
async fn color_columns_take_an_attributes_label_and_sorting_and_read_enum_colors_lists_and_the_row()
{
    let table = Table::new()
        .key("labels")
        .columns((
            TextColumn::new("name"),
            ColorColumn::from_attribute(LabelAttribute::Color)
                .copyable(true)
                .tooltip(|context: Context| async move {
                    let record = context.column_record().expect("the row");
                    Ok(format!(
                        "{}: {}",
                        record.attributes["name"].as_str().unwrap_or_default(),
                        context.column_state().as_str().unwrap_or_default()
                    ))
                }),
            ColorColumn::new("palette").placeholder("No palette"),
        ))
        .records(|_, options| async move {
            let mut labels = vec![
                Record::new(
                    "1".to_owned(),
                    [
                        ("name", json!("Bug")),
                        ("color", json!(Brand::Red)),
                        (
                            "palette",
                            json!([json!(Brand::Red), json!(" "), json!(Brand::Teal)]),
                        ),
                    ],
                ),
                Record::new(
                    "2".to_owned(),
                    [
                        ("name", json!("Idea")),
                        ("color", json!(Brand::Teal)),
                        ("palette", json!([])),
                    ],
                ),
            ];
            if options.sort.as_deref() == Some("color")
                && matches!(options.direction, Direction::Desc)
            {
                labels.reverse();
            }
            Ok(labels)
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);

    let response = app
        .post(common::PAGE)
        .json(common::call(
            "labels",
            "getRecords",
            json!({"sort": "color", "direction": "desc"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    let result = &response["result"];
    assert_eq!(result["columns"][1]["label"], "Label color");
    assert_eq!(result["records"][0]["key"], "2");
    assert_eq!(
        result["records"][1]["cells"][1]["props"],
        json!({"state": "#ef4444", "tooltip": "Bug: #ef4444", "copyable": true, "copyMessage": "Copied"})
    );
    assert_eq!(
        result["records"][1]["cells"][2]["props"],
        json!({"state": null, "items": [{"state": "#ef4444"}, {"state": null}, {"state": "oklch(70% 0.1 200)"}]})
    );
    assert_eq!(
        result["records"][0]["cells"][2]["props"],
        json!({"state": null, "placeholder": "No palette"})
    );

    page(&app, common::PAGE)
        .await
        .table("labels")
        .assert_table_column_state_set("palette", json!(["#ef4444", null, "oklch(70% 0.1 200)"]), 1)
        .assert_table_column_state_set("color", "oklch(70% 0.1 200)", 2);
}

#[laravel::test]
async fn a_standalone_table_requires_a_paginator_exactly_when_paginated() {
    let tables = [
        Table::new()
            .key("paged")
            .columns([TextColumn::new("name")])
            .paginated([10])
            .records(|_, _| async { Ok(Vec::new()) }),
        Table::new()
            .key("all")
            .columns([TextColumn::new("name")])
            .records(|_, _| async { Ok(Paginator::new(Vec::new(), 0, 10, 1)) }),
    ];
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content(tables)])]);
    for key in ["paged", "all"] {
        app.post(common::PAGE)
            .json(common::call(key, "getRecords", json!({}), json!({})))
            .await
            .assert_status(500);
    }
}

#[laravel::test]
async fn mounted_tables_use_shared_display_settings_and_hidden_tables_cannot_load_records() {
    let table = || Table::new().columns([TextColumn::new("name")]);
    let tables = [
        table()
            .key("private")
            .hidden(true)
            .records::<_, Vec<_>>(|_, _| async { panic!("hidden table loaded") }),
        table()
            .hidden(true)
            .visible(true)
            .column_span_full()
            .id("projects")
            .extra_attributes([("data-kind", "recent")])
            .records(|_, _| async { Ok(Vec::new()) }),
    ];
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content(tables)])]);
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.hidden", true)
        .equals("page.schema.1.key", "table")
        .equals("page.schema.1.columnSpan", json!({"default":"full"}))
        .equals(
            "page.schema.1.props.extraAttributes",
            json!({"id":"projects","data-kind":"recent"}),
        );
    app.post(common::PAGE)
        .json(common::call("private", "getRecords", json!({}), json!({})))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn column_layout_settings_resolve_once_per_table_without_a_record() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&calls);
    let table = Table::new()
        .columns((
            TextColumn::new("total")
                .alignment(move |context: Context| {
                    let counted = Arc::clone(&counted);
                    async move {
                        assert!(context.column_record().is_none() && context.row_loop().is_none());
                        counted.fetch_add(1, Ordering::SeqCst);
                        Ok(Alignment::End)
                    }
                })
                .vertical_alignment(|_: Context| async { Ok(VerticalAlignment::End) })
                .width(|_: Context| async { Ok("80px".to_owned()) })
                .grow(true)
                .header_tooltip(|_: Context| async { Ok("About total".to_owned()) }),
            TextColumn::new("status")
                .align_center()
                .align_start()
                .vertically_align_end()
                .vertically_align_center()
                .width(120)
                .width("")
                .header_tooltip("")
                .grow(true),
            ColumnGroup::new("Amounts")
                .label(|_: Context| async { Ok("1 amounts".to_owned()) })
                .columns([TextColumn::new("tax")
                    .align_end()
                    .alignment(Alignment::Start)])
                .alignment(|_: Context| async { Ok(Alignment::End) }),
        ))
        .records(|_, _| async {
            Ok(vec![
                Record::new("a".to_owned(), [("total", json!(5))]),
                Record::new("b".to_owned(), [("total", json!(6))]),
            ])
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let response = app
        .post(common::PAGE)
        .json(common::call("table", "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["result"]["columns"],
        json!([
            {"name":"total", "label":"Total", "sortable":false, "alignment":"end",
                "verticalAlignment":"end", "width":"80px", "headerTooltip":"About total"},
            {"name":"status", "label":"Status", "sortable":false, "grow":true},
            {"name":"tax", "label":"Tax", "sortable":false, "group":0},
        ])
    );
    assert_eq!(
        response["result"]["columnGroups"],
        json!([{"label":"1 amounts", "alignment":"end"}])
    );
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn a_columns_layout_lists_the_columns_of_a_group_without_its_heading() {
    let table = Table::new()
        .columns((
            Stack::new([TextColumn::new("number")]),
            ColumnGroup::new("Amounts").columns([TextColumn::new("total").align_end()]),
        ))
        .records(|_, _| async {
            Ok(vec![Record::new(
                "a".to_owned(),
                [("number", json!("A-1")), ("total", json!(5))],
            )])
        });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let response = app
        .post(common::PAGE)
        .json(common::call("table", "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["result"]["columns"][1],
        json!({"name":"total", "label":"Total", "sortable":false})
    );
    assert!(response["result"].get("columnGroups").is_none());
    assert_eq!(
        response["result"]["records"][0]["layout"][1],
        json!({"name":"total"})
    );
}
