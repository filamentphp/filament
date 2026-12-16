//! Model reads on registered resources, without a page or an HTTP request.

mod common;

use std::collections::BTreeMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::Panel;
use filament::resources::{ListRead, Record, RecordRead, RegisteredResource, Resource};
use laravel::auth;
use laravel::db::{self, AnyRow, Decode, Direction, values};
use laravel::model::model;
use laravel::pagination::Paginator;
use laravel::testing::prelude::*;
use serde::Serialize;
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

struct Access {
    tenant: i64,
    manager: bool,
}

impl Access {
    fn from_case(case: &Value) -> Self {
        Self {
            tenant: case["tenant"].as_i64().expect("tenant"),
            manager: case["manager"] == true,
        }
    }
}

fn panels() -> BTreeMap<&'static str, Panel> {
    let staff = Resource::new(Project::query)
        .modify_query_using(|access: &Access, query| {
            query.filter(Project::organization_id.eq(access.tenant))
        })
        .authorize_record_using(|access: &Access, record: &Project| {
            access.manager || record.status != "closed"
        })
        .attributes(|access: &Access| {
            if access.manager {
                vec!["name", "status", "budget"]
            } else {
                vec!["name", "status"]
            }
        })
        .reads([
            RecordRead::default().into(),
            RecordRead::new("summary").only(["name"]).into(),
            ListRead::default()
                .filters(["budget"])
                .sorts(["budget"])
                .into(),
            ListRead::new("active")
                .filter(Project::active.eq(true))
                .only(["name", "status"])
                .filters(["status"])
                .sorts(["name"])
                .default_sort("name")
                .paginated([2, 5])
                .into(),
        ]);
    let customer = Resource::new(Project::query)
        .modify_query_using(|access: &Access, query| {
            query
                .filter(Project::organization_id.eq(access.tenant))
                .filter(Project::status.eq("open"))
        })
        .attributes(["name"]);

    BTreeMap::from([
        ("staff", Panel::new("staff").pages([]).resources([staff])),
        (
            "customer",
            Panel::new("customer").pages([]).resources([customer]),
        ),
    ])
}

async fn paginate(
    projects: &Resource<Project, Access>,
    access: &Access,
    options: &Value,
) -> laravel::Result<Paginator<Record<u64>>> {
    let mut query = projects.paginate(access);
    if let Some(read) = options["read"].as_str() {
        query = query.read(read);
    }
    if let Some(filters) = options["filters"].as_object() {
        for (name, value) in filters {
            query = query.filter(name, value.clone());
        }
    }
    if let Some(sort) = options["sort"].as_str() {
        query = query.sort(sort);
    }
    if let Some(direction) = options["direction"].as_str() {
        query = query.direction(direction.parse()?);
    }
    if let Some(page) = options.get("page") {
        query = query.page(serde_json::from_value(page.clone())?);
    }
    if let Some(size) = options.get("perPage") {
        query = query.per_page(serde_json::from_value(size.clone())?);
    }
    query.await
}

async fn seed() -> laravel::Result<Value> {
    let cases: Value = serde_json::from_str(include_str!("../../../conformance/reads.json"))?;
    let rows = cases["projects"]
        .as_array()
        .expect("projects")
        .iter()
        .map(|project| {
            values! {
                id: project["id"].as_u64().expect("key"),
                organization_id: project["organization_id"].as_i64().expect("tenant"),
                active: project["active"].as_bool().expect("active"),
                name: project["name"].as_str().expect("name"),
                status: project["status"].as_str().expect("status"),
                budget: project["budget"].as_i64().expect("budget"),
            }
        })
        .collect::<Vec<_>>();
    db::table("projects").insert(rows).await?;
    Ok(cases)
}

#[laravel::test]
async fn shared_reads_apply_the_current_callers_access_to_each_panels_resource() {
    let panels = panels();
    let app = common::configure(panels.clone().into_values())
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        let cases = seed().await?;
        let resource = |case: &Value| {
            panels[case["panel"].as_str().expect("panel")].resource::<Project, Access>("projects")
        };

        for case in cases["records"].as_array().expect("records") {
            let access = Access::from_case(case);
            let key = case["key"].as_u64().expect("key");
            let mut query = resource(case)?.find(&access, key);
            if let Some(read) = case["read"].as_str() {
                query = query.read(read);
            }
            let record = query.await?;
            assert_eq!(
                record.as_ref().map(|record| record.key),
                (!case["attributes"].is_null()).then_some(key),
                "{case}"
            );
            assert_eq!(
                json!(record.map(|record| record.attributes)),
                case["attributes"],
                "{case}"
            );
        }

        let projects = cases["projects"].as_array().expect("projects");
        for case in cases["lists"].as_array().expect("lists") {
            let page = paginate(resource(case)?, &Access::from_case(case), case).await?;
            assert_eq!(page.total(), case["total"], "{case}");
            let keys = page
                .items()
                .iter()
                .map(|record| record.key)
                .collect::<Vec<_>>();
            assert_eq!(json!(keys), case["keys"], "{case}");
            for record in page.items() {
                let row = projects
                    .iter()
                    .find(|row| row["id"] == record.key)
                    .expect("project");
                let expected = case["attributes"]
                    .as_array()
                    .expect("attributes")
                    .iter()
                    .map(|attribute| {
                        let name = attribute.as_str().expect("attribute");
                        (name.to_owned(), row[name].clone())
                    })
                    .collect::<Map<_, _>>();
                assert_eq!(record.attributes, expected, "{case}");
            }
        }

        let staff = panels["staff"].resource::<Project, Access>("projects")?;
        let access = Access {
            tenant: 7,
            manager: false,
        };
        for options in cases["invalidLists"].as_array().expect("invalid lists") {
            assert!(
                paginate(staff, &access, options).await.is_err(),
                "{options}"
            );
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("shared resource reads");
}

async fn view_project(access: &Access, project: &Project) -> laravel::Result<auth::Access> {
    if access.tenant != project.organization_id {
        return Err(laravel::Error::msg("missing membership"));
    }

    Ok(access.manager.into())
}

#[laravel::test]
async fn a_denied_record_is_unavailable_but_a_policy_error_propagates() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query).authorize_record_using(view_project);
        let access = Access {
            tenant: 7,
            manager: false,
        };
        assert!(projects.find(&access, 1).await?.is_none());
        assert!(projects.find(&access, 2).await.is_err());
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("async policy");
}

#[model(table = "regions", route_key = "name")]
struct SalesRegion {
    #[key]
    code: String,
    #[column("region_name")]
    name: String,
}

#[laravel::test]
async fn a_panel_uses_the_model_name_key_and_mapped_columns_and_replaces_earlier_registrations() {
    let panel = Panel::new("staff")
        .resources([Resource::<_, Access>::new(Project::query).attributes(["name"])])
        .resources([
            RegisteredResource::from(Resource::<_, Access>::new(Project::query).slug("work")),
            Resource::<_, Access>::new(SalesRegion::query)
                .attributes(["name"])
                .reads([
                    RecordRead::default().into(),
                    ListRead::default()
                        .filters(["name"])
                        .default_sort("name")
                        .default_sort_direction(Direction::Desc)
                        .into(),
                ])
                .into(),
        ]);
    let app = common::configure([panel.clone()])
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
        };
        assert!(panel.resource::<Project, Access>("projects").is_err());
        assert!(panel.resource::<Project, Access>("sales-regions").is_err());
        let projects = panel.resource::<Project, Access>("work")?;
        assert!(
            projects
                .find(&access, 3)
                .await?
                .expect("project")
                .attributes
                .is_empty()
        );
        assert_eq!(projects.paginate(&access).await?.per_page(), 10);

        db::table("regions")
            .insert([
                values! {code: "CA", region_name: "North"},
                values! {code: "US", region_name: "North"},
            ])
            .await?;
        let regions = panel.resource::<SalesRegion, Access>("sales-regions")?;
        let region = regions
            .find(&access, "CA".to_owned())
            .await?
            .expect("region");
        assert_eq!(region.key, "CA");
        assert_eq!(region.attributes["name"], "North");
        let regions = regions.paginate(&access).filter("name", "North").await?;
        assert_eq!(regions.items()[0].key, "US");
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("registered resources");
}

#[laravel::test]
async fn named_reads_only_narrow_the_scope_and_never_fall_back_to_default_reads() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
        };
        let projects = Resource::new(Project::query)
            .modify_query_using(|_, query| query.filter(Project::id.eq(1) | Project::id.eq(3)))
            .attributes(|_: &Access| ["budget"])
            .attributes(["name", "organization_id"])
            .reads([
                RecordRead::new("summary")
                    .only(["name", "organization_id", "budget"])
                    .into(),
                ListRead::new("active")
                    .filter(Project::active.eq(true))
                    .into(),
            ]);
        let record = projects
            .find(&access, 1)
            .read("summary")
            .await?
            .expect("record");
        assert_eq!(json!(record.attributes), json!({"name": "Oak"}));
        assert!(projects.find(&access, 2).read("summary").await?.is_none());
        assert!(projects.find(&access, 1).await.is_err());
        assert!(projects.paginate(&access).await.is_err());
        let active = projects.paginate(&access).read("active").await?;
        assert_eq!(active.total(), 1);
        assert_eq!(active.items()[0].key, 1);

        let projects = projects
            .attributes(["active", "name"])
            .reads([ListRead::default()
                .only(["active"])
                .filters(["active", "name"])
                .sorts(["name"])
                .into()]);
        let inactive = projects.paginate(&access).filter("active", false).await?;
        assert_eq!(inactive.items()[0].key, 3);
        assert_eq!(
            json!(inactive.items()[0].attributes),
            json!({"active": false})
        );
        assert!(
            projects
                .paginate(&access)
                .filter("name", "Elm")
                .await
                .is_err()
        );
        assert!(projects.paginate(&access).sort("name").await.is_err());
        assert!(
            projects
                .paginate(&access)
                .filter("active", json!([]))
                .await
                .is_err()
        );
        assert!(projects.paginate(&access).page(0).await.is_err());
        assert!(projects.paginate(&access).page(u64::MAX).await.is_err());
        assert!(projects.reads([]).paginate(&access).await.is_err());
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("named reads");
}

#[laravel::test]
async fn a_list_rejects_excluded_options_before_querying_and_can_replace_its_settings() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
        };
        let list = || {
            ListRead::default()
                .filters(["budget"])
                .sorts(["name", "budget"])
                .paginated([2, 10])
                .default_sort("name")
                .default_sort_direction(Direction::Desc)
                .only(["name"])
        };
        let projects = Resource::new(Project::query)
            .attributes(["name", "budget"])
            .reads([list().into()]);

        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |_| {
            counter.fetch_add(1, Ordering::Relaxed);
        });
        assert!(projects.paginate(&access).sort("budget").await.is_err());
        assert!(
            projects
                .paginate(&access)
                .filter("budget", 0)
                .await
                .is_err()
        );
        assert!(projects.paginate(&access).page(0).await.is_err());
        assert_eq!(queries.load(Ordering::Relaxed), 0);

        assert_eq!(projects.paginate(&access).await?.per_page(), 10);
        assert_eq!(
            projects.paginate(&access).per_page(2).await?.items()[0].key,
            8
        );
        let projects = projects.reads([list()
            .without_only()
            .without_default_sort()
            .sorts([])
            .into()]);
        let page = projects.paginate(&access).filter("budget", 0).await?;
        assert_eq!(
            json!(page.items()[0].attributes),
            json!({"name": "Ash", "budget": 0})
        );
        assert_eq!(
            projects.paginate(&access).per_page(2).await?.items()[0].key,
            1
        );
        assert!(projects.paginate(&access).sort("name").await.is_err());
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("replacement list settings");
}

#[model(table = "projects")]
struct RenamedProject {
    id: u64,
    #[serde(skip)]
    organization_id: i64,
    #[serde(rename = "displayName")]
    name: String,
    #[serde(rename = "name")]
    status: String,
}

#[laravel::test]
async fn skipped_or_renamed_fields_cannot_be_substituted_filtered_or_sorted() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
        };
        let projects = Resource::new(RenamedProject::query)
            .attributes(["name", "organization_id"])
            .reads([
                RecordRead::default().into(),
                ListRead::default()
                    .filters(["organization_id"])
                    .sorts(["name"])
                    .into(),
            ]);
        let record = projects.find(&access, 1).await?.expect("project");
        assert!(record.attributes.is_empty());
        assert!(projects.paginate(&access).sort("name").await.is_err());
        for tenant in [7, 999] {
            assert!(
                projects
                    .paginate(&access)
                    .filter("organization_id", tenant)
                    .await
                    .is_err()
            );
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("model field visibility");
}

#[test]
#[should_panic(expected = "duplicate resource slug")]
fn two_resources_cannot_share_a_slug_in_one_panel() {
    let _ = Panel::new("staff").resources([
        Resource::<_, Access>::new(Project::query),
        Resource::new(Project::query),
    ]);
}

#[test]
#[should_panic(expected = "duplicate list read")]
fn a_list_cannot_be_defined_twice() {
    let _ = Resource::<_, Access>::new(Project::query)
        .reads([ListRead::default().into(), ListRead::default().into()]);
}

// Laravel's model hooks cover writes. Count one required column decode per loaded model instead.
static LOADED: AtomicUsize = AtomicUsize::new(0);

#[derive(Clone, Debug, Serialize)]
struct MeasuredBudget(i64);

impl Decode for MeasuredBudget {
    fn decode(row: &AnyRow, index: usize) -> laravel::Result<Self> {
        LOADED.fetch_add(1, Ordering::Relaxed);
        Ok(Self(i64::decode(row, index)?))
    }
}

impl From<&MeasuredBudget> for db::Value<'_> {
    fn from(budget: &MeasuredBudget) -> Self {
        budget.0.into()
    }
}

impl From<MeasuredBudget> for db::Value<'_> {
    fn from(budget: MeasuredBudget) -> Self {
        budget.0.into()
    }
}

#[model(table = "projects")]
struct MeasuredProject {
    id: u64,
    organization_id: i64,
    active: bool,
    name: String,
    status: String,
    budget: MeasuredBudget,
}

#[laravel::test]
async fn a_page_over_ten_thousand_tied_records_counts_once_and_loads_only_that_page() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        for start in (1..=10_000).step_by(100) {
            let rows = (start..start + 100)
                .map(|id| {
                    values! {
                        id: id,
                        organization_id: id % 2,
                        active: id % 3 != 0,
                        name: "Same",
                        status: "open",
                        budget: 123,
                    }
                })
                .collect::<Vec<_>>();
            db::table("projects").insert(rows).await?;
        }
        let projects = Resource::new(MeasuredProject::query)
            .modify_query_using(|access: &Access, query| {
                query.filter(MeasuredProject::organization_id.eq(access.tenant))
            })
            .attributes(["name", "status"])
            .reads([ListRead::new("active")
                .filter(MeasuredProject::active.eq(true))
                .filters(["status"])
                .sorts(["name"])
                .into()]);

        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |_| {
            counter.fetch_add(1, Ordering::Relaxed);
        });
        let access = Access {
            tenant: 1,
            manager: false,
        };
        let page = projects
            .paginate(&access)
            .read("active")
            .filter("status", "open")
            .sort("name")
            .direction(Direction::Desc)
            .page(40)
            .per_page(25)
            .await?;

        assert_eq!(queries.load(Ordering::Relaxed), 2);
        assert_eq!(LOADED.load(Ordering::Relaxed), 25);
        assert_eq!(page.total(), 3333);
        let expected = (1..=10_000)
            .rev()
            .filter(|id| id % 2 == 1 && id % 3 != 0)
            .skip(39 * 25)
            .take(25)
            .collect::<Vec<_>>();
        assert_eq!(
            page.items()
                .iter()
                .map(|record| record.key)
                .collect::<Vec<_>>(),
            expected
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("bounded page");
}
