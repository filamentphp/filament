use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::forms::TextInput;
use filament::resources::filters::{Filter, SelectFilter};
use filament::resources::{
    Attribute as ResourceAttribute, DataSource, DataSourceOptions, Record, RecordList, Resource,
};
use filament::tables::{Direction, ListOptions, PaginationMode, Records, TextColumn};
use filament::{Attribute, Attributes, Context, Page, Panel};
use laravel::Application;
use laravel::Enum;
use laravel::auth::Access;
use laravel::db::{self, Builder, values};
use laravel::model::{BelongsTo, Users, model};
use laravel::pagination::Paginator;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::{User, common, member, migrations, seed};

#[model]
struct Project {
    id: u64,
    #[serde(skip)]
    organization_id: i64,
    active: bool,
    name: String,
    status: String,
    budget: i64,
    #[belongs_to]
    organization: BelongsTo<Organization>,
}

#[model]
struct Organization {
    id: i64,
    name: String,
    #[serde(skip)]
    email: String,
    #[serde(skip)]
    marker: i64,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ProjectAttribute {
    Name,
    Status,
    Budget,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new(Project::name).sortable(true).authorize_view(
                |context: Context| async move {
                    let closed = context
                        .subject::<Project>()?
                        .is_some_and(|project| project.status == "closed");
                    Ok(Access::from(!(is_auditor(&context).await? && closed)))
                },
            ),
            Self::Status => Attribute::new(Project::status),
            Self::Budget => Attribute::new(Project::budget)
                .sortable(true)
                .authorize_view(|context: Context| async move {
                    Ok(Access::from(!is_auditor(&context).await?))
                }),
        }
    }
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum CountryAttribute {
    Name,
    Region,
    Population,
}

impl Attributes for CountryAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new("name").sortable(true),
            Self::Region => {
                Attribute::new("region").authorize_view(|context: Context| async move {
                    let asian = context
                        .subject::<Record<String>>()?
                        .is_some_and(|country| country.attributes["region"] == "asia");
                    Ok(Access::from(!(is_auditor(&context).await? && asian)))
                })
            }
            Self::Population => {
                Attribute::new("population").authorize_view(|context: Context| async move {
                    Ok(Access::from(!is_auditor(&context).await?))
                })
            }
        }
    }
}

/// Whether the caller is auditor 2. A guest may view every value.
async fn is_auditor(context: &Context) -> laravel::Result<bool> {
    Ok(context
        .request()
        .user::<User>()
        .await?
        .is_some_and(|user| user.id == 2))
}

fn fixture() -> Value {
    serde_json::from_str(include_str!("../../../../conformance/data-requests.json")).unwrap()
}

fn scoped() -> Resource<Project, User> {
    Resource::new(Project::query)
        .modify_query_using(|_: &User, query| query.filter(Project::organization_id.eq(7)))
}

fn projects() -> Resource<Project, User> {
    let statuses =
        SelectFilter::new(Project::status).options([("open", "Open"), ("closed", "Closed")]);
    let cost = Filter::new("cost")
        .form([
            TextInput::new("from").integer(),
            TextInput::new("until").integer(),
        ])
        .query(|_, query: Builder<Project>, data| {
            query
                .filter(data["from"].as_i64().map(|from| Project::budget.ge(from)))
                .filter(
                    data["until"]
                        .as_i64()
                        .map(|until| Project::budget.le(until)),
                )
        });
    scoped()
        .authorize_resource_using(|user: &User| user.id != 3)
        .relationships([Project::organization])
        .attributes(ProjectAttribute::VARIANTS)
        .record_title_attribute(Project::name)
        .list(
            RecordList::new()
                .filters((statuses, cost))
                .default_sort(Project::name)
                .paginated([2, 5]),
        )
        .lists([
            (
                "simple",
                RecordList::new().pagination_mode(PaginationMode::Simple),
            ),
            (
                "cursor",
                RecordList::new().pagination_mode(PaginationMode::Cursor),
            ),
            ("active", RecordList::new().filter(Project::active.eq(true))),
            (
                "assignable",
                RecordList::new()
                    .filter(Project::active.eq(true))
                    .filter(Project::status.eq("open")),
            ),
            (
                "closed",
                RecordList::new().filter(Project::status.eq("closed")),
            ),
        ])
        .data_source(|source: DataSource<User>| {
            source
                .lists(["active", "assignable", "simple", "cursor"])
                .only((
                    Project::name,
                    Project::status,
                    Project::budget,
                    "organization.name",
                ))
        })
}

fn countries(countries: Map<String, Value>) -> DataSource {
    DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .record_title_attribute("name")
        .list(
            RecordList::new()
                .filters([SelectFilter::new("region").options([
                    ("europe", "Europe"),
                    ("asia", "Asia"),
                    ("americas", "Americas"),
                ])])
                .sort("region_then_name")
                .default_sort("name")
                .paginated([2, 5]),
        )
        .records(move |_, options: DataSourceOptions| {
            let rows = country_rows(&countries, &options);
            async { Ok(rows) }
        })
}

fn country_rows(
    countries: &Map<String, Value>,
    options: &DataSourceOptions,
) -> Vec<Record<String>> {
    let mut rows: Vec<_> = countries
        .iter()
        .filter(|(key, country)| {
            options
                .list
                .filters
                .get("region")
                .is_none_or(|region| *region == country["region"])
                && options.search.as_ref().is_none_or(|search| {
                    country["name"]
                        .as_str()
                        .unwrap()
                        .to_lowercase()
                        .contains(&search.to_lowercase())
                })
                && options.keys.as_ref().is_none_or(|keys| keys.contains(key))
        })
        .map(|(key, country)| Record::new(key.clone(), country.as_object().unwrap().clone()))
        .collect();
    let sort = options.list.sort.as_deref().unwrap_or("name");
    rows.sort_by(|left, right| {
        let compare = |name: &str| {
            left.attributes[name]
                .as_str()
                .cmp(&right.attributes[name].as_str())
        };
        if sort == "region_then_name" {
            compare("region").then_with(|| compare("name"))
        } else {
            compare(sort)
        }
    });
    if options.list.direction == Direction::Desc {
        rows.reverse();
    }
    rows
}

fn data_app(panel: Panel, source: Option<DataSource>) -> Application {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_routing(move |routing, _| {
            if let Some(source) = source {
                routing.web(|route| source.register(route));
            }
        })
        .with_migrations(migrations())
        .create()
}

async fn seed_organizations() -> laravel::Result<()> {
    for organization in fixture()["organizations"].as_array().unwrap() {
        db::table("organizations")
            .insert(values! {
                id: organization["id"].as_i64().unwrap(),
                name: organization["name"].as_str().unwrap(),
                email: "team@example.com",
                marker: 1,
            })
            .await?;
    }
    Ok(())
}

#[laravel::test]
async fn records_respect_denied_named_sorts_and_the_inherited_allowlist() {
    let projects = scoped()
        .table(|table| {
            table.columns([TextColumn::from_attribute(ProjectAttribute::Budget)
                .sortable_query(|_, _: Builder<Project>, _| panic!("records use the name only"))])
        })
        .list(
            RecordList::new()
                .default_sort(Project::budget)
                .default_sort_direction(Direction::Desc),
        )
        .lists([("limited", RecordList::new().sorts([]))]);
    let records = |_, options: ListOptions| async move {
        // Expose the applied order even when the caller cannot see the budget column.
        let order = format!(
            "{}:{:?}",
            options.sort.as_deref().unwrap_or("key"),
            options.direction
        );
        Ok(vec![Record::new(order, [("budget", json!(30))])])
    };
    let page = Page::new("settings").content(vec![
        projects.get_table().without_query().records(records),
        projects
            .get_table_for_list("limited")
            .key("limited")
            .without_query()
            .records(records),
        projects
            .get_table()
            .key("reset")
            .without_query()
            .without_default_sort()
            .records(records),
    ]);
    let app = data_app(
        Panel::new("admin").resources([projects]).pages([page]),
        None,
    );
    for (id, table, order, sortable) in [
        (1, "projects", "budget:Desc", true),
        (2, "projects", "key:Asc", false),
        (1, "limited", "budget:Desc", false),
        (1, "reset", "key:Asc", true),
    ] {
        let user = member(id, 7);
        let read = |arguments| {
            app.post(common::PAGE).acting_as(&user).json(common::call(
                table,
                "getRecords",
                arguments,
                json!({}),
            ))
        };
        let response = read(json!({})).await;
        response
            .assert_ok()
            .assert_json_path("result.records.0.key", order);
        if id == 2 {
            response
                .assert_json_path("result.columns", json!([]))
                .assert_json_path("result.records.0.cells", json!([]));
        } else {
            response.assert_json_path("result.columns.0.sortable", sortable);
        }
        read(json!({"sort":"budget"}))
            .await
            .assert_status(if sortable { 200 } else { 422 });
    }
}

#[laravel::test]
async fn data_sources_answer_the_shared_data_requests() {
    let fixture = fixture();
    let panel = Panel::new("admin").pages([]).resources(vec![
        projects(),
        scoped().slug("archive").data_source(true),
        scoped()
            .slug("directory")
            .relationships([Project::organization])
            .attributes([
                ResourceAttribute::from_attribute(ProjectAttribute::Name),
                ResourceAttribute::from_attribute(ProjectAttribute::Status),
                ResourceAttribute::from_attribute(ProjectAttribute::Budget).readable(false),
                ResourceAttribute::new("organization.name").readable(false),
            ])
            .record_title_attribute(Project::name)
            .list(RecordList::new().paginated([2, 5]).sort_query(
                "budget",
                |_, query: Builder<Project>, direction| {
                    query.order_by(Project::budget.expr().order(direction))
                },
            ))
            .lists([("statuses", RecordList::new().only([Project::status]))])
            .data_source(|source: DataSource<User>| {
                source.lists(["statuses"]).only((
                    Project::name,
                    Project::status,
                    Project::budget,
                    "organization.name",
                ))
            }),
        scoped().slug("catalog"),
    ]);
    let app = data_app(
        panel,
        Some(countries(fixture["countries"].as_object().unwrap().clone())),
    );
    app.scope(async || {
        seed().await?;
        seed_organizations().await
    })
    .await
    .unwrap();

    for case in fixture["cases"].as_array().unwrap() {
        let mut request = app.post(case["path"].as_str().unwrap()).json(&case["json"]);
        match case["caller"].as_str().unwrap_or("member") {
            "guest" => {}
            "blocked" => request = request.acting_as(&member(3, 7)),
            "auditor" => request = request.acting_as(&member(2, 7)),
            _ => request = request.acting_as(&member(1, 7)),
        }
        let response = request.await;
        assert_eq!(
            u64::from(response.status().as_u16()),
            case["status"].as_u64().unwrap(),
            "{case}: {}",
            response.text()
        );
        if let Some(expected) = case.get("response") {
            assert_eq!(response.text(), expected.to_string(), "{}", case["json"]);
            assert_eq!(
                response.header("cache-control"),
                Some("private, no-store"),
                "{case}"
            );
        } else if let Some(parameter) = case.get("parameter") {
            assert_eq!(
                response.json(),
                json!({"message": "Invalid data request.", "parameter": parameter}),
                "{case}"
            );
        }
    }
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum RelatedAttribute {
    Organization,
}

impl Attributes for RelatedAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("organization.name").authorize_view(|context: Context| async move {
            Ok(Access::from(
                context
                    .subject::<Project>()?
                    .is_none_or(|project| project.active),
            ))
        })
    }
}

#[laravel::test]
async fn data_reads_use_only_variants_and_explicit_related_values_but_keep_list_defaults() {
    let panel = Panel::new("admin").pages([]).resources([
        scoped()
            .relationships([Project::organization])
            .attributes(|_: &User| {
                [
                    ResourceAttribute::from_attribute(ProjectAttribute::Name),
                    ResourceAttribute::new(Project::budget),
                    ResourceAttribute::from_attribute(RelatedAttribute::Organization),
                ]
            })
            .table(|table| {
                table
                    .columns([TextColumn::new(Project::budget)])
                    .default_sort(Project::name)
                    .paginated([2])
            })
            .data_source(|source: DataSource<User>| {
                source.only((Project::name, Project::budget, "organization.name"))
            }),
        scoped()
            .slug("archive")
            .relationships([Project::organization])
            .table(|table| table.columns([TextColumn::from_attribute(ProjectAttribute::Name)]))
            .data_source(|source: DataSource<User>| {
                source.record_only((Project::name, "organization.name"))
            }),
    ]);
    let app = data_app(panel, None);
    app.scope(async || {
        seed().await?;
        seed_organizations().await
    })
    .await
    .unwrap();
    let read = async |slug: &str, body: Value| {
        let response = app
            .post(format!("/admin/_data/{slug}"))
            .acting_as(&member(1, 7))
            .json(body)
            .await;
        response.assert_ok();
        response.json()
    };
    assert_eq!(
        read("projects", json!({})).await["records"],
        json!([
            {"key": "6", "attributes": {"name": "Ash", "organization.name": "North"}},
            {"key": "3", "attributes": {"name": "Elm"}},
        ])
    );
    assert_eq!(
        read("projects", json!({"key": "3"})).await["record"]["attributes"],
        json!({"name": "Elm"})
    );
    assert_eq!(
        read("archive", json!({"key": "3"})).await["record"]["attributes"],
        json!({"organization.name": "North"})
    );
    assert_eq!(
        read("archive", json!({})).await["records"][0]["attributes"],
        json!({})
    );
}

#[laravel::test]
async fn pagination_modes_bind_data_cursors_to_the_source_and_caller() {
    let source = DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .list(
            RecordList::new()
                .sort("name")
                .searchable(["name"])
                .individually_searchable(["region"])
                .paginated([1])
                .pagination_mode(PaginationMode::Cursor),
        )
        .records(|_, options| async move {
            let (key, previous, next) = match options.list.cursor.as_deref() {
                None => ("GB", None, Some("after GB".to_owned())),
                Some("after GB") => ("ZA", Some("before ZA".to_owned()), None),
                _ => panic!("unrecognized cursor"),
            };
            Ok(Records::cursor(
                vec![Record::new(key.to_owned(), Map::new())],
                previous,
                next,
            ))
        });
    let resource = scoped()
        .attributes(ProjectAttribute::VARIANTS)
        .table(|table| table.paginated([2]).pagination_mode(PaginationMode::Cursor))
        .list(
            RecordList::new()
                .searchable([Project::name])
                .individually_searchable([Project::status]),
        )
        .data_source(true);
    let app = data_app(
        Panel::new("admin").pages([]).resources([resource]),
        Some(source),
    );
    app.scope(seed).await.unwrap();
    let post =
        async |path: &str, body: Value| app.post(path).acting_as(&member(1, 7)).json(body).await;
    let countries = "/_data/countries";
    let projects = "/admin/_data/projects";
    post(countries, json!({"sort":"name"}))
        .await
        .assert_status(422)
        .assert_json_path("parameter", "sort");
    let first = post(countries, json!({})).await.assert_ok().json();
    let cursor = first["nextCursor"].as_str().unwrap();
    assert_ne!(cursor, "after GB");
    post(countries, json!({"cursor":cursor}))
        .await
        .assert_ok()
        .assert_json_path("records.0.key", "ZA");
    for request in [
        json!({"cursor":cursor,"search":"Britain"}),
        json!({"cursor":cursor,"columnSearches":{"region":"Europe"}}),
    ] {
        post(countries, request)
            .await
            .assert_status(422)
            .assert_json_path("parameter", "cursor");
    }
    // This provider always returns a cursor page, even when asked for numbered results.
    for request in [
        json!({"options": {}}),
        json!({"optionLabels": ["GB"]}),
        json!({"key": "GB"}),
    ] {
        post(countries, request).await.assert_status(500);
    }
    app.post(countries)
        .acting_as(&member(2, 7))
        .json(json!({"cursor":cursor}))
        .await
        .assert_status(422);
    post(projects, json!({"cursor":cursor}))
        .await
        .assert_status(422);
    let first = post(projects, json!({"attributes":[], "sort":"name"}))
        .await
        .assert_ok()
        .json();
    let cursor = first["nextCursor"].as_str().unwrap();
    post(
        projects,
        json!({"attributes":["name"], "cursor":cursor, "sort":"name"}),
    )
    .await
    .assert_ok()
    .assert_json_path("records.0.attributes.name", "Fir");
    for request in [
        json!({"cursor":null}),
        json!({"cursor":cursor, "key":"1"}),
        json!({"cursor":cursor, "options":{}}),
        json!({"cursor":cursor,"sort":"name","columnSearches":{"status":"open"}}),
    ] {
        post(projects, request)
            .await
            .assert_status(422)
            .assert_json_path("parameter", "cursor");
    }
}

#[laravel::test]
async fn pagination_modes_use_numbered_options_and_lookups_with_a_cursor_provider() {
    let source = DataSource::new("cities")
        .attributes(CountryAttribute::VARIANTS)
        .record_title_attribute("name")
        .list(
            RecordList::new()
                .paginated([1])
                .pagination_mode(|_: &Context| PaginationMode::Cursor),
        )
        .records(|_, options| async move {
            let cities = json!({"3": {"name": "Oslo"}, "5": {"name": "Oxford"}});
            let mut rows = country_rows(cities.as_object().unwrap(), &options);
            if options.list.pagination_mode == PaginationMode::Cursor {
                rows.truncate(1);
                return Ok(Records::cursor(rows, None, Some("after Oslo".to_owned())));
            }
            assert_eq!(options.list.pagination_mode, PaginationMode::Simple);
            assert_eq!(options.list.cursor, None);
            assert_eq!(options.list.per_page, 1);
            let page = options.list.page;
            if options.keys.is_some() {
                let total = rows.len() as u64;
                return Ok(Paginator::new(rows, total, 1, page).into());
            }
            let mut matches = rows.into_iter().skip(usize::try_from(page - 1).unwrap());
            let rows = matches.next().into_iter().collect();
            Ok(Records::simple(rows, matches.next().is_some()))
        });
    let app = data_app(Panel::new("admin").pages([]), Some(source));
    let read = async |body: Value| {
        app.post("/_data/cities")
            .acting_as(&member(1, 7))
            .json(body)
            .await
            .assert_ok()
            .json()
    };
    let first = read(json!({})).await;
    assert_eq!(first["records"][0]["key"], "3");
    assert!(first["nextCursor"].is_string());
    assert_eq!(
        read(json!({"options": {"page": 1}})).await,
        json!({"options": [{"value": "3", "label": "Oslo"}], "hasMore": true})
    );
    for options in [json!({"page": 2, "search": "O"}), json!({"search": "Ox"})] {
        assert_eq!(
            read(json!({"options": options})).await,
            json!({"options": [{"value": "5", "label": "Oxford"}], "hasMore": false})
        );
    }
    assert_eq!(
        read(json!({"optionLabels": ["5"]})).await,
        json!({"optionLabels": {"5": "Oxford"}})
    );
    assert_eq!(read(json!({"key": "5"})).await["record"]["key"], "5");
}

#[laravel::test]
async fn data_source_list_searches_are_scoped_and_separate_from_title_searches() {
    let countries = DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .record_title_attribute("name")
        .list(
            RecordList::new()
                .searchable(["name", "population"])
                .individually_searchable(["region"]),
        )
        .records(|_, options| async move {
            if let Some(title) = options.search {
                assert_eq!(title, "Paris");
                assert!(options.list.search.is_none());
                assert_eq!(options.list.search_words, Vec::<String>::new());
            } else {
                assert_eq!(options.list.search.as_deref(), Some("New \"South Wales\""));
                assert_eq!(options.list.search_words, ["New", "South Wales"]);
                assert_eq!(options.list.search_columns, ["name"]);
                assert_eq!(options.list.column_searches["region"], "a b");
                assert_eq!(options.list.column_search_words["region"], ["a", "b"]);
            }
            Ok(Vec::new())
        });
    let projects = scoped()
        .attributes(ProjectAttribute::VARIANTS)
        .list(
            RecordList::new()
                .searchable([Project::status])
                .individually_searchable((Project::name, Project::budget)),
        )
        .data_source(true);
    let app = data_app(
        Panel::new("admin").pages([]).resources([projects]),
        Some(countries),
    );
    app.scope(seed).await.unwrap();
    let read = |path: &str, body: Value| app.post(path).acting_as(&member(2, 7)).json(body);
    read(
        "/_data/countries",
        json!({"search":"New \"South Wales\"", "columnSearches":{"region":"a b"}}),
    )
    .await
    .assert_ok();
    read("/_data/countries", json!({"options":{"search":"Paris"}}))
        .await
        .assert_ok();
    for invalid in [
        json!({"columnSearches":{"name":"a"}}),
        json!({"columnSearches":[]}),
        json!({"options":{},"search":"abc"}),
        json!({"key":"fr","columnSearches":{"region":"a"}}),
    ] {
        read("/_data/countries", invalid).await.assert_status(422);
    }
    read(
        "/admin/_data/projects",
        json!({"search":"open", "columnSearches":{"name":"ash"}, "attributes":["status"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("total", 1)
    .assert_json_path("records.0.key", "6");
    read(
        "/admin/_data/projects",
        json!({"columnSearches":{"budget":"60"}}),
    )
    .await
    .assert_status(422)
    .assert_json_path("parameter", "columnSearches.budget");
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum GroupingColumn {
    Name,
    Budget,
}

impl Attributes for GroupingColumn {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => {
                Attribute::new(Project::name).authorize_view(|context: Context| async move {
                    Ok(Access::from(
                        context
                            .subject::<Project>()?
                            .is_none_or(|project| project.id != 1),
                    ))
                })
            }
            Self::Budget => {
                Attribute::new(Project::budget).authorize_view(|context: Context| async move {
                    Ok(Access::from(is_auditor(&context).await?))
                })
            }
        }
    }
}

#[laravel::test]
async fn grouping_honors_both_the_column_and_the_resource_attribute_on_each_row() {
    let projects = scoped()
        .attributes(ProjectAttribute::VARIANTS)
        .table(|table| {
            table.columns([
                TextColumn::from_attribute(GroupingColumn::Name),
                TextColumn::from_attribute(GroupingColumn::Budget),
            ])
        })
        .list(RecordList::new().groups(["name", "budget"]));
    let page = Page::new("settings").content([projects.get_table()]);
    let app = data_app(
        Panel::new("admin").resources([projects]).pages([page]),
        None,
    );
    app.scope(seed).await.unwrap();
    for caller in [1, 2] {
        let body = app
            .post(common::PAGE)
            .acting_as(&member(caller, 7))
            .json(common::call(
                "projects",
                "getRecords",
                json!({"grouping":"name"}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            body["result"]["groups"],
            json!([{"id":"name","label":"Name"}])
        );
        for record in body["result"]["records"].as_array().unwrap() {
            let denied = record["key"] == "1" || caller == 2 && record["key"] == "4";
            assert_eq!(record["group"]["key"].is_null(), denied);
            assert_eq!(record["group"]["title"] == "", denied);
        }
    }
}

#[laravel::test]
async fn grouping_for_sources_requires_an_offered_attribute_even_on_sparse_reads() {
    let countries = fixture()["countries"].as_object().unwrap().clone();
    let source = DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .list(
            RecordList::new()
                .groups(["region", "population"])
                .default_group("region")
                .default_group_direction(Direction::Desc),
        )
        .records(move |_, options: DataSourceOptions| {
            let mut rows = country_rows(&countries, &options);
            if let Some(group) = &options.list.grouping {
                assert_eq!(group, "region");
                assert_eq!(options.list.grouping_direction, Direction::Desc);
                rows.sort_by(|left, right| {
                    right.attributes["region"]
                        .as_str()
                        .cmp(&left.attributes["region"].as_str())
                });
            }
            async { Ok(rows) }
        });
    let resource = projects().list(
        RecordList::new()
            .groups(["organization.name", "budget"])
            .default_group("organization.name")
            .default_group_direction(Direction::Desc),
    );
    let app = data_app(
        Panel::new("admin").pages([]).resources([resource]),
        Some(source),
    );
    app.scope(async || {
        seed().await?;
        seed_organizations().await
    })
    .await
    .unwrap();
    for (path, group, value) in [
        ("/_data/countries", "region", "europe"),
        ("/admin/_data/projects", "organization.name", "North"),
    ] {
        let read = async |body: Value| {
            app.post(path)
                .acting_as(&member(1, 7))
                .json(body)
                .await
                .assert_ok()
                .json()
        };
        let body =
            read(json!({"grouping":group,"groupingDirection":"desc","attributes":["name"]})).await;
        assert_eq!(body["grouping"], group);
        assert_eq!(body["groupingDirection"], "desc");
        let first = &body["records"][0];
        assert_eq!(
            first["group"],
            json!({"id":group,"key":value,"title":value})
        );
        assert_eq!(first["attributes"].as_object().unwrap().len(), 1);
        let empty = read(json!({"page":10})).await;
        assert_eq!(empty["records"], json!([]));
        assert_eq!(empty["grouping"], group);
        assert_eq!(empty["groupingDirection"], "desc");
        let cleared = read(json!({"grouping":""})).await;
        assert!(cleared.get("grouping").is_none());
        assert!(cleared.get("groupingDirection").is_none());
        assert!(cleared["records"][0].get("group").is_none());
    }
    let auditor = app
        .post("/_data/countries")
        .acting_as(&member(2, 7))
        .json(json!({"attributes":["name"]}))
        .await
        .assert_ok()
        .json();
    let japan = auditor["records"]
        .as_array()
        .unwrap()
        .iter()
        .find(|row| row["key"] == "jp")
        .unwrap();
    assert_eq!(japan["group"], json!({"id":"region","key":null,"title":""}));
    assert_eq!(auditor["records"][0]["group"]["key"], "europe");
    for (path, group) in [
        ("/_data/countries", "population"),
        ("/admin/_data/projects", "budget"),
    ] {
        app.post(path)
            .acting_as(&member(2, 7))
            .json(json!({"grouping":group}))
            .await
            .assert_status(422)
            .assert_json_path("parameter", "grouping");
    }
}

#[laravel::test]
async fn a_standalone_list_narrows_the_values_and_title_it_offers() {
    let fixture = fixture();
    let reads = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&reads);
    let countries = fixture["countries"].as_object().unwrap().clone();
    let source = DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .record_title_attribute("name")
        .list(RecordList::new().only(["region"]).paginated([2, 5]))
        .records(move |_, options: DataSourceOptions| {
            counted.fetch_add(1, Ordering::Relaxed);
            let rows = country_rows(&countries, &options);
            async { Ok(rows) }
        });
    let app = data_app(Panel::new("admin").pages([]), Some(source));
    let read = async |body: Value| {
        let response = app
            .post("/_data/countries")
            .acting_as(&member(1, 7))
            .json(body)
            .await;
        response.assert_ok();
        response.json()
    };

    assert_eq!(
        read(json!({"perPage": 2})).await["records"],
        json!([
            {"key": "ca", "attributes": {"region": "americas"}},
            {"key": "fr", "attributes": {"region": "europe"}},
        ])
    );
    assert_eq!(
        read(json!({"options": {"page": 1}})).await["options"][0],
        json!({"value": "ca", "label": "ca"})
    );
    assert_eq!(
        read(json!({"optionLabels": ["it"]})).await,
        json!({"optionLabels": {"it": "it"}})
    );
    // A lookup isn't a list read, so the list doesn't narrow it.
    assert_eq!(
        read(json!({"key": "fr"})).await["record"]["attributes"],
        json!({"name": "France", "region": "europe"})
    );
    app.post("/_data/countries")
        .acting_as(&member(1, 7))
        .json(json!({"attributes": ["name"]}))
        .await
        .assert_status(422)
        .assert_json_path("parameter", "attributes");

    // A search can't match a title the list leaves out, so the callback isn't asked.
    let before = reads.load(Ordering::Relaxed);
    assert_eq!(
        read(json!({"options": {"search": "Fr", "page": 1}})).await,
        json!({"options": [], "hasMore": false})
    );
    assert_eq!(reads.load(Ordering::Relaxed), before);
}

#[laravel::test]
async fn options_are_labelled_by_key_when_the_caller_may_never_view_a_standalone_title() {
    let countries = fixture()["countries"].as_object().unwrap().clone();
    let source = DataSource::new("populations")
        .attributes(CountryAttribute::VARIANTS)
        .record_title_attribute("population")
        .list(RecordList::new())
        .records(move |_, options: DataSourceOptions| {
            let rows: Vec<_> = countries
                .iter()
                .filter(|(key, _)| options.keys.as_ref().is_none_or(|keys| keys.contains(key)))
                .map(|(key, country)| {
                    let mut attributes = country.as_object().unwrap().clone();
                    let population = format!("{} people", country["name"].as_str().unwrap());
                    attributes.insert("population".to_owned(), population.into());
                    Record::new(key.clone(), attributes)
                })
                .filter(|country| {
                    options.search.as_ref().is_none_or(|search| {
                        country.attributes["population"]
                            .as_str()
                            .unwrap()
                            .contains(search.as_str())
                    })
                })
                .collect();
            async { Ok(rows) }
        });
    let app = data_app(Panel::new("admin").pages([]), Some(source));
    let read = async |user: i64, body: Value| {
        let response = app
            .post("/_data/populations")
            .acting_as(&member(user, 7))
            .json(body)
            .await;
        response.assert_ok();
        response.json()
    };

    assert_eq!(
        read(1, json!({"optionLabels": ["fr"]})).await,
        json!({"optionLabels": {"fr": "France people"}})
    );
    assert_eq!(
        read(2, json!({"optionLabels": ["fr"]})).await,
        json!({"optionLabels": {"fr": "fr"}})
    );
    assert_eq!(
        read(2, json!({"options": {"search": "people", "page": 1}})).await,
        json!({"options": [], "hasMore": false})
    );
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum TenantAttribute {
    Active,
    OrganizationId,
}

impl Attributes for TenantAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Active => Attribute::new(Project::active),
            Self::OrganizationId => Attribute::new(Project::organization_id).sortable(true),
        }
    }
}

#[laravel::test]
async fn data_sources_need_published_titles_and_canonical_keys() {
    let panel = Panel::new("admin").pages([]).resources([
        scoped()
            .attributes(TenantAttribute::VARIANTS)
            .record_title_attribute(Project::active)
            .list(RecordList::new())
            .data_source(true),
        scoped()
            .slug("tenants")
            .attributes(TenantAttribute::VARIANTS)
            .record_title_attribute(Project::organization_id)
            .list(RecordList::new())
            .data_source(true),
    ]);
    let app = data_app(panel, None);
    app.scope(async || seed().await).await.unwrap();
    let post =
        async |path: &str, body: Value| app.post(path).acting_as(&member(1, 7)).json(body).await;

    // Keys must format back to the same text.
    post(
        "/admin/_data/projects",
        json!({"key": "1", "attributes": ["active"]}),
    )
    .await
    .assert_ok();
    post("/admin/_data/projects", json!({"key": " 1"}))
        .await
        .assert_not_found();
    post("/admin/_data/projects", json!({"key": "01"}))
        .await
        .assert_not_found();

    // Project 2 belongs to another organization.
    let labels = post(
        "/admin/_data/projects",
        json!({"optionLabels": ["3", "4", " 4", "x", "2"]}),
    )
    .await;
    labels.assert_ok();
    // A title that isn't text or a number labels the option by key.
    assert_eq!(labels.json(), json!({"optionLabels": {"3": "3", "4": "4"}}));

    // Serde skips `organization_id`, so a title that orders or matches options by it fails
    // like a sort by it, whether or not the search matches.
    for search in [None, Some("7"), Some("999")] {
        post(
            "/admin/_data/tenants",
            json!({"options": {"search": search}}),
        )
        .await
        .assert_status(500);
    }
    // Labels don't order or match by the title, so they fall back to the key.
    let labels = post("/admin/_data/tenants", json!({"optionLabels": ["3"]})).await;
    labels.assert_ok();
    assert_eq!(labels.json(), json!({"optionLabels": {"3": "3"}}));

    // A guest is turned away before the body is read.
    app.post("/admin/_data/projects")
        .json(json!(["not", "an", "object"]))
        .await
        .assert_status(401);
}

#[test]
#[should_panic(expected = "reads only its own `list()`")]
fn standalone_data_sources_read_only_their_own_list() {
    let source = countries(Map::new()).lists(["active"]);
    let _ = data_app(Panel::new("admin").pages([]), Some(source));
}

#[laravel::test]
async fn data_requests_read_through_the_registered_resource_query() {
    let scopes = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&scopes);
    let projects = projects().modify_query_using(move |_: &User, query| {
        counted.fetch_add(1, Ordering::SeqCst);
        query
    });
    let app = data_app(Panel::new("admin").pages([]).resources([projects]), None);
    app.scope(seed).await.unwrap();

    app.post("/admin/_data/projects")
        .acting_as(&member(1, 7))
        .json(json!({"attributes": ["name"]}))
        .await
        .assert_ok()
        .assert_json_path("total", 6);
    assert!(scopes.load(Ordering::SeqCst) > 0);
}

#[laravel::test]
async fn data_requests_must_be_json_objects() {
    let app = data_app(Panel::new("admin").pages([]).resources([projects()]), None);
    app.scope(seed).await.unwrap();

    for (content_type, body) in [("application/json", r#"["name"]"#), ("text/plain", "{}")] {
        app.post("/admin/_data/projects")
            .acting_as(&member(1, 7))
            .header("content-type", content_type)
            .header("accept", "application/json")
            .body(body)
            .await
            .assert_status(422)
            .assert_json_path("parameter", "body");
    }
}

#[laravel::test]
async fn filter_values_are_scalars_or_filter_form_fields() {
    let app = data_app(Panel::new("admin").pages([]).resources([projects()]), None);
    app.scope(seed).await.unwrap();
    let post = async |filters: Value| {
        app.post("/admin/_data/projects")
            .acting_as(&member(1, 7))
            .json(json!({ "attributes": ["name"], "filters": filters }))
            .await
    };

    // Blank form fields leave the filter inactive, as in a table.
    for filters in [
        json!({"cost": []}),
        json!({"cost": {}}),
        json!({"cost": {"from": null, "until": ""}}),
    ] {
        let response = post(filters).await;
        response.assert_ok();
        response.assert_json_path("total", 6);
    }
    for (filters, parameter) in [
        (json!({"status": null}), "filters.status"),
        (json!({"status": "x".repeat(256)}), "filters.status"),
        (json!({"cost": {"from": {"nested": 1}}}), "filters.cost"),
        (json!({"cost": {"from": [null]}}), "filters.cost"),
    ] {
        let response = post(filters).await;
        response.assert_status(422);
        response.assert_json_path("parameter", parameter);
    }
}

#[laravel::test]
async fn data_sources_need_an_allowed_relationship_for_related_values() {
    let projects =
        scoped().data_source(|source: DataSource<User>| source.only(["organization.name"]));
    let app = data_app(Panel::new("admin").pages([]).resources([projects]), None);
    app.scope(seed).await.unwrap();

    let response = app
        .post("/admin/_data/projects")
        .acting_as(&member(1, 7))
        .json(json!({}))
        .await;
    response.assert_status(500);
    assert!(
        response
            .text()
            .contains("needs a relationship listed in `relationships()`"),
        "{}",
        response.text()
    );
}

#[laravel::test]
async fn the_api_alone_does_not_register_data_requests() {
    let app = data_app(
        Panel::new("admin")
            .pages([])
            .resources([scoped().api(true)]),
        None,
    );

    app.post("/admin/_data/projects")
        .acting_as(&member(1, 7))
        .json(json!({}))
        .await
        .assert_not_found();
}

#[test]
#[should_panic(expected = "unknown data source list [missing] on resource [projects]")]
fn data_sources_publish_only_defined_lists() {
    let _ = Panel::new("admin")
        .pages([])
        .resources([scoped().data_source(|source: DataSource<User>| source.lists(["missing"]))]);
}
