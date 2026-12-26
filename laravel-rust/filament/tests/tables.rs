//! Application-supplied tables work without model or database integration.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::Action;
use filament::forms::{Checkbox, Form, Hidden, Repeater, TextInput};
use filament::query_builder::{
    Constraint, EqualsOperator, Operator, OperatorContext, TextConstraint,
};
use filament::resources::Record;
use filament::resources::filters::{Filter, Indicator, QueryBuilder, SelectFilter};
use filament::schemas::{EmptyState, Method, Section, Text};
use filament::tables::{Column, Direction, Table, TextColumn};
use filament::{Color, Context, Page, Panel};
use laravel::pagination::Paginator;
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;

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
