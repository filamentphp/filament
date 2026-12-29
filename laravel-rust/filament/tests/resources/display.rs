use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::forms::{Form, TextInput};
use filament::infolists::TextEntry;
use filament::resources::{Api, Attribute, Record, RecordList, Resource};
use filament::schemas::Section;
use filament::tables::{Table, TextColumn};
use filament::{Context, Page, Panel, Schema};
use laravel::auth;
use laravel::db::{self, Decode, Row, values};
use laravel::model::{BelongsTo, HasMany, model};
use laravel::testing::prelude::*;
use serde::Serialize;
use serde_json::Value;

use super::{User, common, member, table_app};

static DECODED: Mutex<[Vec<usize>; 3]> = Mutex::new([Vec::new(), Vec::new(), Vec::new()]);

#[derive(Clone, Debug, Serialize)]
struct Measured<const INDEX: usize>(i64);

impl<const INDEX: usize> Decode for Measured<INDEX> {
    fn decode(row: &Row, index: usize) -> laravel::Result<Self> {
        DECODED.lock().unwrap()[INDEX].push(row.len());
        Ok(Self(i64::decode(row, index)?))
    }
}

impl<const INDEX: usize> From<&Measured<INDEX>> for db::Value<'_> {
    fn from(value: &Measured<INDEX>) -> Self {
        value.0.into()
    }
}

impl<const INDEX: usize> From<Measured<INDEX>> for db::Value<'_> {
    fn from(value: Measured<INDEX>) -> Self {
        value.0.into()
    }
}

#[model]
struct Project {
    id: u64,
    #[serde(skip)]
    organization_id: i64,
    name: String,
    budget: Measured<0>,
    #[belongs_to]
    organization: BelongsTo<Organization>,
    #[has_many]
    tasks: HasMany<Task>,
}

#[model]
struct Organization {
    id: i64,
    name: String,
    email: String,
    #[serde(skip)]
    marker: Measured<1>,
}

#[model]
struct Task {
    id: u64,
    project_id: u64,
    marker: Measured<2>,
}

struct Policy;

#[auth::policy]
impl Policy {
    fn view(user: &User, project: &Project) -> bool {
        user.id == 1 && project.budget.0 == 60
    }
}

async fn seed(cases: &Value) -> laravel::Result<()> {
    for organization in cases["organizations"].as_array().unwrap() {
        db::table("organizations").insert(values! {
            id: organization["id"].as_i64().unwrap(), name: organization["name"].as_str().unwrap(),
            email: organization["email"].as_str().unwrap(), marker: 1,
        }).await?;
    }
    for task in cases["tasks"].as_array().unwrap() {
        db::table("tasks").insert(values! {
            id: task["id"].as_u64().unwrap(), project_id: task["project_id"].as_u64().unwrap(), marker: 1,
        }).await?;
    }
    db::table("projects").insert((1..=100).map(|id| values! {
        id: id, organization_id: if id == 2 {9} else {7}, active: true,
        name: match id { 1 => "Oak", 2 => "Ash", _ => "Same" }, status: "open", budget: 60,
    }).collect::<Vec<_>>()).await?;
    Ok(())
}

fn project_resource() -> Resource<Project, User> {
    Resource::new(Project::query)
        .relationships((Project::organization, Project::tasks))
        .table(|table| {
            table.columns([
                TextColumn::new(Project::name),
                TextColumn::new("organization.name"),
                TextColumn::new("organization.email"),
                TextColumn::new("tasks_count").counts(Project::tasks),
            ])
        })
}

fn page_columns(case: &Value) -> [TextColumn<User>; 4] {
    [
        TextColumn::new(Project::name),
        TextColumn::new("organization.name")
            .toggleable(true)
            .toggled_hidden_by_default(case["organization"] != true),
        TextColumn::new("tasks_count")
            .counts(Project::tasks)
            .toggleable(true)
            .toggled_hidden_by_default(case["tasks"] != true),
        TextColumn::new(Project::budget)
            .requires(|_: Context| async {
                Err::<[&str; 1], _>(laravel::Error::msg("hidden column input"))
            })
            .toggleable(true)
            .toggled_hidden_by_default(true),
    ]
}

fn display_panel(cases: &Value) -> Panel {
    let projects = project_resource();
    let detail = Resource::<_, User>::new(Project::query)
        .slug("detail")
        .relationships([Project::organization])
        .authorize_record_using(Policy::view)
        .attributes([
            Attribute::new("organization.name"),
            Attribute::new("organization.email"),
            Attribute::new(Project::budget),
        ]);
    let mut tables = cases["pages"]
        .as_array()
        .unwrap()
        .iter()
        .enumerate()
        .map(|(index, case)| {
            projects
                .get_table()
                .key(format!("table{index}"))
                .columns(page_columns(case))
                .paginated([case["size"].as_u64().unwrap()])
                .lazy_loaded(true)
        })
        .collect::<Vec<_>>();
    tables.push(
        projects
            .get_table()
            .key("summaries")
            .lazy_loaded(true)
            .columns([
                TextColumn::new("any").state(false).exists(Project::tasks),
                TextColumn::new("total")
                    .sum(Project::tasks, Task::id)
                    .toggleable(true)
                    .toggled_hidden_by_default(true),
                TextColumn::new("organization.name")
                    .toggleable(true)
                    .toggled_hidden_by_default(true),
                TextColumn::new("summary")
                    .requires(["total", "organization.name"])
                    .state(|_, record: Record<String>| async move {
                        let owner = record.attributes["organization.name"].as_str().unwrap();
                        Ok(json!(format!("{owner}: {}", record.attributes["total"])))
                    }),
                TextColumn::new("copy")
                    .counts(Project::tasks)
                    .sum(Project::tasks, Task::id),
                TextColumn::new("average").avg(Project::tasks, Task::id),
                TextColumn::new("largest").max(Project::tasks, Task::id),
                TextColumn::new("smallest").min(Project::tasks, Task::id),
                TextColumn::new("organization.marker"),
                TextColumn::new("public").state(|_, record: Record<String>| async move {
                    Ok(json!(record.attributes.len()))
                }),
            ]),
    );
    let reset = Resource::<_, User>::new(Project::query)
        .slug("reset")
        .relationships([Project::tasks])
        .without_relationships();
    tables.push(
        reset
            .get_table()
            .key("undeclared")
            .lazy_loaded(true)
            .columns([
                TextColumn::new("tasks_count").counts(Project::tasks),
                TextColumn::new(Project::name)
                    .counts(Project::tasks)
                    .without_aggregate(),
            ]),
    );
    let details = Section::new("Details").key("details").schema(
        Schema::new((
            TextEntry::new("organization.name"),
            TextEntry::new("organization.email"),
            TextEntry::new("funded").requires([Project::budget]).state(
                |context: Context| async move {
                    assert_eq!(*context.subject::<Value>()?.unwrap(), json!({"budget":60}));
                    Ok(json!("Funded"))
                },
            ),
            Section::new("More")
                .key("more")
                .lazy_loaded(true)
                .schema([TextEntry::new("extra").requires(|_: Context| async {
                    Err::<[&str; 1], _>(laravel::Error::msg("unrequested entry"))
                })]),
        ))
        .lazy_loaded(true)
        .subject(detail.get_record_subject(1)),
    );
    Panel::new("admin")
        .resources([projects, detail, reset])
        .pages([
            Page::new("settings").content(tables),
            Page::new("details").content([details]),
        ])
}

fn first_row(body: &Value) -> Value {
    body["result"]["props"]["records"][0]["cells"]
        .as_array()
        .unwrap()
        .iter()
        .map(|cell| cell["props"]["state"].clone())
        .collect()
}

fn assert_page(case: &Value, body: &Value, queries: usize) {
    let rows = body["result"]["props"]["records"].as_array().unwrap();
    let size = usize::try_from(case["size"].as_u64().unwrap()).unwrap();
    assert_eq!(rows.len(), size);
    assert_eq!(first_row(body), case["first"]);

    let owners = usize::from(case["organization"] == true);
    // Laravel groups task counts by project in one additional query per page.
    assert_eq!(queries, 2 + owners + usize::from(case["tasks"] == true));
    let [projects, organizations, tasks] = std::mem::take(&mut *DECODED.lock().unwrap());
    assert_eq!(projects, vec![4; size]);
    assert_eq!(organizations, vec![4; 2 * owners]);
    assert_eq!(tasks, Vec::<usize>::new());
}

#[laravel::test]
async fn requested_tables_and_nested_details_share_only_authorized_display_reads() {
    let cases: Value =
        serde_json::from_str(include_str!("../../../../conformance/schema-reads.json")).unwrap();
    let app = table_app(display_panel(&cases));
    app.scope(async || {
        seed(&cases).await?;
        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |query| {
            if query.sql.contains("organizations") {
                let sql = query.sql.to_ascii_lowercase();
                assert!(sql.contains(" in ("), "{sql}");
                assert!(!sql.contains("union"), "{sql}");
            }
            counter.fetch_add(1, Ordering::Relaxed);
        });
        let user = member(1, 7);
        for path in [common::PAGE, "/admin/details"] {
            app.get(path)
                .acting_as(&user)
                .await
                .assert_ok()
                .assert_dont_see("North");
        }
        assert_eq!(queries.load(Ordering::Relaxed), 0);
        for (index, case) in cases["pages"].as_array().unwrap().iter().enumerate() {
            let body = app
                .post(common::PAGE)
                .acting_as(&user)
                .json(json!({"component":format!("table{index}"),"method":"filament:load"}))
                .await
                .assert_ok()
                .assert_dont_see("@example.com")
                .json();
            assert_page(case, &body, queries.swap(0, Ordering::Relaxed));
        }
        let load = json!({"component":"details", "method":"filament:load"});
        app.post("/admin/details")
            .acting_as(&user)
            .json(&load)
            .await
            .assert_ok()
            .assert_see("North")
            .assert_see("north@example.com")
            .assert_dont_see("budget");
        assert_eq!(queries.swap(0, Ordering::Relaxed), 2);
        assert_eq!(
            std::mem::take(&mut *DECODED.lock().unwrap()),
            [vec![4], vec![4], vec![]]
        );
        app.post("/admin/details")
            .acting_as(&member(2, 7))
            .json(load)
            .await
            .assert_not_found();
        assert_eq!(queries.swap(0, Ordering::Relaxed), 1);
        assert_eq!(
            std::mem::take(&mut *DECODED.lock().unwrap()),
            [vec![4], vec![], vec![]]
        );
        let summaries = app
            .post(common::PAGE)
            .acting_as(&user)
            .json(json!({"component":"summaries", "method":"filament:load"}))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            first_row(&summaries),
            json!([true, "North: 15", 15, 7.5, 8, 7, null, 0])
        );
        assert_eq!(queries.swap(0, Ordering::Relaxed), 5);
        app.post(common::PAGE)
            .acting_as(&user)
            .json(json!({"component":"undeclared", "method":"filament:load"}))
            .await
            .assert_ok()
            .assert_json_path("result.props.records.0.cells.1.props.state", "Oak")
            .assert_json_path("result.props.records.0.cells.0.props.state", Value::Null);
        assert_eq!(queries.swap(0, Ordering::Relaxed), 2);

        let projects = project_resource();
        let inferred = projects.find(&user, 1).await?.unwrap();
        assert_eq!(json!(inferred.attributes), json!({"name":"Oak"}));
        let projects = projects.attributes([
            Attribute::new(Project::name),
            Attribute::new("organization.name"),
            Attribute::new("tasks_count"),
        ]);
        let explicit = projects.find(&user, 1).await?.unwrap();
        assert_eq!(explicit.attributes, inferred.attributes);
        assert_eq!(queries.load(Ordering::Relaxed), 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn column_preferences_follow_the_user_and_table_and_recheck_current_settings() {
    let table = |key: &'static str| {
        Table::new()
            .key(key)
            .columns([
                TextColumn::new("name"),
                TextColumn::new("status").toggleable(|context: Context| async move {
                    Ok(context.request().header("x-fixed").is_none())
                }),
                TextColumn::new("team")
                    .toggleable(true)
                    .toggled_hidden_by_default(true)
                    .toggleable(true),
            ])
            .column_manager(false)
            .auto_column_manager()
            .reorderable_columns(move |_: Context| async move { Ok(key == "first") })
            .defer_column_manager(false)
            .persist_columns_in_session(|context: Context| async move {
                Ok(context.request().header("x-temporary").is_none())
            })
            .records(|_, _| async { Ok(Vec::new()) })
    };
    let page = Page::new("settings").content([table("first"), table("second")]);
    let app = table_app(Panel::new("admin").pages([page]));
    let user = member(1, 7);
    let state = json!({"reordered":true,"columns":[
        {"name":"team","visible":true},{"name":"status","visible":false}
    ]});
    let call = |arguments| common::call("first", "getRecords", arguments, json!({}));
    let session = app
        .post(common::PAGE)
        .acting_as(&user)
        .json(call(json!({"columnManager":state})))
        .await;
    session
        .assert_ok()
        .assert_json_path("result.columnManager.deferred", false)
        .assert_json_path("result.columnManager.persists", true)
        .assert_json_path("result.columns.0.name", "team");
    let visit = |user: &User| {
        app.get(common::PAGE)
            .acting_as(user)
            .with_cookies_from(&session)
            .header("X-Inertia", "true")
    };
    let names = |props: &Value| {
        props["columns"]
            .as_array()
            .unwrap()
            .iter()
            .map(|column| column["name"].clone())
            .collect::<Vec<_>>()
    };
    let schema = &visit(&user).await.assert_ok().json()["props"]["page"]["schema"];
    assert_eq!(names(&schema[0]["props"]), ["team", "name"]);
    assert_eq!(names(&schema[1]["props"]), ["name", "status", "team"]);
    let fixed = visit(&user).header("x-fixed", "1").await.assert_ok().json();
    assert_eq!(
        names(&fixed["props"]["page"]["schema"][0]["props"]),
        ["team", "status", "name"]
    );
    visit(&member(2, 7))
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.0.props.columns.0.name", "name");
    let read = |arguments| {
        app.post(common::PAGE)
            .acting_as(&user)
            .with_cookies_from(&session)
            .json(call(arguments))
    };
    read(json!({"columnManager":{"reordered":true,"columns":[{"name":"team","visible":0}]}}))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.columnManager"]);
    let temporary = json!({"reordered":false,"columns":[{"name":"team","visible":false}]});
    let response = read(json!({"columnState":temporary}))
        .header("x-temporary", "1")
        .await;
    response
        .assert_ok()
        .assert_json_path("result.columnManager.persists", false);
    assert_eq!(names(&response.json()["result"]), ["name", "status"]);
    read(json!({"columnState":temporary}))
        .await
        .assert_ok()
        .assert_json_path("result.columns.0.name", "team");
    read(json!({"columnManager":null})).await.assert_ok();
    visit(&user)
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.0.props.columns.0.name", "name");
}

#[laravel::test]
async fn fixed_columns_keep_their_position_without_overriding_a_new_visibility_default() {
    let table = Table::new()
        .columns([
            TextColumn::new("name"),
            TextColumn::new("status")
                .toggleable(|context: Context| async move {
                    Ok(context.request().header("x-fixed").is_none())
                })
                .toggled_hidden_by_default(true),
        ])
        .reorderable_columns(true)
        .records(|_, _| async { Ok(Vec::new()) });
    let page = Page::new("settings").content([table]);
    let app = table_app(Panel::new("admin").pages([page]));
    let user = member(1, 7);
    let call = |visible| {
        let arguments = json!({"columnManager":{"reordered":true,"columns":[
            {"name":"status","visible":visible}, {"name":"name"}
        ]}});
        app.post(common::PAGE).acting_as(&user).json(common::call(
            "table",
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    let session = call(json!(true)).header("x-fixed", "1").await;
    session
        .assert_ok()
        .assert_json_path("result.columns.0.name", "status");
    for response in [
        call(Value::Null).await,
        app.post(common::PAGE)
            .acting_as(&user)
            .with_cookies_from(&session)
            .json(common::call("table", "getRecords", json!({}), json!({})))
            .await,
    ] {
        response
            .assert_ok()
            .assert_json_path("result.columnManager.columns.0.name", "status")
            .assert_json_path("result.columnManager.columns.0.visible", false)
            .assert_json_path("result.columns.0.name", "name");
    }
}

#[laravel::test]
async fn column_preferences_preserve_allowed_inputs_and_cannot_restore_unreadable_fields() {
    let projects = Resource::<_, User>::new(super::Project::query)
        .attributes([
            Attribute::new("name"),
            Attribute::new("budget").readable(false),
            Attribute::new("status"),
        ])
        .table(|table| {
            table.columns([
                TextColumn::new("name")
                    .sortable(true)
                    .toggleable(true)
                    .searchable(true)
                    .searchable_is_individual(true),
                TextColumn::new("budget")
                    .toggleable(true)
                    .searchable(true)
                    .searchable_is_individual(true),
                TextColumn::new("summary").requires(["budget"]).state(
                    |_, record: Record<String>| async move {
                        assert!(!record.attributes.contains_key("budget"));
                        assert!(!record.attributes.contains_key("status"));
                        Ok(record.attributes["name"].clone())
                    },
                ),
                TextColumn::new("details")
                    .searchable("status")
                    .requires(["status"])
                    .state(|_, record: Record<String>| async move {
                        assert!(record.attributes.contains_key("name"));
                        Ok(record.attributes["status"].clone())
                    }),
            ])
        });
    let page = Page::new("settings").content([projects.get_table().key("table")]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(super::seed).await.unwrap();
    let user = member(1, 7);
    let session = app
        .post(common::PAGE)
        .acting_as(&user)
        .json(common::call(
            "table",
            "getRecords",
            json!({
                "columnManager":{"reordered":true,"columns":[
                    {"name":"budget","visible":true},{"name":"name","visible":false}
                ]}
            }),
            json!({}),
        ))
        .await;
    session
        .assert_ok()
        .assert_dont_see("budget")
        .assert_json_path("result.columnManager.reordered", false)
        .assert_json_path("result.records.0.cells.0.props.state", "Oak")
        .assert_json_path("result.records.0.cells.1.props.state", "open");
    let read = |arguments| {
        app.post(common::PAGE)
            .acting_as(&user)
            .with_cookies_from(&session)
            .json(common::call("table", "getRecords", arguments, json!({})))
    };
    read(json!({"sort":"name", "search":"Ash open", "columnSearches":{"name":"sh"}}))
        .await
        .assert_ok()
        .assert_dont_see("budget")
        .assert_json_path("result.search", "Ash open")
        .assert_json_path("result.columnSearches.name", "sh")
        .assert_json_path("result.sort", "name")
        .assert_json_path("result.sorts", json!([{"name":"name","label":"Name"}]))
        .assert_json_path("result.columns.0.name", "summary")
        .assert_json_path("result.records.0.cells.0.props.state", "Ash")
        .assert_json_path("result.records.0.cells.1.props.state", "open");
    read(json!({"columnSearches":{"name":"missing"}}))
        .await
        .assert_ok()
        .assert_json_path("result.total", 0);
    read(json!({"columnSearches":{"budget":"60"}}))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.columnSearches.budget"]);
}

#[model(table = "projects")]
struct RelatedProject {
    id: u64,
    organization_id: i64,
    #[belongs_to(owner_key = "marker", filter = RenamedOrganization::id.lt(20))]
    organization: BelongsTo<RenamedOrganization>,
}

#[model(table = "organizations")]
struct RenamedOrganization {
    id: i64,
    marker: i64,
    #[serde(rename = "displayName")]
    name: String,
    #[serde(rename = "name")]
    email: String,
}

#[laravel::test]
async fn a_serialized_alias_cannot_replace_a_related_field_in_tables_or_entries() {
    let projects = Resource::<_, User>::new(RelatedProject::query)
        .relationships([RelatedProject::organization])
        .attributes([
            Attribute::new("organization.id"),
            Attribute::new("organization.name"),
        ])
        .table(|table| {
            table.columns([
                TextColumn::new("organization.id"),
                TextColumn::new("organization.name"),
            ])
        });
    let details = Schema::new([
        TextEntry::new("organization.id"),
        TextEntry::new("organization.name").default("Unavailable"),
    ])
    .subject(projects.get_record_subject(1));
    let page = Page::new("settings").content((
        projects.get_table(),
        Section::new("Details").schema(details),
    ));
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(async || {
        super::seed().await?;
        db::table("organizations")
            .insert(vec![
                values! { id: 17, marker: 7, name: "North", email: "north@example.com" },
                values! { id: 29, marker: 9, name: "South", email: "south@example.com" },
            ])
            .await?;
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    app.get(common::PAGE)
        .acting_as(&member(1, 7))
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .assert_dont_see("@example.com")
        .assert_json_path(
            "props.page.schema.0.props.records.0.cells.0.props.state",
            17,
        )
        .assert_json_path(
            "props.page.schema.0.props.records.1.cells.0.props.state",
            Value::Null,
        )
        .assert_json_path(
            "props.page.schema.0.props.records.0.cells.1.props.state",
            Value::Null,
        )
        .assert_json_path("props.page.schema.1.schema.0.props.state", 17)
        .assert_json_path("props.page.schema.1.schema.1.props.state", "Unavailable");
}

#[laravel::test]
async fn entries_load_only_the_subject_inputs_their_state_needs() {
    let projects = Resource::<_, User>::new(super::Project::query)
        .attributes([Attribute::new("name"), Attribute::new("budget")]);
    let local = Schema::new((
        TextInput::new("name").default("Draft"),
        TextEntry::new("name"),
        TextEntry::new("fixed").state("Constant"),
        TextEntry::new("empty")
            .requires(Vec::<&str>::new())
            .state(|context: Context| async move {
                assert_eq!(*context.subject::<Value>()?.unwrap(), json!({}));
                Ok(json!("Empty"))
            }),
    ))
    .subject(projects.get_record_subject(999))
    .from_state(true);
    let remote = Schema::new([
        TextEntry::new("calculated").state(|context: Context| async move {
            assert_eq!(
                *context.subject::<Value>()?.unwrap(),
                json!({"name":"Oak", "budget":60})
            );
            Ok(json!("Calculated"))
        }),
        TextEntry::new("fixed")
            .state("Constant")
            .requires(["budget"])
            .tooltip(|context: Context| async move {
                assert_eq!(*context.subject::<Value>()?.unwrap(), json!({"budget":60}));
                Ok("Funded".to_owned())
            }),
    ])
    .subject(projects.get_record_subject(1));
    let app = table_app(Panel::new("admin").resources([projects]).pages([
        Page::new("settings").content([Form::new("project").schema(local)]),
        Page::new("remote").content(remote),
    ]));
    app.scope(async || {
        super::seed().await?;
        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |_| {
            counter.fetch_add(1, Ordering::Relaxed);
        });
        let user = member(1, 7);
        app.get(common::PAGE)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_see("Draft")
            .assert_see("Constant")
            .assert_see("Empty");
        assert_eq!(queries.load(Ordering::Relaxed), 0);
        app.get("/admin/remote")
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_see("Calculated")
            .assert_see("Funded");
        assert_eq!(queries.load(Ordering::Relaxed), 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[model(table = "projects")]
struct BudgetProject {
    id: u64,
    budget: i64,
    #[has_many(foreign_key = "project_id")]
    tasks: HasMany<Task>,
}

#[laravel::test]
async fn an_aggregate_alias_does_not_hide_a_declared_api_attribute() {
    let projects = || {
        Resource::<_, User>::new(BudgetProject::query)
            .attributes([Attribute::new(BudgetProject::budget)])
            .relationships([BudgetProject::tasks])
            .table(|table| table.columns([TextColumn::new("budget").counts(BudgetProject::tasks)]))
    };
    let app = table_app(Panel::new("admin").resources([
        projects().slug("projects").api(true),
        projects().slug("public").api(Api::new().only([])),
    ]));
    let cases = app.scope(super::seed).await.unwrap();
    let budget = &cases["projects"][0]["budget"];
    for (slug, expected) in [
        ("projects", json!({"budget": budget})),
        ("public", json!({})),
    ] {
        for (path, field) in [("/1", "data.attributes"), ("", "data.0.attributes")] {
            app.get(format!("/api/admin/{slug}{path}"))
                .acting_as(&member(1, 7))
                .await
                .assert_ok()
                .assert_json_path(field, &expected);
        }
    }
}

#[laravel::test]
async fn a_replacement_table_cannot_read_a_stored_value_under_an_aggregate_alias() {
    let projects = Resource::<_, User>::new(BudgetProject::query)
        .relationships([BudgetProject::tasks])
        .table(|table| table.columns([TextColumn::new("budget").counts(BudgetProject::tasks)]));
    let page =
        Page::new("settings").content([projects.get_table().columns([TextColumn::new("copy")
            .requires([BudgetProject::budget])
            .state(|_, record: Record<String>| async move {
                Ok(json!(record.attributes.contains_key("budget")))
            })])]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(super::seed).await.unwrap();
    app.get(common::PAGE)
        .acting_as(&member(1, 7))
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .assert_json_path(
            "props.page.schema.0.props.records.0.cells.0.props.state",
            false,
        );
}

#[laravel::test]
async fn calculations_respect_read_rules_list_caps_and_serde_without_sharing_inputs() {
    for (readable, capped) in [(true, false), (false, false), (true, true)] {
        let mut projects = Resource::<_, User>::new(super::Project::query)
            .attributes([
                Attribute::new("name"),
                Attribute::new("budget").readable(readable),
                Attribute::new("organization_id"),
            ])
            .table(|table| {
                table.columns([
                    TextColumn::new("name"),
                    TextColumn::new("funded")
                        .requires(["status"])
                        .requires(|_: Context| async {
                            Ok([super::Project::budget, super::Project::organization_id])
                        })
                        .state(|_, record: Record<String>| async move {
                            assert!(!record.attributes.contains_key("organization_id"));
                            Ok(json!(record.attributes.contains_key("budget")))
                        }),
                    TextColumn::new("summary").state(|_, record: Record<String>| async move {
                        Ok(json!(record.attributes.len()))
                    }),
                ])
            });
        let page = Page::new("settings").content([projects.get_table()]);
        if capped {
            projects = projects.list(RecordList::new().only(["name"]));
        }
        let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
        app.scope(super::seed).await.unwrap();
        app.get(common::PAGE)
            .acting_as(&member(1, 7))
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .assert_dont_see("budget")
            .assert_json_path(
                "props.page.schema.0.props.records.0.cells.1.props.state",
                readable && !capped,
            )
            .assert_json_path("props.page.schema.0.props.records.0.cells.2.props.state", 1);
    }
}
