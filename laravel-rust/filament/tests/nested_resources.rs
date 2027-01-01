//! Resources nested under a parent resource, beyond the shared cases in
//! `conformance/nested-resources.json`.
#![cfg(feature = "database")]

#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
mod common;
#[path = "common/user.rs"]
mod user;

use std::collections::BTreeMap;
use std::future::ready;
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::sync::{Arc, Mutex};

use filament::actions::{Action, CreateAction, DeleteAction, EditAction, ReplicateAction};
use filament::forms::TextInput;
use filament::resources::pages::{
    CreateRecord, EditRecord, ListRecords, ManageRecords, ManageRelatedRecords, ViewRecord,
};
use filament::resources::{Api, Attribute, DataSource, DataSourceOptions, Record, Resource};
use filament::tables::TextColumn;
use filament::{Context, HasTenants, Page, Panel, testing};
use laravel::Application;
use laravel::auth::{self, Access};
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
#[cfg(feature = "agents")]
use laravel::http::{Request, Response};
use laravel::model::{BelongsTo, BelongsToMany, HasMany, HasOne, model};
use laravel::testing::prelude::*;
use serde_json::{Value, json};

db::migrations!(fn migrations = "tests/fixtures/nested_resources");
db::migrations!(fn receipts = "tests/fixtures/action_receipts");

const MEDIA_TYPE: &str = "application/vnd.api+json";

#[model]
struct Organization {
    id: u64,
    #[column("handle")]
    slug: String,
}

#[model]
struct Course {
    id: u64,
    organization_id: Option<u64>,
    name: String,
    locked: bool,
    #[belongs_to]
    organization: BelongsTo<Option<Organization>>,
    #[has_many]
    lessons: HasMany<Lesson>,
    #[has_many(foreign_key = "course_id")]
    syllabus: HasMany<Lesson>,
    #[has_one]
    featured_lesson: HasOne<Option<Lesson>>,
    #[belongs_to_many]
    instructors: BelongsToMany<Instructor>,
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
}

#[model]
struct Instructor {
    id: u64,
    name: String,
    #[belongs_to_many]
    courses: BelongsToMany<Course>,
}

#[derive(Clone, auth::Authenticatable)]
struct Viewer {
    id: u64,
    memberships: Vec<u64>,
    password: Option<PasswordHash>,
    remember_token: Option<auth::RememberToken>,
}

impl HasTenants<Organization> for Viewer {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query()
            .order_by(Organization::id.asc())
            .find_many(self.memberships.clone())
            .await
    }

    fn can_access_tenant(
        &self,
        tenant: &Organization,
    ) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(self.memberships.contains(&tenant.id)))
    }
}

/// The shared cases in `conformance/nested-resources.json`.
fn cases() -> Value {
    serde_json::from_str(include_str!("../../../conformance/nested-resources.json")).unwrap()
}

fn keys(records: &Value) -> Vec<Value> {
    records
        .as_array()
        .unwrap()
        .iter()
        .map(|record| record["key"].clone())
        .collect()
}

fn viewer() -> Viewer {
    Viewer {
        id: 7,
        memberships: vec![1],
        password: None,
        remember_token: None,
    }
}

fn courses() -> Resource<Course, Viewer> {
    course_definition().pages([
        ("index", ListRecords::route("/")),
        ("edit", EditRecord::route("/{record}/edit")),
    ])
}

fn course_definition() -> Resource<Course, Viewer> {
    Resource::new(Course::query)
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
        .actions([&EditAction::new()])
}

fn lessons(courses: &Resource<Course, Viewer>) -> Resource<Lesson, Viewer> {
    Resource::new(Lesson::query)
        .parent_resource(courses.as_parent().relationship(Course::lessons))
        .record_title_attribute(Lesson::title)
        .table(|table| table.columns([TextColumn::new(Lesson::title)]))
        .form([TextInput::new(Lesson::title).required(true)])
        .attributes([Attribute::new(Lesson::title)])
        .api(|api: Api<Viewer>| api.create(true).update(true).delete(true))
        .actions([
            &CreateAction::new(),
            &EditAction::new(),
            &DeleteAction::new(),
        ])
        .pages([
            ("index", ListRecords::route("/")),
            ("create", CreateRecord::route("/create")),
            ("edit", EditRecord::route("/{record}/edit")),
        ])
}

async fn seed() -> laravel::Result<()> {
    for (id, handle) in [(1, "north"), (2, "south")] {
        db::table("organizations")
            .insert(values! {id: id, handle: handle})
            .await?;
    }
    for (id, organization, name) in [(1, 1, "PHP"), (2, 2, "Rust")] {
        db::table("courses")
            .insert(values! {id: id, organization_id: organization, name: name, locked: false})
            .await?;
    }
    for (id, course, title) in [(11, 1, "Syntax"), (12, 1, "Types"), (21, 2, "Ownership")] {
        db::table("lessons")
            .insert(values! {id: id, course_id: course, title: title})
            .await?;
    }
    for instructor in cases()["manyToMany"]["instructors"].as_array().unwrap() {
        let id = instructor["id"].as_u64().unwrap();
        db::table("instructors")
            .insert(values! {id: id, name: instructor["name"].as_str().unwrap()})
            .await?;
        db::table("course_instructor")
            .insert(values! {course_id: instructor["course"].as_u64().unwrap(), instructor_id: id})
            .await?;
    }
    Ok(())
}

async fn app(panel: Panel) -> laravel::Result<Application> {
    let app = common::configure([panel]);
    #[cfg(feature = "agents")]
    let app = app.with_routing(|routing, _| {
        routing.web(|route| {
            route.post("/assistant", assistant);
        });
    });
    let app = app
        .with_migrations(migrations())
        .with_migrations(receipts())
        .create();
    app.scope(seed).await?;
    Ok(app)
}

#[cfg(feature = "agents")]
async fn assistant(request: Request) -> laravel::Result<Response> {
    agent_tools::handle(request, "admin").await
}

#[cfg(feature = "agents")]
async fn tenant_assistant(request: Request) -> laravel::Result<Response> {
    let tenant = Organization::find_or_fail(1).await?;
    agent_tools::handle(request, ("app", &tenant)).await
}

#[laravel::test]
async fn nested_pages_take_their_parent_from_the_url_and_stay_out_of_navigation()
-> laravel::Result<()> {
    let courses = course_definition();
    let lessons = Arc::new(lessons(&courses));
    // A link check from a page outside the course can't open a lesson, and doesn't refuse the page.
    let lesson = || {
        Action::new("lesson")
            .url("/admin/courses/1/lessons/11/edit")
            .visible(|context: Context| async move {
                let lesson = Lesson::find_or_fail(11).await?;
                context
                    .resource::<Lesson, Viewer>("lessons")?
                    .can_access_record_page(&context, "edit", &lesson)
                    .await
            })
    };
    let courses = courses.pages([
        ("index", ListRecords::route("/").header_actions([lesson()])),
        (
            "edit",
            EditRecord::route("/{record}/edit").header_actions([lesson()]),
        ),
    ]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([Arc::clone(&lessons)]))
    .await?;

    let urls = app
        .scope(async || {
            Ok::<_, laravel::Error>((
                lessons.url().parent("course", 1).absolute(false).build()?,
                lessons
                    .url()
                    .page("edit")
                    .parent("course", 1)
                    .record(12)
                    .absolute(false)
                    .build()?,
                lessons
                    .url()
                    .page("create")
                    .build()
                    .unwrap_err()
                    .to_string(),
            ))
        })
        .await?;
    assert_eq!(urls.0, "/admin/courses/1/lessons");
    assert_eq!(urls.1, "/admin/courses/1/lessons/12/edit");
    assert!(urls.2.contains("supply the [course] parent"), "{}", urls.2);

    let navigation = app
        .get("/admin/courses")
        .acting_as(&viewer())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["panel"]["navigation"]
        .to_string();
    assert!(navigation.contains("Courses"));
    assert!(!navigation.contains("Lessons"));

    app.get("/admin/courses")
        .acting_as(&viewer())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.headerActions.0.hidden", true);
    // The course's own page names the parent, so the same check opens the lesson.
    let page = app
        .get("/admin/courses/1/edit")
        .acting_as(&viewer())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let action = &page["props"]["page"]["headerActions"][0];
    assert_eq!(
        action["props"]["url"], "/admin/courses/1/lessons/11/edit",
        "{action}"
    );
    assert_ne!(action["hidden"], true, "{action}");
    Ok(())
}

#[laravel::test]
async fn a_custom_relationship_and_inverse_name_the_parent_parameter() -> laravel::Result<()> {
    let case = &cases()["customNames"];
    let inverse = case["inverse"].as_str().unwrap();
    let courses = courses();
    // The typed `syllabus` relationship stands in for the case's relationship name, so the
    // parameter can only come from the inverse.
    let lessons = Arc::new(
        lessons(&courses).parent_resource(
            courses
                .as_parent()
                .relationship(Course::syllabus)
                .inverse_relationship(inverse),
        ),
    );
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([Arc::clone(&lessons)]))
    .await?;

    let url = app
        .scope(async || {
            lessons
                .url()
                .page("edit")
                .parent(inverse, 1)
                .record(11)
                .absolute(false)
                .build()
        })
        .await?;
    assert_eq!(url, case["url"].as_str().unwrap());
    for (path, status) in [(&case["url"], 200), (&case["otherCourse"], 404)] {
        app.get(path.as_str().unwrap())
            .acting_as(&viewer())
            .await
            .assert_status(status);
    }
    Ok(())
}

#[laravel::test]
async fn a_many_to_many_nested_resource_follows_the_current_pivot_membership() -> laravel::Result<()>
{
    let courses = courses();
    let instructors = Resource::<_, Viewer>::new(Instructor::query)
        .parent_resource(
            courses
                .as_parent()
                .relationship(Course::instructors)
                .inverse_relationship("courses"),
        )
        .table(|table| table.columns([TextColumn::new(Instructor::name)]))
        .form([TextInput::new(Instructor::name)])
        .actions([&CreateAction::new(), &EditAction::new()])
        .pages([
            ("index", ListRecords::route("/")),
            ("create", CreateRecord::route("/create")),
            ("edit", EditRecord::route("/{record}/edit")),
        ]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([instructors]))
    .await?;

    let case = &cases()["manyToMany"];
    let member = case["member"].as_str().unwrap();
    app.get(member).acting_as(&viewer()).await.assert_ok();
    app.get(case["other"].as_str().unwrap())
        .acting_as(&viewer())
        .await
        .assert_not_found();

    let create = &case["create"];
    let name = create["name"].as_str().unwrap().to_owned();
    let signed_in = viewer();
    let client = testing::acting_as(&app, &signed_in);
    testing::page(&client, create["path"].as_str().unwrap())
        .await
        .assert_ok()
        .fill_form(json!({"name": name}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors();
    let memberships = app
        .scope(async || {
            let created = Instructor::query()
                .filter(Instructor::name.eq(name.clone()))
                .first_or_fail()
                .await?;
            db::table("course_instructor")
                .filter(db::col("instructor_id").eq(created.id))
                .pluck::<u64>("course_id")
                .await
        })
        .await?;
    assert_eq!(json!(memberships), create["courses"]);

    let first = case["instructors"][0]["id"].as_u64().unwrap();
    app.scope(async || {
        db::table("course_instructor")
            .filter(db::col("instructor_id").eq(first))
            .delete()
            .await
    })
    .await?;
    app.get(member)
        .acting_as(&viewer())
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn writes_cannot_target_or_move_a_record_to_another_parent() -> laravel::Result<()> {
    let courses = courses();
    let lessons = lessons(&courses).actions([
        &CreateAction::new(),
        &EditAction::new()
            .mutate_data_using(|_, mut data| async move {
                data.set(Lesson::course_id, 2)?;
                Ok(data)
            })
            .after(|_, mut lesson: Lesson| async move {
                if lesson.title == "Escaped" {
                    lesson.update().course_id(2_u64).await?;
                }
                Ok(())
            }),
        &DeleteAction::new(),
    ]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons]))
    .await?;

    app.delete("/api/admin/courses/2/lessons/11")
        .acting_as(&viewer())
        .header("Content-Type", MEDIA_TYPE)
        .header("Accept", MEDIA_TYPE)
        .await
        .assert_not_found();
    let patch = async |title: &str| {
        let document =
            json!({"data": {"type": "lessons", "id": "11", "attributes": {"title": title}}});
        app.patch("/api/admin/courses/1/lessons/11")
            .acting_as(&viewer())
            .header("Content-Type", MEDIA_TYPE)
            .header("Accept", MEDIA_TYPE)
            .body(document.to_string())
            .await
    };
    // The parent's relationship sets the course, whatever course the data names.
    patch("Moved").await.assert_ok();
    let lesson = app.scope(async || Lesson::find_or_fail(11).await).await?;
    assert_eq!((lesson.course_id, lesson.title.as_str()), (1, "Moved"));
    // A hook that moves the lesson out of its course rolls the save back.
    patch("Escaped").await.assert_not_found();
    let lesson = app.scope(async || Lesson::find_or_fail(11).await).await?;
    assert_eq!((lesson.course_id, lesson.title.as_str()), (1, "Moved"));
    Ok(())
}

#[laravel::test]
async fn a_replicated_nested_record_stays_under_its_parent() -> laravel::Result<()> {
    let courses = courses();
    let lessons = lessons(&courses)
        .table(|table| {
            table
                .columns([TextColumn::new(Lesson::title)])
                .record_actions([ReplicateAction::<Lesson>::new()
                    .mutate_record_data_using(|context, data| async move {
                        assert_eq!(context.subject::<Lesson>()?.unwrap().id, 11);
                        assert_eq!(context.replica_source::<Lesson>()?.unwrap().id, 11);
                        assert_eq!(context.parent_subject::<Course>()?.unwrap().id, 1);
                        Ok(data)
                    })
                    .mutate_data_using(|context, data| async move {
                        assert_eq!(context.subject::<Lesson>()?.unwrap().id, 11);
                        assert_eq!(context.parent_subject::<Course>()?.unwrap().id, 1);
                        Ok(data)
                    })
                    .before(|context| async move {
                        assert_eq!(context.subject::<Lesson>()?.unwrap().id, 11);
                        assert_eq!(context.parent_subject::<Course>()?.unwrap().id, 1);
                        Ok(())
                    })
                    .before_replica_saved(|context, replica| async move {
                        assert_eq!(context.subject::<Lesson>()?.unwrap().id, 11);
                        assert_eq!(context.replica_source::<Lesson>()?.unwrap().id, 11);
                        assert_eq!(context.parent_subject::<Course>()?.unwrap().id, 1);
                        Ok(replica)
                    })
                    .after(|context, replica| async move {
                        assert_eq!(context.subject::<Lesson>()?.unwrap().id, replica.id);
                        assert_eq!(context.replica_source::<Lesson>()?.unwrap().id, 11);
                        assert_eq!(context.parent_subject::<Course>()?.unwrap().id, 1);
                        assert_ne!(replica.id, 11);
                        Ok(())
                    })
                    .success_notification_title(|context: Context| async move {
                        let source = context.replica_source::<Lesson>()?.unwrap();
                        let copy = context.subject::<Lesson>()?.unwrap();
                        let owner = context.parent_subject::<Course>()?.unwrap();
                        assert_ne!(source.id, copy.id);
                        Ok(format!("Copied {} in course {}", source.title, owner.id))
                    })])
        })
        .pages([("index", ListRecords::route("/"))]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons]))
    .await?;
    let row = |course: u64| {
        let request = common::call("form", "submit", json!({}), json!({}));
        let mut request = common::call(
            &common::record_action_component("lessons", "11", "replicate"),
            "applySurface",
            json!({"surface": "modal", "key": "modal", "request": request}),
            json!({}),
        );
        request["table"] = json!({"component": "lessons", "key": "11"});
        app.post(format!("/admin/courses/{course}/lessons"))
            .acting_as(&viewer())
            .json(request)
    };
    // Under another course, the lesson isn't there to copy.
    row(2).await.assert_not_found();
    row(1)
        .await
        .assert_ok()
        .assert_json_path("notifications.0.title", "Copied Syntax in course 1");
    let copies = app
        .scope(async || {
            Lesson::query()
                .filter(Lesson::title.eq("Syntax"))
                .get()
                .await
        })
        .await?
        .into_iter()
        .map(|lesson| (lesson.id, lesson.course_id))
        .collect::<Vec<_>>();
    assert_eq!(copies.len(), 2);
    assert!(copies.contains(&(11, 1)));
    let copy = copies.iter().find(|(id, _)| *id != 11).unwrap();
    assert_ne!(copy.0, 11);
    assert_eq!(copy.1, 1);
    Ok(())
}

#[test]
fn registration_rejects_a_relationship_that_holds_one_record() {
    let courses = courses();
    let error = catch_unwind(AssertUnwindSafe(|| {
        lessons(&courses).parent_resource(courses.as_parent().relationship(Course::featured_lesson))
    }))
    .expect_err("registration fails");
    let message = panic_message(error.as_ref());
    assert!(
        message.contains(
            "the [featured_lesson] relationship on [courses] must be a has-many or many-to-many relationship to [Lesson]"
        ),
        "{message}"
    );
}

fn panic_message(error: &(dyn std::any::Any + Send)) -> String {
    error
        .downcast_ref::<String>()
        .cloned()
        .or_else(|| {
            error
                .downcast_ref::<&str>()
                .map(|message| (*message).to_owned())
        })
        .unwrap_or_default()
}

#[test]
fn registration_rejects_a_reserved_parent_parameter() {
    for inverse in ["record", "tenant", "key", "file"] {
        let courses = courses();
        let lessons = lessons(&courses).parent_resource(
            courses
                .as_parent()
                .relationship(Course::lessons)
                .inverse_relationship(inverse),
        );
        let error = catch_unwind(AssertUnwindSafe(|| {
            Panel::new("admin")
                .resources([courses])
                .resources([lessons])
        }))
        .expect_err("registration fails");
        let message = panic_message(error.as_ref());
        assert!(
            message.contains(&format!("instead of [{inverse}]")),
            "{inverse}: {message}"
        );
    }
    // The parameter is the snake case of the inverse relationship, so it is always lowercase.
    let courses = courses();
    let lessons = lessons(&courses).parent_resource(
        courses
            .as_parent()
            .relationship(Course::lessons)
            .inverse_relationship("requestId"),
    );
    let panel = Panel::new("admin")
        .resources([courses])
        .resources([lessons]);
    assert!(format!("{panel:?}").contains("courses/{request_id}/lessons"));
}

#[laravel::test]
async fn a_nested_resource_needs_its_parent_on_the_same_panel() {
    let courses = courses();
    let error = common::configure([Panel::new("studio").resources([lessons(&courses)])])
        .with_migrations(migrations())
        .with_migrations(receipts())
        .create()
        .boot()
        .await
        .expect_err("booting fails")
        .to_string();
    assert!(
        error.contains("register its parent resource \"courses\""),
        "{error}"
    );
}

#[laravel::test]
async fn a_nested_simple_resource_manages_its_records_on_one_page_under_its_parent()
-> laravel::Result<()> {
    let courses = courses();
    let lessons = lessons(&courses);
    let edit = lessons.action("edit").unwrap();
    let create = lessons.action("create").unwrap();
    let lessons = lessons
        .table(move |table| {
            table
                .columns([TextColumn::new(Lesson::title)])
                .record_actions([edit.clone()])
        })
        .pages([("index", ManageRecords::route("/").header_actions([create]))])
        .globally_searchable(true)
        .globally_searchable_attributes([Lesson::title]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons]))
    .await?;
    let case = &cases()["simpleResource"];
    let path = case["path"].as_str().unwrap();
    let page = app
        .get(path)
        .acting_as(&viewer())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]
        .clone();
    let table = &page["schema"][0];
    assert_eq!(
        Value::Array(keys(&table["props"]["records"])),
        case["lessons"]
    );
    assert_eq!(page["breadcrumbs"], case["breadcrumbs"]);

    let post = |body: Value| app.post(path).acting_as(&viewer()).json(body);
    let create = &case["create"];
    post(common::call(
        page["headerActions"][0]["key"].as_str().unwrap(),
        "applySurface",
        json!({
            "surface": "modal", "key": "modal",
            "request": common::call("form", "submit", json!({}), json!({"title": create["title"]})),
        }),
        json!({}),
    ))
    .await
    .assert_ok();
    app.assert_database_has(
        "lessons",
        json!({"title": create["title"], "course_id": create["course"]}),
    )
    .await;

    let search = &case["search"];
    let results = post(common::call(
        "filament:globalSearch",
        "getResults",
        json!({"search": search["term"]}),
        json!({}),
    ))
    .await
    .assert_ok()
    .json()["result"][0]["results"]
        .clone();
    let urls: Vec<Value> = results
        .as_array()
        .unwrap()
        .iter()
        .map(|result| result["url"].clone())
        .collect();
    assert_eq!(Value::Array(urls), search["urls"]);

    // A dialog link never finds another course's lesson.
    post(common::call(
        table["key"].as_str().unwrap(),
        "getRecord",
        json!({"key": case["otherCourse"], "linked": true}),
        json!({}),
    ))
    .await
    .assert_ok()
    .assert_json_path("result.record", Value::Null);
    Ok(())
}

async fn seed_exercises(
    app: &Application,
    exercises: impl Iterator<Item = &Value>,
) -> laravel::Result<()> {
    let exercises: Vec<Value> = exercises.cloned().collect();
    app.scope(async || {
        for exercise in &exercises {
            db::table("exercises")
                .insert(values! {
                    id: exercise["id"].as_u64().unwrap(),
                    lesson_id: exercise["lesson_id"].as_u64().unwrap(),
                    prompt: exercise["prompt"].as_str().unwrap(),
                })
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await
}

#[laravel::test]
async fn a_related_page_on_a_nested_owner_verifies_the_whole_chain() -> laravel::Result<()> {
    let cases = cases();
    let case = &cases["relatedPage"];
    let denied: u64 = case["denied"].as_str().unwrap().parse().unwrap();
    let courses = courses();
    let lessons = lessons(&courses);
    let exercises = Resource::<_, Viewer>::new(Exercise::query)
        .parent_resource(lessons.as_parent().relationship(Lesson::exercises))
        .record_title_attribute(Exercise::prompt)
        .form([TextInput::new(Exercise::prompt)])
        .authorize_edit_using(move |_: &Viewer, exercise: &Exercise| exercise.id != denied)
        .actions([&EditAction::new()]);
    let edit = exercises.action("edit").unwrap();
    let exercises = exercises
        .table(move |table| {
            table
                .columns([TextColumn::new(Exercise::prompt)])
                .record_actions([edit.clone()])
        })
        .pages([("edit", EditRecord::route("/{record}/edit"))]);
    let lessons = lessons.pages([
        ("index", ListRecords::route("/")),
        ("edit", EditRecord::route("/{record}/edit")),
        (
            "exercises",
            ManageRelatedRecords::route("/{record}/exercises")
                .relationship(Lesson::exercises)
                .related_resource(&exercises)
                .into(),
        ),
    ]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons])
        .resources([exercises]))
    .await?;
    // An exercise of another lesson in the same course, beyond the shared seed.
    let other_lesson = json!({"id": 121, "lesson_id": 12, "prompt": "Generics"});
    let seed = cases["exercises"].as_array().unwrap().iter();
    seed_exercises(&app, seed.chain([&case["exercise"], &other_lesson])).await?;
    let path = case["path"].as_str().unwrap();
    let response = app
        .get(path)
        .acting_as(&viewer())
        .header("X-Inertia", "true");
    let body = response.await.assert_ok().json();
    let page = &body["props"]["page"];
    // The page's actions post back under the whole chain.
    assert_eq!(page["methodsUrl"], path);
    let table = &page["schema"][0];
    let records = &table["props"]["records"];
    assert_eq!(Value::Array(keys(records)), case["exercises"]);
    let labels: Vec<Value> = page["breadcrumbs"]
        .as_array()
        .unwrap()
        .iter()
        .map(|breadcrumb| breadcrumb["label"].clone())
        .collect();
    assert_eq!(Value::Array(labels), case["breadcrumbs"]);
    app.get(case["otherCourse"].as_str().unwrap())
        .acting_as(&viewer())
        .await
        .assert_not_found();

    // The exercise resource's own edit denial still holds on the lesson's page.
    let component = table["key"].as_str().unwrap();
    let edit = |path: &str, key: &str| {
        app.post(path).acting_as(&viewer()).json(json!({
            "component": common::record_action_component(component, key, "edit"),
            "method": "prepareSurface",
            "arguments": {"surface": "modal"},
            "state": {},
            "table": {"component": component, "key": key},
        }))
    };
    for record in records.as_array().unwrap() {
        let key = record["key"].as_str().unwrap();
        let shown = record["recordActions"].as_array().is_some_and(|actions| {
            actions
                .iter()
                .any(|action| action["props"]["actionName"] == "edit")
        });
        assert_eq!(shown, record["key"] != case["denied"], "{key}");
        edit(path, key)
            .await
            .assert_status(if shown { 200 } else { 404 });
    }
    // Another lesson's exercise, and the lesson under a course that doesn't own it.
    edit(path, "121").await.assert_not_found();
    edit(case["otherCourse"].as_str().unwrap(), "112")
        .await
        .assert_not_found();
    // Another course's lesson, or a course that doesn't exist.
    for path in [
        "/admin/courses/1/lessons/21/exercises",
        "/admin/courses/9/lessons/11/exercises",
    ] {
        app.get(path).acting_as(&viewer()).await.assert_not_found();
    }
    Ok(())
}

#[laravel::test]
async fn a_parent_record_page_lists_the_nested_records_of_its_own_record() -> laravel::Result<()> {
    let courses = courses();
    let lessons = lessons(&courses);
    let table = lessons.get_table();
    let courses = courses.pages([
        ("index", ListRecords::route("/")),
        ("edit", EditRecord::route("/{record}/edit").content([table])),
    ]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons]))
    .await?;

    for case in cases()["embeddedTable"].as_array().unwrap() {
        let path = case["path"].as_str().unwrap();
        let records = app
            .get(path)
            .acting_as(&viewer())
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json()["props"]["page"]["schema"][0]["props"]["records"]
            .clone();
        assert_eq!(Value::Array(keys(&records)), case["lessons"], "{path}");
    }
    Ok(())
}

#[laravel::test]
async fn a_tenant_panel_refuses_a_parent_of_another_tenant() -> laravel::Result<()> {
    let courses = courses();
    let lessons = lessons(&courses).scope_to_tenant(false);
    let panel = Panel::new("app")
        .login::<Viewer>()
        .can_access_panel(true)
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .resources([courses])
        .resources([lessons])
        .pages([Page::new("dashboard")]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_migrations(migrations())
        .with_migrations(receipts());
    #[cfg(feature = "agents")]
    let app = app.with_routing(|routing, _| {
        routing.web(|route| {
            route.post("/assistant", tenant_assistant);
        });
    });
    let app = app.create();
    app.scope(seed).await?;

    #[cfg(feature = "agents")]
    tenant_parent_tools(&app).await;

    let response = app
        .get("/app/north/courses/1/lessons/11/edit")
        .acting_as(&viewer())
        .await;
    response.assert_ok();
    assert!(response.text().contains("Syntax"));
    for path in [
        "/app/north/courses/2/lessons",
        "/app/north/courses/2/lessons/21/edit",
    ] {
        app.get(path).acting_as(&viewer()).await.assert_not_found();
    }
    app.get("/api/app/north/courses/2/lessons")
        .acting_as(&viewer())
        .header("Accept", MEDIA_TYPE)
        .await
        .assert_not_found();
    // The other tenant can't hold this course, so its switcher link opens the course list.
    let switcher = app
        .get("/app/north/courses/1/lessons")
        .acting_as(&Viewer {
            memberships: vec![1, 2],
            ..viewer()
        })
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["panel"]["tenantMenu"]["tenants"][0]["url"]
        .clone();
    assert!(
        switcher
            .as_str()
            .is_some_and(|url| url.ends_with("/app/south/courses")),
        "{switcher}"
    );
    let listed = app
        .get("/api/app/north/courses/1/lessons")
        .acting_as(&viewer())
        .header("Accept", MEDIA_TYPE)
        .await
        .assert_ok()
        .json()["data"]
        .as_array()
        .unwrap()
        .len();
    assert_eq!(listed, 2);
    Ok(())
}

#[cfg(feature = "agents")]
async fn tenant_parent_tools(app: &Application) {
    // Membership in both tenants must not let a parent argument change the tool's tenant.
    let member = Viewer {
        memberships: vec![1, 2],
        ..viewer()
    };
    for (course, expected) in [
        ("1", json!(["11", "12"])),
        ("2", Value::Null),
        ("1", json!(["11", "12"])),
    ] {
        let result = app
            .post("/assistant")
            .acting_as(&member)
            .json(json!({"resources":{"lessons":["list"]}, "tool":"lessons_list", "arguments":{"course":course}}))
            .await
            .assert_ok()
            .json()["result"]
            .clone();
        if expected.is_null() {
            assert_eq!(result["errors"][0]["status"], "404", "{result}");
        } else {
            let ids: Vec<&Value> = result["data"]
                .as_array()
                .unwrap_or_else(|| panic!("{result}"))
                .iter()
                .map(|lesson| &lesson["id"])
                .collect();
            assert_eq!(json!(ids), expected, "{result}");
        }
    }
}

#[laravel::test]
async fn a_nested_data_source_reads_and_writes_under_the_verified_parent() -> laravel::Result<()> {
    let notes = Arc::new(Mutex::new(BTreeMap::from([
        ("n1".to_owned(), (1, "Bring a laptop".to_owned())),
        ("n2".to_owned(), (2, "Read chapter 1".to_owned())),
    ])));
    let (read, write) = (Arc::clone(&notes), Arc::clone(&notes));
    let source = DataSource::new("notes")
        .records(move |context: Context, options: DataSourceOptions| {
            let notes = Arc::clone(&read);
            async move {
                let course = context.parent_record::<Course>()?;
                let notes = notes.lock().unwrap();
                Ok(notes
                    .iter()
                    .filter(|(key, (owner, _))| {
                        *owner == course.id
                            && options.keys.as_ref().is_none_or(|keys| keys.contains(key))
                    })
                    .map(|(key, (_, body))| Record::new(key.clone(), [("body", json!(body))]))
                    .collect::<Vec<_>>())
            }
        })
        .create_using(move |context: Context, data| {
            let notes = Arc::clone(&write);
            async move {
                let course = context.parent_record::<Course>()?;
                let body = data["body"].as_str().unwrap_or_default().to_owned();
                notes
                    .lock()
                    .unwrap()
                    .insert("n3".to_owned(), (course.id, body));
                Ok(Record::new("n3".to_owned(), data))
            }
        });
    let courses = courses();
    let resource = Resource::from_source(source)
        .parent_resource(courses.as_parent())
        .attributes([Attribute::new("body")])
        .actions([&CreateAction::new()])
        .api(|api: Api<Context>| api.create(true));
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([resource]))
    .await?;
    app.scope(async || {
        db::table("courses")
            .insert(values! {id: 3, organization_id: 1, name: "Go", locked: true})
            .await
    })
    .await?;

    let listed = app
        .get("/api/admin/courses/2/notes")
        .acting_as(&viewer())
        .header("Accept", MEDIA_TYPE)
        .await
        .assert_ok()
        .json()["data"]
        .as_array()
        .unwrap()
        .iter()
        .map(|note| note["id"].clone())
        .collect::<Vec<_>>();
    assert_eq!(listed, [json!("n2")]);
    for (path, status) in [
        ("/api/admin/courses/2/notes/n1", 404),
        ("/api/admin/courses/3/notes", 403),
        ("/api/admin/courses/9/notes", 404),
    ] {
        app.get(path)
            .acting_as(&viewer())
            .header("Accept", MEDIA_TYPE)
            .await
            .assert_status(status);
    }
    #[cfg(feature = "agents")]
    {
        nested_source_tools(&app).await;
        assert_eq!(notes.lock().unwrap()["n3"], (2, "Install Rust".to_owned()));
    }
    app.post("/api/admin/courses/1/notes")
        .acting_as(&viewer())
        .header("Content-Type", MEDIA_TYPE)
        .header("Accept", MEDIA_TYPE)
        .body(json!({"data": {"type": "notes", "attributes": {"body": "Install PHP"}}}).to_string())
        .await
        .assert_status(201);
    assert_eq!(notes.lock().unwrap()["n3"].0, 1);
    Ok(())
}

#[cfg(feature = "agents")]
async fn nested_source_tools(app: &Application) {
    let ask = async |input: Value| {
        app.post("/assistant")
            .acting_as(&viewer())
            .json(input)
            .await
            .assert_ok()
            .json()
    };
    let resources = json!({"notes":["list", "create"]});
    // Describing the source must not need the parent that only a later call supplies.
    let offered = ask(json!({"resources":resources})).await;
    let tools = offered["tools"].as_array().unwrap();
    assert_eq!(tools.len(), 2, "{offered}");
    for name in ["notes_list", "notes_create"] {
        let tool = tools.iter().find(|tool| tool["name"] == name).unwrap();
        assert_eq!(tool["parameters"]["properties"]["course"]["type"], "string");
        assert!(
            tool["parameters"]["required"]
                .as_array()
                .unwrap()
                .contains(&json!("course"))
        );
    }
    for (course, expected) in [("1", "n1"), ("2", "n2"), ("1", "n1")] {
        let result =
            ask(json!({"resources":resources, "tool":"notes_list", "arguments":{"course":course}}))
                .await;
        let records = result["result"]["data"]
            .as_array()
            .unwrap_or_else(|| panic!("{result}"));
        assert_eq!(records.len(), 1, "{result}");
        assert_eq!(records[0]["id"], expected, "{result}");
    }
    for (arguments, status) in [
        (json!({}), "404"),
        (json!({"course":"3"}), "403"),
        (json!({"course":"9"}), "404"),
    ] {
        let result =
            ask(json!({"resources":resources, "tool":"notes_list", "arguments":arguments})).await;
        assert_eq!(result["result"]["errors"][0]["status"], status, "{result}");
    }
    let created = ask(json!({"resources":resources, "tool":"notes_create", "arguments":{"course":"2", "attributes":{"body":"Install Rust"}}})).await;
    assert_eq!(created["result"]["meta"]["outcome"], "success", "{created}");
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn exercise_agent_tools_verify_both_parent_arguments() -> laravel::Result<()> {
    let courses = courses();
    let lessons = lessons(&courses);
    let exercises = Resource::<_, Viewer>::new(Exercise::query)
        .parent_resource(lessons.as_parent().relationship(Lesson::exercises))
        .attributes([Attribute::new(Exercise::prompt)])
        .api(Api::new())
        .table(|table| table.columns([TextColumn::new(Exercise::prompt)]));
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons])
        .resources([exercises]))
    .await?;
    seed_exercises(&app, cases()["exercises"].as_array().unwrap().iter()).await?;
    let ask = async |input: Value| {
        app.post("/assistant")
            .acting_as(&viewer())
            .json(input)
            .await
            .assert_ok()
            .json()
    };
    let resources = json!({"exercises":["list", "read"]});
    let offered = ask(json!({"resources":resources})).await;
    let tools = offered["tools"].as_array().unwrap();
    assert_eq!(tools.len(), 2, "{offered}");
    for tool in tools {
        for parent in ["course", "lesson"] {
            assert_eq!(
                tool["parameters"]["properties"][parent]["type"], "string",
                "{tool}"
            );
            assert!(
                tool["parameters"]["required"]
                    .as_array()
                    .unwrap()
                    .contains(&json!(parent)),
                "{tool}"
            );
        }
    }
    for (course, lesson, exercise) in [("1", "11", "111"), ("2", "21", "211"), ("1", "11", "111")] {
        let listed = ask(json!({"resources":resources, "tool":"exercises_list", "arguments":{"course":course, "lesson":lesson}})).await;
        let records = listed["result"]["data"]
            .as_array()
            .unwrap_or_else(|| panic!("{listed}"));
        assert_eq!(records.len(), 1, "{listed}");
        assert_eq!(records[0]["id"], exercise, "{listed}");
        let read = ask(json!({"resources":resources, "tool":"exercises_read", "arguments":{"course":course, "lesson":lesson, "key":exercise}})).await;
        assert_eq!(read["result"]["data"]["id"], exercise, "{read}");
    }
    for tool in ["exercises_list", "exercises_read"] {
        let refused = ask(json!({"resources":resources, "tool":tool, "arguments":{"course":"2", "lesson":"11", "key":"111"}})).await;
        assert_eq!(refused["result"]["errors"][0]["status"], "404", "{refused}");
    }
    Ok(())
}

async fn lessons_breadcrumb(app: &Application, path: &str) -> Value {
    app.get(path)
        .acting_as(&viewer())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["breadcrumbs"][2]
        .clone()
}

#[laravel::test]
async fn the_breadcrumb_links_to_the_parent_relation_page_without_a_list() -> laravel::Result<()> {
    let courses = courses().pages([
        ("index", ListRecords::route("/")),
        ("edit", EditRecord::route("/{record}/edit")),
        ("lessons", ViewRecord::route("/{record}/lessons")),
    ]);
    let lessons = lessons(&courses).pages([("edit", EditRecord::route("/{record}/edit"))]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons]))
    .await?;
    let case = &cases()["relationPage"];
    assert_eq!(
        lessons_breadcrumb(&app, case["path"].as_str().unwrap()).await,
        case["breadcrumb"]
    );
    Ok(())
}

#[laravel::test]
async fn the_breadcrumb_prefers_the_parent_page_that_page_names() -> laravel::Result<()> {
    let case = &cases()["namedPage"];
    let name = case["page"].as_str().unwrap();
    let courses = courses().pages([
        ("index", ListRecords::route("/")),
        ("edit", EditRecord::route("/{record}/edit")),
        (name, ViewRecord::route(format!("/{{record}}/{name}"))),
    ]);
    let lessons = lessons(&courses)
        .parent_resource(courses.as_parent().relationship(Course::lessons).page(name));
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons]))
    .await?;
    assert_eq!(
        lessons_breadcrumb(&app, case["path"].as_str().unwrap()).await,
        case["breadcrumb"]
    );
    Ok(())
}

#[laravel::test]
async fn the_parent_breadcrumb_uses_the_label_the_parent_has_on_the_panel() -> laravel::Result<()> {
    let courses = courses();
    let lessons = lessons(&courses);
    let app = app(Panel::new("admin")
        .resources([courses.breadcrumb("Classes")])
        .resources([lessons]))
    .await?;
    let breadcrumbs = app
        .get("/admin/courses/1/lessons/12/edit")
        .acting_as(&viewer())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["breadcrumbs"][0]
        .clone();
    assert_eq!(breadcrumbs["label"], "Classes");
    Ok(())
}

#[laravel::test]
async fn a_nested_list_cannot_overlap_a_parent_record_page_that_wins_another_segment() {
    // Both match `/admin/courses/archived/lessons`, and neither is more specific everywhere.
    let courses = courses().pages([
        ("index", ListRecords::route("/")),
        ("archived", ViewRecord::route("/archived/{record}")),
    ]);
    let lessons = lessons(&courses);
    let error = common::configure([Panel::new("admin")
        .resources([courses])
        .resources([lessons])])
    .with_migrations(migrations())
    .with_migrations(receipts())
    .create()
    .boot()
    .await
    .expect_err("booting fails")
    .to_string();
    assert!(
        error.contains(r#"page "courses/{course}/lessons": dynamic route overlaps page "courses/archived/{record}""#)
            || error.contains(r#"page "courses/archived/{record}": dynamic route overlaps page "courses/{course}/lessons""#),
        "{error}"
    );
}

#[laravel::test]
async fn a_nested_create_page_coexists_with_a_record_page() -> laravel::Result<()> {
    let courses = courses();
    let lessons = lessons(&courses).pages([
        ("create", CreateRecord::route("/create")),
        ("view", ViewRecord::route("/{record}")),
    ]);
    let app = app(Panel::new("admin")
        .resources([courses])
        .resources([lessons]))
    .await?;
    for path in [
        "/admin/courses/1/lessons/create",
        "/admin/courses/1/lessons/11",
    ] {
        app.get(path).acting_as(&viewer()).await.assert_ok();
    }
    Ok(())
}

mod imports {
    use filament::actions::ImportAction;
    use filament::actions::imports::{ImportColumn, ImportRecord, ImportRow, Importer};
    use laravel::http::client::Attachment;
    use laravel::model::Users;

    use super::*;

    #[model]
    #[derive(auth::Authenticatable)]
    struct Member {
        id: u64,
        email: String,
        #[serde(skip)]
        password: Option<PasswordHash>,
        #[serde(skip)]
        remember_token: Option<auth::RememberToken>,
    }

    struct LessonImporter;

    impl Importer<Lesson> for LessonImporter {
        type User = Member;

        fn columns(&self) -> Vec<ImportColumn> {
            vec![
                ImportColumn::new(Lesson::course_id).integer(true),
                ImportColumn::new(Lesson::title).required_mapping(true),
            ]
        }

        async fn resolve_record(
            &self,
            row: &ImportRow<Lesson>,
        ) -> laravel::Result<ImportRecord<Lesson>> {
            // Deliberately unscoped: the parent check must refuse a row that leaves the course.
            Ok(match row.data["title"].as_str() {
                Some("Moved") => ImportRecord::Update(Lesson::find_or_fail(11).await?),
                _ => ImportRecord::Create,
            })
        }
    }

    fn app() -> laravel::Result<Application> {
        let courses = Resource::<_, Member>::new(Course::query)
            .table(|table| table.columns([TextColumn::new(Course::name)]))
            .pages([("index", ListRecords::route("/"))]);
        let lessons = Resource::<_, Member>::new(Lesson::query)
            .parent_resource(courses.as_parent().relationship(Course::lessons))
            .table(|table| table.columns([TextColumn::new(Lesson::title)]))
            .actions([&ImportAction::new().importer(LessonImporter)]);
        let list = ListRecords::route("/").header_actions([lessons.action("import")?]);
        let panel = Panel::new("admin")
            .can_access_panel::<Member>(true)
            .database_notifications(true)
            .resources([courses])
            .resources([lessons.pages([("index", list)])]);
        Ok(common::without_test_transaction([])
            .with_env("DATABASE_URL", "sqlite::memory:")
            .with_config(|config, _| config.queue.default = "database".into())
            .with_migrations(migrations())
            .with_migrations(receipts())
            .with_providers(|providers| {
                providers.add(panel);
            })
            .with_auth(|auth, _| {
                auth.session::<Users<Member>>();
            })
            .create())
    }

    #[laravel::test]
    async fn an_import_creates_through_the_parent_and_refuses_moving_a_row_out()
    -> laravel::Result<()> {
        let app = app()?;
        app.scope(async || {
            laravel::storage::fake("local")?;
            db::migrate().await?;
            seed().await?;
            let connection = db::default_connection()?;
            for statement in [
                "CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT, payload TEXT, attempts INTEGER, reserved_at TIMESTAMP, available_at TIMESTAMP, created_at TIMESTAMP)",
                "CREATE TABLE failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT UNIQUE, connection TEXT, queue TEXT, payload TEXT, error TEXT, failed_at TIMESTAMP)",
                "CREATE TABLE filament_notifications (id TEXT PRIMARY KEY, scope TEXT, kind TEXT, data TEXT, created_at TIMESTAMP, read_at TIMESTAMP)",
                "CREATE TABLE members (id INTEGER PRIMARY KEY, email TEXT, password TEXT, remember_token TEXT)",
                "INSERT INTO members VALUES (1, 'one@example.com', null, null)",
            ] {
                connection.query(statement).statement().await?;
            }
            let member = Member::find_or_fail(1).await?;
            let url = app
                .get("/admin/courses/1/lessons")
                .acting_as(&member)
                .await
                .assert_ok()
                .assert_inertia()
                .prop("page.methodsUrl")
                .unwrap()
                .as_str()
                .unwrap()
                .to_owned();
            let csv = "Course,Title\n2,Closures\n2,Moved\n";
            let response = app
                .post(&url)
                .acting_as(&member)
                .header("x-filament-upload", "upload")
                .form([("component", "headerActions.import")])
                .attach(
                    "file",
                    Attachment::from_data(csv.as_bytes().to_vec(), "lessons.csv").mime("text/csv"),
                )
                .await;
            let file = json!({"reference": response.assert_status(201).json()["reference"], "name": "lessons.csv"});
            let state = json!({"file": file, "columnMap.course_id": "Course", "columnMap.title": "Title"});
            app.post(&url)
                .acting_as(&member)
                .json(json!({"component":"headerActions.import","method":"applySurface","arguments":{"surface":"modal","key":"modal","request":common::call("form","submit",json!({}),state)}}))
                .await
                .assert_ok()
                .assert_json_path("result.outcome", "accepted");
            app.command("queue:work --stop-when-empty --max-jobs=1")
                .await
                .assert_successful();
            assert_eq!(
                db::table("failed_jobs").value::<String>("error").await?,
                None
            );
            let created = Lesson::query()
                .filter(Lesson::title.eq("Closures"))
                .first_or_fail()
                .await?;
            assert_eq!(created.course_id, 1);
            let kept = Lesson::find_or_fail(11).await?;
            assert_eq!((kept.course_id, kept.title.as_str()), (1, "Syntax"));
            let notification = db::table("filament_notifications")
                .value::<String>("data")
                .await?
                .unwrap_or_default();
            assert!(notification.contains("Rows imported: 1. Failed: 1."), "{notification}");
            Ok::<_, laravel::Error>(())
        })
        .await
    }
}

mod collaboration {
    use filament::collaboration::Discussion;
    use filament::schemas::{CollaborationCenter, Timeline};
    use laravel::model::create;

    use super::user::{self, User};
    use super::*;

    db::migrations!(fn users = "tests/fixtures/authentication");
    db::migrations!(fn discussions = "tests/fixtures/discussions");

    async fn methods(app: &Application, user: &User, path: &str) -> String {
        app.get(path)
            .acting_as(user)
            .await
            .assert_ok()
            .assert_inertia()
            .prop("page.methodsUrl")
            .unwrap()
            .as_str()
            .unwrap()
            .to_owned()
    }

    async fn call(
        app: &Application,
        user: &User,
        url: &str,
        method: &str,
        arguments: Value,
    ) -> Value {
        app.post(url)
            .acting_as(user)
            .json(json!({"component":"timeline", "method":method, "arguments":arguments}))
            .await
            .assert_ok()
            .json()
    }

    #[laravel::test]
    async fn the_center_lists_discussions_under_every_parent_in_one_request() -> laravel::Result<()>
    {
        let courses = Resource::<_, User>::new(Course::query)
            .pages([("edit", EditRecord::route("/{record}/edit"))]);
        let lessons = Resource::<_, User>::new(Lesson::query)
            .parent_resource(courses.as_parent().relationship(Course::lessons))
            .pages([(
                "edit",
                EditRecord::route("/{record}/edit")
                    .content([Timeline::new().sources([Discussion::for_record::<Lesson>()
                        .authorize_using(|_, _: User| async { Ok(true) })])]),
            )]);
        let app = user::configure([])
            .with_env("BCRYPT_ROUNDS", "4")
            .with_migrations(users())
            .with_migrations(migrations())
            .with_migrations(receipts())
            .with_migrations(discussions())
            .with_providers(move |providers| {
                providers.add(
                    Panel::new("admin")
                        .login::<User>()
                        .can_access_panel(|_: &User| true)
                        .resources([courses])
                        .resources([lessons])
                        .pages([Page::new("center").content([CollaborationCenter::new()])]),
                );
            })
            .create();
        app.scope(async || {
            seed().await?;
            let alice = create!(User {
                name: "Alice",
                email: "alice@example.com",
                password: "password"
            })
            .await?;
            let bob = create!(User {
                name: "Bob",
                email: "bob@example.com",
                password: "password"
            })
            .await?;
            let pages = [
                "/admin/courses/1/lessons/11/edit",
                "/admin/courses/2/lessons/21/edit",
            ];
            for page in pages {
                let url = methods(&app, &alice, page).await;
                let scope =
                    call(&app, &alice, &url, "getTimeline", json!({})).await["result"]["sources"]
                        [0]["props"]["scope"]
                        .clone();
                call(
                    &app,
                    &alice,
                    &url,
                    "discussion:post",
                    json!({"scope":scope, "body":page}),
                )
                .await;
            }
            // Each stored origin rebinds under its own course, though one request reads both.
            let center = app
                .post("/admin/center")
                .acting_as(&bob)
                .json(common::call(
                    "collaborationCenter",
                    "getDiscussions",
                    json!({"tab":"unread", "page":1}),
                    json!({}),
                ))
                .await
                .assert_ok()
                .json()["result"]
                .clone();
            assert_eq!(center["counts"]["unread"], 2, "{center}");
            let mut links: Vec<&str> = center["items"]
                .as_array()
                .unwrap()
                .iter()
                .filter_map(|item| item["url"].as_str())
                .map(|url| url.split('#').next().unwrap_or_default())
                .collect();
            links.sort_unstable();
            assert_eq!(links, pages, "{center}");
            Ok::<_, laravel::Error>(())
        })
        .await
    }

    #[cfg(feature = "agents")]
    mod agents {
        use filament::agents::{Agent, ResourceTools};
        use laravel::ai::{self, Agent as LaravelAgent, Reply, Tool, ToolOutput, Tools};
        use laravel::config::ai::Ai;

        use super::*;

        db::migrations!(fn conversations = "tests/fixtures/agents");

        #[derive(Clone)]
        struct Tutor;

        #[ai::agent(max_steps = 5)]
        impl LaravelAgent for Tutor {
            fn instructions(&self) -> String {
                "Answer questions about the lesson.".to_owned()
            }
        }

        /// Records each step, so a test can read what its resource tools returned.
        #[derive(Clone, Default)]
        struct Librarian {
            steps: Arc<Mutex<Vec<ai::PendingStep>>>,
        }

        #[ai::agent(max_steps = 5)]
        impl LaravelAgent for Librarian {
            fn instructions(&self) -> String {
                "Answer questions about the lessons.".to_owned()
            }

            fn prepare_step(
                &self,
                step: ai::PendingStep,
            ) -> impl Future<Output = laravel::Result<ai::PendingStep>> {
                self.steps.lock().unwrap().push(step.clone());
                std::future::ready(Ok(step))
            }
        }

        struct Visit {
            url: String,
            agent: Value,
        }

        async fn visit(app: &Application, user: &User, path: &str) -> Visit {
            let response = app.get(path).acting_as(user).await;
            let page = response.assert_ok().assert_inertia();
            Visit {
                url: page
                    .prop("page.methodsUrl")
                    .unwrap()
                    .as_str()
                    .unwrap()
                    .to_owned(),
                agent: page.prop("panel.agent").unwrap().clone(),
            }
        }

        async fn send(app: &Application, user: &User, visit: &Visit, arguments: Value) -> Value {
            let mut arguments = arguments;
            arguments["scope"] = visit.agent["scope"].clone();
            app.post(&visit.url)
                .acting_as(user)
                .json(json!({"component":"filament:agent", "method":"send", "arguments":arguments}))
                .await
                .assert_ok()
                .json()
        }

        #[laravel::test]
        async fn a_continued_thread_runs_its_tools_under_the_origin_parent() -> laravel::Result<()>
        {
            let seen = Arc::new(Mutex::new(Vec::new()));
            let recorded = Arc::clone(&seen);
            let courses = Resource::<_, User>::new(Course::query)
                .pages([("edit", EditRecord::route("/{record}/edit"))]);
            let lessons = Resource::<_, User>::new(Lesson::query)
                .parent_resource(courses.as_parent().relationship(Course::lessons))
                .table(|table| table.columns([TextColumn::new(Lesson::title)]))
                .pages([
                    ("index", ListRecords::route("/")),
                    ("edit", EditRecord::route("/{record}/edit")),
                ]);
            let agent = Agent::new(Tutor).tools(move |context: Context| {
                let seen = Arc::clone(&recorded);
                async move {
                    // The tool reads the parent of the page that started the thread.
                    Ok(Tools::new().with(Tool::dynamic(
                        "courseName",
                        "Read the lesson's course.",
                        json!({"type":"object"}),
                        move |_, _| {
                            let course = context.parent_record::<Course>().map_or_else(
                                |_| "missing".to_owned(),
                                |course| course.name.clone(),
                            );
                            seen.lock().unwrap().push(course.clone());
                            ready(Ok(ToolOutput::text(course)))
                        },
                    )))
                }
            });
            let app = user::configure([])
                .with_env("BCRYPT_ROUNDS", "4")
                .with_migrations(users())
                .with_migrations(migrations())
                .with_migrations(receipts())
                .with_migrations(discussions())
                .with_migrations(conversations())
                .with_config(|config, _| {
                    config.set(Ai::default());
                })
                .with_providers(move |providers| {
                    providers.add(
                        Panel::new("admin")
                            .login::<User>()
                            .can_access_panel(|_: &User| true)
                            .agent(agent)
                            .pages([Page::new("home")])
                            .resources([courses])
                            .resources([lessons]),
                    );
                })
                .create();
            app.scope(async || {
                seed().await?;
                let alice = create!(User { name: "Alice", email: "alice@example.com", password: "password" }).await?;
                let fake = ai::fake().prevent_stray_prompts();
                let fake = (0..3).fold(fake, |fake, _| {
                    fake.script::<Tutor>([Reply::call("courseName", json!({})), Reply::text("Done")])
                });
                let origin = visit(&app, &alice, "/admin/courses/2/lessons/21/edit").await;
                let tool = origin.agent["source"]["choices"]
                    .as_array()
                    .unwrap()
                    .iter()
                    .find(|choice| choice["kind"] == "tool")
                    .unwrap()["key"]
                    .clone();
                let mut arguments = json!({"question":"Which course?", "choices":[tool]});
                arguments["source"] = origin.agent["source"]["key"].clone();
                let thread = send(&app, &alice, &origin, arguments).await;
                let id = thread["result"]["id"].clone();
                // Continue the thread under another course, then from a page outside any course.
                for (revision, path) in [(1, "/admin/courses/1/lessons"), (2, "/admin/home")] {
                    let page = visit(&app, &alice, path).await;
                    send(&app, &alice, &page, json!({"id":id, "revision":revision, "question":"Which course?", "choices":[tool]})).await;
                }
                fake.assert_prompted_times::<Tutor>(3);
                assert_eq!(*seen.lock().unwrap(), ["Rust", "Rust", "Rust"]);
                Ok::<_, laravel::Error>(())
            })
            .await
        }

        #[laravel::test]
        async fn a_page_agents_resource_tools_read_under_the_course_they_name_and_not_the_pages()
        -> laravel::Result<()> {
            let librarian = Librarian::default();
            let courses = Resource::<_, User>::new(Course::query)
                .pages([("edit", EditRecord::route("/{record}/edit"))]);
            let lessons = Resource::<_, User>::new(Lesson::query)
                .parent_resource(courses.as_parent().relationship(Course::lessons))
                .table(|table| table.columns([TextColumn::new(Lesson::title)]))
                .attributes([Attribute::new(Lesson::title)])
                .pages([
                    ("index", ListRecords::route("/")),
                    ("edit", EditRecord::route("/{record}/edit")),
                ]);
            let agent = Agent::new(librarian.clone())
                .resource_tools(ResourceTools::new().resource("lessons", ["list"]));
            let app = user::configure([])
                .with_env("BCRYPT_ROUNDS", "4")
                .with_migrations(users())
                .with_migrations(migrations())
                .with_migrations(discussions())
                .with_migrations(conversations())
                .with_config(|config, _| {
                    config.set(Ai::default());
                })
                .with_providers(move |providers| {
                    providers.add(
                        Panel::new("admin")
                            .login::<User>()
                            .can_access_panel(|_: &User| true)
                            .agent(agent)
                            .resources([courses])
                            .resources([lessons]),
                    );
                })
                .create();
            app.scope(async || {
                seed().await?;
                let alice = create!(User {
                    name: "Alice",
                    email: "alice@example.com",
                    password: "password"
                })
                .await?;
                let fake = ai::fake().prevent_stray_prompts().script::<Librarian>([
                    Reply::call("lessons_list", json!({"course":"1"})),
                    Reply::text("Done"),
                ]);
                // The page verifies the second course, which a call under the first must not reuse.
                let page = visit(&app, &alice, "/admin/courses/2/lessons/21/edit").await;
                let tool = page.agent["source"]["choices"]
                    .as_array()
                    .unwrap()
                    .iter()
                    .find(|choice| choice["field"] == "lessons_list")
                    .unwrap()["key"]
                    .clone();
                let mut arguments = json!({"question":"Which lessons?", "choices":[tool]});
                arguments["source"] = page.agent["source"]["key"].clone();
                send(&app, &alice, &page, arguments).await;
                fake.assert_tool_called::<Librarian>("lessons_list");
                let output = librarian
                    .steps
                    .lock()
                    .unwrap()
                    .last()
                    .unwrap()
                    .response_messages
                    .iter()
                    .flat_map(ai::Message::tool_results_iter)
                    .find(|result| result.name == "lessons_list")
                    .unwrap()
                    .output
                    .as_text();
                let document: Value = serde_json::from_str(&output)?;
                let keys: Vec<&Value> = document["data"]
                    .as_array()
                    .unwrap_or_else(|| panic!("{document}"))
                    .iter()
                    .map(|lesson| &lesson["id"])
                    .collect();
                assert_eq!(keys, [&json!("11"), &json!("12")], "{document}");
                Ok::<_, laravel::Error>(())
            })
            .await
        }
    }
}
