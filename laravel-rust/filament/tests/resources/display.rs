use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::forms::{Form, TextInput};
use filament::infolists::TextEntry;
use filament::resources::{Api, Attribute, AttributeGroup, Record, RecordList, Resource};
use filament::schemas::Section;
use filament::tables::{Direction, PaginationMode, Table, TextColumn};
use filament::testing::{acting_as, page};
use filament::{Context, Page, Panel, Schema};
use laravel::auth;
use laravel::db::{self, Builder, Decode, Row, values};
use laravel::model::{BelongsTo, BelongsToMany, HasMany, HasManyThrough, HasOne, model};
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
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
    let projects = project_resource()
        .queryable_relationships(|user: &User| user.editor.then_some(Project::tasks));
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
                TextColumn::new("average").avg(Project::tasks, "id"),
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
        .queryable_relationships([Project::tasks])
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
    // Counts without a displayed list take one additional query per page.
    assert_eq!(queries, 2 + owners + usize::from(case["tasks"] == true));
    let [projects, organizations, tasks] = std::mem::take(&mut *DECODED.lock().unwrap());
    assert_eq!(projects, vec![4; size]);
    assert_eq!(organizations, vec![4; 2 * owners]);
    // A count also verifies that the populated relationship is published by Serde.
    assert_eq!(tasks, vec![6; 3 * usize::from(case["tasks"] == true)]);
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
        let mut editor = member(2, 7);
        editor.editor = true;
        let summaries = app
            .post(common::PAGE)
            .acting_as(&editor)
            .json(json!({"component":"summaries", "method":"filament:load"}))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            first_row(&summaries),
            json!([true, "North: 15", 15, 7.5, 8, 7, null, 0])
        );
        let [_, _, tasks] = std::mem::take(&mut *DECODED.lock().unwrap());
        assert!(tasks.is_empty(), "SQL summaries should not load tasks");
        assert_eq!(queries.swap(0, Ordering::Relaxed), 4);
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

#[model(table = "projects")]
struct Work {
    id: u64,
    organization_id: i64,
    name: String,
    code: String,
    #[belongs_to]
    organization: BelongsTo<Office>,
    #[has_many(foreign_key = "project_id", filter = Job::deleted_at.is_null())]
    tasks: HasMany<Job>,
    #[has_many(local_key = "code", foreign_key = "project_code", filter = Job::deleted_at.is_null())]
    coded_tasks: HasMany<Job>,
    #[has_one(local_key = "code", foreign_key = "project_code", filter = Job::open.eq(false))]
    closed_task: HasOne<Option<Job>>,
    #[has_many(foreign_key = "project_id", filter = Job::deleted_at.is_null())]
    #[serde(skip_serializing_if = "hide_collection")]
    private_tasks: HasMany<Job>,
    #[has_many(foreign_key = "project_id", filter = Job::deleted_at.is_null())]
    #[serde(skip_serializing_if = "empty_collection")]
    assigned_tasks: HasMany<Job>,
    #[belongs_to_many(table = "tasks", foreign_join_key = "project_id", related_join_key = "marker", filter = db::col("tasks.open").eq(true) & Office::name.starts_with("N"))]
    editors: BelongsToMany<Office>,
}

fn hide_collection(tasks: &HasMany<Job>) -> bool {
    tasks.try_loaded().is_some_and(|items| items.len() > 1)
}

fn empty_collection(tasks: &HasMany<Job>) -> bool {
    tasks.try_loaded().is_some_and(<[Job]>::is_empty)
}

#[model(table = "organizations")]
struct Office {
    id: i64,
    name: String,
    #[serde(skip_serializing_if = "private_email")]
    email: String,
    #[serde(skip)]
    marker: i64,
    #[has_many(foreign_key = "organization_id")]
    projects: HasMany<Work>,
    #[has_many_through(Office::projects, Work::tasks)]
    tasks: HasManyThrough<Job>,
}

fn private_email(email: &str) -> bool {
    email.starts_with("south")
}

#[model(table = "tasks")]
struct Job {
    id: u64,
    project_id: u64,
    project_code: Option<String>,
    #[column("marker")]
    hours: i64,
    title: String,
    open: bool,
    deleted_at: Option<Timestamp>,
}

async fn seed_related() -> laravel::Result<Value> {
    let fixture: Value =
        serde_json::from_str(include_str!("../../../../conformance/schema-reads.json"))?;
    for office in fixture["organizations"].as_array().unwrap() {
        db::table("organizations")
            .insert(values! {
                id: office["id"].as_i64().unwrap(), name: office["name"].as_str().unwrap(),
                email: office["email"].as_str().unwrap(), marker: 100,
            })
            .await?;
    }
    db::table("projects")
        .insert(
            (1..=50)
                .map(|id| {
                    values! {
                        id: id, organization_id: if id == 2 {9} else {7}, active: true,
                        code: if id == 1 { "2".to_owned() } else { format!("P{id}") },
                        name: "Project", status: "open", budget: 60,
                    }
                })
                .collect::<Vec<_>>(),
        )
        .await?;
    for (task, hours) in fixture["related"]["tasks"]
        .as_array()
        .unwrap()
        .iter()
        .zip([0, 7, 2, 6])
    {
        db::table("tasks")
            .insert(values! {
                id: task["id"].as_u64().unwrap(), project_id: task["project_id"].as_u64().unwrap(),
                project_code: if task["project_id"] == 1 { "P2" } else { "2" },
                title: task["title"].as_str().unwrap(), open: task["open"] == 1,
                marker: hours,
            })
            .await?;
    }
    db::table("tasks").insert(values! {id: 5, project_id: 1, title: "Deleted", open: true, marker: 100, deleted_at: Timestamp::now()}).await?;
    Ok(fixture["related"].clone())
}

fn open(_: &Context, query: Builder<Job>) -> Builder<Job> {
    query.filter(Job::open.eq(true) | Job::hours.eq(100))
}

#[laravel::test]
async fn related_reads_keep_native_local_keys_separate_from_parent_ids() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships((Work::coded_tasks, Work::closed_task, Work::organization))
        .table(|table| {
            table
                .columns([
                    TextColumn::new("coded_tasks.title").searchable(true),
                    TextColumn::new("coded_tasks.open").sortable(true),
                    TextColumn::new("hours").sum(Work::coded_tasks, Job::hours),
                    TextColumn::new("closed_task.title"),
                    TextColumn::new("closed_hours").sum(Work::closed_task, Job::hours),
                    TextColumn::new("office").max(Work::organization, Office::id),
                ])
                .paginated([50])
        });
    let settings = Page::new("settings").content([projects.get_table()]);
    let titles = Page::new("titles").content([projects
        .get_table()
        .columns([TextColumn::new("coded_tasks.title")])]);
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([settings, titles]),
    );
    app.scope(async || {
        seed_related().await?;
        let queries = Arc::new(Mutex::new(Vec::new()));
        let observed = queries.clone();
        db::listen(move |query| observed.lock().unwrap().push(query.sql.to_lowercase()));
        let user = member(1, 7);
        let client = acting_as(&app, &user);
        let table = page(&client, common::PAGE)
            .await
            .assert_table_column_state_set(
                "coded_tasks.title",
                json!(["Design 500", "Review A"]),
                1,
            )
            .assert_table_column_state_set(
                "coded_tasks.title",
                json!(["Design 50%", "Review Z"]),
                2,
            )
            .assert_table_column_state_set("hours", 8, 1)
            .assert_table_column_state_set("hours", 7, 2)
            .assert_table_column_state_set("closed_task.title", Value::Null, 1)
            .assert_table_column_state_set("closed_task.title", "Review Z", 2)
            .assert_table_column_state_set("closed_hours", 7, 2)
            .assert_table_column_state_set("office", 7, 1)
            .assert_table_column_state_set("office", 9, 2);
        // Count and page plus one query per collection, has-one and belongs-to.
        let statements = std::mem::take(&mut *queries.lock().unwrap());
        assert_eq!(statements.len(), 5, "{statements:?}");
        assert!(!statements.iter().any(|sql| sql.contains("union")));
        page(&client, "/admin/titles")
            .await
            .assert_table_column_state_set(
                "coded_tasks.title",
                json!(["Design 500", "Review A"]),
                1,
            )
            .assert_table_column_state_set(
                "coded_tasks.title",
                json!(["Design 50%", "Review Z"]),
                2,
            );
        assert_eq!(std::mem::take(&mut *queries.lock().unwrap()).len(), 3);
        table
            .search_table("Design")
            .await
            .sort_table_by_direction("coded_tasks.open", Direction::Asc)
            .await
            .assert_can_see_table_records_in_order([2, 1])
            .sort_table_by_direction("coded_tasks.open", Direction::Desc)
            .await
            .assert_can_see_table_records_in_order([1, 2]);
        // PostgreSQL has no `min(boolean)`. The inner order and limit must survive correlation.
        let statements = queries.lock().unwrap();
        let sorted = statements
            .iter()
            .find(|sql| sql.matches("order by").count() > 1)
            .unwrap();
        assert!(
            !sorted.contains("min(") && sorted.matches("limit").count() >= 2,
            "{sorted}"
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn query_grants_cannot_skip_an_intermediate_model() -> laravel::Result<()> {
    let offices = Resource::<_, User>::new(Office::query)
        .relationships([Office::tasks])
        .queryable_relationships([Office::tasks])
        .table(|table| table.columns([TextColumn::new("total").counts(Office::tasks)]));
    let settings = Page::new("settings").content([offices.get_table()]);
    let app = table_app(Panel::new("admin").resources([offices]).pages([settings]));
    app.scope(seed_related).await?;
    app.get(common::PAGE)
        .acting_as(&member(1, 7))
        .header("X-Inertia", "true")
        .await
        .assert_status(500);
    Ok(())
}

#[laravel::test]
async fn related_counts_and_existence_verify_the_populated_collection() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships((Work::private_tasks, Work::assigned_tasks))
        .queryable_relationships([Work::assigned_tasks])
        // Replace the entire grant. Even editors cannot sort by the hidden assigned count.
        .queryable_relationships(|user: &User| user.editor.then_some(Work::private_tasks))
        .table(|table| {
            table
                .columns([
                    TextColumn::new("total").counts(Work::private_tasks),
                    TextColumn::new("any").exists(Work::private_tasks),
                    TextColumn::new("assigned")
                        .counts(Work::assigned_tasks)
                        .sortable(true),
                    TextColumn::new("private_tasks.title"),
                ])
                .paginated([50])
        });
    let settings = Page::new("settings").content([projects.get_table().key("work")]);
    let counts = Page::new("counts").content([projects
        .get_table()
        .columns([TextColumn::new("open_tasks").counts_where(Work::private_tasks, open)])]);
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([settings, counts]),
    );
    app.scope(async || {
        seed_related().await?;
        let queries = Arc::new(AtomicUsize::new(0));
        let observed = queries.clone();
        db::listen(move |_| {
            observed.fetch_add(1, Ordering::Relaxed);
        });
        let user = member(1, 7);
        let client = acting_as(&app, &user);
        page(&client, common::PAGE)
            .await
            .assert_table_column_state_set("total", Value::Null, 1)
            .assert_table_column_state_set("any", Value::Null, 1)
            .assert_table_column_state_set("assigned", 2, 1)
            .assert_table_column_state_set("assigned", Value::Null, 3)
            .assert_table_column_state_set("total", 0, 3)
            .assert_table_column_state_set("any", false, 3);
        assert_eq!(queries.swap(0, Ordering::Relaxed), 4);
        page(&client, "/admin/counts")
            .await
            .assert_table_column_state_set("open_tasks", Value::Null, 1)
            .assert_table_column_state_set("open_tasks", 0, 50);
        assert_eq!(queries.load(Ordering::Relaxed), 3);
        let mut editor = member(2, 7);
        editor.editor = true;
        let client = acting_as(&app, &editor);
        page(&client, "/admin/counts")
            .await
            .assert_table_column_state_set("open_tasks", 1, 1);
        page(&client, common::PAGE)
            .await
            .assert_table_column_state_set("total", 2, 1)
            .assert_table_column_state_set("any", true, 1)
            .assert_table_column_state_set("private_tasks.title", Value::Null, 1)
            .assert_table_column_state_set("assigned", Value::Null, 3);
        app.post(common::PAGE)
            .acting_as(&editor)
            .json(common::call(
                "work",
                "getRecords",
                json!({"sort":"assigned"}),
                json!({}),
            ))
            .await
            .assert_status(422);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn related_values_are_searched_and_sorted_before_pagination() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships((Work::organization, Work::tasks))
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Work::name).searchable(true),
                    TextColumn::new("organization.name")
                        .searchable(true)
                        .sortable(true),
                    TextColumn::new("tasks.title")
                        .searchable(true)
                        .searchable_is_individual(true)
                        .sortable(true),
                    TextColumn::new("open_tasks")
                        .counts_where(Work::tasks, open)
                        .searchable(true)
                        .searchable_is_individual(true)
                        .sortable(true),
                ])
                .paginated([1])
                .default_sort("open_tasks")
                .default_sort_direction(Direction::Desc)
        });
    let settings = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    let fixture = app.scope(seed_related).await?;
    let user = member(1, 7);
    let client = acting_as(&app, &user);
    let mut table = page(&client, common::PAGE)
        .await
        .assert_can_see_table_records([2])
        .search_table(fixture["search"].as_str().unwrap())
        .await
        .assert_count_table_records(2);
    for order in fixture["orders"].as_array().unwrap() {
        let direction = if order["direction"] == "desc" {
            Direction::Desc
        } else {
            Direction::Asc
        };
        table = table
            .sort_table_by_direction(order["column"].as_str().unwrap(), direction)
            .await
            .assert_can_see_table_records([order["first"].as_u64().unwrap()]);
    }
    table
        .search_table("South Design")
        .await
        .assert_can_see_table_records([2])
        .search_table_columns([("open_tasks", "1")])
        .await
        .assert_count_table_records(0)
        .search_table("")
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([1])
        .search_table_columns([("tasks.title", "Review 50%")])
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([1])
        .search_table_columns([])
        .await
        .search_table("2")
        .await
        .assert_can_see_table_records([2])
        .search_table("Deleted")
        .await
        .assert_count_table_records(0);
    Ok(())
}

#[laravel::test]
async fn related_lists_hold_one_value_per_row_so_a_calculation_can_pair_fields()
-> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships([Work::tasks])
        .table(|table| {
            table.columns([
                TextColumn::new("tasks.project_code"),
                TextColumn::new("uncoded")
                    .requires(["tasks.title", "tasks.project_code"])
                    .state(|_, record: Record<String>| async move {
                        let list = |path: &str| {
                            record
                                .attributes
                                .get(path)
                                .and_then(Value::as_array)
                                .cloned()
                        };
                        let (titles, codes) = (list("tasks.title"), list("tasks.project_code"));
                        Ok(titles
                            .unwrap_or_default()
                            .into_iter()
                            .zip(codes.unwrap_or_default())
                            .filter_map(|(title, code)| code.is_null().then_some(title))
                            .collect::<Value>())
                    }),
            ])
        });
    let settings = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(async || {
        seed_related().await?;
        db::table("tasks")
            .filter(db::col("id").eq(1))
            .update(values! { project_code: None::<String> })
            .await
    })
    .await?;
    let user = member(1, 7);
    page(&acting_as(&app, &user), common::PAGE)
        .await
        .assert_table_column_state_set("tasks.project_code", json!(["P2"]), 1)
        .assert_table_column_state_set("uncoded", json!(["Design 50%"]), 1)
        .assert_table_column_state_set("uncoded", Value::Null, 2);
    Ok(())
}

#[laravel::test]
async fn related_mappings_stay_relative_and_preserve_explicit_search_paths_and_orders()
-> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships((Work::organization, Work::tasks))
        .table(|table| {
            table
                .columns([
                    TextColumn::new("organization.name")
                        .searchable("id")
                        .searchable_is_individual(true)
                        .sortable([Office::id]),
                    TextColumn::new("organization.id")
                        .searchable(Office::name)
                        .searchable_is_individual(true)
                        .sortable(["name"]),
                    TextColumn::new("tasks.title")
                        .searchable("organization.name")
                        .searchable_is_individual(true)
                        .sortable_query(|_, query: Builder<Work>, _| {
                            query.order_by(Work::id.desc())
                        }),
                    TextColumn::new("tasks_count")
                        .counts(Work::tasks)
                        .sortable(true),
                ])
                .searchable([Work::name])
                .paginated([1])
                .sort_query("tasks_count", |_, query: Builder<Work>, _| {
                    query.order_by(Work::id.desc())
                })
        });
    let settings = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(seed_related).await?;
    let user = member(1, 7);
    let client = acting_as(&app, &user);
    page(&client, common::PAGE)
        .await
        .search_table_columns([("organization.name", "9")])
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([2])
        .search_table_columns([("organization.id", "South")])
        .await
        .assert_can_see_table_records([2])
        .search_table_columns([("tasks.title", "South")])
        .await
        .assert_can_see_table_records([2])
        .search_table_columns([])
        .await
        .search_table("Project")
        .await
        .assert_count_table_records(50)
        .sort_table_by_direction("organization.name", Direction::Desc)
        .await
        .assert_can_see_table_records([2])
        .sort_table_by_direction("organization.id", Direction::Desc)
        .await
        .assert_can_see_table_records([2])
        .sort_table_by_direction("tasks.title", Direction::Asc)
        .await
        .assert_can_see_table_records([50])
        .sort_table_by_direction("tasks_count", Direction::Asc)
        .await
        .assert_can_see_table_records([50]);
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each kind of related value joins the same fifty rows"
)]
async fn related_collections_and_counts_share_a_single_query_for_fifty_rows() -> laravel::Result<()>
{
    let projects = Resource::<_, User>::new(Work::query)
        .relationships((Work::organization, Work::tasks))
        .queryable_relationships((Work::organization, Work::tasks))
        .list(RecordList::new().groups(["organization.id", "tasks.title"]))
        .attributes([
            Attribute::new("organization.id"),
            Attribute::new("organization.name"),
            Attribute::new("tasks.title"),
            Attribute::new("tasks.hours"),
            Attribute::new("tasks_count"),
            Attribute::new("open_tasks"),
            Attribute::new("open_hours"),
        ])
        .table(|table| {
            table
                .columns([
                    TextColumn::new("organization.name").sortable(true),
                    TextColumn::new("tasks.title").searchable(true),
                    TextColumn::new("tasks.hours"),
                    TextColumn::new("tasks_count").counts(Work::tasks),
                    TextColumn::new("open_tasks")
                        .counts_where(Work::tasks, open)
                        .sortable(true),
                    TextColumn::new("open_hours").sum_where(Work::tasks, Job::hours, open),
                ])
                .paginated([50])
        });
    let settings = Page::new("settings").content([projects.get_table().key("work")]);
    let detail = Page::new("detail")
        .content([TextEntry::new("tasks.title").subject(projects.get_record_subject(1))]);
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([settings, detail]),
    );
    app.scope(async || {
        seed_related().await?;
        let queries = Arc::new(Mutex::new(Vec::new()));
        let observed = queries.clone();
        db::listen(move |query| observed.lock().unwrap().push(query.sql.to_lowercase()));
        let user = member(1, 7);
        let result = app
            .get(common::PAGE)
            .acting_as(&user)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .assert_dont_see("Deleted")
            .json();
        let records = &result["props"]["page"]["schema"][0]["props"]["records"];
        assert_eq!(records.as_array().unwrap().len(), 50);
        let cells = &records[0]["cells"];
        assert_eq!(cells[0]["props"]["state"], "North");
        assert_eq!(
            cells[1]["props"]["items"],
            json!([{"state":"Design 50%"},{"state":"Review Z"}])
        );
        assert_eq!(cells[2]["props"]["items"], json!([{"state":0},{"state":7}]));
        assert_eq!(cells[3]["props"]["state"], 2);
        assert_eq!(cells[4]["props"]["state"], 1);
        assert_eq!(cells[5]["props"]["state"], 0);
        assert_eq!(records[1]["cells"][5]["props"]["state"], 8);
        assert_eq!(records[2]["cells"][4]["props"]["state"], 0);
        assert_eq!(records[2]["cells"][1]["props"]["state"], Value::Null);
        let page_queries = std::mem::take(&mut *queries.lock().unwrap());
        assert_eq!(page_queries.len(), 4, "{page_queries:?}");
        for related in ["organizations", "tasks"] {
            let queries: Vec<_> = page_queries
                .iter()
                .filter(|query| query.contains(related))
                .collect();
            assert_eq!(queries.len(), 1);
            assert!(queries[0].contains(" in (") && !queries[0].contains("union"));
        }
        for input in [
            json!({"search":"Design"}),
            json!({"sort":"open_tasks"}),
            json!({"search":"Design", "sort":"open_tasks"}),
            json!({"search":"Design", "sort":"organization.name"}),
        ] {
            app.post(common::PAGE)
                .acting_as(&user)
                .json(common::call("work", "getRecords", input, json!({})))
                .await
                .assert_ok();
            let filtered = std::mem::take(&mut *queries.lock().unwrap());
            assert_eq!(filtered.len(), 4, "{filtered:?}");
        }
        app.post(common::PAGE)
            .acting_as(&user)
            .json(common::call(
                "work",
                "getRecords",
                json!({"grouping":"organization.id", "sort":"open_tasks"}),
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.records.0.group.key", "7");
        assert_eq!(std::mem::take(&mut *queries.lock().unwrap()).len(), 4);
        app.post(common::PAGE)
            .acting_as(&user)
            .json(common::call(
                "work",
                "getRecords",
                json!({"grouping":"tasks.title"}),
                json!({}),
            ))
            .await
            .assert_status(422);
        app.get("/admin/detail")
            .acting_as(&user)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .assert_json_path("props.page.schema.0.props.items.0.text", "Design 50%")
            .assert_json_path("props.page.schema.0.props.items.1.text", "Review Z");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn related_calculations_have_independent_filters_and_cannot_include_deleted_rows()
-> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships([Work::tasks])
        .queryable_relationships([Work::tasks])
        .table(|table| {
            table
                .columns([
                    TextColumn::new("total").counts(Work::tasks),
                    TextColumn::new("open").counts_where(Work::tasks, open),
                    TextColumn::new("closed")
                        .counts_where(Work::tasks, |_, query| query.filter(Job::open.eq(false))),
                    TextColumn::new("exists").exists_where(Work::tasks, open),
                    TextColumn::new("sum").sum_where(Work::tasks, "hours", open),
                    TextColumn::new("avg").avg_where(Work::tasks, Job::hours, open),
                    TextColumn::new("min").min_where(Work::tasks, "hours", open),
                    TextColumn::new("max").max_where(Work::tasks, Job::hours, open),
                    TextColumn::new("matched").counts_where(Work::tasks, |_, query| {
                        query.join("organizations", Job::hours.expr().eq(Office::id.expr()))
                    }),
                ])
                .paginated([50])
        });
    let settings = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    let queries = Arc::new(AtomicUsize::new(0));
    app.scope(async || {
        seed_related().await?;
        let observed = Arc::clone(&queries);
        db::listen(move |_| {
            observed.fetch_add(1, Ordering::Relaxed);
        });
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let result = app
        .get(common::PAGE)
        .acting_as(&member(1, 7))
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let rows = &result["props"]["page"]["schema"][0]["props"]["records"];
    let states = |index: usize| {
        rows[index]["cells"]
            .as_array()
            .unwrap()
            .iter()
            .map(|cell| cell["props"]["state"].clone())
            .collect::<Value>()
    };
    assert_eq!(states(0), json!([2, 1, 1, true, 0, 0.0, 0, 0, 1]));
    assert_eq!(states(1), json!([2, 2, 0, true, 8, 4.0, 2, 6, 0]));
    assert_eq!(
        states(2),
        json!([0, 0, 0, false, null, null, null, null, 0])
    );
    assert_eq!(queries.load(Ordering::Relaxed), 3);
    Ok(())
}

#[laravel::test]
async fn related_summary_aliases_do_not_override_a_denied_input() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships([Work::tasks])
        .queryable_relationships([Work::tasks])
        .attributes([
            AttributeGroup::new("private")
                .readable(false)
                .attributes([Attribute::new("tasks.hours")]),
            AttributeGroup::new("totals").attributes([
                Attribute::from_attribute(RestrictedAttribute::TaskProject),
                Attribute::new("total"),
                Attribute::new("project"),
                Attribute::new("max_id"),
            ]),
        ])
        .table(|table| {
            table.columns([
                TextColumn::new("total")
                    .sum(Work::tasks, Job::hours)
                    .sortable(true)
                    .searchable_is_individual(true),
                TextColumn::new("project")
                    .min(Work::tasks, Job::project_id)
                    .sortable_query(|_, query: Builder<Work>, _| query.order_by(Work::id.desc()))
                    .searchable_is_individual(true),
                TextColumn::new("max_id").max(Work::tasks, Job::id),
            ])
        });
    let settings = Page::new("settings").content([projects.get_table().key("work")]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(seed_related).await?;
    let user = member(1, 7);
    let read = |input| {
        app.post(common::PAGE).acting_as(&user).json(common::call(
            "work",
            "getRecords",
            input,
            json!({}),
        ))
    };
    let client = acting_as(&app, &user);
    page(&client, common::PAGE)
        .await
        .assert_table_column_state_set("total", Value::Null, 1)
        .assert_table_column_state_set("project", Value::Null, 1)
        .assert_table_column_state_set("project", Value::Null, 2)
        .assert_table_column_state_set("max_id", 2, 1);
    for name in ["total", "project"] {
        read(json!({"sort":name})).await.assert_status(422);
        read(json!({"columnSearches":{(name):"7"}}))
            .await
            .assert_status(422);
    }
    Ok(())
}

#[laravel::test]
async fn related_filters_keep_each_join_row_with_its_own_parent() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships([Work::editors])
        .table(|table| {
            table.columns([
                TextColumn::new("editors.name")
                    .searchable(true)
                    .sortable(true),
                TextColumn::new("editors_count")
                    .counts(Work::editors)
                    .searchable_is_individual(true)
                    .sortable(true),
            ])
        });
    let settings = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(async || {
        seed_related().await?;
        // The North office is linked to project 1 by a closed task and project 2 by an open task.
        db::table("tasks")
            .insert(vec![
                values! {id: 6, project_id: 2, marker: 7, open: true},
                values! {id: 7, project_id: 2, marker: 9, open: true},
            ])
            .await
    })
    .await?;
    let user = member(1, 7);
    let client = acting_as(&app, &user);
    page(&client, common::PAGE)
        .await
        .assert_table_column_state_set("editors_count", 0, 1)
        .assert_table_column_state_set("editors.name", json!(["North"]), 2)
        .search_table("North")
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([2])
        .search_table("")
        .await
        .search_table_columns([("editors_count", "1")])
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([2]);
    Ok(())
}

#[derive(Clone, Copy, serde::Deserialize, Serialize, laravel::Enum)]
enum RestrictedAttribute {
    Offices,
    OtherOffices,
    TaskProject,
}

impl filament::Attributes for RestrictedAttribute {
    fn attribute(self) -> filament::Attribute {
        let (name, denied) = match self {
            Self::Offices => ("offices", 1),
            Self::OtherOffices => ("offices", 2),
            Self::TaskProject => ("tasks.project_id", 1),
        };
        filament::Attribute::new(name).authorize_view(move |context: Context| async move {
            Ok(auth::Access::from(
                context
                    .subject::<Work>()?
                    .is_none_or(|project| project.id != denied),
            ))
        })
    }
}

#[laravel::test]
async fn related_projection_checks_both_attribute_cases_before_sharing_inputs()
-> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Work::query)
        .relationships([Work::organization])
        .attributes([Attribute::from_attribute(RestrictedAttribute::Offices)])
        .table(|table| {
            table.columns([
                TextColumn::from_attribute(RestrictedAttribute::OtherOffices)
                    .counts(Work::organization),
                TextColumn::new("copy").requires(["offices"]).state(
                    |_, record: Record<String>| async move {
                        Ok(json!(record.attributes.contains_key("offices")))
                    },
                ),
            ])
        });
    let settings = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(seed_related).await?;
    let result = app
        .get(common::PAGE)
        .acting_as(&member(1, 7))
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let records = &result["props"]["page"]["schema"][0]["props"]["records"];
    for (index, allowed) in [false, false, true].into_iter().enumerate() {
        assert_eq!(records[index]["cells"][1]["props"]["state"], allowed);
    }
    Ok(())
}

#[laravel::test]
async fn related_sorts_and_searches_cannot_bypass_read_rules_or_the_cursor() -> laravel::Result<()>
{
    let projects = Resource::<_, User>::new(Work::query)
        .relationships([Work::organization])
        .queryable_relationships([Work::organization])
        .without_queryable_relationships()
        .attributes([
            AttributeGroup::new("private")
                .readable(false)
                .attributes([Attribute::new("organization.name")]),
            AttributeGroup::new("readable").attributes([
                Attribute::new("organization.marker"),
                Attribute::new("organization.email"),
                Attribute::new("tasks_count"),
                Attribute::new("organization.id"),
                Attribute::new("allowed"),
                Attribute::from_attribute(RestrictedAttribute::Offices),
            ]),
        ])
        .list(RecordList::new().only([
            "organization.name",
            "organization.marker",
            "organization.email",
            "tasks_count",
            "allowed",
            "offices",
        ]))
        .table(|table| {
            table.columns([
                TextColumn::new("organization.name")
                    .sortable(true)
                    .searchable_is_individual(true),
                TextColumn::new("organization.marker")
                    .sortable(true)
                    .searchable_is_individual(true),
                TextColumn::new("organization.email")
                    .sortable(true)
                    .searchable_is_individual(true),
                TextColumn::new("organization.id")
                    .sortable(true)
                    .searchable_is_individual(true),
                TextColumn::new("tasks_count")
                    .counts(Work::tasks)
                    .sortable(true)
                    .searchable_is_individual(true),
                TextColumn::new("allowed")
                    .counts(Work::organization)
                    .sortable(true),
                TextColumn::new("offices")
                    .counts(Work::organization)
                    .sortable(true)
                    .searchable_is_individual(true),
            ])
        });
    let settings = Page::new("settings").content([
        projects.get_table().key("page"),
        projects
            .get_table()
            .key("cursor")
            .pagination_mode(PaginationMode::Cursor),
    ]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(seed_related).await?;
    let user = member(1, 7);
    let read = |key, input| {
        app.post(common::PAGE).acting_as(&user).json(common::call(
            key,
            "getRecords",
            input,
            json!({}),
        ))
    };
    read("page", json!({"sort":"allowed"}))
        .await
        .assert_ok()
        .assert_dont_see("North");
    read("cursor", json!({"sort":"allowed"}))
        .await
        .assert_status(422);
    for name in [
        "organization.name",
        "organization.id",
        "organization.marker",
        "organization.email",
        "tasks_count",
        "offices",
    ] {
        read("page", json!({"sort":name})).await.assert_status(422);
        read("page", json!({"columnSearches":{(name):"1"}}))
            .await
            .assert_status(422);
    }
    Ok(())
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
