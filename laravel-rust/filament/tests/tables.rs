//! Application-supplied tables work without model or database integration.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::forms::{Form, TextInput};
use filament::resources::Record;
use filament::resources::filters::SelectFilter;
use filament::tables::{Column, Direction, Table, TextColumn};
use filament::{Context, Page, Panel};
use laravel::pagination::Paginator;
use laravel::testing::prelude::*;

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
        .filters([SelectFilter::new("status")
            .options(move |_: &Context| {
                counter.fetch_add(1, Ordering::Relaxed);
                [("open", "Open"), ("closed", "Closed")]
            })
            .into()])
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
            let record = Record {
                key: "9007199254740993".to_owned(),
                attributes: [
                    ("name".to_owned(), "Oak".into()),
                    ("status".to_owned(), "open".into()),
                    ("private".to_owned(), "not a cell".into()),
                ]
                .into_iter()
                .collect(),
            };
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
            Ok(vec![Record {
                key: "invoice".to_owned(),
                attributes: [("amount".to_owned(), u64::MAX.into())]
                    .into_iter()
                    .collect(),
            }])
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
