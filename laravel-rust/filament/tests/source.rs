//! Source-backed resources and actions on opaque, non-model records.

#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::time::Duration;

use filament::actions::{Action, CreateAction, DeleteAction, EditAction};
use filament::forms::TextInput;
use filament::resources::filters::TextFilter;
use filament::resources::pages::ListRecords;
use filament::resources::{Api, Attribute, DataSource, Record, RecordList, Resource};
use filament::tables::TextColumn;
use filament::{Context, Page, Panel};
use laravel::Enum;
use laravel::auth::{Access, Authenticatable, RememberToken};
use laravel::hash::PasswordHash;
use laravel::model::{Users, model};
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

const MEDIA_TYPE: &str = "application/vnd.api+json";

#[model]
#[derive(Default, Authenticatable)]
struct User {
    id: i64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

fn app(panel: Panel) -> Application {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create()
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum CountryAttribute {
    Name,
    Region,
    Rank,
}

impl filament::Attributes for CountryAttribute {
    fn attribute(self) -> filament::Attribute {
        match self {
            Self::Name => {
                filament::Attribute::new("name").rules([laravel::validation::Rule::required()])
            }
            Self::Region => {
                filament::Attribute::new("region").authorize_update(Access::deny_as_not_found())
            }
            Self::Rank => filament::Attribute::new("rank")
                .sortable(true)
                .searchable(true),
        }
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the same provider and caller exercise the table, API and browser routes"
)]
async fn source_tables_api_and_browser_data_share_scoped_lists() {
    let calls = Arc::new(AtomicUsize::new(0));
    let reads = Arc::clone(&calls);
    let countries = Resource::from_source(
        DataSource::new("countries")
            .list(RecordList::new().searchable(["name"]).paginated([1, 2, 3]))
            .default_list(RecordList::new().paginated([1, 2]))
            .records(move |_, input| {
                reads.fetch_add(1, Ordering::SeqCst);
                async move {
                    if let Some(name) = input.list_name {
                        assert_eq!(name, "brief");
                        assert_eq!(input.list.per_page, 1);
                    }
                    Ok([("9", "Private"), ("007", "Canada"), ("0", "Japan")]
                        .into_iter()
                        .filter(|(_, name)| {
                            input
                                .list
                                .search
                                .as_ref()
                                .is_none_or(|term| name.contains(term))
                        })
                        .map(|(key, name)| {
                            Record::new(
                                key.to_owned(),
                                [
                                    ("name", json!(name)),
                                    ("region", json!("Public")),
                                    ("secret", json!(true)),
                                ],
                            )
                        })
                        .collect::<Vec<_>>())
                }
            }),
    )
    .attributes([
        Attribute::new("name").sortable(true),
        Attribute::new("region"),
        Attribute::new("secret").readable(false),
    ])
    .authorize_record_using(|_: &Context, row: &Record<String>| row.key != "9")
    .lists([("brief", RecordList::new().paginated([1]).sorts([]))])
    .api(Api::new().lists(["brief"]).only(["name"]))
    .data_source(DataSource::default().lists(["brief"]).only(["name"]))
    .table(|table| {
        table
            .columns([
                TextColumn::new("name"),
                TextColumn::new("summary").state(|_: Context, row: Record<String>| async move {
                    assert_eq!(row.attributes.len(), 1);
                    Ok(row.attributes["name"].clone())
                }),
                TextColumn::new("location")
                    .requires(["region", "secret"])
                    .state(|_: Context, row: Record<String>| async move {
                        assert!(!row.attributes.contains_key("secret"));
                        Ok(row.attributes["region"].clone())
                    }),
            ])
            .poll(Duration::from_secs(10))
    });
    let page = Page::new("source-table").content([countries.get_table()]);
    let app = app(Panel::new("admin")
        .resources([countries])
        .pages([page])
        .open_api(true));
    let member = User {
        id: 7,
        ..Default::default()
    };
    let document = app
        .get("/api/admin/openapi.json")
        .acting_as(&member)
        .await
        .assert_ok()
        .json();
    let path = "/api/admin/countries/lists/brief";
    let parameters = document["paths"][path]["get"]["parameters"]
        .as_array()
        .unwrap();
    assert!(
        parameters
            .iter()
            .any(|parameter| parameter["name"] == "searchTerm")
    );
    assert!(
        !parameters
            .iter()
            .any(|parameter| parameter["name"] == "sort")
    );
    app.get(format!("{path}?sort=name"))
        .acting_as(&member)
        .await
        .assert_status(400);
    let browser = "/admin/_data/countries";
    app.post(browser)
        .acting_as(&member)
        .json(json!({"attributes":["secret"]}))
        .await
        .assert_status(422);
    app.post(browser)
        .acting_as(&member)
        .json(json!({"list":"brief","perPage":2}))
        .await
        .assert_status(422);
    let table = async |method: &str, arguments: Value| {
        app.post("/admin/source-table")
            .json(json!({"component":"countries","method":method,"arguments":arguments}))
            .await
    };
    table("getRecords", json!({"sort":"secret"}))
        .await
        .assert_status(422);
    table("getRecords", json!({"perPage":3}))
        .await
        .assert_status(422);
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    table("filament:refresh", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.pollingInterval", 10000)
        .assert_json_path("result.props.total", 2)
        .assert_json_path("result.props.records.0.key", "007")
        .assert_json_path("result.props.records.0.cells.1.props.state", "Canada")
        .assert_json_path("result.props.records.0.cells.2.props.state", "Public");
    table(
        "getRecords",
        json!({"sort":"name","perPage":2,"search":" Japan "}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.records.0.key", "0");
    app.get(path)
        .acting_as(&member)
        .await
        .assert_ok()
        .assert_json_path("data.0.attributes", json!({"name":"Canada"}));
    app.post(browser)
        .acting_as(&member)
        .json(json!({"key":"9"}))
        .await
        .assert_status(404);
    app.post(browser)
        .acting_as(&member)
        .json(json!({"key":"007"}))
        .await
        .assert_ok()
        .assert_json_path("record.attributes", json!({"name":"Canada"}));
}

#[laravel::test]
async fn source_actions_use_the_list_subject_but_reload_before_deleting() {
    let calls = Arc::new(AtomicUsize::new(0));
    let reads = Arc::clone(&calls);
    let source = DataSource::new("countries")
        .records(move |_, _| {
            let version = reads.fetch_add(1, Ordering::SeqCst);
            async move {
                Ok(["fr", "jp"]
                    .map(|key| {
                        Record::new(
                            key.to_owned(),
                            [
                                ("name", json!(key)),
                                ("internal", json!("staff-only")),
                                ("version", json!(version)),
                            ],
                        )
                    })
                    .to_vec())
            }
        })
        .update_using(|_, _, _| async { unreachable!() })
        .delete_using(|_, row| async move {
            assert_eq!(row.attributes["version"], 1);
            Ok(())
        });
    let countries = Resource::from_source(source)
        .attributes([Attribute::new("name")])
        .authorize_record_using(|_: &Context, row: &Record<String>| row.attributes["version"] == 0)
        .authorize_delete_using(|_: &Context, row: &Record<String>| {
            row.attributes["internal"] == "staff-only"
        })
        .read_identifier_using(|row| row.attributes["version"].clone())
        .actions([
            &EditAction::new().requires_read_identifier(true),
            &DeleteAction::new(),
        ])
        .api(Api::new().delete(true))
        .table(|table| table.columns([TextColumn::new("name")]));
    let table = countries.get_table().record_actions([
        countries.action("edit").unwrap(),
        countries.action("delete").unwrap(),
    ]);
    let app = app(Panel::new("admin")
        .resources([countries])
        .pages([Page::new("list").content([table])]));
    let member = User {
        id: 7,
        ..Default::default()
    };
    let result = app
        .post("/admin/list")
        .acting_as(&member)
        .json(json!({"component":"countries","method":"getRecords","arguments":{}}))
        .await
        .assert_ok()
        .json();
    let records = &result["result"]["records"];
    assert_eq!(records[0]["recordActions"].as_array().unwrap().len(), 2);
    assert!(!result.to_string().contains("staff-only"));
    assert_eq!(calls.load(Ordering::SeqCst), 1);
    app.delete("/api/admin/countries/fr")
        .acting_as(&member)
        .header("Accept", MEDIA_TYPE)
        .await
        .assert_ok();
    assert_eq!(calls.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn inline_source_row_actions_inherit_the_resource_form_record_and_policies() {
    let writes = Arc::new(AtomicUsize::new(0));
    let updates = Arc::clone(&writes);
    let deletions = Arc::clone(&writes);
    let source = DataSource::new("countries")
        .records(|_, _| async {
            Ok(vec![
                Record::new("007".to_owned(), [("name", json!("Canada"))]),
                Record::new("jp".to_owned(), [("name", json!("Japan"))]),
            ])
        })
        .update_using(move |_, record, data| {
            assert_eq!(record.key, "007");
            assert_eq!(data["name"], "New");
            updates.fetch_add(1, Ordering::SeqCst);
            async move { Ok(Record::new(record.key, data)) }
        })
        .delete_using(move |_, record| {
            assert_eq!(record.key, "jp");
            deletions.fetch_add(1, Ordering::SeqCst);
            async { Ok(()) }
        });
    let countries = Resource::from_source(source)
        .attributes([Attribute::new("name")])
        .form([TextInput::new("name").required(true)])
        .authorize_edit_using(|_: &Context, row: &Record<String>| row.key == "007")
        .authorize_delete_using(|_: &Context, row: &Record<String>| row.key == "jp")
        .table(|table| table.columns([TextColumn::new("name")]));
    let saved = Arc::new(AtomicBool::new(false));
    let after = Arc::clone(&saved);
    let table = countries
        .get_table()
        .record_actions(
            [EditAction::<Record<String>>::new().after(move |_, record| {
                after.store(record.attributes["name"] == "New", Ordering::SeqCst);
                async { Ok(()) }
            })],
        )
        .push_record_actions([DeleteAction::<Record<String>, Context>::new()])
        .record_action("edit");
    assert!(countries.action("edit").is_err());
    let app = app(Panel::new("admin")
        .resources([countries])
        .pages([Page::new("list").content([table])]));
    let member = User {
        id: 7,
        ..Default::default()
    };
    app.post("/admin/list")
        .acting_as(&member)
        .json(common::call(
            "countries",
            "getRecords",
            json!({}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "result.records.0.recordAction",
            common::record_action_component("countries", "007", "edit"),
        );
    let call = async |key: &str, action: &str, method: &str, arguments: Value| {
        let component = common::record_action_component("countries", key, action);
        let mut request = common::call(&component, method, arguments, json!({}));
        request["table"] = json!({"component":"countries", "key":key});
        app.post("/admin/list")
            .acting_as(&member)
            .json(request)
            .await
    };
    call("007", "edit", "prepareSurface", json!({"surface":"modal"}))
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.props.state.name", "Canada");
    let form = common::call("form", "submit", json!({}), json!({"name":"New"}));
    let submit = json!({"surface":"modal", "key":"modal", "request":form});
    call("jp", "edit", "applySurface", submit.clone())
        .await
        .assert_not_found();
    call("007", "delete", "action", json!({}))
        .await
        .assert_not_found();
    assert_eq!(writes.load(Ordering::SeqCst), 0);
    call("007", "edit", "applySurface", submit)
        .await
        .assert_ok();
    assert!(saved.load(Ordering::SeqCst));
    call("jp", "delete", "action", json!({})).await.assert_ok();
    assert_eq!(writes.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn inline_source_create_actions_use_the_page_and_table_host_not_the_api_action() {
    let writes = Arc::new(AtomicUsize::new(0));
    let creates = Arc::clone(&writes);
    let source = DataSource::new("countries")
        .records(|_, _| async { Ok(Vec::<Record<String>>::new()) })
        .create_using(move |_, data| {
            assert_eq!(data["name"], "Japan");
            creates.fetch_add(1, Ordering::SeqCst);
            async move { Ok(Record::new("jp".to_owned(), data)) }
        });
    let countries = Resource::from_source(source)
        .attributes([Attribute::new("name")])
        .form([TextInput::new("name").required(true)])
        .actions([&CreateAction::new().authorize(false)])
        .api(Api::new().create(true))
        .table(|table| {
            table
                .columns([TextColumn::new("name")])
                .header_actions([CreateAction::<Record<String>>::new()])
        })
        .pages([(
            "index",
            ListRecords::route("/").header_actions([CreateAction::<Record<String>>::new()]),
        )]);
    let app = app(Panel::new("admin").resources([countries]));
    let member = User {
        id: 7,
        ..Default::default()
    };
    for key in ["headerActions.create", "countries.headerActions.create"] {
        let form = common::call("form", "submit", json!({}), json!({"name":"Japan"}));
        let mut request = common::call(
            key,
            "applySurface",
            json!({"surface":"modal", "key":"modal", "request":form}),
            json!({}),
        );
        if key.starts_with("countries.") {
            request["table"] = json!({"component":"countries"});
        }
        app.post("/admin/countries")
            .acting_as(&member)
            .json(request)
            .await
            .assert_ok();
    }
    app.post("/api/admin/countries")
        .acting_as(&member)
        .header("Content-Type", MEDIA_TYPE)
        .body(json!({"data":{"type":"countries","attributes":{"name":"Japan"}}}).to_string())
        .await
        .assert_status(403);
    assert_eq!(writes.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn registered_source_creates_refresh_only_their_own_list_page_header() {
    let source = Arc::new(
        DataSource::new("countries")
            .records(|_, _| async { Ok(Vec::<Record<String>>::new()) })
            .create_using(|_, data| async move { Ok(Record::new("jp".to_owned(), data)) }),
    );
    let create = CreateAction::new();
    let countries = Resource::from_source(Arc::clone(&source))
        .attributes([Attribute::new("name")])
        .form([TextInput::new("name")])
        .actions([&create]);
    let archived = Resource::from_source(source)
        .slug("archived")
        .attributes([Attribute::new("name")])
        .form([TextInput::new("name")])
        .actions([&create]);
    let placement = countries.action("create").unwrap();
    let index = ListRecords::route("/").header_actions([
        placement.clone(),
        placement
            .clone()
            .key("custom")
            .success_redirect_url("/archive"),
        archived.action("create").unwrap().key("other"),
        Action::from(CreateAction::<Record<String>>::new().success_redirect_url(
            |context: Context| async move {
                let saved = context.subject::<Record<String>>()?.expect("saved country");
                Ok(format!("/countries/{}", saved.key))
            },
        ))
        .key("inline"),
        Action::from(CreateAction::<Record<String>>::new().without_success_redirect_url())
            .key("stay"),
    ]);
    let countries = countries
        .table(move |table| {
            table
                .columns([TextColumn::new("name")])
                .header_actions([placement.clone()])
        })
        .pages([("index", index)]);
    let app = app(Panel::new("admin").resources([countries, archived]));
    let member = User {
        id: 7,
        ..Default::default()
    };
    let url = "/admin/countries?filter=a%20b&page=2";
    app.get(url)
        .acting_as(&member)
        .await
        .assert_ok()
        .assert_inertia();
    for (key, redirect) in [
        ("headerActions.create", Some(url)),
        ("headerActions.custom", Some("/archive")),
        ("headerActions.other", None),
        ("headerActions.inline", Some("/countries/jp")),
        ("headerActions.stay", None),
        ("countries.headerActions.create", None),
    ] {
        let form = common::call("form", "submit", json!({}), json!({"name":"Japan"}));
        let mut request = common::call(
            key,
            "applySurface",
            json!({"surface":"modal", "key":"modal", "request":form}),
            json!({}),
        );
        if key.starts_with("countries.") {
            request["table"] = json!({"component":"countries"});
        }
        let saved = app
            .post(url)
            .acting_as(&member)
            .json(request)
            .await
            .assert_ok()
            .json();
        let success = &saved["result"]["actionSuccess"];
        assert!(success.is_object(), "{key}: {saved}");
        assert_eq!(success["redirectUrl"], json!(redirect), "{key}: {saved}");
    }
}

#[laravel::test]
async fn source_attributes_limit_local_overrides_and_hidden_columns_keep_the_server_order() {
    let calls = Arc::new(AtomicUsize::new(0));
    let reads = Arc::clone(&calls);
    let resource = Resource::from_source(
        DataSource::new("countries")
            .attributes(CountryAttribute::VARIANTS)
            .list(RecordList::new().default_sort("rank").sort("alphabetical"))
            .records(move |_, options| {
                reads.fetch_add(1, Ordering::SeqCst);
                async move {
                    assert_eq!(options.list.search_columns, Vec::<&str>::new());
                    assert!(matches!(
                        options.list.sort.as_deref(),
                        Some("rank" | "alphabetical")
                    ));
                    Ok(vec![Record::new(
                        "jp".to_owned(),
                        [("name", json!("Japan")), ("rank", json!(1))],
                    )])
                }
            }),
    )
    .attributes([
        Attribute::new("name").searchable(true).sortable(true),
        Attribute::new("rank").searchable(false),
    ])
    .table(|table| {
        table.columns([
            TextColumn::new("name"),
            TextColumn::new("rank").hidden(true),
        ])
    });
    let page = Page::new("countries").content([resource.get_table()]);
    let app = app(Panel::new("admin").resources([resource]).pages([page]));
    let read = async |arguments: Value| {
        app.post("/admin/countries")
            .json(json!({"component":"countries","method":"getRecords","arguments":arguments}))
            .await
    };
    for arguments in [
        json!({"sort":"rank"}),
        json!({"sort":"name"}),
        json!({"search":"Japan"}),
    ] {
        read(arguments).await.assert_status(422);
    }
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    read(json!({})).await.assert_ok();
    read(json!({"sort":"alphabetical"})).await.assert_ok();
    assert_eq!(calls.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn manual_attributes_narrow_explicit_source_search_once_per_request() {
    let checks = Arc::new(AtomicUsize::new(0));
    let checked = Arc::clone(&checks);
    let source = DataSource::new("countries")
        .list(RecordList::new().searchable(["name", "region"]))
        .default_list(RecordList::new().sorts(["name"]))
        .records(|_, options| async move {
            assert_eq!(options.list.search_columns, ["region"]);
            Ok(Vec::<Record<String>>::new())
        });
    let countries = Resource::from_source(source)
        .attributes([
            Attribute::new("name").searchable(false).sortable(false),
            Attribute::new("region")
                .searchable(move |_: &Context| checked.fetch_add(1, Ordering::SeqCst) != 0),
        ])
        .data_source(true);
    let app = app(Panel::new("admin").resources([countries]));
    let member = User {
        id: 7,
        ..Default::default()
    };
    let search = async || {
        app.post("/admin/_data/countries")
            .acting_as(&member)
            .json(json!({"search":"Asia"}))
            .await
    };
    search().await.assert_status(422);
    assert_eq!(checks.load(Ordering::SeqCst), 1);
    search().await.assert_ok();
    assert_eq!(checks.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn provider_defaults_cannot_add_search_or_sort_choices_before_the_resource_narrows_them() {
    let calls = Arc::new(AtomicUsize::new(0));
    let resources = [
        ("global", RecordList::new().searchable(["region"])),
        (
            "individual",
            RecordList::new().individually_searchable(["region"]),
        ),
        ("ordering", RecordList::new().sorts(["region"])),
        ("unknown", RecordList::new().sorts(["missing"])),
    ]
    .map(|(slug, defaults)| {
        let reads = Arc::clone(&calls);
        let source = DataSource::new(slug)
            .list(
                RecordList::new()
                    .searchable(["name"])
                    .individually_searchable(["name"])
                    .sorts(["name"]),
            )
            .default_list(defaults)
            .records(move |_, _| {
                reads.fetch_add(1, Ordering::SeqCst);
                async { Ok(Vec::<Record<String>>::new()) }
            });
        Resource::from_source(source)
            .attributes([
                Attribute::new("name").sortable(true),
                Attribute::new("region").sortable(true),
            ])
            .data_source(true)
    });
    let app = app(Panel::new("admin").resources(resources));
    let member = User {
        id: 7,
        ..Default::default()
    };
    for slug in ["global", "individual", "ordering", "unknown"] {
        app.post(format!("/admin/_data/{slug}"))
            .acting_as(&member)
            .json(json!({}))
            .await
            .assert_status(500);
    }
    assert_eq!(calls.load(Ordering::SeqCst), 0);
}

#[laravel::test]
async fn inherited_source_choices_are_intersected_before_consumers_narrow_the_list() {
    let calls = Arc::new(AtomicUsize::new(0));
    let reads = Arc::clone(&calls);
    let choices = || {
        RecordList::new()
            .sorts(["rank", "region"])
            .searchable(["rank", "region"])
            .individually_searchable(["rank", "region"])
            .filters([TextFilter::new("rank"), TextFilter::new("region")])
            .groups(["rank", "region"])
    };
    let source = DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .list(choices().sort("region"))
        .default_list(choices())
        .records(move |_, options| {
            reads.fetch_add(1, Ordering::SeqCst);
            async move {
                assert!(options.list.sort.is_none());
                assert_eq!(options.list.search_columns, ["rank"]);
                Ok(vec![Record::new(
                    "jp".to_owned(),
                    [("rank", json!(1)), ("region", json!("Asia"))],
                )])
            }
        });
    let countries = Resource::from_source(source)
        .attributes([Attribute::new("rank").sortable(false)])
        .lists([("expanded", RecordList::new().sorts(["rank"]))])
        .data_source(DataSource::default().lists(["expanded"]));
    let app = app(Panel::new("admin").resources([countries]));
    let member = User {
        id: 7,
        ..Default::default()
    };
    let read = async |input: Value| {
        app.post("/admin/_data/countries")
            .acting_as(&member)
            .json(input)
            .await
    };
    read(json!({"list":"expanded"})).await.assert_status(500);
    for input in [
        json!({"sort":"rank"}),
        json!({"sort":"region"}),
        json!({"columnSearches":{"region":"Asia"}}),
        json!({"filters":{"region":"Asia"}}),
        json!({"grouping":"region"}),
    ] {
        read(input).await.assert_status(422);
    }
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    read(json!({}))
        .await
        .assert_ok()
        .assert_json_path("records.0.attributes", json!({"rank":1}));
    read(json!({
        "search": "1",
        "columnSearches": {"rank": "1"},
        "filters": {"rank": "1"},
        "grouping": "rank"
    }))
    .await
    .assert_ok()
    .assert_json_path("grouping", "rank");
    assert_eq!(calls.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn source_api_rechecks_the_original_record_and_rejects_stale_or_unexpected_input() {
    let writes = Arc::new(AtomicUsize::new(0));
    let updates = Arc::clone(&writes);
    let source = DataSource::new("countries")
        .records(|_, _| async {
            Ok(vec![Record::new(
                "007".to_owned(),
                [("name", json!("Canada")), ("version", json!(1))],
            )])
        })
        .update_using(move |_, row, mut data| {
            updates.fetch_add(1, Ordering::SeqCst);
            async move {
                assert_eq!(row.attributes["version"], 1);
                assert_eq!(data["secret"], "private");
                data.insert("version".to_owned(), json!(2));
                Ok(Record::new(row.key, data))
            }
        });
    let countries = Resource::from_source(source)
        .attributes([
            Attribute::new("name"),
            Attribute::new("secret").readable(false),
            Attribute::new("id"),
            Attribute::new("blocked"),
        ])
        .read_identifier_using(|record| record.attributes["version"].clone())
        .authorize_edit_using(|_: &Context, record: &Record<String>| {
            record.attributes["version"] == 1
        })
        .actions([&EditAction::new().requires_read_identifier(true).after(
            |context, saved: Record<String>| async move {
                let current = context.subject::<Record<String>>()?.unwrap();
                assert_eq!(current.attributes, saved.attributes);
                assert_eq!(current.attributes["version"], 2);
                if saved.attributes["name"] == "Fail" {
                    return Err(laravel::validation::InvalidInput::new()
                        .with("name", "Already saved")
                        .into());
                }
                Ok(())
            },
        )])
        .api(
            Api::new()
                .update(true)
                .update_only(["name", "secret", "id"]),
        );
    let app = app(Panel::new("admin").resources([countries]));
    let member = User {
        id: 7,
        ..Default::default()
    };
    let url = "/api/admin/countries/007";
    let read = app.get(url).acting_as(&member).await.assert_ok().json();
    let identifier = &read["data"]["meta"]["readIdentifier"];
    assert!(identifier.is_string());
    let patch = async |attributes: Value, version: &Value| {
        let body = json!({
            "data": {"type": "countries", "id": "007", "attributes": attributes},
            "meta": {"readIdentifier": version},
        });
        app.patch(url)
            .acting_as(&member)
            .header("Content-Type", MEDIA_TYPE)
            .header("Accept", MEDIA_TYPE)
            .body(body.to_string())
            .await
    };
    patch(json!({"name":"New"}), &json!("stale"))
        .await
        .assert_status(409);
    patch(json!({"version":9}), identifier)
        .await
        .assert_status(422);
    patch(json!({"id":"changed"}), identifier)
        .await
        .assert_status(422);
    patch(json!({"blocked":true}), identifier)
        .await
        .assert_status(422);
    assert_eq!(writes.load(Ordering::SeqCst), 0);
    let saved = patch(json!({"name":"New","secret":"private"}), identifier)
        .await
        .assert_ok()
        .assert_json_path("data.attributes", json!({"name":"New"}))
        .json();
    assert_ne!(&saved["data"]["meta"]["readIdentifier"], identifier);
    assert_eq!(writes.load(Ordering::SeqCst), 1);
    patch(json!({"name":"Fail","secret":"private"}), identifier)
        .await
        .assert_status(500)
        .assert_json_path("meta.outcome", "unknown");
    assert_eq!(writes.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn direct_source_actions_validate_without_registering_a_resource() {
    let source = Arc::new(
        DataSource::new("countries")
            .records(|_, _| async {
                Ok(vec![Record::new(
                    "0".to_owned(),
                    [("name", json!("Japan"))],
                )])
            })
            .create_using(|_, data| async move { Ok(Record::new("0".to_owned(), data)) })
            .update_using(|_, row, data| async move { Ok(Record::new(row.key, data)) })
            .delete_using(|_, row| async move {
                assert_eq!(row.key, "0");
                Ok(())
            }),
    );
    let create = CreateAction::new()
        .source(Arc::clone(&source))
        .schema([TextInput::new("name").required(true)]);
    let edit = EditAction::new()
        .source(Arc::clone(&source))
        .schema([TextInput::new("name").required(true)]);
    let delete = DeleteAction::new().source(source);
    let page = Page::new("actions").content([filament::schemas::CustomComponent::new(
        "source",
        move |context: Context| {
            let (create, edit, delete) = (create.clone(), edit.clone(), delete.clone());
            async move {
                assert!(create.run(&context, Map::new()).await.is_err());
                let input = Map::from_iter([("name".to_owned(), json!("New"))]);
                let created = create.run(&context, input.clone()).await?;
                let disabled = Resource::from_source(
                    DataSource::new("disabled")
                        .create_using(|_, _| async { unreachable!() })
                        .without_create_using()
                        .update_using(|_, _, _| async { unreachable!() })
                        .delete_using(|_, _| async { unreachable!() }),
                );
                assert!(!disabled.can_create(&context).await?);
                assert!(!disabled.can_edit(&context, &created).await?);
                assert!(!disabled.can_delete(&context, &created).await?);
                let updated = edit.run(&context, &created.key, input.clone()).await?;
                assert_eq!(updated.attributes, input);
                assert!(
                    delete
                        .clone()
                        .authorize(false)
                        .run(&context, &updated.key)
                        .await
                        .is_err()
                );
                delete.run(&context, &updated.key).await?;
                Ok(json!({"key":updated.key}))
            }
        },
    )]);
    let app = app(Panel::new("admin").pages([page]));
    app.get("/admin/actions")
        .header("X-Inertia", "true")
        .await
        .assert_status(401);
    app.get("/admin/actions")
        .acting_as(&User {
            id: 7,
            ..Default::default()
        })
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.0.props.key", "0");
}

#[laravel::test]
async fn a_create_only_source_applies_the_modal_field_transform_once() {
    let writes = Arc::new(AtomicUsize::new(0));
    let saved = Arc::clone(&writes);
    let source = DataSource::new("countries").create_using(move |_, data| {
        saved.fetch_add(1, Ordering::SeqCst);
        async move {
            assert_eq!(data["name"], "Japan!");
            Ok(Record::new("0".to_owned(), data))
        }
    });
    let action = CreateAction::new()
        .label("Add country")
        .without_success_notification_title()
        .schema([TextInput::new("name").submit_using(|_, value| async move {
            Ok(json!(format!("{}!", value.as_str().unwrap())))
        })]);
    let resource = Resource::from_source(source)
        .attributes([Attribute::new("name")])
        .actions([&action]);
    let page = Page::new("new").content([resource.action("create").unwrap()]);
    let app = app(Panel::new("admin").resources([resource]).pages([page]));
    let request = common::call("form", "submit", json!({}), json!({"name":"Japan"}));
    let submit = common::call(
        "create",
        "applySurface",
        json!({"surface":"modal","key":"modal","request":request}),
        json!({}),
    );
    app.post("/admin/new")
        .json(submit.clone())
        .await
        .assert_status(404);
    assert_eq!(writes.load(Ordering::SeqCst), 0);
    app.post("/admin/new")
        .acting_as(&User {
            id: 7,
            ..Default::default()
        })
        .json(submit)
        .await
        .assert_ok();
    assert_eq!(writes.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn clearing_resource_attributes_restores_provider_write_authorization_for_modal_forms() {
    let writes = Arc::new(AtomicUsize::new(0));
    let saved = Arc::clone(&writes);
    let source = DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .create_using(move |_, data| {
            saved.fetch_add(1, Ordering::SeqCst);
            async move { Ok(Record::new("jp".to_owned(), data)) }
        });
    let action = CreateAction::new().schema([TextInput::new("name"), TextInput::new("region")]);
    let resource = Resource::from_source(source)
        .attributes([Attribute::new("name")])
        .without_attributes()
        .actions([&action]);
    let page = Page::new("new").content([resource.action("create").unwrap()]);
    let app = app(Panel::new("admin").resources([resource]).pages([page]));
    let request = common::call(
        "form",
        "submit",
        json!({}),
        json!({"name":"Japan","region":"Asia"}),
    );
    app.post("/admin/new")
        .acting_as(&User {
            id: 7,
            ..Default::default()
        })
        .json(common::call(
            "create",
            "applySurface",
            json!({"surface":"modal","key":"modal","request":request}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.errors.region", "Unexpected action input.");
    assert_eq!(writes.load(Ordering::SeqCst), 0);
}

#[laravel::test]
async fn a_create_only_api_exposes_no_reads_and_enforces_source_rules() {
    static ALLOWED: AtomicBool = AtomicBool::new(true);
    let source = DataSource::new("countries")
        .attributes(CountryAttribute::VARIANTS)
        .create_using(|_, data| {
            ALLOWED.store(data["name"] != "Private", Ordering::SeqCst);
            async move { Ok(Record::new("007".to_owned(), data)) }
        });
    let resource = Resource::from_source(source)
        .authorize_resource_using(|_: &Context| ALLOWED.load(Ordering::SeqCst))
        .actions([&CreateAction::new()])
        .api(Api::new().create(true));
    let app = app(Panel::new("admin").resources([resource]).open_api(true));
    let member = User {
        id: 7,
        ..Default::default()
    };
    app.get("/api/admin/openapi.json")
        .acting_as(&member)
        .await
        .assert_ok()
        .assert_json_path("paths", json!({}));
    let create = async |attributes: Value| {
        app.post("/api/admin/countries")
            .acting_as(&member)
            .header("Content-Type", MEDIA_TYPE)
            .body(json!({"data":{"type":"countries","attributes":attributes}}).to_string())
            .await
    };
    create(json!({})).await.assert_status(422);
    create(json!({"name":"Canada", "region":"Americas"}))
        .await
        .assert_status(422);
    create(json!({"name":"Canada"}))
        .await
        .assert_status(201)
        .assert_json_path("data.id", "007");
    let result = create(json!({"name":"Private"}))
        .await
        .assert_status(201)
        .json();
    assert!(result.get("data").is_none());
}

#[cfg(feature = "agents")]
#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum InvoiceAttribute {
    Number,
    Status,
    Total,
}

#[cfg(feature = "agents")]
impl filament::Attributes for InvoiceAttribute {
    fn attribute(self) -> filament::Attribute {
        match self {
            Self::Number => filament::Attribute::new("number"),
            Self::Status => {
                filament::Attribute::new("status").options([("paid", "Paid"), ("open", "Open")])
            }
            Self::Total => filament::Attribute::new("total"),
        }
    }
}

#[cfg(feature = "agents")]
async fn assistant(request: laravel::http::Request) -> laravel::Result<laravel::http::Response> {
    agent_tools::handle(request, "staff").await
}

#[cfg(feature = "agents")]
fn invoices_app(source: DataSource, writes: bool) -> Application {
    let resource = Resource::from_source(source);
    let resource = if writes {
        resource.actions([&EditAction::new()])
    } else {
        resource
    };
    common::configure([Panel::new("staff").resources([resource.api(true)])])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.post("/assistant", assistant);
            });
        })
        .create()
}

#[cfg(feature = "agents")]
#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the offering, the source's caps and both configuration errors share one source"
)]
async fn offers_agent_tools_only_for_the_reads_and_writes_the_source_supports() {
    use filament::resources::filters::SelectFilter;

    let source = || {
        DataSource::new("invoices")
            .attributes(InvoiceAttribute::VARIANTS)
            .list(
                RecordList::new()
                    .filters([SelectFilter::from_attribute(InvoiceAttribute::Status)])
                    .paginated([5]),
            )
            .records(|_, _| async {
                Ok(vec![
                    Record::new(
                        "007".to_owned(),
                        [
                            ("number", json!("A")),
                            ("status", json!("paid")),
                            ("total", json!(42)),
                        ],
                    ),
                    Record::new(
                        "B-2".to_owned(),
                        [
                            ("number", json!("B")),
                            ("status", json!("open")),
                            ("total", json!(80)),
                        ],
                    ),
                ])
            })
    };
    let app = invoices_app(
        source().update_using(|_, record, data| async move {
            let mut attributes = record.attributes;
            attributes.extend(data);
            Ok(Record::new(record.key, attributes))
        }),
        true,
    );
    let member = User {
        id: 1,
        ..Default::default()
    };
    let ask = async |app: &Application, operations: Value, tool: Option<&str>, arguments: Value| {
        app.post("/assistant")
            .acting_as(&member)
            .json(json!({"resources":{"invoices":operations}, "tool":tool, "arguments":arguments}))
            .await
    };
    let call = async |tool: &str, arguments: Value| {
        ask(
            &app,
            json!(["read", "list", "update"]),
            Some(tool),
            arguments,
        )
        .await
        .assert_ok()
        .json()["result"]
            .clone()
    };

    let offered = ask(&app, json!(["read", "list", "update"]), None, json!({}))
        .await
        .assert_ok()
        .json();
    let names: Vec<&str> = offered["tools"]
        .as_array()
        .unwrap()
        .iter()
        .map(|tool| tool["name"].as_str().unwrap())
        .collect();
    assert_eq!(names, ["invoices_read", "invoices_list", "invoices_update"]);
    let expected = app
        .get("/api/staff/invoices?filter[status]=open")
        .acting_as(&member)
        .header("Accept", MEDIA_TYPE)
        .await
        .assert_ok()
        .json();
    assert_eq!(
        call("invoices_list", json!({"filter":{"status":"open"}})).await,
        expected
    );
    for (arguments, parameter) in [
        (json!({"filter":{"notes":"x"}}), "filter[notes]"),
        (json!({"page":{"size":10}}), "page[size]"),
        (json!({"sort":"status"}), "sort"),
    ] {
        assert_eq!(
            call("invoices_list", arguments).await["errors"][0]["source"]["parameter"],
            parameter
        );
    }
    assert_eq!(
        call("invoices_read", json!({"key":"007"})).await["data"]["attributes"]["number"],
        "A"
    );
    assert_eq!(
        call(
            "invoices_update",
            json!({"key":"007", "attributes":{"number":"AB"}})
        )
        .await["data"]["attributes"]["number"],
        "AB"
    );
    let create = ask(&app, json!(["create"]), None, json!({})).await;
    create.assert_status(500);
    assert!(
        create.text().contains("`create_using()`"),
        "{}",
        create.text()
    );

    let lookups = invoices_app(source().record(false), false);
    let read = ask(&lookups, json!(["read"]), None, json!({})).await;
    read.assert_status(500);
    assert!(
        read.text().contains("requires record lookups"),
        "{}",
        read.text()
    );
}
