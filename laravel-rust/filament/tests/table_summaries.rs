//! Summaries of standalone tables, resource lists and API reads.
#![cfg(feature = "database")]

#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
mod common;

use std::collections::BTreeMap;
use std::future::ready;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::Action;
use filament::resources::{Attribute, Record, RecordList, Resource};
use filament::tables::summarizers::{Average, Count, Range, Sum, Summarizer, SummaryScope};
use filament::tables::{Group, PaginationMode, Table, TextColumn};
use filament::{Attribute as RecordAttribute, Attributes, Context, Page, Panel};
use laravel::auth::{Access, Authenticatable, Authenticate, RememberToken, RequestGuard};
use laravel::db::{self, Builder, Direction, Expr, values};
use laravel::hash::PasswordHash;
use laravel::http::Request;
use laravel::model::{BelongsTo, Users, model};
use laravel::testing::prelude::*;
use laravel::{Application, Enum};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

db::migrations!(fn migrations = "tests/fixtures/resources");

#[model]
struct Project {
    id: u64,
    #[serde(skip)]
    organization_id: i64,
    active: bool,
    name: String,
    status: String,
    budget: i64,
}

#[model]
#[derive(Default, Authenticatable)]
struct User {
    id: i64,
    email: String,
    organization_id: i64,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

/// Projects that read their organization, for related summaries.
#[model(table = "projects")]
struct OwnedProject {
    id: u64,
    #[serde(skip)]
    organization_id: i64,
    name: String,
    #[belongs_to]
    organization: BelongsTo<Organization>,
}

#[model]
struct Organization {
    id: i64,
    marker: i64,
}

/// Links between projects and members, which may repeat a project.
#[model(table = "summary_memberships")]
struct Membership {
    id: u64,
    project_id: u64,
    role: String,
    hours: i64,
}

/// Rows whose columns are reserved words.
#[model(table = "summary_entries")]
struct Entry {
    id: u64,
    group: Option<String>,
    order: i64,
}

fn member(id: i64, organization_id: i64) -> User {
    User {
        id,
        email: format!("member{id}@example.com"),
        organization_id,
        ..User::default()
    }
}

fn table_app(panel: Panel) -> Application {
    let app = common::configure([panel]).with_auth(|auth, _| {
        auth.session::<Users<User>>();
    });
    #[cfg(feature = "agents")]
    let app = app.with_routing(|routing, _| {
        routing.web(|route| {
            route.post("/assistant", assistant);
        });
    });
    app.with_migrations(migrations()).create()
}

#[cfg(feature = "agents")]
async fn assistant(request: Request) -> laravel::Result<laravel::http::Response> {
    agent_tools::handle(request, "admin").await
}

async fn seed() -> laravel::Result<()> {
    let cases: Value = serde_json::from_str(include_str!("../../../conformance/reads.json"))?;
    for project in cases["projects"].as_array().expect("projects") {
        db::table("projects")
            .insert(values! {
                id: project["id"].as_u64().expect("key"),
                organization_id: project["organization_id"].as_i64().expect("tenant"),
                active: project["active"].as_bool().expect("active"),
                name: project["name"].as_str().expect("name"),
                status: project["status"].as_str().expect("status"),
                budget: project["budget"].as_i64().expect("budget"),
            })
            .await?;
    }
    Ok(())
}

fn app(table: Table) -> Application {
    table_app(Panel::new("admin").pages([Page::new("settings").content([table.key("orders")])]))
}

async fn read(app: &Application, arguments: Value) -> Value {
    app.post(common::PAGE)
        .acting_as(&member(1, 7))
        .json(common::call("orders", "getRecords", arguments, json!({})))
        .await
        .assert_ok()
        .json()["result"]
        .take()
}

async fn render(table: Table, arguments: Value) -> Value {
    let app = app(table);
    app.scope(seed).await.expect("seed projects");
    read(&app, arguments).await
}

fn projects() -> Table {
    Table::new()
        .query(Project::query().filter(Project::organization_id.eq(7)))
        .columns([
            TextColumn::new(Project::name).searchable(true),
            TextColumn::new(Project::status),
            TextColumn::new(Project::budget),
        ])
        .default_sort(Project::name)
}

fn status(status: &'static str) -> impl Fn(&Context, Builder<Project>) -> Builder<Project> {
    move |_, query| query.filter(Project::status.eq(status))
}

/// The formatted state, or range, of each summary by column.
fn values(summary: &Value) -> Value {
    let columns = summary["columns"].as_object().expect("summary columns");
    Value::Object(
        columns
            .iter()
            .map(|(column, items)| {
                let items = items.as_array().expect("column summaries").iter();
                let states = items.map(|item| item.get("state").unwrap_or(&item["range"]).clone());
                (column.clone(), Value::Array(states.collect()))
            })
            .collect::<Map<_, _>>(),
    )
}

fn keys(result: &Value) -> Value {
    let records = result["records"].as_array().expect("records").iter();
    records.map(|record| record["key"].clone()).collect()
}

/// The key and values of each group summary, independent of database NULL ordering.
fn group_values(result: &Value) -> Value {
    let groups = result["groupSummaries"]
        .as_array()
        .expect("group summaries");
    let mut groups: Vec<_> = groups.iter().collect();
    groups.sort_by(|left, right| left["key"].as_str().cmp(&right["key"].as_str()));
    groups
        .iter()
        .map(|group| json!([group["key"], values(group)]))
        .collect()
}

fn groups(result: &Value) -> Value {
    let groups = result["groupSummaries"]
        .as_array()
        .expect("group summaries");
    groups
        .iter()
        .map(|group| json!([group["key"], group["heading"], values(group)]))
        .collect()
}

#[laravel::test]
async fn a_standalone_table_matches_the_shared_table_summary_cases() {
    let cases: Vec<Value> =
        serde_json::from_str(include_str!("../../../conformance/table-summaries.json"))
            .expect("table summary cases");
    for case in cases {
        let mode = if case["mode"] == "cursor" {
            PaginationMode::Cursor
        } else {
            PaginationMode::Default
        };
        let table = projects().paginated([2, 5]).pagination_mode(mode).list(
            RecordList::new()
                .groups([Project::status])
                .summarize(
                    Project::budget,
                    (Sum::new(), Average::new(), Count::new(), Range::new()),
                )
                .summarize(
                    Project::status,
                    Count::new().id("open").label("Open").query(status("open")),
                ),
        );
        let result = render(table, case["arguments"].clone()).await;
        assert_eq!(keys(&result), case["keys"], "{case}");
        assert_eq!(result.get("summaries"), case.get("summaries"), "{case}");
        assert_eq!(
            result.get("groupSummaries"),
            case.get("groupSummaries"),
            "{case}"
        );
    }
}

#[laravel::test]
async fn summaries_keep_zero_empty_narrowed_and_custom_values_distinct() {
    let table = projects().paginated([10]).list(
        RecordList::new().summarize(
            Project::budget,
            (
                Sum::new()
                    .id("closed")
                    .query(status("closed"))
                    .placeholder("None"),
                Sum::new()
                    .id("void")
                    .query(status("void"))
                    .placeholder("None"),
                Count::new().id("void_count").query(status("void")),
                Average::new().id("hidden").hidden(true),
                Summarizer::new()
                    .id("highest")
                    .label("Highest")
                    .using(|_, query: Builder<Project>, column| async move {
                        query.max::<i64>(column).await
                    })
                    .prefix("$"),
            ),
        ),
    );
    let result = render(table, json!({})).await;
    assert_eq!(
        values(&result["summaries"]["all"]),
        json!({"budget": ["10", "None", "0", "$90"]})
    );
    assert_eq!(result["summaries"]["all"]["heading"], "Summary");
    assert_eq!(
        result["summaries"]["all"]["columns"]["budget"][3]["label"],
        "Highest"
    );
    assert!(result["summaries"].get("page").is_none());

    // A `query()` callback may only add conditions, not limit, join or group the records.
    let widened = projects().paginated([10]).list(
        RecordList::new().summarize(
            Project::budget,
            Sum::new()
                .id("limited")
                .query(|_, query: Builder<Project>| {
                    query.filter(Project::status.eq("open")).limit(1)
                }),
        ),
    );
    let app = app(widened);
    app.scope(seed).await.expect("seed projects");
    app.post(common::PAGE)
        .acting_as(&member(1, 7))
        .json(common::call("orders", "getRecords", json!({}), json!({})))
        .await
        .assert_status(500);
}

#[laravel::test]
async fn summaries_format_with_locales_money_and_markup() {
    let table = projects().paginated([10]).list(
        RecordList::new().summarize(
            Project::budget,
            (
                Sum::new()
                    .id("money")
                    .money("EUR")
                    .money_divide_by(10)
                    .money_locale("de"),
                Average::new()
                    .id("rounded")
                    .query(|_, query: Builder<Project>| {
                        query
                            .filter(Project::budget.gt(0))
                            .filter(Project::budget.lt(90))
                    })
                    .numeric_decimal_places(1)
                    .numeric_locale("de"),
                Sum::new()
                    .id("html")
                    .format_state_using(|_, state| {
                        format!("<b>{state}</b><script>alert(1)</script>")
                    })
                    .html(true),
                Sum::new()
                    .id("empty")
                    .query(status("void"))
                    .html(true)
                    .placeholder("—"),
            ),
        ),
    );
    let result = render(table, json!({})).await;
    let summaries = &result["summaries"]["all"]["columns"]["budget"];
    assert_eq!(summaries[0]["state"], "24,00\u{a0}€");
    assert_eq!(summaries[1]["state"], "37,5");
    assert_eq!(
        summaries[2],
        json!({"label": "Sum", "state": "<b>240</b><script>alert(1)</script>", "html": true})
    );
    assert_eq!(summaries[3]["state"], "—");
}

#[laravel::test]
async fn empty_ranges_show_the_placeholder_and_minimal_ranges_add_the_prefix() {
    let table = projects().paginated([10]).list(
        RecordList::new()
            .summarize(
                Project::budget,
                Range::new()
                    .id("none")
                    .query(status("void"))
                    .placeholder("—"),
            )
            .summarize(
                Project::status,
                Range::new()
                    .id("statuses")
                    .minimal_textual_difference()
                    .prefix("#"),
            ),
    );
    let result = render(table, json!({})).await;
    assert_eq!(
        values(&result["summaries"]["all"]),
        json!({"budget": ["—"], "status": [["#c", "#o"]]})
    );
}

#[laravel::test]
async fn simple_and_cursor_pages_summarize_only_the_page_unless_the_table_opts_in() {
    for mode in [PaginationMode::Simple, PaginationMode::Cursor] {
        let list = || {
            RecordList::new()
                .pagination_mode(mode)
                .summarize(Project::budget, Sum::new())
        };
        let result = render(projects().paginated([2]).list(list()), json!({})).await;
        let summaries = result["summaries"].as_object().expect("summaries");
        assert_eq!(summaries.keys().collect::<Vec<_>>(), ["page"]);
        assert_eq!(summaries["page"]["heading"], "This page");
        // Ash and Elm come first by name.
        assert_eq!(values(&summaries["page"]), json!({"budget": ["50"]}));

        let opted_in = projects()
            .paginated([2])
            .summaries_all_table_condition(true)
            .list(list());
        let result = render(opted_in, json!({})).await;
        assert_eq!(
            values(&result["summaries"]["all"]),
            json!({"budget": ["240"]})
        );

        // A standalone table's choice overrides its list.
        let disabled = projects()
            .paginated([2])
            .summaries_page_condition(false)
            .list(list().summaries_page_condition(true));
        let result = render(disabled, json!({})).await;
        assert!(result.get("summaries").is_none());
    }
}

#[laravel::test]
async fn summaries_cover_only_what_the_search_matches_under_visible_columns() {
    let table = Table::new()
        .query(Project::query().filter(Project::organization_id.eq(7)))
        .columns([
            TextColumn::new(Project::name).searchable(true),
            TextColumn::new(Project::budget),
            TextColumn::new(Project::status).toggleable(true),
        ])
        .paginated([10])
        .list(
            RecordList::new()
                .summarize(Project::budget, Sum::new())
                .summarize(Project::status, Count::new()),
        );
    let result = render(
        table,
        json!({
            "search": "Oak",
            "columnManager": {"reordered": false, "columns": [{"name": "status", "visible": false}]},
        }),
    )
    .await;
    assert_eq!(
        values(&result["summaries"]["all"]),
        json!({"budget": ["180"]})
    );
}

#[laravel::test]
async fn group_summaries_follow_the_last_record_or_appear_in_the_header() {
    let table = |header| {
        projects().paginated([3]).list(
            RecordList::new()
                .groups([Group::new(Project::status).summaries_in_header(header)])
                .default_group(Project::status)
                .summarize(Project::budget, Sum::new()),
        )
    };
    let trailing = render(table(false), json!({})).await;
    assert_eq!(keys(&trailing), json!(["4", "6", "3"]));
    // The open group continues on the next page, so its summary waits for it.
    assert_eq!(
        groups(&trailing),
        json!([["closed", "closed summary", {"budget": ["10"]}]])
    );
    assert!(trailing.get("summariesInHeader").is_none());

    let header = render(table(true), json!({})).await;
    assert_eq!(header["summariesInHeader"], true);
    assert_eq!(
        groups(&header),
        json!([
            ["closed", "closed summary", {"budget": ["10"]}],
            ["open", "open summary", {"budget": ["230"]}],
        ])
    );

    let next = render(table(false), json!({"page": 2})).await;
    assert_eq!(keys(&next), json!(["1", "5", "8"]));
    assert_eq!(
        groups(&next),
        json!([["open", "open summary", {"budget": ["230"]}]])
    );
}

#[laravel::test]
async fn blank_group_keys_share_the_summary_of_the_null_group() {
    let highest = Summarizer::new()
        .id("highest")
        .using(|_, query: Builder<Project>, column| async move { query.max::<i64>(column).await });
    let list = RecordList::new()
        .groups([Project::status])
        .summarize(Project::budget, (Sum::new(), highest));
    let app = app(projects().paginated([10]).list(list));
    app.scope(async || {
        seed().await?;
        for (id, name, status, budget) in [(9_u64, "Yew", "", 5_i64), (10, "Zed", " ", 7)] {
            db::table("projects")
                .insert(values! {
                    id: id, organization_id: 7, active: true, name: name, status: status,
                    budget: budget,
                })
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("seed projects");

    let result = read(&app, json!({"grouping": "status"})).await;
    assert_eq!(
        group_values(&result),
        json!([
            [null, {"budget": ["12", "7"]}],
            ["closed", {"budget": ["10", "10"]}],
            ["open", {"budget": ["230", "90"]}],
        ])
    );
}

#[laravel::test]
async fn groups_with_a_custom_key_summarize_by_their_group_query() {
    let list = || {
        let status = |record: &Record<String>| {
            record.attributes["status"]
                .as_str()
                .unwrap_or_default()
                .to_owned()
        };
        RecordList::new()
            .groups([Group::new(Project::status)
                .get_key_from_record_using(move |_: &Context, record| status(record).to_lowercase())
                .get_title_from_record_using(move |_: &Context, record| {
                    let name = record.attributes["name"].as_str().unwrap_or_default();
                    format!("{} from {name}", status(record))
                })
                .order_query_using(|_, query: Builder<Project>, direction| {
                    query.order_by(Expr::from(db::raw!("lower(status)")).order(direction))
                })
                .group_query_using(|_| Expr::from(db::raw!("lower(projects.status)")))])
            .default_group(Project::status)
            .summarize(
                Project::budget,
                (
                    Sum::new(),
                    Summarizer::new().id("highest").using(
                        |_, query: Builder<Project>, column| async move {
                            query.max::<i64>(column).await
                        },
                    ),
                ),
            )
    };
    let seeded = async |table: Table| {
        let app = app(table);
        app.scope(async || {
            seed().await?;
            db::table("projects")
                .insert(values! {
                    id: 9, organization_id: 7, active: true, name: "Yew", status: "OPEN", budget: 5,
                })
                .await?;
            Ok::<_, laravel::Error>(())
        })
        .await
        .expect("seed projects");
        read(&app, json!({})).await
    };
    let groups_only = seeded(projects().paginated([10]).groups_only(true).list(list())).await;
    assert_eq!(
        groups(&groups_only),
        json!([
            ["closed", "closed from Fir", {"budget": ["10", "10"]}],
            ["open", "open from Oak", {"budget": ["235", "90"]}],
        ])
    );
    let records = seeded(projects().paginated([10]).list(list())).await;
    assert_eq!(
        group_values(&records),
        json!([
            ["closed", {"budget": ["10", "10"]}],
            ["open", {"budget": ["235", "90"]}],
        ])
    );
}

#[laravel::test]
async fn joined_lists_summarize_each_pivot_link_once() {
    let table = Table::new()
        .query(
            Membership::query()
                .join(
                    "projects",
                    Project::id.expr().eq(Membership::project_id.expr()),
                )
                .filter(Project::organization_id.eq(7)),
        )
        .columns([
            TextColumn::new(Membership::role),
            TextColumn::new(Membership::hours),
        ])
        .list(
            RecordList::new()
                .groups([Membership::role])
                .default_group(Membership::role)
                .summarize(Membership::hours, (Sum::new(), Count::new())),
        );
    let app = app(table);
    app.scope(async || {
        seed().await?;
        db::default_connection()?
            .schema()
            .create("summary_memberships", |table| {
                table.id();
                table.big_integer("project_id");
                table.string("role");
                table.big_integer("hours");
            })
            .await?;
        // Links 1 and 2 repeat project 1, and project 2 belongs to another organization.
        let links = [
            (1_u64, 1_u64, "lead", 5_i64),
            (2, 1, "lead", 3),
            (3, 3, "member", 2),
            (4, 2, "lead", 100),
        ];
        for (id, project_id, role, hours) in links {
            db::table("summary_memberships")
                .insert(values! { id: id, project_id: project_id, role: role, hours: hours })
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("seed memberships");
    let result = read(&app, json!({})).await;
    assert_eq!(
        values(&result["summaries"]["all"]),
        json!({"hours": ["10", "3"]})
    );
    assert_eq!(
        group_values(&result),
        json!([["lead", {"hours": ["8", "2"]}], ["member", {"hours": ["2", "1"]}]])
    );
}

#[laravel::test]
async fn summaries_quote_reserved_group_and_summary_columns() {
    let table = Table::new()
        .query(Entry::query())
        .columns([TextColumn::new(Entry::group), TextColumn::new(Entry::order)])
        .list(
            RecordList::new()
                .groups([Entry::group])
                .default_group(Entry::group)
                .summarize(
                    Entry::order,
                    Sum::new().query(|_, query: Builder<Entry>| query.filter(Entry::order.gt(2))),
                ),
        );
    let app = app(table);
    app.scope(async || {
        db::default_connection()?
            .schema()
            .create("summary_entries", |table| {
                table.id();
                table.string("group").nullable();
                table.big_integer("order");
            })
            .await?;
        for (id, order) in [(1_u64, 2_i64), (2, 3)] {
            db::table("summary_entries")
                .insert(values! { id: id, group: "a", order: order })
                .await?;
        }
        db::table("summary_entries")
            .insert(values! { id: 3_u64, order: 7_i64 })
            .await?;
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("seed entries");
    let result = read(&app, json!({})).await;
    assert_eq!(
        values(&result["summaries"]["all"]),
        json!({"order": ["10"]})
    );
    assert_eq!(
        group_values(&result),
        json!([[null, {"order": ["7"]}], ["a", {"order": ["3"]}]])
    );
}

#[laravel::test]
async fn tables_summarize_a_related_value_through_a_readable_to_one_relationship() {
    let projects = Resource::<OwnedProject, User>::new(OwnedProject::query)
        .modify_query_using(|user: &User, query| {
            query.filter(OwnedProject::organization_id.eq(user.organization_id))
        })
        .relationships([OwnedProject::organization])
        .list(
            RecordList::new()
                .paginated([10])
                .summarize("organization.marker", Sum::new()),
        )
        .table(|table| {
            table.columns([
                TextColumn::new(OwnedProject::name),
                TextColumn::new("organization.marker"),
            ])
        });
    let page = Page::new("settings").content([projects.get_table().key("orders")]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(async || {
        seed().await?;
        for (id, marker) in [(7_i64, 2_i64), (9, 100)] {
            db::table("organizations")
                .insert(values! {
                    id: id, name: "Acme", email: "acme@example.com", marker: marker,
                })
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("seed projects");
    let result = read(&app, json!({})).await;
    // Each of the caller's six projects counts its own organization once.
    assert_eq!(
        values(&result["summaries"]["all"]),
        json!({"organization.marker": ["12"]})
    );
}

#[laravel::test]
async fn a_resource_tables_summary_choice_applies_where_its_list_has_none() {
    let projects = Resource::<Project, User>::new(Project::query)
        .list(
            RecordList::new()
                .paginated([2])
                .summaries_all_table_condition(true)
                .summarize(Project::budget, Sum::new()),
        )
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Project::name),
                    TextColumn::new(Project::budget),
                ])
                .summaries_page_condition(false)
                .summaries_all_table_condition(false)
        });
    let page = Page::new("settings").content([projects.get_table().key("orders")]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await.expect("seed projects");
    let result = read(&app, json!({})).await;
    let summaries = result["summaries"].as_object().expect("summaries");
    assert_eq!(summaries.keys().collect::<Vec<_>>(), ["all"]);
}

#[test]
#[should_panic(expected = "not only digits")]
fn summary_ids_cannot_be_only_digits() {
    let _ = RecordList::<Context>::new().summarize(Project::budget, Sum::new().id("2026"));
}

#[laravel::test]
async fn a_linked_record_opens_from_a_groups_only_table() {
    let table = projects()
        .paginated([1])
        .groups_only(true)
        .record_actions([Action::new("inspect").url("/inspect")])
        .list(
            RecordList::new()
                .groups([Project::status])
                .default_group(Project::status)
                .summarize(Project::budget, Sum::new()),
        );
    let app = app(table);
    app.scope(seed).await.expect("seed projects");
    let record = app
        .post(common::PAGE)
        .acting_as(&member(1, 7))
        .json(common::call(
            "orders",
            "getRecord",
            json!({"key": "5", "linked": true}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json()["result"]["record"]["key"]
        .take();
    assert_eq!(record, json!("5"));
}

#[laravel::test]
async fn a_page_of_groups_shows_only_group_summaries() {
    let title = |_: &Context, record: &Record<String>| {
        let status = record.attributes["status"].as_str().unwrap_or_default();
        let mut characters = status.chars();
        characters.next().map_or_else(String::new, |first| {
            first.to_uppercase().chain(characters).collect()
        })
    };
    let table = projects().paginated([2]).groups_only(true).list(
        RecordList::new()
            .groups([Group::new(Project::status).get_title_from_record_using(title)])
            .default_group(Project::status)
            .default_group_direction(Direction::Desc)
            .summarize(
                Project::budget,
                (
                    Sum::new(),
                    Summarizer::new().id("highest").using(
                        |_, query: Builder<Project>, column| async move {
                            query.max::<i64>(column).await
                        },
                    ),
                    // A narrowed summary reads the groups on the page.
                    Sum::new()
                        .id("others")
                        .query(|_, query: Builder<Project>| query.filter(Project::name.ne("Oak"))),
                ),
            ),
    );
    let app = app(table);
    app.scope(async || {
        seed().await?;
        db::table("projects")
            .insert(values! {
                id: 9, organization_id: 7, active: true, name: "Yew", status: "void", budget: 0,
            })
            .await?;
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("seed projects");

    let first = read(&app, json!({})).await;
    assert_eq!(first["records"], json!([]));
    assert_eq!(first["groupsOnly"], true);
    assert_eq!(first["total"], 3);
    assert_eq!(
        groups(&first),
        json!([
            ["void", "Void", {"budget": ["0", "0", "0"]}],
            ["open", "Open", {"budget": ["230", "90", "50"]}],
        ])
    );
    assert_eq!(
        values(&first["summaries"]["all"]),
        json!({"budget": ["240", "90", "60"]})
    );
    // The database pages the groups, and still counts all of them.
    let second = read(&app, json!({"page": 2})).await;
    assert_eq!(second["total"], 3);
    assert_eq!(
        groups(&second),
        json!([["closed", "Closed", {"budget": ["10", "10", "10"]}]])
    );
    let empty = read(&app, json!({"search": "nothing"})).await;
    assert_eq!(empty["total"], 0);
    assert!(empty.get("groupSummaries").is_none());
    assert!(empty.get("summaries").is_none());
}

#[laravel::test]
async fn supplied_records_only_use_their_own_calculations() {
    let table = Table::new()
        .columns([TextColumn::new("amount")])
        .list(RecordList::new().summarize(
            "amount",
            (
                Sum::new(),
                Summarizer::new().id("total").label("Total").using_records(
                    |_, _, scope| async move {
                        Ok(match scope {
                            SummaryScope::All => 999,
                            SummaryScope::Page(records) => records
                                .iter()
                                .filter_map(|record| record.attributes["amount"].as_i64())
                                .sum(),
                        })
                    },
                ),
            ),
        ))
        .records(|_, _| async {
            Ok(vec![
                Record::new("1".to_owned(), [("amount", json!(3))]),
                Record::new("2".to_owned(), [("amount", json!(4))]),
            ])
        });
    let result = render(table, json!({})).await;
    assert_eq!(
        result["summaries"],
        json!({"all": {"heading": "Summary", "columns": {"amount": [{"label": "Total", "state": "999"}]}}})
    );
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum SummarizedAttribute {
    Status,
}

impl Attributes for SummarizedAttribute {
    fn attribute(self) -> RecordAttribute {
        match self {
            Self::Status => RecordAttribute::new(Project::status)
                .authorize_view(|_: Context| async { Ok(Access::allow()) }),
        }
    }
}

#[laravel::test]
async fn a_resource_summarizes_every_record_its_list_matches_for_other_callers() {
    let projects = Arc::new(
        Resource::<Project, User>::new(Project::query)
            .modify_query_using(|user: &User, query| {
                query.filter(Project::organization_id.eq(user.organization_id))
            })
            .attributes([
                Attribute::new(Project::name).searchable(true),
                Attribute::new(Project::budget),
                Attribute::from_attribute(SummarizedAttribute::Status),
            ])
            .list(
                RecordList::new()
                    .summarize(Project::budget, (Sum::new(), Count::new()))
                    .summarize(Project::status, Count::new().id("statuses")),
            ),
    );
    let app = table_app(Panel::new("admin").resources([projects.clone()]));
    let user = member(1, 7);
    app.scope(async || {
        seed().await?;
        assert_eq!(projects.summarize(&user, "budget_sum").await?, json!(240));
        assert_eq!(
            Value::Object(
                projects
                    .summarize(&user, ["budget_sum", "budget_count"])
                    .search("Oak")
                    .await?
            ),
            json!({"budget_sum": 180, "budget_count": 3})
        );
        // A per-record view decision can't apply to a total.
        assert!(projects.summarize(&user, "statuses").await.is_err());
        assert!(projects.summarize(&user, "unknown").await.is_err());
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("resource summaries");
}

#[laravel::test]
async fn summaries_run_a_fixed_number_of_queries_regardless_of_the_page_size() {
    let table = |size: u64, groups_only: bool, custom: bool| {
        let list = RecordList::new()
            .groups([Project::status])
            .summarize(Project::budget, (Sum::new(), Range::new()))
            .summarize(
                Project::status,
                Count::new().id("open").query(status("open")),
            );
        let list = if custom {
            list.summarize(
                Project::budget,
                Summarizer::new()
                    .id("highest")
                    .using(|_, query: Builder<Project>, column| async move {
                        query.max::<i64>(column).await
                    }),
            )
        } else {
            list
        };
        projects()
            .paginated([size])
            .groups_only(groups_only)
            .list(list)
    };
    let count = async |table: Table| {
        let app = app(table);
        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        app.scope(async move || {
            seed().await?;
            db::listen(move |_| {
                counter.fetch_add(1, Ordering::Relaxed);
            });
            Ok::<_, laravel::Error>(())
        })
        .await
        .expect("seed projects");
        let result = read(&app, json!({"grouping": "status"})).await;
        assert!(result.get("groupSummaries").is_some());
        queries.load(Ordering::Relaxed)
    };
    for groups_only in [false, true] {
        let built_in = count(table(1, groups_only, false)).await;
        assert_eq!(built_in, count(table(3, groups_only, false)).await);
        // A custom calculation takes one query for all records, one for the records page and
        // one for each group on the page: the closed group, not the open one after it.
        let custom = count(table(1, groups_only, true)).await;
        assert_eq!(custom - built_in, if groups_only { 2 } else { 3 });
    }
}

#[laravel::test]
async fn groups_only_tables_need_numbered_or_simple_pages_of_queried_records() {
    // Without a default grouping, cursor pagination would otherwise read ungrouped records.
    let list = || {
        RecordList::new()
            .groups([Project::status])
            .summarize(Project::budget, Sum::new())
    };
    let cursor = projects()
        .paginated([2])
        .pagination_mode(PaginationMode::Cursor)
        .groups_only(true)
        .list(list());
    let supplied = Table::new()
        .columns([TextColumn::new("budget")])
        .groups_only(true)
        .list(list())
        .records(|_, _| async { Ok(vec![Record::new("1".to_owned(), [("budget", json!(3))])]) });
    for table in [cursor, supplied] {
        let app = app(table);
        app.scope(seed).await.expect("seed projects");
        app.post(common::PAGE)
            .acting_as(&member(1, 7))
            .json(common::call("orders", "getRecords", json!({}), json!({})))
            .await
            .assert_status(500);
    }
}

#[laravel::test]
async fn groups_whose_key_a_per_record_rule_may_hide_have_no_summaries() {
    let projects = Resource::<Project, User>::new(Project::query)
        .modify_query_using(|user: &User, query| {
            query.filter(Project::organization_id.eq(user.organization_id))
        })
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::budget),
            Attribute::from_attribute(SummarizedAttribute::Status),
        ])
        .list(
            RecordList::new()
                .paginated([2])
                .default_sort(Project::name)
                .groups([Project::status])
                .default_group(Project::status)
                .summarize(Project::budget, Sum::new()),
        )
        .table(|table| {
            table.columns([
                TextColumn::new(Project::name),
                TextColumn::new(Project::status),
                TextColumn::new(Project::budget),
            ])
        })
        .api(true);
    let page = Page::new("settings").content([
        projects.get_table().key("records"),
        projects.get_table().key("groups").groups_only(true),
    ]);
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([page])
            .open_api(true),
    );
    app.scope(seed).await.expect("seed projects");
    let user = member(1, 7);
    for table in ["records", "groups"] {
        let result = app
            .post(common::PAGE)
            .acting_as(&user)
            .json(common::call(table, "getRecords", json!({}), json!({})))
            .await
            .assert_ok()
            .json()["result"]
            .take();
        // The records stay, grouped as usual, but no group summary reveals or totals a key.
        assert_eq!(keys(&result), json!(["4", "6"]), "{table}");
        assert!(result.get("groupSummaries").is_none(), "{table}");
        assert!(result.get("groupsOnly").is_none(), "{table}");
        assert_eq!(
            values(&result["summaries"]["all"]),
            json!({"budget": ["240"]}),
            "{table}"
        );
    }
    let path = "/api/admin/projects";
    app.get(format!(
        "{path}?groupBy=status&summaries[groups]=budget_sum"
    ))
    .acting_as(&user)
    .await
    .assert_status(400)
    .assert_json_path("errors.0.source.parameter", "summaries[groups]");
    let read = app
        .get(format!("{path}?groupBy=status&summaries[all]=budget_sum"))
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_json_path("meta.summaries.all.budget_sum", 240)
        .json();
    // Agent list tools take the same parameters as arguments and return the same document.
    #[cfg(feature = "agents")]
    assert_eq!(
        app.post("/assistant")
            .acting_as(&user)
            .json(json!({
                "resources": {"projects": ["list"]}, "tool": "projects_list",
                "arguments": {"groupBy": "status", "summaries": {"all": ["budget_sum"]}},
            }))
            .await
            .assert_ok()
            .json()["result"],
        read
    );
    #[cfg(not(feature = "agents"))]
    drop(read);
    let document = app
        .get("/api/admin/openapi.json")
        .acting_as(&user)
        .await
        .assert_ok()
        .json();
    let parameters = parameters(&document["paths"][path]["get"]);
    assert!(parameters.contains_key("summaries[all]"));
    assert!(!parameters.contains_key("summaries[groups]"));
}

const MEDIA_TYPE: &str = "application/vnd.api+json";

#[derive(Clone, Authenticatable)]
struct Caller {
    id: i64,
    role: String,
    tenant: i64,
    password: Option<PasswordHash>,
    remember_token: Option<RememberToken>,
}

struct Tokens;

impl RequestGuard for Tokens {
    type User = Caller;

    fn user(&self, request: &mut Request) -> impl Future<Output = laravel::Result<Option<Caller>>> {
        let Some(role @ ("manager" | "staff")) = request.bearer_token() else {
            return ready(Ok(None));
        };
        ready(Ok(Some(Caller {
            id: 1,
            role: role.to_owned(),
            tenant: 7,
            password: None,
            remember_token: None,
        })))
    }
}

fn staff_api(resource: Resource<Project, Caller>) -> Application {
    common::configure([])
        .with_services(|services| {
            services.singleton(|_| async { Ok(Tokens) });
        })
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .open_api(true)
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources([resource]),
            );
        })
        .create()
}

/// Projects in the caller's organization, whose budgets only managers may read.
fn api_projects() -> Resource<Project, Caller> {
    Resource::new(Project::query)
        .modify_query_using(|caller: &Caller, query| {
            query.filter(Project::organization_id.eq(caller.tenant))
        })
        .attributes([
            Attribute::new(Project::name).sortable(true),
            Attribute::new(Project::status),
            Attribute::new(Project::budget).readable(|caller: &Caller| caller.role == "manager"),
        ])
}

fn parameters(operation: &Value) -> BTreeMap<&str, &Value> {
    let parameters = operation["parameters"].as_array().expect("parameters");
    parameters
        .iter()
        .map(|parameter| (parameter["name"].as_str().expect("name"), parameter))
        .collect()
}

fn response_schema(operation: &Value) -> &Value {
    &operation["responses"]["200"]["content"][MEDIA_TYPE]["schema"]
}

#[laravel::test]
async fn reads_return_the_raw_summaries_the_request_asks_for() {
    let app = staff_api(
        api_projects()
            .list(
                RecordList::new()
                    .paginated([3])
                    .default_sort(Project::name)
                    .groups([Project::status])
                    .summarize(Project::budget, (Sum::new(), Count::new())),
            )
            .api(true),
    );
    app.scope(seed).await.expect("seed projects");
    let path = "/api/staff/projects";
    let body = app
        .get(format!(
            "{path}?groupBy=status&summaries[all]=budget_sum&summaries[page]=budget_sum,budget_count&summaries[groups]=budget_sum"
        ))
        .token("manager")
        .await
        .assert_ok()
        .json();
    assert_eq!(body["meta"]["total"], 6);
    // The page holds Fir, which closes its group, then Ash and Elm, which continue the open group.
    assert_eq!(
        body["meta"]["summaries"],
        json!({
            "all": {"budget_sum": 240},
            "page": {"budget_sum": 60, "budget_count": 3},
            "groups": [
                {"id": "status", "key": "closed", "values": {"budget_sum": 10}},
                {"id": "status", "key": "open", "values": {"budget_sum": 230}},
            ],
        })
    );
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    let operation = &document["paths"][path]["get"];
    assert!(jsonschema::is_valid(response_schema(operation), &body));
    assert_eq!(
        parameters(operation)["summaries[all]"]["schema"]["items"]["enum"],
        json!(["budget_sum", "budget_count"])
    );
    assert_eq!(
        response_schema(operation)["properties"]["meta"]["properties"]["summaries"]["properties"]["groups"]
            ["items"]["properties"]["values"]["properties"]["budget_count"],
        json!({"type": "integer", "minimum": 0})
    );

    let plain = app.get(path).token("manager").await.assert_ok().json();
    assert!(plain["meta"].get("summaries").is_none());
    // Staff can't read budgets, a group summary needs a grouping, and IDs can't be empty.
    for (role, query, parameter) in [
        ("staff", "summaries[all]=budget_sum", "summaries[all]"),
        ("manager", "summaries[all]=unknown", "summaries[all]"),
        (
            "manager",
            "summaries[groups]=budget_sum",
            "summaries[groups]",
        ),
        ("manager", "summaries[page]=budget_sum,", "summaries[page]"),
    ] {
        app.get(format!("{path}?{query}"))
            .token(role)
            .await
            .assert_status(400)
            .assert_json_path("errors.0.source.parameter", parameter);
    }
    let staff = app
        .get("/api/staff/openapi.json")
        .token("staff")
        .await
        .assert_ok()
        .json();
    assert!(!parameters(&staff["paths"][path]["get"]).contains_key("summaries[all]"));
}

#[laravel::test]
async fn data_sources_reject_summaries_as_a_configuration_error() {
    use filament::resources::DataSource;

    let calls = Arc::new(AtomicUsize::new(0));
    let source = |name: &str, list: Option<RecordList<Context>>| {
        let reads = Arc::clone(&calls);
        let source = DataSource::new(name).records(move |_, _| {
            reads.fetch_add(1, Ordering::SeqCst);
            async {
                Ok(vec![Record::new(
                    "fr".to_owned(),
                    [("name", json!("France"))],
                )])
            }
        });
        match list {
            Some(list) => source.list(list),
            None => source,
        }
    };
    let summarized = || RecordList::new().summarize("name", Count::new());
    let resource = |source: DataSource| {
        Resource::from_source(source)
            .attributes([Attribute::new("name")])
            .api(true)
            .data_source(true)
            .table(|table| table.columns([TextColumn::new("name")]))
    };
    // The resource's list, the source's own list, or neither declares summaries.
    let listed = resource(source("listed", None)).list(summarized());
    let provided = resource(source("provided", Some(summarized())));
    let plain = resource(source("plain", None));
    let table = listed.get_table().key("listed");
    let standalone = source("standalone", Some(summarized()));
    let app = common::configure([Panel::new("admin")
        .resources([listed, provided, plain])
        .pages([Page::new("settings").content([table])])
        .open_api(true)])
    .with_auth(|auth, _| {
        auth.session::<Users<User>>();
    })
    .with_routing(move |routing, _| {
        routing.web(|route| standalone.register(route));
    })
    .create();
    let user = member(1, 7);

    app.post(common::PAGE)
        .acting_as(&user)
        .json(common::call("listed", "getRecords", json!({}), json!({})))
        .await
        .assert_status(500);
    for path in ["/api/admin/listed", "/api/admin/provided"] {
        app.get(path).acting_as(&user).await.assert_status(500);
    }
    for path in [
        "/admin/_data/listed",
        "/admin/_data/provided",
        "/_data/standalone",
    ] {
        app.post(path)
            .acting_as(&user)
            .json(json!({}))
            .await
            .assert_status(500);
    }
    // A source has no summaries to request, so the first requested scope is unknown.
    for (query, parameter) in [
        ("summaries[all]=name_count", "summaries[all]"),
        (
            "summaries[page]=name_count&summaries[all]=name_count",
            "summaries[page]",
        ),
    ] {
        app.get(format!("/api/admin/plain?{query}"))
            .acting_as(&user)
            .await
            .assert_status(400)
            .assert_json_path("errors.0.source.parameter", parameter);
    }
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    app.get("/api/admin/plain")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_json_path("data.0.id", "fr");
}
