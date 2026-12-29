use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use filament::resources::{Attribute, Record, RecordList, Resource};
use filament::{Context, Page, Panel};
use laravel::auth::Access;
use laravel::db::{self, values};
use laravel::model::{BelongsTo, HasMany, HasOne, model};
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{User, common, editor, seed, table_app};

#[derive(Clone, Copy, Debug, PartialEq, serde::Deserialize, serde::Serialize, laravel::Enum)]
#[serde(rename_all = "snake_case")]
enum Status {
    Open,
    Closed,
}

impl filament::HasLabel for Status {
    fn label(&self) -> String {
        match self {
            Self::Open => "In progress",
            Self::Closed => "Completed",
        }
        .to_owned()
    }
}

#[model]
struct Project {
    id: u64,
    organization_id: i64,
    name: String,
    status: Status,
    budget: i64,
    #[belongs_to]
    organization: BelongsTo<Organization>,
    #[has_many]
    tasks: HasMany<Task>,
    #[has_one]
    task: HasOne<Option<Task>>,
}

#[model]
struct Task {
    id: u64,
    project_id: u64,
    title: String,
}

#[model]
struct Organization {
    id: i64,
    name: String,
}

#[derive(Clone, Copy, serde::Deserialize, serde::Serialize, laravel::Enum)]
enum ProjectAttribute {
    Budget,
    Status,
}

impl filament::Attributes for ProjectAttribute {
    fn attribute(self) -> filament::Attribute {
        if matches!(self, Self::Status) {
            return filament::Attribute::new(Project::status);
        }
        filament::Attribute::new(Project::budget)
            .searchable(true)
            .authorize_view(|context: Context| async move {
                Ok(Access::from(
                    context
                        .subject::<Project>()?
                        .is_none_or(|project| project.id == 8),
                ))
            })
    }
}

async fn organizations() -> laravel::Result<()> {
    for (id, name) in [(7, "North"), (9, "South")] {
        db::table("organizations")
            .insert(values! { id: id, name: name, email: "staff@example.com", marker: 1 })
            .await?;
    }
    Ok(())
}

fn request(term: &str) -> Value {
    common::call(
        "filament:globalSearch",
        "getResults",
        json!({"search":term}),
        json!({}),
    )
}

fn urls(response: &Value) -> Value {
    response["result"]
        .as_array()
        .unwrap()
        .iter()
        .flat_map(|group| group["results"].as_array().unwrap())
        .map(|result| result["url"].clone())
        .collect()
}

#[laravel::test]
async fn groups_matches_by_resource_and_searches_only_readable_attributes() -> laravel::Result<()> {
    let cases: Value =
        serde_json::from_str(include_str!("../../../../conformance/global-search.json"))?;
    let projects = Resource::<_, User>::new(Project::query)
        .globally_searchable(true)
        .record_title_attribute(Project::name)
        .modify_query_using(|user, query| {
            query.filter(Project::organization_id.eq(user.organization_id))
        })
        .authorize_record_using(|_: &User, project: &Project| project.status != Status::Closed)
        .attributes([
            Attribute::new(Project::name).searchable(true),
            Attribute::new(Project::status),
            Attribute::new("organization.name").searchable(true),
            Attribute::new(Project::budget)
                .searchable(true)
                .readable(false),
        ])
        .relationships([Project::organization])
        .queryable_relationships([Project::organization])
        .global_search_results_limit(2)
        .global_search_sort(-2)
        .without_global_search_sort()
        .global_search_result_title("Custom title")
        .without_global_search_result_title()
        .global_search_result_url("/items")
        .without_global_search_result_url()
        .global_search_result_details([("Status", "status"), ("Budget", "budget")])
        .pages([
            ("view", Page::route("/{record}")),
            ("edit", Page::route("/{record}/edit")),
        ]);
    let catalogue = Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .plural_model_label("catalogue")
        .globally_searchable(true)
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::status).searchable(true),
        ])
        .globally_searchable_attributes([Project::name])
        .global_search_sort(-1)
        .global_search_results_limit(1)
        .global_search_result_title(|_: &User, record: &Record<u64>| format!("Item {}", record.key))
        .global_search_result_url(|_: &User, record: &Record<u64>| {
            (record.key == 1).then(|| "/items/1".to_owned())
        });
    let app = table_app(
        Panel::new("staff")
            .global_search_key_bindings(["command+k", "ctrl+k"])
            .global_search_debounce(|_: Context| async { Ok(Duration::from_millis(250)) })
            .resources([projects, catalogue])
            .pages([Page::new("home"), Page::simple("simple")]),
    );
    app.scope(seed).await?;
    app.scope(organizations).await?;
    let user = editor();
    let url = "/staff/home";
    app.get(url)
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("panel.globalSearch", cases["panel"].clone());
    app.post(url)
        .acting_as(&user)
        .json(cases["request"].clone())
        .await
        .assert_ok()
        .assert_json_path("result", cases["groups"].clone());
    for case in cases["queries"].as_array().unwrap() {
        let response = app
            .post(url)
            .acting_as(&user)
            .json(request(case["search"].as_str().unwrap()))
            .await
            .assert_ok()
            .json();
        assert_eq!(urls(&response), case["urls"], "{case}");
    }
    app.post(url)
        .acting_as(&user)
        .json(request(&"x".repeat(1001)))
        .await
        .assert_status(422);
    app.post("/staff/simple")
        .acting_as(&user)
        .json(request("Oak"))
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn checks_page_and_edit_access_including_custom_links() -> laravel::Result<()> {
    let projects = || {
        Resource::<_, User>::new(Project::query)
            .globally_searchable(true)
            .attributes([Attribute::new(Project::name).searchable(true)])
            .authorize_edit_using(|_: &User, project: &Project| project.budget == 30)
            .pages([
                (
                    "view",
                    Page::route("/{record}").authorize_access(|context: Context| async move {
                        Ok(Access::from(context.request().route("record") == Some("1")))
                    }),
                ),
                ("edit", Page::route("/{record}/edit")),
            ])
    };
    let links =
        projects()
            .slug("links")
            .global_search_result_url(|_: &User, record: &Record<u64>| {
                Some(format!("/staff/links/{}/?tab=1", record.key))
            });
    let editors =
        projects()
            .slug("editors")
            .global_search_result_url(|_: &User, record: &Record<u64>| {
                Some(format!("/staff/editors/{}/edit", record.key))
            });
    let reports = projects().slug("reports-source").global_search_result_url(
        |_: &User, record: &Record<u64>| Some(format!("/staff/reports?project={}", record.key)),
    );
    let app = table_app(
        Panel::new("staff")
            .global_search_debounce(Duration::ZERO)
            .without_global_search_debounce()
            .resources([projects(), links, editors, reports])
            .pages([
                Page::new("dashboard"),
                Page::new("reports").authorize_access(|context: Context| async move {
                    Ok(Access::from(
                        context.request().uri().query() == Some("project=5"),
                    ))
                }),
            ]),
    );
    app.scope(seed).await?;
    app.get("/staff/dashboard")
        .acting_as(&editor())
        .await
        .assert_inertia()
        .equals(
            "panel.globalSearch",
            json!({"keyBindings": [], "debounce": 500}),
        );
    for origin in ["/staff/dashboard", "/staff/projects/1"] {
        let response = app
            .post(origin)
            .acting_as(&editor())
            .json(request("Oak"))
            .await
            .assert_ok()
            .json();
        assert_eq!(response["result"][0]["results"][1]["title"], "5");
        assert_eq!(
            urls(&response),
            json!([
                "/staff/projects/1",
                "/staff/projects/5/edit",
                "/staff/links/1/?tab=1",
                "/staff/editors/5/edit",
                "/staff/reports?project=5",
            ])
        );
    }
    Ok(())
}

#[laravel::test]
async fn rejects_other_record_destinations_but_prefers_static_pages() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .globally_searchable(true)
        .attributes([Attribute::new(Project::name).searchable(true)])
        .pages([
            ("view", Page::route("/{record}")),
            ("summary", Page::route("/summary")),
        ])
        .global_search_result_url(|_: &User, record: &Record<u64>| {
            Some(match record.key {
                1 => "/staff/projects/%35?tab=tasks".to_owned(),
                5 => "/staff/other/5/edit".to_owned(),
                _ => "/staff/projects/summary".to_owned(),
            })
        });
    let other = Resource::<_, User>::new(Project::query)
        .slug("other")
        .pages([("edit", Page::route("/{record}/edit"))]);
    let app = table_app(Panel::new("staff").resources([projects, other]));
    app.scope(seed).await?;
    let response = app
        .post("/staff/dashboard")
        .acting_as(&editor())
        .json(request("Oak"))
        .await
        .assert_ok()
        .json();
    assert_eq!(urls(&response), json!(["/staff/projects/summary"]));
    Ok(())
}

#[laravel::test]
async fn rechecks_all_words_once_per_set_of_readable_fields() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .globally_searchable(true)
        .attributes([
            Attribute::new(Project::name).searchable(true),
            Attribute::from_attribute(ProjectAttribute::Budget),
            Attribute::from_attribute(ProjectAttribute::Status),
        ])
        .global_search_result_details([("Status", Project::status)])
        .pages([("view", Page::route("/{record}"))]);
    let app = table_app(Panel::new("staff").resources([projects]));
    app.scope(async || {
        seed().await?;
        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |_| {
            counter.fetch_add(1, Ordering::Relaxed);
        });
        for (term, expected, count) in [
            (
                "Oak",
                json!([
                    "/staff/projects/1",
                    "/staff/projects/5",
                    "/staff/projects/8"
                ]),
                2,
            ),
            ("60", json!([]), 2),
            ("Oak 60", json!([]), 2),
            ("Oak 90", json!(["/staff/projects/8"]), 1),
        ] {
            let response = app
                .post("/staff/dashboard")
                .acting_as(&editor())
                .json(request(term))
                .await
                .assert_ok()
                .json();
            assert_eq!(urls(&response), expected, "{term}");
            if term == "Oak" {
                assert_eq!(
                    response["result"][0]["results"][0]["details"][0]["value"],
                    "In progress"
                );
            }
            assert_eq!(queries.swap(0, Ordering::Relaxed), count, "{term}");
        }
        Ok::<_, laravel::Error>(())
    })
    .await
}

#[laravel::test]
async fn hides_the_field_and_method_without_an_accessible_opted_in_resource() {
    for enabled in [true, false] {
        let resource = || {
            Resource::<_, User>::new(Project::query)
                .record_title_attribute(Project::name)
                .attributes([Attribute::new(Project::name).searchable(true)])
        };
        let app = table_app(
            Panel::new("staff").global_search(enabled).resources([
                resource(),
                resource()
                    .slug("disabled")
                    .globally_searchable(true)
                    .globally_searchable(false),
                resource()
                    .slug("denied")
                    .globally_searchable(true)
                    .authorize_resource_using(move |_: &User| !enabled),
                resource()
                    .slug("restricted")
                    .globally_searchable(true)
                    .list(RecordList::new().only([Project::status])),
                resource()
                    .slug("related")
                    .globally_searchable(true)
                    .relationships([Project::organization])
                    .attributes([Attribute::new("organization.name").searchable(true)]),
            ]),
        );
        app.get("/staff/dashboard")
            .acting_as(&editor())
            .await
            .assert_inertia()
            .missing("panel.globalSearch");
        app.post("/staff/dashboard")
            .acting_as(&editor())
            .json(request("Oak"))
            .await
            .assert_not_found();
    }
}

#[laravel::test]
async fn searches_collections_in_sql_and_projects_only_one_related_record() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .globally_searchable(true)
        .relationships((Project::tasks, Project::task))
        .queryable_relationships([Project::tasks])
        .attributes([
            Attribute::new("tasks.title").searchable(true),
            Attribute::new("task.title"),
        ])
        .global_search_result_title(|_: &User, record: &Record<u64>| {
            assert!(!record.attributes.contains_key("tasks.title"));
            record.attributes["task.title"].as_str().unwrap().to_owned()
        })
        .global_search_result_url("/items");
    let app = table_app(Panel::new("staff").resources([projects]));
    app.scope(async || {
        seed().await?;
        for id in 1..=3 {
            db::table("tasks")
                .insert(values! { id: id, project_id: 1, marker: 1, title: "Design" })
                .await?;
        }
        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |query| {
            let sql = query.sql.to_ascii_lowercase();
            assert!(sql.contains("limit"), "{sql}");
            counter.fetch_add(1, Ordering::Relaxed);
        });
        app.post("/staff/dashboard")
            .acting_as(&editor())
            .json(request("Design"))
            .await
            .assert_ok()
            .assert_json_path("result.0.results.0.title", "Design");
        assert_eq!(queries.load(Ordering::Relaxed), 2);
        Ok::<_, laravel::Error>(())
    })
    .await
}

#[laravel::test]
async fn batches_related_details_for_one_or_fifty_matches_without_a_count() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .globally_searchable(true)
        .attributes([
            Attribute::new(Project::name),
            Attribute::new("organization.name"),
            Attribute::new(Project::budget).readable(false),
        ])
        .globally_searchable_attributes((Project::name, "organization.name"))
        .relationships([Project::organization])
        .queryable_relationships([Project::organization])
        .split_global_search_terms(false)
        .global_search_result_details(|_: &User, record: &Record<u64>| {
            assert!(!record.attributes.contains_key("budget"));
            [
                (
                    "Organization",
                    record.attributes["organization.name"].clone(),
                ),
                ("Archived", json!(false)),
            ]
        })
        .pages([("view", Page::route("/{record}"))]);
    let app = table_app(Panel::new("staff").resources([projects]));
    app.scope(async || {
        organizations().await?;
        let projects = (1..=70)
            .map(|id| {
                values! {
                    id: id, organization_id: 7, active: true,
                    name: if id == 1 {"Oak"} else {"Ash"}, status: "open", budget: 1,
                }
            })
            .collect::<Vec<_>>();
        db::table("projects").insert(projects).await?;
        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |query| {
            let sql = query.sql.to_ascii_lowercase();
            assert!(!sql.contains("count("), "{sql}");
            if sql.contains("projects") {
                assert!(sql.contains("limit"), "{sql}");
            }
            counter.fetch_add(1, Ordering::Relaxed);
        });
        for (term, expected) in [("Oak", 1), ("North", 50), ("Oak North", 0)] {
            let response = app
                .post("/staff/dashboard")
                .acting_as(&editor())
                .json(request(term))
                .await
                .assert_ok()
                .json();
            if expected == 0 {
                assert_eq!(response["result"], json!([]));
                continue;
            }
            let results = &response["result"][0]["results"];
            assert_eq!(results.as_array().unwrap().len(), expected);
            assert_eq!(
                results[0]["details"],
                json!([{"label":"Organization", "value":"North"}, {"label":"Archived", "value":"false"}])
            );
            assert_eq!(queries.swap(0, Ordering::Relaxed), 2);
        }
        Ok::<_, laravel::Error>(())
    })
    .await
}
