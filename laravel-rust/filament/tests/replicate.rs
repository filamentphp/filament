//! Copying a record with `ReplicateAction`, from tables and record pages.
#![cfg(feature = "database")]

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, AtomicUsize, Ordering};

use filament::actions::{Action, ActionFailed, ReplicateAction};
use filament::forms::{Repeater, Select, TextInput};
use filament::persistence::ModelPersistence;
use filament::resources::pages::{EditRecord, ListRecords, ManageRelatedRecords, ViewRecord};
use filament::resources::{Attribute, DataSource, Record, Resource};
use filament::schemas::{Method, Section};
use filament::tables::TextColumn;
use filament::{Context, Page, Panel};
use laravel::Application;
use laravel::auth;
use laravel::db::{self, values};
use laravel::foundation::ApplicationBuilder;
use laravel::hash::PasswordHash;
use laravel::model::{
    BelongsTo, BelongsToMany, HasMany, MorphMany, MorphOne, MorphTo, MorphType, Users, model, morph,
};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::{Map, Value};

db::migrations!(fn migrations = "tests/fixtures/replicate");

#[model]
#[derive(Default, auth::Authenticatable)]
struct Editor {
    id: u64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

#[model]
struct Project {
    id: u64,
    name: String,
    slug: Option<String>,
    status: Option<String>,
    completed_at: Option<String>,
    client_id: Option<u64>,
    #[has_many]
    tasks: HasMany<Task>,
    #[has_many]
    comments: HasMany<Comment>,
    #[belongs_to_many]
    tags: BelongsToMany<Tag>,
    #[belongs_to]
    client: BelongsTo<Option<Client>>,
    #[morph_one(Address::addressable)]
    address: MorphOne<Option<Address>>,
    #[morph_many(Contact::contactable)]
    contacts: MorphMany<Contact>,
}

#[morph]
#[expect(
    clippy::large_enum_variant,
    reason = "morph variants hold models directly, including the project with its relationships"
)]
enum Addressable {
    Project(Project),
    Client(Client),
}

#[morph]
#[expect(
    clippy::large_enum_variant,
    reason = "morph variants hold models directly, including the project with its relationships"
)]
enum Contactable {
    Project(Project),
    Client(Client),
}

#[model]
struct Address {
    id: u64,
    addressable_type: MorphType<Addressable>,
    addressable_id: u64,
    street: String,
    #[morph_to]
    addressable: MorphTo<Addressable>,
}

#[model]
struct Contact {
    id: u64,
    contactable_type: MorphType<Contactable>,
    contactable_id: u64,
    name: String,
    #[morph_to]
    contactable: MorphTo<Contactable>,
}

#[model]
struct Task {
    id: u64,
    project_id: Option<u64>,
    name: Option<String>,
}

#[model]
struct Comment {
    id: u64,
    project_id: Option<u64>,
    body: Option<String>,
}

#[model]
struct Tag {
    id: u64,
    name: String,
    allowed: bool,
}

#[model]
struct Client {
    id: u64,
    name: String,
}

const LIST: &str = "/studio/projects";

fn editor() -> Editor {
    Editor {
        id: 7,
        ..Editor::default()
    }
}

fn projects() -> Resource<Project, Editor> {
    Resource::new(Project::query).record_title_attribute(Project::name)
}

fn app(resource: Resource<Project, Editor>) -> Application {
    app_builder(resource).create()
}

fn app_builder(resource: Resource<Project, Editor>) -> ApplicationBuilder {
    common::configure([Panel::new("studio").resources([resource])])
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_migrations(migrations())
}

/// An app whose project list has `replicate` on each row.
fn table_app(
    resource: Resource<Project, Editor>,
    replicate: ReplicateAction<Project>,
) -> Application {
    table_app_builder(resource, replicate).create()
}

fn table_app_builder(
    resource: Resource<Project, Editor>,
    replicate: ReplicateAction<Project>,
) -> ApplicationBuilder {
    app_builder(
        resource
            .table(move |table| {
                table
                    .columns([TextColumn::new(Project::name)])
                    .record_actions([replicate.clone()])
            })
            .pages([("index", ListRecords::route("/"))]),
    )
}

async fn seed() -> laravel::Result<()> {
    let project_id = db::table("projects")
        .insert_get_id(
            values! {name: "Atlas", slug: "atlas", status: "active", completed_at: "2026-12-01"},
            "id",
        )
        .await?;
    db::table("tasks")
        .insert(values! {project_id: project_id, name: "Plan"})
        .await?;
    Ok(())
}

async fn source_project() -> laravel::Result<Project> {
    Project::query()
        .filter(Project::slug.eq(Some("atlas".to_owned())))
        .sole()
        .await
}

async fn copied_project() -> laravel::Result<Project> {
    Project::query()
        .filter(Project::id.ne(source_project().await?.id))
        .sole()
        .await
}

async fn post(app: &Application, path: &str, request: Value) -> TestResponse {
    app.post(path).acting_as(&editor()).json(request).await
}

async fn rows(app: &Application) -> Value {
    post(
        app,
        LIST,
        common::call("projects", "getRecords", json!({}), json!({})),
    )
    .await
    .assert_ok()
    .json()["result"]["records"]
        .take()
}

async fn row_call(method: &str, arguments: Value) -> Value {
    let key = source_project().await.unwrap().id.to_string();
    let mut request = common::call(
        &common::record_action_component("projects", &key, "replicate"),
        method,
        arguments,
        json!({}),
    );
    request["table"] = json!({"component": "projects", "key": key});
    request
}

async fn open() -> Value {
    row_call("prepareSurface", json!({"surface": "modal"})).await
}

async fn submit(state: Value) -> Value {
    let request = common::call("form", "submit", json!({}), state);
    row_call(
        "applySurface",
        json!({"surface": "modal", "key": "modal", "request": request}),
    )
    .await
}

#[laravel::test]
async fn copies_a_record_without_a_form_leaving_out_excluded_attributes_and_related_records() {
    let replicate = ReplicateAction::<Project>::new()
        .requires_confirmation(true)
        .exclude_attributes([Project::completed_at])
        .before_replica_saved(|context: Context, replica| async move {
            let source = context.subject::<Project>()?.unwrap();
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            assert!(context.parent_subject::<Project>()?.is_none());
            let slug = format!("{}-copy", source.slug.as_deref().unwrap_or_default());
            Ok(replica.set(Project::slug, Some(slug)))
        });
    let app = table_app(projects(), replicate);
    app.scope(async || {
        seed().await?;
        let modal = &rows(&app).await[0]["recordActions"][0]["surfaces"]["modal"]["props"];
        assert_eq!(
            modal["description"], "Are you sure you would like to do this?",
            "{modal}"
        );
        post(&app, LIST, open().await).await.assert_ok();
        post(&app, LIST, submit(json!({})).await).await.assert_ok();
        let copy = copied_project().await?;
        assert_eq!(copy.name, "Atlas");
        assert_eq!(copy.slug.as_deref(), Some("atlas-copy"));
        assert_eq!(copy.status.as_deref(), Some("active"));
        assert_eq!(copy.completed_at, None);
        assert_eq!(source_project().await?.slug.as_deref(), Some("atlas"));
        assert_eq!(Task::query().count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn mutate_record_data_using_changes_the_copy_when_there_is_no_form() {
    let replicate =
        ReplicateAction::<Project>::new().mutate_record_data_using(|_, mut data| async move {
            let slug = format!("{}-2", data["name"].as_str().unwrap_or_default());
            data.insert("slug".to_owned(), slug.into());
            data.insert("status".to_owned(), "draft".into());
            Ok(data)
        });
    let app = table_app(projects(), replicate);
    app.scope(async || {
        seed().await?;
        post(&app, LIST, open().await).await.assert_ok();
        post(&app, LIST, submit(json!({})).await)
            .await
            .assert_ok()
            .assert_json_path("notifications.0.title", "Replicated");
        let copy = copied_project().await?;
        assert_eq!(copy.slug.as_deref(), Some("Atlas-2"));
        assert_eq!(copy.status.as_deref(), Some("draft"));
        assert_eq!(copy.completed_at.as_deref(), Some("2026-12-01"));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn no_form_mutation_replaces_only_explicitly_supplied_excluded_attributes() {
    for empty_schema in [false, true] {
        let replicate = ReplicateAction::<Project>::new()
            .exclude_attributes([Project::slug, Project::status])
            .mutate_record_data_using(|_, mut data| async move {
                assert_eq!(data["name"], "Atlas");
                assert!(!data.contains_key("slug"));
                assert!(!data.contains_key("status"));
                data.insert("id".to_owned(), source_project().await?.id.into());
                data.insert("name".to_owned(), "Atlas II".into());
                data.insert("slug".to_owned(), "atlas-copy".into());
                Ok(data)
            });
        let replicate = if empty_schema {
            replicate.schema([] as [TextInput; 0])
        } else {
            replicate
        };
        let app = table_app(projects(), replicate);
        app.scope(async || {
            seed().await?;
            post(&app, LIST, open().await).await.assert_ok();
            post(&app, LIST, submit(json!({})).await)
                .await
                .assert_ok()
                .assert_json_path("notifications.0.title", "Replicated");
            let copy = copied_project().await?;
            assert_eq!(copy.name, "Atlas II");
            assert_eq!(copy.slug.as_deref(), Some("atlas-copy"));
            assert_eq!(copy.status, None);
            assert_eq!(copy.completed_at.as_deref(), Some("2026-12-01"));
            assert_eq!(Project::query().count().await?, 2);
            let source = source_project().await?;
            assert_eq!(source.name, "Atlas");
            assert_eq!(source.slug.as_deref(), Some("atlas"));
            assert_eq!(source.status.as_deref(), Some("active"));
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn excludes_root_attributes_at_aliased_and_nested_paths_without_removing_child_values() {
    let replicate = ReplicateAction::<Project>::new()
        .exclude_attributes([Project::slug, Project::status])
        .schema((
            TextInput::new("permalink").attribute(Project::slug),
            Section::new("Details")
                .state_path("details")
                .schema(|_: Context| async { Ok([TextInput::new(Project::status)]) }),
            Repeater::new("tasks")
                .relationship(Project::tasks)
                .schema([TextInput::new("status").attribute(Task::name)]),
        ))
        .mutate_record_data_using(|_, data| async move {
            assert!(!data.contains_key("permalink"), "{data:?}");
            assert!(data["details"].get("status").is_none(), "{data:?}");
            assert_eq!(data["tasks"][0]["status"], "Plan");
            Ok(data)
        });
    let app = table_app(projects(), replicate);
    app.scope(async || {
        seed().await?;
        let original_task = Task::query().sole().await?;
        let opened = post(&app, LIST, open().await).await.assert_ok().json();
        let mut state = opened["result"]["schema"][0]["props"]["state"].clone();
        assert!(
            state["permalink"].as_str().unwrap_or_default().is_empty(),
            "{state}"
        );
        assert!(
            state["details.status"]
                .as_str()
                .unwrap_or_default()
                .is_empty(),
            "{state}"
        );
        let item = state["tasks"][0].as_str().unwrap();
        assert_eq!(state[format!("tasks.{item}.status")], "Plan", "{state}");
        state["permalink"] = "atlas-copy".into();
        state["details.status"] = "draft".into();
        post(&app, LIST, submit(state).await)
            .await
            .assert_ok()
            .assert_json_path("notifications.0.title", "Replicated");
        let copy = copied_project().await?;
        assert_eq!(copy.slug.as_deref(), Some("atlas-copy"));
        assert_eq!(copy.status.as_deref(), Some("draft"));
        let source = source_project().await?;
        assert_eq!(source.status.as_deref(), Some("active"));
        let unchanged_task = Task::find_or_fail(original_task.id).await?;
        assert_eq!(unchanged_task.project_id, Some(source.id));
        assert_eq!(unchanged_task.name, original_task.name);
        let copied_task = Task::query()
            .filter(Task::project_id.eq(Some(copy.id)))
            .sole()
            .await?;
        assert_ne!(copied_task.id, original_task.id);
        assert_eq!(copied_task.name.as_deref(), Some("Plan"));
        assert_eq!(original_task.name.as_deref(), Some("Plan"));
        assert_eq!(Task::query().count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one form submission checks source and copy context throughout the lifecycle"
)]
async fn fills_the_form_from_the_record_and_copies_the_owned_records_it_lists() {
    let replicate = ReplicateAction::<Project>::new()
        .schema((
            TextInput::new(Project::name).required(true),
            TextInput::new(Project::slug).required(true),
            Repeater::new("tasks")
                .relationship(Project::tasks)
                .schema([TextInput::new(Task::name)]),
        ))
        .exclude_attributes(["slug"])
        .before_form_filled(|context| async move {
            let source = source_project().await?;
            assert_eq!(context.subject::<Project>()?.unwrap().id, source.id);
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            assert!(context.parent_subject::<Project>()?.is_none());
            assert!(context.replica_source::<Task>().is_err());
            Ok(())
        })
        .after_form_filled(|context| async move {
            let source = source_project().await?;
            assert_eq!(context.subject::<Project>()?.unwrap().id, source.id);
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            Ok(())
        })
        .before_form_validated(|context| async move {
            let source = source_project().await?;
            assert_eq!(context.subject::<Project>()?.unwrap().id, source.id);
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            Ok(())
        })
        .after_form_validated(|context| async move {
            let source = source_project().await?;
            assert_eq!(context.subject::<Project>()?.unwrap().id, source.id);
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            Ok(())
        })
        .mutate_record_data_using(|context, mut data| async move {
            let source = context.subject::<Project>()?.unwrap();
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            data.insert("name".to_owned(), format!("{} (copy)", source.name).into());
            Ok(data)
        })
        .mutate_data_using(|context, data| async move {
            let source = source_project().await?;
            assert_eq!(context.subject::<Project>()?.unwrap().id, source.id);
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            assert!(context.parent_subject::<Project>()?.is_none());
            Ok(data)
        })
        .before(|context| async move {
            let source = source_project().await?;
            assert_eq!(context.subject::<Project>()?.unwrap().id, source.id);
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            assert!(context.parent_subject::<Project>()?.is_none());
            Ok(())
        })
        .before_replica_saved(|context, replica| async move {
            let source = source_project().await?;
            assert_eq!(context.subject::<Project>()?.unwrap().id, source.id);
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            assert!(context.parent_subject::<Project>()?.is_none());
            Ok(replica)
        })
        .after(|context, mut replica| async move {
            let source = context.replica_source::<Project>()?.unwrap();
            let copy = context.subject::<Project>()?.unwrap();
            assert_eq!(source.id, source_project().await?.id);
            assert_eq!(copy.id, replica.id);
            assert_eq!(copy.id, copied_project().await?.id);
            assert_ne!(source.id, copy.id);
            assert!(context.parent_subject::<Project>()?.is_none());
            assert_eq!(
                Task::query()
                    .filter(Task::project_id.eq(Some(copy.id)))
                    .count()
                    .await?,
                1
            );
            replica
                .update()
                .status(Some(format!("Copied {}", source.name)))
                .await?;
            Ok(())
        })
        .success_notification_title(|context: Context| async move {
            let source = context.replica_source::<Project>()?.unwrap();
            let copy = context.subject::<Project>()?.unwrap();
            Ok(format!("Copied {} to {}", source.id, copy.id))
        })
        .success_redirect_url(|context: Context| async move {
            let replica = context.subject::<Project>()?.unwrap();
            assert_eq!(
                context.replica_source::<Project>()?.unwrap().id,
                source_project().await?.id
            );
            assert!(context.parent_subject::<Project>()?.is_none());
            Ok(format!("{LIST}/{}", replica.id))
        });
    let app = table_app(projects(), replicate);
    app.scope(async || {
        seed().await?;
        let original_task = Task::query().sole().await?;
        let opened = post(&app, LIST, open().await).await.assert_ok().json();
        let state = opened["result"]["schema"][0]["props"]["state"].clone();
        assert_eq!(state["name"], "Atlas (copy)", "{state}");
        assert!(
            state["slug"].as_str().unwrap_or_default().is_empty(),
            "{state}"
        );
        let item = state["tasks"][0].as_str().unwrap().to_owned();
        assert_eq!(state[format!("tasks.{item}.name")], "Plan", "{state}");
        assert!(state[format!("tasks.{item}._record")].is_null(), "{state}");

        let mut draft = state.clone();
        draft["slug"] = "".into();
        post(&app, LIST, submit(draft).await)
            .await
            .assert_ok()
            .assert_json_path("result.errors.slug", "The slug field is required.");
        assert_eq!(Project::query().count().await?, 1);

        let mut draft = state;
        draft["slug"] = "atlas-copy".into();
        let response = post(&app, LIST, submit(draft).await).await;
        response.assert_ok();
        let copy = copied_project().await?;
        let source = source_project().await?;
        response
            .assert_json_path(
                "notifications.0.title",
                format!("Copied {} to {}", source.id, copy.id),
            )
            .assert_json_path(
                "result.actionSuccess.redirectUrl",
                format!("{LIST}/{}", copy.id),
            );
        assert_eq!(copy.name, "Atlas (copy)");
        assert_eq!(copy.slug.as_deref(), Some("atlas-copy"));
        assert_eq!(copy.status.as_deref(), Some("Copied Atlas"));
        assert_eq!(source.name, "Atlas");
        assert_eq!(source.status.as_deref(), Some("active"));
        let unchanged_task = Task::find_or_fail(original_task.id).await?;
        assert_eq!(unchanged_task.project_id, Some(source.id));
        assert_eq!(unchanged_task.name, original_task.name);
        let copied_task = Task::query()
            .filter(Task::project_id.eq(Some(copy.id)))
            .sole()
            .await?;
        assert_ne!(copied_task.id, original_task.id);
        assert_eq!(copied_task.name.as_deref(), Some("Plan"));
        assert_eq!(Task::query().count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn links_the_copy_only_to_the_related_records_the_user_may_still_choose() {
    let replicate = ReplicateAction::<Project>::new()
        .exclude_attributes([Project::slug])
        .schema([Select::new("tags")
            .relationship(Project::tags, Tag::name)
            .authorize_option_using(|_, tag: Tag| async move { Ok(tag.allowed) })]);
    let app = table_app(projects(), replicate);
    app.scope(async || {
        seed().await?;
        let source = source_project().await?;
        db::table("tags")
            .insert([
                values! {id: 1, name: "Design", allowed: true},
                values! {id: 2, name: "Legacy", allowed: false},
            ])
            .await?;
        db::table("project_tag")
            .insert([
                values! {project_id: source.id, tag_id: 1},
                values! {project_id: source.id, tag_id: 2},
            ])
            .await?;
        let opened = post(&app, LIST, open().await).await.assert_ok().json();
        let state = opened["result"]["schema"][0]["props"]["state"].clone();
        assert_eq!(state["tags"], json!(["1"]), "{state}");
        let forged = post(&app, LIST, submit(json!({"tags": ["1", "2"]})).await)
            .await
            .assert_ok()
            .json();
        assert!(forged["result"]["errors"]["tags"].is_string(), "{forged}");
        post(&app, LIST, submit(state).await)
            .await
            .assert_ok()
            .assert_json_missing_path("result.errors");
        let links = |project: u64| async move {
            db::table("project_tag")
                .filter(db::col("project_id").eq(project))
                .count()
                .await
        };
        assert_eq!(links(copied_project().await?.id).await?, 1);
        assert_eq!(links(source.id).await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
#[should_panic(
    expected = "A replicate form cannot edit the linked [client] record. The copy keeps the same link."
)]
async fn a_replicate_form_cannot_edit_a_linked_record() {
    let replicate = ReplicateAction::<Project>::new().schema([Section::new("Client")
        .relationship(Project::client)
        .relationship_persistence(
            ModelPersistence::<Client>::new().authorize_using(|_, _| async { Ok(()) }),
        )
        .schema([TextInput::new(Client::name)])]);
    // The schema is known where the action is placed, so the panel fails to boot.
    table_app(projects(), replicate)
        .get(LIST)
        .acting_as(&editor())
        .await;
}

#[laravel::test]
async fn rejects_dynamic_linked_layouts_when_opening_and_before_saving() {
    for (linked_on_open, linked_after_mutation, debug) in [
        (true, false, true),
        (false, true, true),
        (false, false, true),
        (false, false, false),
    ] {
        let replicate = ReplicateAction::<Project>::new()
            .exclude_attributes([Project::slug])
            .schema((
                TextInput::new("edit_client").submitted(false),
                Section::new("Dynamic").schema(move |context: Context| async move {
                    Ok(if linked_on_open || context.get("edit_client") == "yes" {
                        vec![
                            Section::new("Client")
                                .relationship(Project::client)
                                .relationship_persistence(
                                    ModelPersistence::<Client>::new()
                                        .authorize_using(|_, _| async { Ok(()) }),
                                )
                                .schema([TextInput::new(Client::name)]),
                        ]
                    } else {
                        Vec::new()
                    })
                }),
            ))
            .mutate_record_data_using(move |_, mut data| async move {
                if linked_after_mutation {
                    data.insert("edit_client".to_owned(), "yes".into());
                }
                Ok(data)
            });
        let app = table_app_builder(projects(), replicate)
            .with_env("APP_DEBUG", if debug { "true" } else { "false" })
            .create();
        app.scope(async || {
            seed().await?;
            db::table("clients").insert(values! {id: 1, name: "Acme"}).await?;
            source_project().await?.update().client_id(Some(1)).await?;
            let request = if linked_on_open || linked_after_mutation {
                open().await
            } else {
                post(&app, LIST, open().await).await.assert_ok();
                submit(json!({"edit_client": "yes", "client.name": "Changed"})).await
            };
            let response = post(&app, LIST, request).await;
            if debug || linked_on_open || linked_after_mutation {
                response.assert_status(500).assert_json_path("message", "A replicate form cannot edit the linked [client] record. The copy keeps the same link.");
            } else {
                response
                    .assert_ok()
                    .assert_json_path("result.outcome", "failure")
                    .assert_json_missing_path("notifications");
            }
            assert_eq!(Project::query().count().await?, 1);
            assert_eq!(Client::find_or_fail(1).await?.name, "Acme");
            assert_eq!(source_project().await?.client_id, Some(1));
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn rejects_dynamic_morph_links_in_their_collection_item_context() {
    for (linked_on_open, debug) in [(true, true), (false, true), (false, false)] {
        let replicate = ReplicateAction::<Project>::new()
            .exclude_attributes([Project::slug])
            .schema([Repeater::new("contacts")
                .relationship(Project::contacts)
                .schema((
                    TextInput::new(Contact::name),
                    Section::new("Dynamic").schema(move |context: Context| async move {
                        // This callback belongs to the contact item, not the project root.
                        context.subject::<Contact>()?;
                        context.parent_subject::<Project>()?;
                        Ok(if context.get("name") == "Edit owner" {
                            vec![
                                Section::new("Owner")
                                    .relationship(Contact::contactable)
                                    .relationship_related_model(|_: Context| async {
                                        Ok(MorphType::<Contactable>::of::<Project>())
                                    })
                                    .relationship_persistence((
                                        ModelPersistence::<Project>::new()
                                            .authorize_using(|_, _| async { Ok(()) }),
                                        ModelPersistence::<Client>::new()
                                            .authorize_using(|_, _| async { Ok(()) }),
                                    ))
                                    .schema([TextInput::new((Project::name, Client::name))
                                        .key("owner_name")]),
                            ]
                        } else {
                            Vec::new()
                        })
                    }),
                ))]);
        let app = table_app_builder(projects(), replicate)
            .with_env("APP_DEBUG", if debug { "true" } else { "false" })
            .create();
        app.scope(async || {
            seed().await?;
            let name = if linked_on_open { "Edit owner" } else { "Ada" };
            db::table("contacts")
                .insert(values! {id: 1, contactable_type: "project", contactable_id: source_project().await?.id, name: name})
                .await?;
            let request = if linked_on_open {
                open().await
            } else {
                let opened = post(&app, LIST, open().await).await.assert_ok().json();
                let mut state = opened["result"]["schema"][0]["props"]["state"].clone();
                let item = state["contacts"][0].as_str().unwrap().to_owned();
                state[format!("contacts.{item}.name")] = "Edit owner".into();
                state[format!("contacts.{item}.contactable.name")] = "Changed".into();
                submit(state).await
            };
            let response = post(&app, LIST, request).await;
            if debug || linked_on_open {
                response.assert_status(500).assert_json_path("message", "A replicate form cannot edit the linked [contactable] record. The copy keeps the same link.");
            } else {
                response
                    .assert_ok()
                    .assert_json_path("result.outcome", "failure")
                    .assert_json_missing_path("notifications");
            }
            assert_eq!(Project::query().count().await?, 1);
            assert_eq!(source_project().await?.name, "Atlas");
            assert_eq!(Contact::query().count().await?, 1);
            assert_eq!(Contact::find_or_fail(1).await?.name, name);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the same related-page request checks both owned and many-to-many copies"
)]
async fn keeps_the_copy_in_the_relationship_of_a_related_records_page() {
    static SOURCE_TASK_ID: AtomicU64 = AtomicU64::new(0);
    let tasks = Resource::<_, Editor>::new(Task::query)
        .table(|table| table.columns([TextColumn::new(Task::name)]));
    let tags = Resource::<_, Editor>::new(Tag::query)
        .table(|table| table.columns([TextColumn::new(Tag::name)]));
    let projects = projects().pages([
        (
            "tasks",
            ManageRelatedRecords::route("/{record}/tasks")
                .relationship(Project::tasks)
                .related_resource(&tasks)
                .table(|table| {
                    table.record_actions([ReplicateAction::<Task>::new()
                        .schema([TextInput::new(Task::name)])
                        .before_form_filled(|context| async move {
                            let source = Task::query().sole().await?;
                            assert_eq!(context.subject::<Task>()?.unwrap().id, source.id);
                            assert_eq!(context.replica_source::<Task>()?.unwrap().id, source.id);
                            assert_eq!(
                                context.parent_subject::<Project>()?.unwrap().id,
                                source_project().await?.id
                            );
                            Ok(())
                        })
                        .before_replica_saved(|context, replica| async move {
                            let source = Task::query().sole().await?;
                            assert_eq!(context.subject::<Task>()?.unwrap().id, source.id);
                            assert_eq!(context.replica_source::<Task>()?.unwrap().id, source.id);
                            assert_eq!(
                                context.parent_subject::<Project>()?.unwrap().id,
                                source_project().await?.id
                            );
                            Ok(replica)
                        })
                        .after(|context, replica| async move {
                            let source_id = SOURCE_TASK_ID.load(Ordering::SeqCst);
                            assert_eq!(context.subject::<Task>()?.unwrap().id, replica.id);
                            assert_eq!(context.replica_source::<Task>()?.unwrap().id, source_id);
                            assert_eq!(
                                context.parent_subject::<Project>()?.unwrap().id,
                                source_project().await?.id
                            );
                            assert_ne!(replica.id, source_id);
                            Ok(())
                        })])
                })
                .into(),
        ),
        (
            "tags",
            ManageRelatedRecords::route("/{record}/tags")
                .relationship(Project::tags)
                .related_resource(&tags)
                .table(|table| table.record_actions([ReplicateAction::<Tag>::new()]))
                .into(),
        ),
    ]);
    let app = common::configure([Panel::new("studio")
        .resources([projects])
        .resources([tasks])
        .resources([tags])])
    .with_auth(|auth, _| {
        auth.session::<Users<Editor>>();
    })
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        seed().await?;
        let source = source_project().await?;
        let original_task = Task::query().sole().await?;
        SOURCE_TASK_ID.store(original_task.id, Ordering::SeqCst);
        let original_tag_id = u64::try_from(
            db::table("tags")
                .insert_get_id(values! {name: "Urgent", allowed: true}, "id")
                .await?,
        )
        .unwrap();
        db::table("project_tag")
            .insert(values! {project_id: source.id, tag_id: original_tag_id})
            .await?;
        for relationship in ["tasks", "tags"] {
            let path = format!("/studio/projects/{}/{relationship}", source.id);
            let rows = post(
                &app,
                &path,
                common::call(relationship, "getRecords", json!({}), json!({})),
            )
            .await
            .assert_ok()
            .json();
            let key = rows["result"]["records"][0]["key"]
                .as_str()
                .unwrap()
                .to_owned();
            let request = common::call("form", "submit", json!({}), json!({}));
            let mut submit = common::call(
                &common::record_action_component(relationship, &key, "replicate"),
                "applySurface",
                json!({"surface": "modal", "key": "modal", "request": request}),
                json!({}),
            );
            submit["table"] = json!({"component": relationship, "key": key});
            post(&app, &path, submit)
                .await
                .assert_ok()
                .assert_json_path("notifications.0.title", "Replicated");
        }
        let owners = Task::query()
            .order_by(Task::id.asc())
            .get()
            .await?
            .into_iter()
            .map(|task| task.project_id)
            .collect::<Vec<_>>();
        assert_eq!(owners, [Some(source.id), Some(source.id)]);
        assert_eq!(
            Task::find_or_fail(original_task.id).await?.name,
            original_task.name
        );
        let copied_tag = Tag::query()
            .filter(Tag::id.ne(original_tag_id))
            .sole()
            .await?;
        assert_ne!(copied_tag.id, original_tag_id);
        let linked = db::table("project_tag")
            .filter(db::col("project_id").eq(source.id))
            .order_by(db::col("tag_id").asc())
            .pluck::<u64>("tag_id")
            .await?;
        let mut expected = [original_tag_id, copied_tag.id];
        expected.sort_unstable();
        assert_eq!(linked, expected);
        assert_eq!(copied_tag.name, "Urgent");
        assert_eq!(Tag::find_or_fail(original_tag_id).await?.name, "Urgent");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one submission checks both morph types, new identities and unchanged source records"
)]
async fn copies_owned_morph_records_as_new_records_of_the_copy() {
    let replicate = ReplicateAction::<Project>::new()
        .exclude_attributes([Project::slug])
        .schema((
            TextInput::new(Project::name).required(true),
            Section::new("Address")
                .relationship(Project::address)
                .schema([TextInput::new(Address::street)]),
            Repeater::new("contacts")
                .relationship(Project::contacts)
                .schema([TextInput::new(Contact::name)]),
        ));
    let app = table_app(projects(), replicate);
    app.scope(async || {
        seed().await?;
        let source = source_project().await?;
        // The client shares the project's ID, so a copy that ignores the type fails.
        db::table("clients")
            .insert(values! {id: source.id, name: "Acme"})
            .await?;
        let mut original_addresses = Vec::new();
        for (kind, street) in [("project", "Main Street"), ("client", "Side Street")] {
            let id = db::table("addresses")
                .insert_get_id(
                    values! {addressable_type: kind, addressable_id: source.id, street: street},
                    "id",
                )
                .await?;
            original_addresses.push((
                u64::try_from(id).unwrap(),
                kind == "project",
                source.id,
                street.to_owned(),
            ));
        }
        let mut original_contacts = Vec::new();
        for (kind, name) in [
            ("project", "Ada"),
            ("project", "Grace"),
            ("client", "Linus"),
        ] {
            let id = db::table("contacts")
                .insert_get_id(
                    values! {contactable_type: kind, contactable_id: source.id, name: name},
                    "id",
                )
                .await?;
            original_contacts.push((
                u64::try_from(id).unwrap(),
                kind == "project",
                source.id,
                name.to_owned(),
            ));
        }
        let opened = post(&app, LIST, open().await).await.assert_ok().json();
        let state = opened["result"]["schema"][0]["props"]["state"].clone();
        assert_eq!(state["address.street"], "Main Street", "{state}");
        post(&app, LIST, submit(state).await)
            .await
            .assert_ok()
            .assert_json_missing_path("result.errors")
            .assert_json_path("notifications.0.title", "Replicated");
        let copy = copied_project().await?;
        let addresses = Address::query()
            .order_by(Address::id.asc())
            .get()
            .await?
            .into_iter()
            .map(|address| {
                (
                    address.id,
                    address.addressable_type.is::<Project>(),
                    address.addressable_id,
                    address.street,
                )
            })
            .collect::<Vec<_>>();
        let (copied_addresses, unchanged_addresses): (Vec<_>, Vec<_>) = addresses
            .into_iter()
            .partition(|address| address.2 == copy.id);
        assert_eq!(unchanged_addresses, original_addresses);
        assert_eq!(copied_addresses.len(), 1);
        assert!(
            !original_addresses
                .iter()
                .any(|address| address.0 == copied_addresses[0].0)
        );
        assert_eq!(
            (
                copied_addresses[0].1,
                copied_addresses[0].2,
                copied_addresses[0].3.as_str()
            ),
            (true, copy.id, "Main Street")
        );
        let contacts = Contact::query()
            .order_by(Contact::id.asc())
            .get()
            .await?
            .into_iter()
            .map(|contact| {
                (
                    contact.id,
                    contact.contactable_type.is::<Project>(),
                    contact.contactable_id,
                    contact.name,
                )
            })
            .collect::<Vec<_>>();
        let (copied_contacts, unchanged_contacts): (Vec<_>, Vec<_>) = contacts
            .into_iter()
            .partition(|contact| contact.2 == copy.id);
        assert_eq!(unchanged_contacts, original_contacts);
        let mut names = Vec::new();
        for (id, is_project, owner, name) in copied_contacts {
            assert!(!original_contacts.iter().any(|contact| contact.0 == id));
            assert!(is_project);
            assert_eq!(owner, copy.id);
            names.push(name);
        }
        names.sort();
        assert_eq!(names, ["Ada", "Grace"]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

static DENIED: AtomicUsize = AtomicUsize::new(0);

#[laravel::test]
async fn checks_view_create_and_replicate_access_to_the_record_on_the_server() {
    // 1 denies viewing, 2 creating and 3 replicating.
    let resource = projects()
        .authorize_record_using(|_: &Editor, _: &Project| DENIED.load(Ordering::SeqCst) != 1)
        .authorize_create_using(|_: &Editor| DENIED.load(Ordering::SeqCst) != 2)
        .authorize_replicate_using(|_: &Editor, _: &Project| DENIED.load(Ordering::SeqCst) != 3);
    let app = table_app(
        resource,
        ReplicateAction::<Project>::new().exclude_attributes([Project::slug]),
    );
    app.scope(async || {
        seed().await?;
        for denied in [1, 2, 3, 0] {
            DENIED.store(denied, Ordering::SeqCst);
            let rows = rows(&app).await;
            // A hidden action is left out of the row or marked hidden.
            let available = rows[0]["recordActions"]
                .as_array()
                .into_iter()
                .flatten()
                .any(|action| {
                    action["key"]
                        .as_str()
                        .is_some_and(|key| key.ends_with("replicate"))
                        && action["hidden"] != true
                });
            assert_eq!(available, denied == 0, "{rows}");
            let status = if denied == 0 { 200 } else { 404 };
            post(&app, LIST, open().await).await.assert_status(status);
            post(&app, LIST, submit(json!({})).await)
                .await
                .assert_status(status);
        }
        assert_eq!(Project::query().count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn authorize_replicate_using_restricts_copies() {
    let projects = projects().authorize_replicate_using(|_: &Editor, project: &Project| {
        project.status.as_deref() == Some("active")
    });
    let app = app(self::projects());
    app.scope(async || {
        seed().await?;
        let mut project = source_project().await?;
        assert!(projects.can_replicate(&editor(), &project).await?);
        project.status = Some("archived".to_owned());
        assert!(!projects.can_replicate(&editor(), &project).await?);
        assert!(
            projects
                .authorize_replicate(&editor(), &project)
                .await
                .is_err()
        );
        assert!(
            !projects
                .replicate_authorization_response(&editor(), &project)
                .await?
                .allowed()
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn stops_the_copy_when_a_hook_halts_it() {
    let replicate = ReplicateAction::<Project>::new()
        .exclude_attributes([Project::slug])
        .before(|context| async move {
            assert_eq!(
                context.subject::<Project>()?.unwrap().id,
                source_project().await?.id
            );
            Err(context.halt_with_message("Upgrade to copy projects."))
        });
    let app = table_app(projects(), replicate);
    app.scope(async || {
        seed().await?;
        post(&app, LIST, submit(json!({})).await)
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "halt")
            .assert_json_path("result.message", "Upgrade to copy projects.")
            .assert_json_missing_path("notifications");
        assert_eq!(Project::query().count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn using_replaces_the_insert_with_the_prepared_copy() {
    let replicate = ReplicateAction::<Project>::new()
        .schema([TextInput::new(Project::name).required(true)])
        .exclude_attributes([Project::slug])
        .before_replica_saved(|_, _| async { panic!("using() replaces the insert") })
        .using(|context, replica| async move {
            let source = source_project().await?;
            assert_eq!(context.subject::<Project>()?.unwrap().id, source.id);
            assert_eq!(context.replica_source::<Project>()?.unwrap().id, source.id);
            assert!(context.parent_subject::<Project>()?.is_none());
            replica.set(Project::status, Some("draft".to_owned())).await
        })
        .after(|context, replica| async move {
            assert_eq!(context.subject::<Project>()?.unwrap().id, replica.id);
            assert_eq!(
                context.replica_source::<Project>()?.unwrap().id,
                source_project().await?.id
            );
            assert!(context.parent_subject::<Project>()?.is_none());
            assert_eq!(replica.id, copied_project().await?.id);
            assert_ne!(replica.id, source_project().await?.id);
            Ok(())
        });
    let app = table_app(projects(), replicate);
    app.scope(async || {
        seed().await?;
        post(&app, LIST, submit(json!({"name": "Orion"})).await)
            .await
            .assert_ok()
            .assert_json_path("notifications.0.title", "Replicated");
        let copy = copied_project().await?;
        assert_eq!(copy.name, "Orion");
        assert_eq!(copy.slug, None);
        assert_eq!(copy.status.as_deref(), Some("draft"));
        assert_eq!(copy.completed_at.as_deref(), Some("2026-12-01"));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn translates_its_built_in_text() {
    let resource = projects()
        .table(|table| {
            table
                .columns([TextColumn::new(Project::name)])
                .record_actions([
                    ReplicateAction::<Project>::new().exclude_attributes([Project::slug])
                ])
        })
        .pages([("index", ListRecords::route("/"))]);
    let app = common::configure([Panel::new("studio")
        .middleware(common::request_locale)
        .resources([resource])])
    .with_auth(|auth, _| {
        auth.session::<Users<Editor>>();
    })
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        seed().await?;
        let rows = app
            .post(LIST)
            .acting_as(&editor())
            .header("X-Locale", "ar")
            .json(common::call("projects", "getRecords", json!({}), json!({})))
            .await
            .assert_ok()
            .json();
        let action = &rows["result"]["records"][0]["recordActions"][0];
        assert_eq!(action["props"]["label"], "نسخة", "{action}");
        let modal = &action["surfaces"]["modal"]["props"];
        assert_eq!(modal["heading"], "استنساخ Atlas", "{modal}");
        assert_eq!(modal["submitActionLabel"], "نسخ", "{modal}");
        app.post(LIST)
            .acting_as(&editor())
            .header("X-Locale", "ar")
            .json(submit(json!({})).await)
            .await
            .assert_ok()
            .assert_json_path("notifications.0.title", "تم النسخ");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

/// An app with `replicate` in the header of each record page.
fn record_app(
    resource: Resource<Project, Editor>,
    replicate: ReplicateAction<Project>,
) -> Application {
    let resource = resource.form([TextInput::new(Project::name)]).pages([
        (
            "view",
            ViewRecord::route("/{record}").header_actions([replicate.clone()]),
        ),
        (
            "edit",
            EditRecord::route("/{record}/edit").header_actions([replicate]),
        ),
    ]);
    app(resource)
}

fn header_call(method: &str, arguments: Value) -> Value {
    common::call("headerActions.replicate", method, arguments, json!({}))
}

fn header_submit(state: Value) -> Value {
    let request = common::call("form", "submit", json!({}), state);
    header_call(
        "applySurface",
        json!({"surface": "modal", "key": "modal", "request": request}),
    )
}

#[laravel::test]
async fn opens_the_copy_from_a_record_page_when_the_user_may_edit_it() {
    for (can_edit, stay) in [(true, false), (false, false), (true, true)] {
        let resource = projects().authorize_edit_using(move |_: &Editor, _: &Project| can_edit);
        let mut replicate = ReplicateAction::<Project>::new().exclude_attributes([Project::slug]);
        if stay {
            replicate = replicate.without_success_redirect_url();
        }
        let app = record_app(resource, replicate);
        app.scope(async || {
            seed().await?;
            let path = format!("{LIST}/{}", source_project().await?.id);
            app.get(&path)
                .acting_as(&editor())
                .await
                .assert_ok()
                .assert_inertia()
                .equals(
                    "page.headerActions.0.surfaces.modal.props.heading",
                    "Replicate Atlas",
                );
            let body = post(&app, &path, header_submit(json!({})))
                .await
                .assert_ok()
                .json();
            let copy = copied_project().await?;
            if can_edit && !stay {
                let redirect = body["result"]["actionSuccess"]["redirectUrl"]
                    .as_str()
                    .unwrap_or_default();
                assert!(
                    redirect.ends_with(&format!("{LIST}/{}/edit", copy.id)),
                    "{body}"
                );
            } else {
                assert!(
                    body["result"]["actionSuccess"].get("redirectUrl").is_none(),
                    "{body}"
                );
            }
            assert_eq!(Project::query().count().await?, 2);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the shared conformance case checks every outcome, the copy and denial on one page"
)]
async fn replicates_a_project_from_its_edit_page() {
    static REPLICATE: AtomicBool = AtomicBool::new(true);
    let fixture: Value =
        serde_json::from_str(include_str!("../../../conformance/replicate-action.json")).unwrap();
    let replicate = ReplicateAction::<Project>::new()
        .schema((
            TextInput::new(Project::name).required(true),
            Repeater::new("tasks")
                .relationship(Project::tasks)
                .schema([TextInput::new(Task::name)]),
        ))
        .exclude_attributes([Project::completed_at])
        .mutate_record_data_using(|_, mut data| async move {
            let name = format!("{} (copy)", data["name"].as_str().unwrap_or_default());
            data.insert("name".to_owned(), name.into());
            Ok(data)
        })
        .before(|context| async move {
            if context.get("name") == "Paused" {
                return Err(context.halt_with_message("Check your plan."));
            }
            Ok(())
        })
        .after(|_, replica| async move {
            if replica.name == "Rollback" {
                return Err(ActionFailed.into());
            }
            Ok(())
        });
    let resource = projects()
        .authorize_replicate_using(|_: &Editor, _: &Project| REPLICATE.load(Ordering::SeqCst))
        .form([TextInput::new(Project::name)])
        .pages([(
            "edit",
            EditRecord::route("/{record}/edit").header_actions([replicate]),
        )]);
    let app = app(resource);
    app.scope(async || {
        let source = &fixture["source"];
        let source_id = u64::try_from(
            db::table("projects")
                .insert_get_id(
                    values! {
                        name: source["name"].as_str().unwrap(),
                        status: source["status"].as_str().unwrap(),
                        completed_at: source["completed_at"].as_str().unwrap()
                    },
                    "id",
                )
                .await?,
        )
        .unwrap();
        let mut original_tasks = Vec::new();
        for name in source["tasks"].as_array().unwrap() {
            let id = db::table("tasks")
                .insert_get_id(
                    values! {project_id: source_id, name: name.as_str().unwrap()},
                    "id",
                )
                .await?;
            original_tasks.push((
                u64::try_from(id).unwrap(),
                Some(name.as_str().unwrap().to_owned()),
            ));
        }
        let mut original_comments = Vec::new();
        for body in source["comments"].as_array().unwrap() {
            let id = db::table("comments")
                .insert_get_id(
                    values! {project_id: source_id, body: body.as_str().unwrap()},
                    "id",
                )
                .await?;
            original_comments.push((
                u64::try_from(id).unwrap(),
                Some(body.as_str().unwrap().to_owned()),
            ));
        }
        let path = format!("{LIST}/{source_id}/edit");
        let page = app
            .get(&path)
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia();
        page.equals("page.headerActions.0.props.label", &fixture["label"]);
        page.equals(
            "page.headerActions.0.surfaces.modal.props.heading",
            &fixture["heading"],
        );
        page.equals(
            "page.headerActions.0.surfaces.modal.props.submitActionLabel",
            &fixture["submit"],
        );
        let open = header_call("prepareSurface", json!({"surface": "modal"}));
        let opened = post(&app, &path, open.clone()).await.assert_ok().json();
        let state = opened["result"]["schema"][0]["props"]["state"].clone();
        assert_eq!(state["name"], fixture["fill"], "{state}");
        let tasks = state["tasks"]
            .as_array()
            .unwrap()
            .iter()
            .map(|item| state[format!("tasks.{}.name", item.as_str().unwrap())].clone())
            .collect::<Vec<_>>();
        assert_eq!(&Value::from(tasks), &source["tasks"]);

        for case in fixture["cases"].as_array().unwrap() {
            let mut draft = state.clone();
            draft["name"] = case["name"].clone();
            let body = post(&app, &path, header_submit(draft))
                .await
                .assert_ok()
                .json();
            let result = &body["result"];
            match case["outcome"].as_str().unwrap() {
                "validation" => assert!(result["errors"]["name"].is_string(), "{body}"),
                "halt" => {
                    assert_eq!(result["outcome"], "halt", "{body}");
                    assert_eq!(result["message"], case["message"]);
                    assert!(body.get("notifications").is_none(), "{body}");
                }
                "failure" => {
                    assert_eq!(result["outcome"], "failure", "{body}");
                    assert_eq!(result["message"], fixture["failure"]);
                    assert!(body.get("notifications").is_none(), "{body}");
                }
                "success" => {
                    assert_eq!(
                        body["notifications"][0]["title"], fixture["notification"],
                        "{body}"
                    );
                    let redirect = result["actionSuccess"]["redirectUrl"]
                        .as_str()
                        .unwrap_or_default();
                    let copy = Project::query()
                        .filter(Project::id.ne(source_id))
                        .sole()
                        .await?;
                    assert_ne!(copy.id, source_id);
                    assert!(
                        redirect.ends_with(&format!("{LIST}/{}/edit", copy.id)),
                        "{body}"
                    );
                }
                outcome => panic!("unexpected outcome {outcome}"),
            }
            assert_eq!(json!(Project::query().count().await?), case["count"]);
        }

        let replica = &fixture["replica"];
        let copy = Project::query()
            .filter(Project::id.ne(source_id))
            .sole()
            .await?;
        assert_ne!(copy.id, source_id);
        assert_eq!(json!(copy.name), replica["name"]);
        assert_eq!(json!(copy.status), replica["status"]);
        assert_eq!(json!(copy.completed_at), replica["completed_at"]);
        let names = |project: u64| async move {
            Ok::<_, laravel::Error>(
                Task::query()
                    .filter(Task::project_id.eq(Some(project)))
                    .order_by(Task::id.asc())
                    .get()
                    .await?
                    .into_iter()
                    .map(|task| (task.id, task.name))
                    .collect::<Vec<_>>(),
            )
        };
        let copied_tasks = names(copy.id).await?;
        assert!(copied_tasks.iter().all(|(id, _)| {
            !original_tasks
                .iter()
                .any(|(original_id, _)| id == original_id)
        }));
        let copied = copied_tasks
            .into_iter()
            .map(|(_, name)| name)
            .collect::<Vec<_>>();
        assert_eq!(json!(copied), replica["tasks"]);
        assert_eq!(names(source_id).await?, original_tasks);
        let unchanged_source = Project::find_or_fail(source_id).await?;
        assert_eq!(json!(unchanged_source.name), source["name"]);
        assert_eq!(json!(unchanged_source.status), source["status"]);
        assert_eq!(json!(unchanged_source.completed_at), source["completed_at"]);
        let unchanged_comments = Comment::query()
            .filter(Comment::project_id.eq(Some(source_id)))
            .order_by(Comment::id.asc())
            .get()
            .await?
            .into_iter()
            .map(|comment| (comment.id, comment.body))
            .collect::<Vec<_>>();
        assert_eq!(unchanged_comments, original_comments);
        let comments = Comment::query()
            .filter(Comment::project_id.eq(Some(copy.id)))
            .get()
            .await?
            .into_iter()
            .map(|comment| comment.body)
            .collect::<Vec<_>>();
        assert_eq!(json!(comments), replica["comments"]);

        REPLICATE.store(false, Ordering::SeqCst);
        let denied = u16::try_from(fixture["denied"].as_u64().unwrap()).unwrap();
        post(&app, &path, open).await.assert_status(denied);
        let mut draft = state;
        draft["name"] = "Denied".into();
        post(&app, &path, header_submit(draft))
            .await
            .assert_status(denied);
        assert_eq!(Project::query().count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

/// An app whose `direct` page runs `run` from its own code, with `projects` registered.
fn direct_app(projects: Arc<Resource<Project, Editor>>, run: Action) -> Application {
    common::configure([Panel::new("studio")
        .resources([projects])
        .pages([Page::new("direct").content([run])])])
    .with_auth(|auth, _| {
        auth.session::<Users<Editor>>();
    })
    .with_migrations(migrations())
    .create()
}

async fn run_directly(app: &Application) {
    post(
        app,
        "/studio/direct",
        common::call("run", "action", json!({}), json!({})),
    )
    .await
    .assert_ok();
}

#[laravel::test]
async fn runs_without_a_page() {
    let run = Action::new("run").action(Method::write(|context, _: Value| async move {
        assert!(context.replica_source::<Project>()?.is_none());
        let replicate = ReplicateAction::<Project>::new()
            .record(source_project().await?)
            .exclude_attributes([Project::slug])
            .mutate_record_data_using(|_, mut data| async move {
                data.insert("name".to_owned(), "Atlas II".into());
                Ok(data)
            })
            .after(|context, replica| async move {
                assert_eq!(context.subject::<Project>()?.unwrap().id, replica.id);
                assert_eq!(
                    context.replica_source::<Project>()?.unwrap().id,
                    source_project().await?.id
                );
                assert_ne!(replica.id, source_project().await?.id);
                assert!(context.parent_subject::<Project>()?.is_none());
                Ok(())
            });
        let denied = Box::pin(
            replicate
                .clone()
                .authorize(false)
                .run_standalone(&context, Map::new()),
        )
        .await;
        assert_eq!(denied.unwrap_err().status(), 403);
        assert_eq!(Project::query().count().await?, 1);
        let replica = Box::pin(replicate.run_standalone(&context, Map::new())).await?;
        assert!(context.replica_source::<Project>()?.is_none());
        let copy = Project::find_or_fail(replica.id).await?;
        assert_eq!(copy.id, copied_project().await?.id);
        assert_ne!(copy.id, source_project().await?.id);
        assert_eq!(
            (copy.name.as_str(), copy.slug, copy.status.as_deref()),
            ("Atlas II", None, Some("active"))
        );
        Ok(())
    }));
    let app = direct_app(Arc::new(projects()), run);
    app.scope(async || {
        seed().await?;
        run_directly(&app).await;
        assert_eq!(Project::query().count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn runs_the_registered_definition_with_its_resource_checks() {
    static ALLOWED: AtomicBool = AtomicBool::new(true);
    let replicate = ReplicateAction::<Project>::new()
        .schema((
            TextInput::new(Project::name).required(true),
            Repeater::new("tasks")
                .relationship(Project::tasks)
                .schema([TextInput::new(Task::name)]),
        ))
        .exclude_attributes([Project::slug]);
    let projects = Arc::new(
        projects()
            .authorize_replicate_using(|_: &Editor, _: &Project| ALLOWED.load(Ordering::SeqCst))
            .actions([&replicate]),
    );
    let owner = Arc::clone(&projects);
    let run = Action::new("run").action(Method::write(move |context, _: Value| {
        let replicate = replicate.clone();
        let projects = Arc::clone(&owner);
        async move {
            let source = source_project().await?;
            let input = |name: &str| Map::from_iter([("name".to_owned(), json!(name))]);
            let invalid = Box::pin(replicate.run(&projects, &context, source.id, input(""))).await;
            assert_eq!(invalid.unwrap_err().status(), 422);
            let missing =
                Box::pin(replicate.run(&projects, &context, source.id + 1, input("Orion"))).await;
            assert_eq!(missing.unwrap_err().status(), 404);
            ALLOWED.store(false, Ordering::SeqCst);
            let denied =
                Box::pin(replicate.run(&projects, &context, source.id, input("Orion"))).await;
            assert_eq!(denied.unwrap_err().status(), 403);
            assert_eq!(Project::query().count().await?, 1);
            ALLOWED.store(true, Ordering::SeqCst);
            let replica =
                Box::pin(replicate.run(&projects, &context, source.id, input("Orion"))).await?;
            assert_ne!(replica.id, source.id);
            assert_eq!(replica.name, "Orion");
            let copy = copied_project().await?;
            assert_eq!(replica.id, copy.id);
            assert_eq!((copy.slug, copy.status.as_deref()), (None, Some("active")));
            Ok(())
        }
    }));
    let app = direct_app(projects, run);
    app.scope(async || {
        seed().await?;
        run_directly(&app).await;
        assert_eq!(Project::query().count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

/// Boots a panel with `countries`, a resource whose records come from a data source.
async fn boot_source(
    configure: impl FnOnce(Resource<Record<String>, Context>) -> Resource<Record<String>, Context>,
) {
    let source = DataSource::new("countries").records(|_, _| async {
        Ok(vec![Record::new(
            "jp".to_owned(),
            [("name", json!("Japan"))],
        )])
    });
    let countries = configure(
        Resource::from_source(source)
            .attributes([Attribute::new("name")])
            .table(|table| table.columns([TextColumn::new("name")])),
    );
    let app = common::configure([Panel::new("studio").resources([countries])]).create();
    app.get("/studio/countries").await;
}

#[laravel::test]
#[should_panic(expected = "action [replicate] requires a model-backed resource")]
async fn a_data_source_table_rejects_replicate_actions() {
    boot_source(|countries| {
        countries
            .table(|table| {
                table
                    .columns([TextColumn::new("name")])
                    .record_actions([ReplicateAction::<Project>::new()])
            })
            .pages([("index", ListRecords::route("/"))])
    })
    .await;
}

#[laravel::test]
#[should_panic(expected = "action [replicate] requires a model-backed resource")]
async fn a_data_source_list_page_rejects_replicate_actions() {
    boot_source(|countries| {
        countries.pages([(
            "index",
            ListRecords::route("/").header_actions([ReplicateAction::<Project>::new()]),
        )])
    })
    .await;
}
