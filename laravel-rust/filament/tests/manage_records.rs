//! Resources that manage their records in dialogs on one list page.
#![cfg(feature = "database")]

mod common;

use filament::Panel;
use filament::actions::{Action, CreateAction, EditAction, ViewAction};
use filament::forms::TextInput;
use filament::resources::pages::{ManageRecords, ViewRecord};
use filament::resources::{Attribute, DataSource, Record, RecordList, Resource};
use filament::tables::{Table, TextColumn};
use laravel::Application;
use laravel::auth::{Authenticatable, RememberToken};
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::model::{Users, model};
use laravel::testing::prelude::*;
use serde_json::Value;

db::migrations!(fn migrations = "tests/fixtures/resources");

#[model]
#[derive(Default, Authenticatable)]
struct User {
    id: u64,
    email: String,
    organization_id: i64,
    editor: bool,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

#[model(table = "managed_projects")]
struct Project {
    id: u64,
    name: String,
    archived: bool,
}

type RowActions = fn(&Resource<Project, User>) -> Vec<Action>;
type ConfigureTable = fn(Table<User>) -> Table<User>;

fn user() -> User {
    User {
        id: 1,
        ..User::default()
    }
}

fn case() -> Value {
    serde_json::from_str(include_str!("../../../conformance/record-dialogs.json")).unwrap()
}

fn projects(
    row_actions: RowActions,
    table: impl Fn(Table<User>) -> Table<User> + Send + Sync + 'static,
) -> Resource<Project, User> {
    let per_page = case()["perPage"].as_u64().unwrap();
    let projects = Resource::new(Project::query)
        .record_title_attribute(Project::name)
        .modify_query_using(|_: &User, query| query.filter(Project::archived.eq(false)))
        .form([TextInput::new(Project::name).required(true)])
        .actions([&CreateAction::new(), &EditAction::new(), &ViewAction::new()]);
    let actions = row_actions(&projects);
    let create = projects.action("create").unwrap();
    projects
        .table(move |configured| {
            table(
                configured
                    .columns([TextColumn::new(Project::name)])
                    .default_sort(Project::name)
                    .paginated([per_page])
                    .record_actions(actions.clone()),
            )
        })
        .pages([("index", ManageRecords::route("/").header_actions([create]))])
}

fn view_and_edit(projects: &Resource<Project, User>) -> Vec<Action> {
    vec![
        projects.action("view").unwrap(),
        projects.action("edit").unwrap(),
    ]
}

fn edit_only(projects: &Resource<Project, User>) -> Vec<Action> {
    vec![projects.action("edit").unwrap()]
}

async fn app(projects: Resource<Project, User>) -> Application {
    let app = common::configure([Panel::new("app").resources([projects])])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create();
    app.scope(seed).await.unwrap();
    app
}

async fn seed() -> laravel::Result<()> {
    db::default_connection()?
        .schema()
        .create("managed_projects", |table| {
            table.id();
            table.string("name");
            table.boolean("archived");
        })
        .await?;
    for project in case()["projects"].as_array().unwrap() {
        db::table("managed_projects")
            .insert(values! {
                id: project["id"].as_u64().unwrap(),
                name: project["name"].as_str().unwrap(),
                archived: project["archived"].as_bool().unwrap(),
            })
            .await?;
    }
    Ok(())
}

async fn page(app: &Application) -> Value {
    app.get(case()["path"].as_str().unwrap())
        .acting_as(&user())
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page")
        .unwrap()
        .clone()
}

fn find_table(node: &Value) -> Option<&Value> {
    if node["type"] == "table" {
        return Some(node);
    }
    match node {
        Value::Array(items) => items.iter().find_map(find_table),
        Value::Object(map) => map.values().find_map(find_table),
        _ => None,
    }
}

fn row_action<'a>(row: &'a Value, name: &str) -> &'a Value {
    let suffix = format!(".{name}");
    row["recordActions"]
        .as_array()
        .unwrap()
        .iter()
        .find(|action| action["key"].as_str().unwrap().ends_with(&suffix))
        .unwrap_or_else(|| panic!("no {name} action in {row}"))
}

#[laravel::test]
async fn opens_a_row_dialog_for_a_record_on_another_page_of_the_scoped_list() {
    let case = case();
    let path = case["path"].as_str().unwrap();
    let linked = &case["linked"];
    let app = app(projects(view_and_edit, |table| table)).await;

    let page = page(&app).await;
    assert!(page.get("breadcrumbs").is_none(), "{}", page["breadcrumbs"]);
    let table = find_table(&page["schema"]).unwrap()["key"].clone();
    let get_record = |arguments: Value| {
        app.post(path).acting_as(&user()).json(common::call(
            table.as_str().unwrap(),
            "getRecord",
            arguments,
            json!({}),
        ))
    };

    let record = get_record(json!({"key": linked["key"], "linked": true}))
        .await
        .assert_ok()
        .json()["result"]["record"]
        .clone();
    assert_eq!(record["key"], linked["key"]);
    // Without a dialog link, a request finds only the current page's records.
    get_record(json!({"key": linked["key"]}))
        .await
        .assert_ok()
        .assert_json_path("result.record", Value::Null);
    assert_eq!(record["cells"][0]["props"]["state"], linked["name"]);
    let actions: Vec<_> = record["recordActions"]
        .as_array()
        .unwrap()
        .iter()
        .chain(page["headerActions"].as_array().unwrap())
        .collect();
    for name in case["openFromUrl"].as_array().unwrap() {
        let action = actions
            .iter()
            .find(|action| action["props"]["actionName"] == *name)
            .unwrap_or_else(|| panic!("no {name} action"));
        assert_eq!(action["props"]["openFromUrl"], true, "{name}");
    }

    let open = |selection: Value| {
        json!({
            "component": row_action(&record, "edit")["key"],
            "method": "prepareSurface",
            "arguments": {"surface": "modal"},
            "state": {},
            "table": selection,
        })
    };
    let surface = app
        .post(path)
        .acting_as(&user())
        .json(open(
            json!({"component": table, "key": linked["key"], "linked": true}),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(surface["result"]["heading"], linked["heading"]);
    assert_eq!(
        surface["result"]["schema"][0]["props"]["state"]["name"],
        linked["name"]
    );
    app.post(path)
        .acting_as(&user())
        .json(open(json!({"component": table, "key": linked["key"]})))
        .await
        .assert_not_found();

    for key in case["unavailable"].as_array().unwrap() {
        get_record(json!({"key": key, "linked": true}))
            .await
            .assert_ok()
            .assert_json_path("result.record", Value::Null);
        app.post(path)
            .acting_as(&user())
            .json(open(
                json!({"component": table, "key": key, "linked": true}),
            ))
            .await
            .assert_not_found();
    }
    get_record(json!({"key": 3, "linked": true}))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn links_a_search_result_to_the_record_dialog_without_record_pages() {
    let case = case();
    let search = &case["search"];
    let denied = |_: &User, _: &Project| false;
    for (resource, expected) in [
        (
            projects(view_and_edit, |table| table),
            json!([search["url"]]),
        ),
        (
            projects(edit_only, |table| table),
            json!([search["withoutViewUrl"]]),
        ),
        (
            projects(edit_only, |table| table).authorize_edit_using(denied),
            json!([]),
        ),
    ] {
        let app = app(resource
            .globally_searchable(true)
            .globally_searchable_attributes([Project::name]))
        .await;
        let response = app
            .post(case["path"].as_str().unwrap())
            .acting_as(&user())
            .json(common::call(
                "filament:globalSearch",
                "getResults",
                json!({"search": search["query"]}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let urls: Vec<_> = response["result"]
            .as_array()
            .unwrap()
            .iter()
            .flat_map(|group| group["results"].as_array().unwrap())
            .map(|result| result["url"].clone())
            .collect();
        assert_eq!(Value::Array(urls), expected);
    }
}

#[laravel::test]
async fn rows_open_the_view_then_the_edit_dialog_unless_the_table_names_a_record_action() {
    let hidden_view: RowActions = |projects| {
        vec![
            projects.action("view").unwrap().hidden(true),
            projects.action("edit").unwrap(),
        ]
    };
    let linked_view: RowActions = |projects| {
        vec![
            Action::new("view").url("/elsewhere"),
            projects.action("edit").unwrap(),
        ]
    };
    let unchanged: ConfigureTable = |table| table;
    let cases: [(RowActions, ConfigureTable, _); 6] = [
        (view_and_edit, unchanged, Some("view")),
        (hidden_view, unchanged, Some("edit")),
        (edit_only, unchanged, Some("edit")),
        (linked_view, unchanged, Some("edit")),
        (
            view_and_edit,
            |table| table.record_action("edit"),
            Some("edit"),
        ),
        (view_and_edit, Table::without_record_action, None),
    ];
    for (row_actions, table, expected) in cases {
        let app = app(projects(row_actions, table)).await;
        let page = page(&app).await;
        let row = &find_table(&page["schema"]).unwrap()["props"]["records"][0];
        let target = expected.map(|name| row_action(row, name)["key"].clone());
        assert_eq!(row.get("recordAction"), target.as_ref(), "{row}");
    }
}

#[laravel::test]
async fn rows_keep_the_view_page_link_instead_of_a_default_row_dialog() {
    let with_view_page = |resource: Resource<Project, User>| {
        resource.pages([
            ("index", ManageRecords::route("/")),
            ("view", ViewRecord::route("/{record}")),
        ])
    };
    for resource in [
        projects(view_and_edit, |table| table),
        projects(view_and_edit, Table::without_record_action),
    ] {
        let app = app(with_view_page(resource)).await;
        let page = page(&app).await;
        let row = &find_table(&page["schema"]).unwrap()["props"]["records"][0];
        assert_eq!(row["hasRecordUrl"], true, "{row}");
        assert!(row.get("recordAction").is_none(), "{row}");
    }
}

#[laravel::test]
async fn a_source_resource_opens_a_row_dialog_for_a_record_on_another_page() {
    let case = case();
    let rows: Vec<_> = case["projects"]
        .as_array()
        .unwrap()
        .iter()
        .filter(|project| project["archived"] == false)
        .map(|project| {
            Record::new(
                project["id"].to_string(),
                [("name", project["name"].clone())],
            )
        })
        .collect();
    let per_page = case["perPage"].as_u64().unwrap();
    let projects = Resource::from_source(
        DataSource::new("projects")
            .list(RecordList::new().paginated([per_page]))
            .records(move |_, _| {
                let rows = rows.clone();
                async move { Ok(rows) }
            })
            .update_using(|_, record, _| async move { Ok(record) }),
    )
    .attributes([Attribute::new("name")])
    .record_title_attribute("name")
    .form([TextInput::new("name")])
    .actions([&EditAction::new()]);
    let edit = projects.action("edit").unwrap();
    let projects = projects
        .table(move |table| {
            table
                .columns([TextColumn::new("name")])
                .record_actions([edit.clone()])
        })
        .pages([("index", ManageRecords::route("/"))]);
    let app = common::configure([Panel::new("app").resources([projects])])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();

    let page = page(&app).await;
    let table = find_table(&page["schema"]).unwrap();
    assert_eq!(table["props"]["records"][0]["key"], "1");
    let get_record = async |arguments: Value| {
        app.post(case["path"].as_str().unwrap())
            .acting_as(&user())
            .json(common::call(
                table["key"].as_str().unwrap(),
                "getRecord",
                arguments,
                json!({}),
            ))
            .await
            .assert_ok()
            .json()["result"]["record"]
            .clone()
    };
    let linked = &case["linked"]["key"];
    assert_eq!(
        get_record(json!({"key": linked, "linked": true})).await["key"],
        *linked
    );
    assert_eq!(get_record(json!({"key": linked})).await, Value::Null);
    for key in case["unavailable"].as_array().unwrap() {
        assert_eq!(
            get_record(json!({"key": key, "linked": true})).await,
            Value::Null
        );
    }
}
