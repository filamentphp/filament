//! The nested resource cases in `conformance/nested-resources.json`: lessons under courses, and
//! exercises under lessons.

use filament::actions::{CreateAction, DeleteAction, EditAction};
use filament::forms::TextInput;
use filament::resources::pages::{CreateRecord, EditRecord, ListRecords, RecordPage, ViewRecord};
use filament::resources::{Api, Attribute, Resource};
use filament::tables::TextColumn;
use filament::{Panel, testing};
use laravel::Application;
use laravel::auth::{self, Access};
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::model::{BelongsTo, HasMany, model};
use laravel::testing::prelude::*;
use serde_json::{Value, json};

use super::common;

db::migrations!(fn migrations = "tests/fixtures/nested_resources");
db::migrations!(fn receipts = "tests/fixtures/action_receipts");

const MEDIA_TYPE: &str = "application/vnd.api+json";

#[model]
struct Course {
    id: u64,
    name: String,
    locked: bool,
    #[has_many]
    lessons: HasMany<Lesson>,
}

#[model]
struct Lesson {
    id: u64,
    course_id: u64,
    title: String,
    #[belongs_to]
    course: BelongsTo<Course>,
    #[has_many]
    exercises: HasMany<Exercise>,
}

#[model]
struct Exercise {
    id: u64,
    lesson_id: u64,
    prompt: String,
    #[belongs_to]
    lesson: BelongsTo<Lesson>,
}

#[derive(Clone, auth::Authenticatable)]
struct Viewer {
    id: u64,
    password: Option<PasswordHash>,
    remember_token: Option<auth::RememberToken>,
}

fn viewer() -> Viewer {
    Viewer {
        id: 7,
        password: None,
        remember_token: None,
    }
}

fn cases() -> Value {
    serde_json::from_str(include_str!(
        "../../../../conformance/nested-resources.json"
    ))
    .expect("nested resource cases")
}

fn panel(searchable: bool) -> Panel {
    let courses = Resource::<_, Viewer>::new(Course::query)
        .record_title_attribute(Course::name)
        .authorize_record_using(|_: &Viewer, course: &Course| {
            if course.locked {
                Access::deny("This course is locked.")
            } else {
                Access::allow()
            }
        })
        .table(|table| table.columns([TextColumn::new(Course::name)]))
        .form([TextInput::new(Course::name)])
        .attributes([Attribute::new(Course::name).searchable(true)])
        .globally_searchable(searchable)
        .actions([&EditAction::new()])
        .pages([
            ("index", ListRecords::route("/")),
            ("edit", EditRecord::route("/{record}/edit")),
        ]);
    let lessons = Resource::<_, Viewer>::new(Lesson::query)
        .parent_resource(courses.as_parent().relationship(Course::lessons))
        .record_title_attribute(Lesson::title)
        .table(|table| table.columns([TextColumn::new(Lesson::title)]))
        .form([TextInput::new(Lesson::title).required(true)])
        .attributes([Attribute::new(Lesson::title).searchable(true)])
        .globally_searchable(searchable)
        .api(|api: Api<Viewer>| api.create(true).update(true).delete(true))
        .data_source(true)
        .actions([
            &CreateAction::new(),
            &EditAction::new(),
            &DeleteAction::new(),
        ])
        .pages([
            ("index", ListRecords::route("/")),
            ("create", CreateRecord::route("/create")),
            ("view", ViewRecord::route("/{record}")),
            ("edit", EditRecord::route("/{record}/edit")),
            (
                "outline",
                RecordPage::route("/{record}/outline").title("Outline"),
            ),
        ])
        .record_sub_navigation(["view", "edit", "outline"]);
    let exercises = Resource::<_, Viewer>::new(Exercise::query)
        .parent_resource(lessons.as_parent().relationship(Lesson::exercises))
        .table(|table| table.columns([TextColumn::new(Exercise::prompt)]))
        .form([TextInput::new(Exercise::prompt)])
        .actions([&EditAction::new()])
        .pages([
            ("index", ListRecords::route("/")),
            ("edit", EditRecord::route("/{record}/edit")),
        ]);
    Panel::new("admin")
        .open_api(true)
        .resources([courses])
        .resources([lessons])
        .resources([exercises])
}

async fn app(searchable: bool) -> laravel::Result<(Application, Value)> {
    seeded(
        common::configure([panel(searchable)])
            .with_migrations(migrations())
            .with_migrations(receipts())
            .create(),
    )
    .await
}

async fn seeded(app: Application) -> laravel::Result<(Application, Value)> {
    let cases = cases();
    let seeded = cases.clone();
    app.scope(async move || {
        for course in seeded["courses"].as_array().unwrap() {
            db::table("courses")
                .insert(values! {
                    id: course["id"].as_u64().unwrap(),
                    name: course["name"].as_str().unwrap(),
                    locked: course["locked"].as_bool().unwrap(),
                })
                .await?;
        }
        for lesson in seeded["lessons"].as_array().unwrap() {
            db::table("lessons")
                .insert(values! {
                    id: lesson["id"].as_u64().unwrap(),
                    course_id: lesson["course_id"].as_u64().unwrap(),
                    title: lesson["title"].as_str().unwrap(),
                })
                .await?;
        }
        for exercise in seeded["exercises"].as_array().unwrap() {
            db::table("exercises")
                .insert(values! {
                    id: exercise["id"].as_u64().unwrap(),
                    lesson_id: exercise["lesson_id"].as_u64().unwrap(),
                    prompt: exercise["prompt"].as_str().unwrap(),
                })
                .await?;
        }
        // PostgreSQL doesn't move a sequence past explicit keys, so the cases' next key would be taken.
        let connection = db::default_connection()?;
        if connection.driver() == db::Driver::Postgres {
            connection
                .query("SELECT setval(pg_get_serial_sequence('lessons', 'id'), (SELECT MAX(id) FROM lessons))")
                .statement()
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await?;
    Ok((app, cases))
}

fn lesson_keys(data: &Value) -> Vec<u64> {
    let records = match data {
        Value::Array(records) => records.clone(),
        record => vec![record.clone()],
    };
    records
        .iter()
        .map(|record| record["id"].as_str().unwrap().parse().unwrap())
        .collect()
}

#[laravel::test]
async fn nested_visits_refuse_a_wrong_missing_or_locked_parent() -> laravel::Result<()> {
    let (app, cases) = app(false).await?;
    for visit in cases["visits"].as_array().unwrap() {
        let path = visit["path"].as_str().unwrap();
        let mut request = app.get(path).acting_as(&viewer());
        if path.starts_with("/api/") {
            request = request.header("Accept", MEDIA_TYPE);
        }
        let response = request.await;
        assert_eq!(
            u64::from(response.status().as_u16()),
            visit["status"].as_u64().unwrap(),
            "{}",
            visit["name"]
        );
        if let Some(lessons) = visit.get("lessons") {
            let keys: Vec<Value> = lesson_keys(&response.json()["data"])
                .into_iter()
                .map(Value::from)
                .collect();
            assert_eq!(&Value::Array(keys), lessons, "{}", visit["name"]);
        }
    }
    for request in cases["data"].as_array().unwrap() {
        let response = app
            .post(request["path"].as_str().unwrap())
            .acting_as(&viewer())
            .json(json!({}))
            .await;
        assert_eq!(
            u64::from(response.status().as_u16()),
            request["status"].as_u64().unwrap(),
            "{}",
            request["name"]
        );
        if let Some(lessons) = request.get("lessons") {
            let keys: Vec<Value> = response.json()["records"]
                .as_array()
                .unwrap()
                .iter()
                .map(|record| Value::from(record["key"].as_str().unwrap().parse::<u64>().unwrap()))
                .collect();
            assert_eq!(&Value::Array(keys), lessons, "{}", request["name"]);
        }
    }
    Ok(())
}

#[laravel::test]
async fn a_nested_record_s_sub_navigation_links_under_its_parent() -> laravel::Result<()> {
    let (app, cases) = app(false).await?;
    let expected = &cases["subNavigation"];
    let response = app
        .get(expected["path"].as_str().unwrap())
        .acting_as(&viewer())
        .header("X-Inertia", "true")
        .await;
    let items = &response.assert_ok().json()["props"]["page"]["subNavigation"][0]["items"];
    let items = items.as_array().unwrap();
    let urls: Vec<Value> = items.iter().map(|item| item["url"].clone()).collect();
    let active: Vec<bool> = items.iter().map(|item| item["active"] == true).collect();
    assert_eq!(Value::from(urls), expected["urls"]);
    assert_eq!(active, [false, false, true]);
    Ok(())
}

#[laravel::test]
async fn nested_pages_title_and_trail_their_parents() -> laravel::Result<()> {
    let (app, cases) = app(false).await?;
    for case in ["page", "exercisePage", "recordPage"] {
        let expected = &cases[case];
        let response = app
            .get(expected["path"].as_str().unwrap())
            .acting_as(&viewer())
            .header("X-Inertia", "true")
            .await;
        let page = &response.assert_ok().json()["props"]["page"];
        for key in ["title", "heading", "breadcrumbs"] {
            if let Some(value) = expected.get(key) {
                assert_eq!(&page[key], value, "{case} {key}");
            }
        }
    }

    let document = app
        .get("/api/admin/openapi.json")
        .acting_as(&viewer())
        .await
        .assert_ok()
        .json();
    let path = cases["openApi"]["path"].as_str().unwrap();
    let parameters: Vec<&Value> = document["paths"][path]["get"]["parameters"]
        .as_array()
        .unwrap()
        .iter()
        .filter(|parameter| parameter["in"] == "path")
        .map(|parameter| &parameter["name"])
        .collect();
    let expected: Vec<&Value> = cases["openApi"]["parameters"]
        .as_array()
        .unwrap()
        .iter()
        .collect();
    assert_eq!(parameters, expected);
    Ok(())
}

#[laravel::test]
async fn nested_creates_join_the_parent_from_the_page_and_the_api() -> laravel::Result<()> {
    let (app, cases) = app(false).await?;
    for case in cases["creates"].as_array().unwrap() {
        let path = case["path"].as_str().unwrap();
        let title = case["title"].as_str().unwrap();
        let mut redirect = None;
        if path.starts_with("/api/") {
            let mut attributes = json!({"title": title});
            if let Some(extra) = case.get("attributes").and_then(Value::as_object) {
                attributes.as_object_mut().unwrap().extend(extra.clone());
            }
            let document = json!({"data": {"type": "lessons", "attributes": attributes}});
            app.post(path)
                .acting_as(&viewer())
                .header("Content-Type", MEDIA_TYPE)
                .header("Accept", MEDIA_TYPE)
                .body(document.to_string())
                .await
                .assert_status(
                    u16::try_from(case.get("status").and_then(Value::as_u64).unwrap_or(201))
                        .unwrap(),
                );
        } else {
            let signed_in = viewer();
            let client = testing::acting_as(&app, &signed_in);
            let page = testing::page(&client, path)
                .await
                .assert_ok()
                .fill_form(json!({"title": title}))
                .await
                .submit_form()
                .await
                .assert_has_no_form_errors();
            let url = page.response.json()["actionSuccess"]["redirectUrl"].clone();
            redirect = Some(url::Url::parse(url.as_str().unwrap())?.path().to_owned());
        }
        let lesson = app
            .scope(async move || {
                Lesson::query()
                    .filter(Lesson::title.eq(title))
                    .first()
                    .await
                    .map(|lesson| lesson.map(|lesson| (lesson.id, lesson.course_id)))
            })
            .await?;
        if let Some(redirect) = redirect {
            // Auto-increment IDs keep counting between tests on MySQL and PostgreSQL, so the
            // created lesson's key replaces the one the case expects.
            let expected = case["redirect"].as_str().unwrap();
            let (parent, _) = expected.trim_end_matches("/edit").rsplit_once('/').unwrap();
            let (id, _) = lesson.expect("the page created the lesson");
            assert_eq!(redirect, format!("{parent}/{id}/edit"), "{}", case["name"]);
        }
        assert_eq!(
            lesson.map_or(Value::Null, |(_, course)| Value::from(course)),
            case.get("course").cloned().unwrap_or(Value::Null),
            "{}",
            case["name"]
        );
    }
    Ok(())
}

#[laravel::test]
async fn nested_saves_recheck_the_parent_on_every_request() -> laravel::Result<()> {
    let (app, cases) = app(false).await?;
    let case = &cases["revoked"];
    let signed_in = viewer();
    let client = testing::acting_as(&app, &signed_in);
    let page = testing::page(&client, case["path"].as_str().unwrap())
        .await
        .assert_ok();
    let lock = case["lock"].as_u64().unwrap();
    app.scope(async move || {
        db::table("courses")
            .filter(db::col("id").eq(lock))
            .update(values! {locked: true})
            .await
    })
    .await?;
    let page = page
        .fill_form(json!({"title": case["title"]}))
        .await
        .submit_form()
        .await;
    assert_eq!(
        u64::from(page.response.status().as_u16()),
        case["status"].as_u64().unwrap()
    );
    let title = app
        .scope(async || Ok::<_, laravel::Error>(Lesson::find_or_fail(12).await?.title))
        .await?;
    assert_eq!(title, case["kept"].as_str().unwrap());
    Ok(())
}

#[laravel::test]
async fn nested_global_search_stays_under_the_current_parent() -> laravel::Result<()> {
    let (app, cases) = app(true).await?;
    let search = &cases["search"];
    for case in search["pages"].as_array().unwrap() {
        let path = case["path"].as_str().unwrap();
        let methods = app
            .get(path)
            .acting_as(&viewer())
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json()["props"]["page"]["methodsUrl"]
            .as_str()
            .unwrap()
            .to_owned();
        let groups = app
            .post(&methods)
            .acting_as(&viewer())
            .json(common::call(
                "filament:globalSearch",
                "getResults",
                json!({"search": search["term"]}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json()["result"]
            .clone();
        let resources: Vec<Value> = groups
            .as_array()
            .unwrap()
            .iter()
            .map(|group| group["resource"].clone())
            .collect();
        assert_eq!(&Value::Array(resources), &case["groups"], "{path}");
        if let Some(lessons) = case.get("lessons") {
            let results: Vec<Value> = groups[1]["results"]
                .as_array()
                .unwrap()
                .iter()
                .map(|result| json!({"title": result["title"], "url": result["url"]}))
                .collect();
            assert_eq!(&Value::Array(results), lessons, "{path}");
        }
    }
    Ok(())
}

#[cfg(feature = "agents")]
async fn assistant(request: laravel::http::Request) -> laravel::Result<laravel::http::Response> {
    super::agent_tools::handle(request, "admin").await
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn nested_agent_tools_read_and_create_lessons_only_under_the_course_they_name()
-> laravel::Result<()> {
    let (app, _) = seeded(
        common::configure([panel(false)])
            .with_routing(|routing, _| {
                routing.web(|route| {
                    route.post("/assistant", assistant);
                });
            })
            .with_migrations(migrations())
            .with_migrations(receipts())
            .create(),
    )
    .await?;
    let tools: Value =
        serde_json::from_str(include_str!("../../../../conformance/agent-tools.json"))
            .expect("agent tool cases");
    let cases = &tools["nested"];
    assert_eq!(cases["panel"], "admin");
    let resources = &cases["resources"];
    let ask = async |input: Value| {
        app.post("/assistant")
            .acting_as(&viewer())
            .json(input)
            .await
            .assert_ok()
            .json()
    };
    let call = async |tool: &Value, arguments: &Value| {
        ask(json!({"resources":resources, "tool":tool, "arguments":arguments})).await["result"]
            .clone()
    };

    let offered = ask(json!({"resources":resources})).await;
    for case in cases["arguments"].as_array().unwrap() {
        let tool = offered["tools"]
            .as_array()
            .unwrap()
            .iter()
            .find(|tool| tool["name"] == case["tool"])
            .expect("offered tool");
        let properties: Vec<&String> = tool["parameters"]["properties"]
            .as_object()
            .unwrap()
            .keys()
            .collect();
        assert_eq!(json!(properties), case["properties"], "{case}");
    }

    for case in cases["calls"].as_array().unwrap() {
        let result = call(&case["tool"], &case["arguments"]).await;
        match case.get("path").and_then(Value::as_str) {
            Some(path) => {
                let expected = app
                    .get(path)
                    .acting_as(&viewer())
                    .header("Accept", MEDIA_TYPE)
                    .await
                    .json();
                assert_eq!(result, expected, "{case}");
            }
            None => assert_eq!(
                result["errors"][0]["status"],
                case["status"].to_string(),
                "{case}"
            ),
        }
    }

    for case in cases["creates"].as_array().unwrap() {
        let result = call(&json!("lessons_create"), &case["arguments"]).await;
        match case.get("status") {
            Some(status) => assert_eq!(result["errors"][0]["status"], status.to_string(), "{case}"),
            None => assert_eq!(result["meta"]["outcome"], "success", "{case}"),
        }
        let title = case["arguments"]["attributes"]["title"].as_str().unwrap();
        let course = app
            .scope(async move || {
                Lesson::query()
                    .filter(Lesson::title.eq(title))
                    .first()
                    .await
                    .map(|lesson| lesson.map(|lesson| lesson.course_id))
            })
            .await?;
        assert_eq!(
            course.map_or(Value::Null, Value::from),
            case.get("course").cloned().unwrap_or(Value::Null),
            "{case}"
        );
    }
    Ok(())
}
