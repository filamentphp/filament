//! Native root and owned-relationship persistence through the form HTTP API.
#![cfg(feature = "database")]

#[path = "persistence/authorization.rs"]
mod authorization;
use crate::common;
#[path = "persistence/concurrent.rs"]
mod concurrent;
#[path = "persistence/conditions.rs"]
mod conditions;
#[path = "persistence/recovery.rs"]
mod recovery;
#[path = "persistence/scalars.rs"]
mod scalars;

use std::io;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::expression::state;
use filament::forms::{
    BoxFuture, Field, FieldBase, FieldName, Form, KeyValue, Repeater, ResolvedField, Select,
    SelectOption, TextInput,
};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::persistence::{ModelPersistence, Operation};
use filament::props::Props;
use filament::schemas::{Component, Fieldset, Grid, Group, Method, Modal, Section};
use filament::{Context, Page, Panel, Schema, Subject};
use laravel::config::database::ConnectionConfig;
use laravel::db;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{HasMany, HasOne, model};
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission};

db::migrations!(fn migrations = "tests/fixtures/persistence");

#[model(table = "persisted_articles")]
struct Article {
    id: u64,
    title: String,
    owner: String,
    #[has_one(foreign_key = "article_id")]
    details: HasOne<Details>,
    #[has_one(foreign_key = "article_id")]
    featured_note: HasOne<Note>,
    #[has_many(foreign_key = "article_id")]
    notes: HasMany<Note>,
}

#[model(table = "persisted_details")]
struct Details {
    id: u64,
    article_id: u64,
    summary: String,
    subtitle: Option<String>,
}

#[model(table = "persisted_notes")]
struct Note {
    id: u64,
    article_id: u64,
    body: String,
    #[default]
    position: i64,
    #[has_one(foreign_key = "note_id")]
    annotation: HasOne<Annotation>,
    #[has_many(foreign_key = "note_id")]
    annotations: HasMany<Annotation>,
}

#[model(table = "persisted_annotations")]
struct Annotation {
    id: u64,
    note_id: u64,
    content: String,
    #[has_many(foreign_key = "annotation_id")]
    attachments: HasMany<Attachment>,
}

#[model(table = "persisted_attachments")]
struct Attachment {
    id: u64,
    annotation_id: u64,
    name: String,
}

#[derive(Clone, Debug)]
struct ApplicationField(FieldBase);

filament::field_builders!(ApplicationField);

impl ApplicationField {
    fn new(name: impl Into<FieldName>) -> Self {
        Self(FieldBase::new("application-field", name))
    }
}

impl Field for ApplicationField {
    fn base(&self) -> &FieldBase {
        &self.0
    }
    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.0
    }
    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }
}

/// The article whose ID `selected` holds, as a form's subject.
fn selected_article(selected: &Arc<AtomicU64>) -> Subject {
    let selected = Arc::clone(selected);
    Subject::of::<Article>().resolve_using(move |_| {
        let selected = selected.load(Ordering::SeqCst);
        async move { Article::find_or_fail(selected).await }
    })
}

fn mapping() -> ModelPersistence<Article> {
    ModelPersistence::new()
        .authorize_using(|_, _| async { Ok(()) })
        .value(Article::owner, "server".to_owned())
}

/// Open the page's protected edit form. Reuse the returned submitter for retries of the same draft.
async fn edit(app: &Application) -> impl Fn(Value) -> Value + use<> {
    let response = app.get(PAGE).await;
    let page = response.assert_ok().assert_inertia();
    let form = page
        .prop("page.schema")
        .and_then(Value::as_array)
        .expect("schema")
        .iter()
        .find(|node| node["props"]["editBaseline"].is_string())
        .expect("edit form")
        .clone();
    move |state| {
        let mut request = common::submit_to(form["key"].as_str().expect("form key"), state);
        request["editBaseline"] = form["props"]["editBaseline"].clone();
        request
    }
}

async fn reveal(app: &Application, path: &str, state: &Value) -> Value {
    let mut update = common::update(path, state);
    update["editBaseline"] = edit(app).await(state.clone())["editBaseline"].clone();
    let response = app.post(METHODS).json(update).await.assert_ok().json();
    assert!(response["editBaseline"].is_string());
    response
}

fn submit_revealed(response: &Value, state: Value) -> Value {
    let mut submit = common::submit(state);
    submit["editBaseline"] = response["editBaseline"].clone();
    submit
}

#[laravel::test]
async fn conflict_protection_requires_persistence_at_startup() {
    let form = Form::new("settings").protect_against_conflicts(true);
    let page = Page::new("settings").content([form]);
    let error = common::configure([Panel::new("admin").pages([page])])
        .create()
        .boot()
        .await
        .expect_err("conflict protection without persistence")
        .to_string();
    assert!(
        error.contains("protect_against_conflicts() requires model persistence"),
        "{error}"
    );
}

#[laravel::test]
async fn conflict_protection_is_off_by_default_and_can_be_turned_back_off() {
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema([TextInput::new(Article::title)
            .live(true)
            .after_state_updated(|_: Context| async { panic!("stale hook") })]);
    for form in [
        form.clone(),
        form.protect_against_conflicts(true)
            .protect_against_conflicts(false),
    ] {
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
                .with_migrations(migrations())
                .create();
        app.scope(async || {
            let article = Article::create()
                .title("Original")
                .owner("Ada")
                .await
                .expect("article");
            app.get(PAGE)
                .await
                .assert_ok()
                .assert_inertia()
                .equals("page.schema.0.props.state.title", "Original")
                .missing("page.schema.0.props.editBaseline");

            let state = json!({"title":"Stale"});
            for mut stale in [common::update("title", &state), common::submit(state)] {
                stale["editBaseline"] = json!("old proof");
                app.post(METHODS)
                    .json(stale)
                    .await
                    .assert_ok()
                    .assert_json_path("conflict.reason", "reload");
            }
            assert_eq!(
                Article::find_or_fail(article.id)
                    .await
                    .expect("article")
                    .title,
                "Original"
            );

            app.post(METHODS)
                .json(common::submit(json!({"title":"Changed"})))
                .await
                .assert_submitted()
                .assert_json_missing_path("submitted.editBaseline");
            assert_eq!(
                Article::find_or_fail(article.id)
                    .await
                    .expect("article")
                    .title,
                "Changed"
            );
        })
        .await;
    }
}

#[laravel::test]
async fn direct_forms_cannot_submit_a_protected_edit_without_a_baseline() {
    let form = Form::new("settings")
        .persistence(mapping())
        .protect_against_conflicts(true)
        .submit_directly(true);
    let error = common::form_app(form)
        .boot()
        .await
        .expect_err("direct protected edit");
    assert!(error.to_string().contains("protect_against_conflicts()"));
}

#[laravel::test]
async fn direct_forms_authorize_and_save_only_transformed_submitted_attributes() {
    let selected = Arc::new(AtomicU64::new(0));
    let mapping =
        ModelPersistence::<Article>::new().authorize_using(|context, operation| async move {
            if operation == Operation::Update && context.request().header("x-deny").is_some() {
                return Err(laravel::abort(403));
            }
            Ok(())
        });
    let form = Form::new("settings")
        .submit_directly(true)
        .subject(selected_article(&selected))
        .persistence(mapping)
        .schema([
            TextInput::new("headline")
                .attribute(Article::title)
                .required(true)
                .submit_using(|_, value| async move {
                    Ok(json!(value.as_str().expect("headline").to_uppercase()))
                }),
            TextInput::new(Article::owner).submitted(false),
        ]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("Trusted")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({"headline":"Original", "owner":"Trusted"}),
        );
        let submit = || app.post(PAGE).header("X-Filament-Form", "settings");
        submit()
            .header("X-Deny", "true")
            .json(json!({"headline":"Denied"}))
            .await
            .assert_forbidden();
        let stored = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(stored.title, "Original");

        submit()
            .json(json!({"headline":"Edited", "owner":"Forged", "title":"Forged"}))
            .await
            .assert_redirect_to(PAGE);
        let stored = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(stored.title, "EDITED");
        assert_eq!(stored.owner, "Trusted");
    })
    .await;
}

#[laravel::test]
async fn conflict_protection_only_requires_a_baseline_once_the_record_exists() {
    let form = Form::new("settings")
        .protect_against_conflicts(true)
        .persistence(mapping())
        .schema([TextInput::new(Article::title)]);
    let page = Page::new("settings").content([Section::new("").schema(move |_: Context| {
        let mut form = form.clone();
        async move {
            if let Some(article) = Article::query().first().await? {
                form = form.subject(Subject::of::<Article>().resolve_using(move |_| {
                    let id = article.id;
                    async move { Article::find_or_fail(id).await }
                }));
            }
            Ok([form])
        }
    })]);
    let app = common::configure([Panel::new("admin").pages([page])])
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .missing("page.schema.0.schema.0.props.editBaseline");
        let created = app
            .post(METHODS)
            .json(common::submit(json!({"title":"Created"})))
            .await;
        assert!(created.assert_submitted().json()["submitted"]["editBaseline"].is_string());
        app.post(METHODS)
            .json(common::submit(json!({"title":"Unchecked"})))
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "reload");
        assert_eq!(
            Article::query()
                .first_or_fail()
                .await
                .expect("article")
                .title,
            "Created"
        );
    })
    .await;
}

#[laravel::test]
async fn refreshing_moved_rows_keeps_local_deletions_and_conflicting_edits() -> laravel::Result<()>
{
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .protect_against_conflicts(true)
        .schema((
            TextInput::new(Article::title),
            Repeater::new("notes")
                .relationship(Article::notes)
                .order_column(Note::position)
                .schema([TextInput::new(Note::body)]),
        ));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let mut article = Article::create().title("Original").owner("server").await?;
        let mut first = article.notes().create().body("First").position(1).await?;
        article.notes().create().body("Second").position(2).await?;
        let mut third = article.notes().create().body("Third").position(3).await?;
        let mut refresh = edit(&app).await(json!({
            "title":"Original", "notes":["third","first"],
            "notes.third._record":third.id, "notes.third.body":"Mine",
            "notes.first._record":first.id, "notes.first.body":"First"
        }));
        refresh["method"] = json!("filament:refreshForm");
        article.update().title("Renamed").await?;
        first.update().body("Published").await?;
        third.update().body("Remote").await?;

        let read = app.post(METHODS).json(refresh).await.assert_ok().json();
        assert_eq!(
            read["state"],
            json!({
                "title":"Renamed", "notes":["third","first"],
                "notes.third._record":third.id, "notes.third.body":"Mine",
                "notes.first._record":first.id, "notes.first.body":"Published"
            })
        );
        let mut draft = read["state"].clone();
        draft["title"] = json!("Edited");
        draft["notes.first.body"] = json!("Edited too");
        let response = app
            .post(METHODS)
            .json(submit_revealed(&read, draft))
            .await
            .assert_ok()
            .json();
        let fields = response["conflict"]["fields"].as_array().expect("conflict");
        assert_eq!(fields.len(), 1);
        assert_eq!(fields[0]["path"], "notes.third.body");
        assert_eq!(article.notes().count().await?, 3);
        assert_eq!(Article::find_or_fail(article.id).await?.title, "Renamed");
        // The untouched first row's deletion proof advanced independently of
        // the conflicting third row and the locally removed second row.
        app.post(METHODS)
            .json(submit_revealed(
                &read,
                json!({
                    "title":"Renamed", "notes":["third"],
                    "notes.third._record":third.id, "notes.third.body":"Remote"
                }),
            ))
            .await
            .assert_submitted();
        assert_eq!(article.notes().count().await?, 1);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn refresh_preserves_item_keys_when_another_editor_reorders_and_adds_rows()
-> laravel::Result<()> {
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .protect_against_conflicts(true)
        .schema([Repeater::new("notes")
            .relationship(Article::notes)
            .order_column(Note::position)
            .schema([TextInput::new(Note::body)])]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await?;
        let mut first = article.notes().create().body("First").position(1).await?;
        let second = article.notes().create().body("Second").position(2).await?;
        let mut refresh = edit(&app).await(json!({
            "notes":["0","second"], "notes.0._record":first.id, "notes.0.body":"First",
            "notes.second._record":second.id, "notes.second.body":"Second"
        }));
        refresh["method"] = json!("filament:refreshForm");
        first.update().position(3).await?;
        let added = article.notes().create().body("Added").position(1).await?;
        let read = app.post(METHODS).json(refresh).await.assert_ok().json();
        let state = &read["state"];
        let key = state["notes"][0].as_str().expect("new item key");
        assert_ne!(key, "0");
        assert_ne!(key, "second");
        assert_eq!(state["notes"], json!([key, "second", "0"]));
        assert_eq!(state[format!("notes.{key}._record")], added.id);
        assert_eq!(state["notes.second._record"], second.id);
        assert_eq!(state["notes.0._record"], first.id);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn refreshing_whole_relationships_allows_deleting_the_adopted_versions() -> laravel::Result<()>
{
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .protect_against_conflicts(true)
        .schema((
            Repeater::new("notes")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)]),
            Section::new("Details")
                .state_path("brief")
                .relationship(Article::details)
                .relationship_condition(state("brief.summary").is_filled())
                .schema([TextInput::new(Details::summary)]),
        ));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await?;
        let mut note = article.notes().create().body("First").await?;
        let response = app.get(PAGE).await;
        let page = response.assert_ok().assert_inertia();
        let props = page.prop("page.schema.0.props").expect("edit form");
        let mut refresh = common::call(
            "settings",
            "filament:refreshForm",
            json!({}),
            props["state"].clone(),
        );
        refresh["editBaseline"] = props["editBaseline"].clone();
        note.update().body("Latest").await?;
        Details::create()
            .article_id(article.id)
            .summary("Added")
            .await?;
        let read = app.post(METHODS).json(refresh).await.assert_ok().json();
        assert_eq!(read["state"]["notes.0.body"], "Latest");
        assert_eq!(read["state"]["brief.summary"], "Added");
        app.post(METHODS)
            .json(submit_revealed(
                &read,
                json!({"notes":[],"brief.summary":""}),
            ))
            .await
            .assert_submitted();
        assert_eq!(article.notes().count().await?, 0);
        assert!(Details::query().first().await?.is_none());
        Ok(())
    })
    .await
}

#[laravel::test]
async fn repeated_refreshes_keep_raw_changes_hidden_by_a_lossy_fill() -> laravel::Result<()> {
    let uppercase = |_: Context, value: Value| async move {
        Ok(json!(value.as_str().expect("text").to_uppercase()))
    };
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .protect_against_conflicts(true)
        .schema((
            TextInput::new(Article::title).fill_using(uppercase),
            Section::new("Details")
                .relationship(Article::details)
                .schema([
                    TextInput::new(Details::summary).fill_using(uppercase),
                    TextInput::new(Details::subtitle),
                ]),
        ));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let mut article = Article::create().title("Example").owner("server").await?;
        let mut details = Details::create()
            .article_id(article.id)
            .summary("Original")
            .await?;
        let mut request = edit(&app).await(json!({
            "title":"EXAMPLE", "details.summary":"ORIGINAL", "details.subtitle":null
        }));
        article.update().title("example").await?;
        details.update().summary("original").await?;
        for _ in 0..2 {
            request["method"] = json!("filament:refreshForm");
            let read = app.post(METHODS).json(request).await.assert_ok().json();
            assert_eq!(read["state"]["title"], "EXAMPLE");
            assert_eq!(read["state"]["details.summary"], "ORIGINAL");
            request = submit_revealed(&read, read["state"].clone());
        }
        request["state"]["details.subtitle"] = json!("Edited");
        app.post(METHODS).json(request).await.assert_submitted();
        assert_eq!(Article::find_or_fail(article.id).await?.title, "example");
        let details = Details::find_or_fail(details.id).await?;
        assert_eq!(details.summary, "original");
        assert_eq!(details.subtitle.as_deref(), Some("Edited"));
        Ok(())
    })
    .await
}

#[laravel::test]
async fn refreshing_a_driver_compares_the_newly_displayed_attribute() -> laravel::Result<()> {
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }))
        .protect_against_conflicts(true)
        .columns(|context: Context| async move {
            Ok(if context.get("owner") == "Grace" {
                2
            } else {
                1
            })
        })
        .column_span_full()
        .column_order(|context: Context| async move {
            Ok(if context.get("owner") == "Grace" {
                -1
            } else {
                0
            })
        })
        .schema((
            TextInput::new(Article::title),
            Section::new("Details").schema(|context: Context| async move {
                Ok(if context.get("title") == "Published" {
                    vec![TextInput::new(Article::owner)]
                } else {
                    Vec::new()
                })
            }),
        ));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let mut article = Article::create().title("Original").owner("Ada").await?;
        let mut request = edit(&app).await(json!({"title":"Original"}));
        request["method"] = json!("filament:refreshForm");
        article.update().title("Published").owner("Grace").await?;
        let read = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(read["state"], json!({"title":"Published","owner":"Grace"}));
        assert_eq!(read["schemaLayout"], json!({"columns":{"lg":2}}));
        assert_eq!(
            read["gridPlacement"],
            json!({"columnSpan":{"default":"full"},"columnOrder":{"lg":-1}})
        );
        app.post(METHODS)
            .json(submit_revealed(
                &read,
                json!({"title":"Published","owner":"Edited"}),
            ))
            .await
            .assert_submitted();
        assert_eq!(Article::find_or_fail(article.id).await?.owner, "Edited");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn persistence_loads_and_saves_separate_attributes_with_the_same_name_in_form_slots() {
    let selected = Arc::new(AtomicU64::new(0));
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(selected_article(&selected))
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .header(
                TextInput::new("text")
                    .attribute(Article::title)
                    .required(true),
            )
            .footer(
                TextInput::new("text")
                    .attribute(Article::owner)
                    .required(true),
            ),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("Editor")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({"header.text": "Original", "footer.text": "Editor"}),
        );
        app.post(METHODS)
            .json(common::submit(
                json!({"header.text": "Changed", "footer.text": "Publisher"}),
            ))
            .await
            .assert_submitted();
        let saved = Article::find_or_fail(article.id)
            .await
            .expect("saved article");
        assert_eq!(saved.title, "Changed");
        assert_eq!(saved.owner, "Publisher");
    })
    .await;
}

#[laravel::test]
async fn persistence_loads_and_writes_fields_in_root_section_slots_and_related_layouts() {
    let summary = || [TextInput::new(Details::summary).required(true)];
    for (details, summary_path) in [
        (
            Component::from(
                Fieldset::new("Details")
                    .key("details")
                    .relationship(Article::details)
                    .schema(summary()),
            ),
            "footer.details.summary",
        ),
        (
            Section::new("Details")
                .key("details")
                .relationship(Article::details)
                .after_header(summary())
                .into(),
            "footer.details.afterHeader.summary",
        ),
        (
            Group::new(summary())
                .key("details")
                .state_path("about")
                .relationship(Article::details)
                .into(),
            "footer.about.summary",
        ),
        (
            Grid::new()
                .key("details")
                .relationship(Article::details)
                .state_path("about")
                .schema(summary())
                .into(),
            "footer.about.summary",
        ),
    ] {
        let selected = Arc::new(AtomicU64::new(0));
        let editing = Arc::clone(&selected);
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([
                Form::new("settings")
                    .subject(Subject::of::<Article>().resolve_using(move |_| {
                        let selected = editing.load(Ordering::SeqCst);
                        async move { Article::find_or_fail(selected).await }
                    }))
                    .persistence(
                        ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
                    )
                    .schema([Section::new("Billing")
                        .key("billing")
                        .after_header([TextInput::new("headline")
                            .attribute(Article::title)
                            .required(true)])
                        .footer([details])]),
            ])])])
            .with_migrations(migrations())
            .create();
        app.scope(async || {
            let article = Article::create()
                .title("Original")
                .owner("Trusted")
                .await
                .expect("article");
            selected.store(article.id, Ordering::SeqCst);
            Details::create()
                .article_id(article.id)
                .summary("Original summary")
                .await
                .expect("details");
            app.get(PAGE).await.assert_ok().assert_inertia().equals(
                "page.schema.0.props.state",
                json!({"afterHeader.headline": "Original", (summary_path): "Original summary"}),
            );
            app.post(METHODS)
                .json(common::submit(json!({
                    "afterHeader.headline": "Changed", (summary_path): "Changed summary"
                })))
                .await
                .assert_submitted();
            let article = Article::find_or_fail(article.id).await.expect("article");
            assert_eq!(article.title, "Changed");
            assert_eq!(article.owner, "Trusted");
            assert_eq!(
                Details::query()
                    .first()
                    .await
                    .expect("query")
                    .expect("details")
                    .summary,
                "Changed summary"
            );
        })
        .await;
    }
}

#[laravel::test]
async fn repeater_wrapper_fields_load_and_save_on_the_parent_record() {
    let selected = Arc::new(AtomicU64::new(0));
    let mapping = ModelPersistence::<Article>::new()
        .authorize_using(|_, _| async { Ok(()) })
        .mutate_data_before_fill_using(|_, mut data| async move {
            for name in ["title", "owner"] {
                if let Some(Value::String(value)) = data.get_mut(name) {
                    value.make_ascii_uppercase();
                }
            }
            Ok(data)
        });
    let notes = Repeater::new("notes")
        .relationship(Article::notes)
        .below_content(|context: Context| async move {
            if context.get("title").is_null()
                || TextEntry::new("showOwner").resolve_state(&context).await? != true
            {
                return Ok(Schema::default());
            }
            Ok(Schema::new([TextInput::new(Article::owner)]))
        })
        .schema([TextInput::new(Note::body)]);
    let form = Form::new("settings")
        .subject(selected_article(&selected))
        .persistence(mapping)
        .schema((
            Repeater::new("tags")
                .default_items(0)
                .above_content((
                    TextInput::new(Article::title),
                    Section::new("Details")
                        .relationship(Article::details)
                        .schema([TextInput::new(Details::summary)]),
                ))
                .schema([TextInput::new("name")]),
            Section::new("Notes")
                .subject(json!({"showOwner": true}))
                .schema([notes]),
        ));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("Ada")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let note = article.notes().create().body("Note").await.expect("note");
        let details = Details::create()
            .article_id(article.id)
            .summary("Summary")
            .await
            .expect("details");
        let mut state = json!({"title": "ORIGINAL", "owner": "ADA", "details.summary": "Summary",
            "tags": [], "notes": ["0"], "notes.0._record": note.id, "notes.0.body": "Note"});
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.state", state.clone());
        state["title"] = json!("Changed");
        state["owner"] = json!("Grace");
        state["details.summary"] = json!("Updated");
        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_submitted();
        let article = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(article.title, "Changed");
        assert_eq!(article.owner, "Grace");
        let details = Details::find_or_fail(details.id).await.expect("details");
        assert_eq!(details.summary, "Updated");
        let note = Note::find_or_fail(note.id).await.expect("note");
        assert_eq!(note.body, "Note");
    })
    .await;
}

#[laravel::test]
async fn conditional_row_slots_apply_fill_mutations_and_remove_relationships_with_the_row() {
    let selected = Arc::new(AtomicU64::new(0));
    let notes = Repeater::new("notes")
        .relationship(Article::notes)
        .relationship_persistence(
            ModelPersistence::<Note>::new().mutate_data_before_fill_using(
                |_, mut data| async move {
                    if let Some(position) = data.get_mut("position") {
                        *position = json!(position.as_i64().expect("position") + 10);
                    }
                    Ok(data)
                },
            ),
        )
        .schema([
            TextInput::new(Note::id).submitted(false),
            TextInput::new(Note::body).below_content(|context: Context| async move {
                if context.get("body") == "Ordered" && !context.get("id").is_null() {
                    return Ok(Schema::new((
                        TextInput::new(Note::position).integer(),
                        Section::new("Annotation")
                            .relationship(Note::annotation)
                            .schema([TextInput::new(Annotation::content)]),
                    )));
                }
                Ok(Schema::default())
            }),
        ]);
    let form = Form::new("settings")
        .subject(selected_article(&selected))
        .persistence(mapping())
        .schema([notes]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create()
            .title("Article")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let note = article
            .notes()
            .create()
            .body("Ordered")
            .position(7)
            .await
            .expect("note");
        note.annotation().create().content("Stored").await.expect("annotation");
        let mut state = json!({"notes": ["0"], "notes.0._record": note.id, "notes.0.id": note.id.to_string(),
            "notes.0.body": "Ordered", "notes.0.position": 17, "notes.0.annotation.content": "Stored"});
        app.get(PAGE).await.assert_ok().assert_inertia().equals("page.schema.0.props.state", state.clone());
        state["notes.0.annotation.content"] = json!("Edited");
        app.post(METHODS).json(common::submit(state)).await.assert_submitted();
        let annotation = Annotation::query().first_or_fail().await.expect("annotation");
        assert_eq!(annotation.content, "Edited");
        app.post(METHODS).json(common::submit(json!({"notes": []}))).await.assert_submitted();
        assert_eq!(Annotation::query().count().await.expect("annotations"), 0);
    })
    .await;
}

#[laravel::test]
async fn relationship_item_selectors_are_visible_only_to_the_item_schema_and_its_subject() {
    let notes =
        Repeater::new("notes")
            .relationship(Article::notes)
            .schema(|context: Context| async move {
                assert_eq!(context.item_key(), Some("0"));
                assert_eq!(context.item_index(), Some(0));
                let item = Subject::of::<Value>().resolve_using(|context: Context| async move {
                    assert_eq!(context.item_key(), Some("0"));
                    assert_eq!(context.item_index(), Some(0));
                    let note = context.subject::<Note>()?.expect("note");
                    Ok(json!({"name": note.body}))
                });
                let details = Subject::of::<Value>().resolve_using(|context: Context| async move {
                    assert_eq!(context.item_key(), None);
                    assert_eq!(context.item_index(), None);
                    Ok((*context.subject::<Value>()?.expect("item")).clone())
                });
                let section = Section::new("Details")
                    .schema(Schema::new([TextEntry::new("name")]).subject(details));
                let annotations = Repeater::new("annotations")
                    .relationship(Note::annotations)
                    .hidden(|context: Context| async move {
                        Ok(context.item_key().is_none() && context.item_index().is_none())
                    })
                    .schema(|_: Context| async {
                        Err::<Schema, _>(laravel::Error::msg("the hidden annotation schema ran"))
                    });
                Ok(Schema::new((section, annotations)).subject(item))
            });
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema([notes]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();

    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let note = article.notes().create().body("Note").await.expect("note");
        note.annotations()
            .create()
            .content("Stored")
            .await
            .expect("annotation");

        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.schema.0.schema.0.schema.0.schema.0.props.state",
            "Note",
        );
    })
    .await;
}

#[laravel::test]
async fn repeatable_entries_display_native_relationship_results_without_mapping_or_serializing_them()
 {
    let notes = RepeatableEntry::new("notes")
        .state(|context: Context| async move {
            context
                .subject::<Article>()?
                .expect("article")
                .notes()
                .get()
                .await
        })
        .schema(
            [TextEntry::new("body").state(|context: Context| async move {
                let note = context.subject::<Note>()?.expect("note");
                let article = context.parent_subject::<Article>()?.expect("article");
                assert_eq!(note.article_id, article.id);
                Ok(json!(format!("{}: {}", article.title, note.body)))
            })],
        );
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema([notes]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();

    app.scope(async || {
        let article = Article::create()
            .title("Release")
            .owner("private-owner")
            .await
            .expect("article");
        article.notes().create().body("Ready").await.expect("note");
        let response = app.get(PAGE).await;
        response
            .assert_ok()
            .assert_inertia()
            .equals(
                "page.schema.0.schema.0.schema.0.schema.0.props.state",
                "Release: Ready",
            )
            .equals("page.schema.0.props.state", json!({}));
        assert!(!response.text().contains("private-owner"));
    })
    .await;
}

#[laravel::test]
async fn repeatable_entries_reject_owned_relationship_mappings_at_startup() {
    let details = Section::new("Details")
        .state_path("details")
        .relationship(Article::details);
    let page = Page::new("settings").content([RepeatableEntry::new("articles").schema([details])]);
    let error = common::configure([Panel::new("admin").pages([page])])
        .create()
        .boot()
        .await
        .expect_err("invalid display mapping");
    assert!(error.to_string().contains("persistence mappings"));
}

#[laravel::test]
async fn a_key_value_field_rejects_a_relationship_at_startup() {
    let error = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings").schema([KeyValue::new("notes").relationship(Article::notes)]),
    ])])])
    .create()
    .boot()
    .await
    .expect_err("booting fails")
    .to_string();

    assert!(
        error.contains("it has relationship(), which it doesn't support"),
        "{error}"
    );
}

#[laravel::test]
async fn a_singular_relationship_rejects_query_and_record_modifiers_at_startup() {
    for details in [
        ModelPersistence::<Details>::new().modify_query_using(|query| query),
        ModelPersistence::<Details>::new().modify_records_using(|records| records),
    ] {
        let page = Page::new("settings").content([Form::new("settings")
            .persistence(mapping())
            .schema((Section::new("Details")
                .state_path("details")
                .relationship(Article::details)
                .relationship_persistence(details)
                .schema((TextInput::new(Details::summary),)),))]);
        let error = common::configure([Panel::new("admin").pages([page])])
            .with_migrations(migrations())
            .create()
            .boot()
            .await
            .expect_err("a filtered singular relationship")
            .to_string();
        assert!(
            error.contains("a singular relationship doesn't support modify_query_using() or modify_records_using()"),
            "{error}"
        );
    }
}

#[laravel::test]
async fn create_using_replaces_only_a_root_insert() {
    let created = |title: &'static str| {
        move |_: Context, create: laravel::model::CreateBuilder<Article>| async move {
            create.set(Article::title, title.to_owned()).await
        }
    };
    let form = |persistence: ModelPersistence<Article>| {
        Form::new("settings")
            .persistence(persistence)
            .schema([TextInput::new(Article::title)])
    };
    for (persistence, title) in [
        (mapping().create_using(created("Inserted")), "Inserted"),
        (
            mapping()
                .create_using(created("Inserted"))
                .save_using(|_, input: Value| async move {
                    Article::create()
                        .title(input["title"].as_str().expect("title").to_owned())
                        .owner("saver")
                        .await
                }),
            "Submitted",
        ),
    ] {
        let app = common::configure([
            Panel::new("admin").pages([Page::new("settings").content([form(persistence)])])
        ])
        .with_migrations(migrations())
        .create();
        app.post(METHODS)
            .json(common::submit(json!({"title":"Submitted"})))
            .await
            .assert_ok();
        app.scope(async || {
            assert_eq!(Article::query().first_or_fail().await.unwrap().title, title);
        })
        .await;
    }

    let page = Page::new("settings").content([form(mapping()).schema([Repeater::new("notes")
        .relationship(Article::notes)
        .relationship_persistence(ModelPersistence::<Note>::new().create_using(
            |_, create: laravel::model::CreateBuilder<Note>| async move { create.await },
        ))
        .schema([TextInput::new(Note::body)])])]);
    let error = common::configure([Panel::new("admin").pages([page])])
        .create()
        .boot()
        .await
        .expect_err("create_using on a related mapping")
        .to_string();
    assert!(
        error.contains("related persistence cannot configure an after_save or create_using hook"),
        "{error}"
    );
}

#[laravel::test]
async fn relationship_persistence_works_in_either_order_and_a_mismatch_fails_at_startup() {
    let form = || Form::new("settings").persistence(mapping());
    let page = Page::new("settings").content([form().schema([
        Component::from(
            Repeater::new("notes")
                .relationship_persistence(ModelPersistence::<Article>::new())
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)]),
        ),
        Repeater::new("orphans")
            .relationship_persistence(ModelPersistence::<Note>::new())
            .schema([TextInput::new(Note::body)])
            .into(),
        Section::new("Details")
            .key("details")
            .relationship_persistence(ModelPersistence::<Details>::new())
            .schema([TextInput::new(Details::summary)])
            .into(),
    ])]);
    let error = common::configure([Panel::new("admin").pages([page])])
        .create()
        .boot()
        .await
        .expect_err("invalid relationship persistence")
        .to_string();
    for problem in [
        r#"field "notes": its relationship_persistence() is for the Article model, but the relationship's related model is Note"#,
        r#"field "orphans": it has relationship_persistence() without relationship()"#,
        r#"component "settings.details": it has relationship_persistence() without relationship()"#,
    ] {
        assert!(error.contains(problem), "{problem}\n{error}");
    }

    // Order doesn't matter: the persistence applies once the relationship is set.
    let denied = || {
        ModelPersistence::<Note>::new().authorize_using(|_, operation| async move {
            if operation == Operation::Create {
                return Err(laravel::Error::msg("denied"));
            }
            Ok(())
        })
    };
    for notes in [
        Repeater::new("notes")
            .relationship(Article::notes)
            .relationship_persistence(denied()),
        Repeater::new("notes")
            .relationship_persistence(denied())
            .relationship(Article::notes),
    ] {
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([
                form().schema([
                    Component::from(TextInput::new(Article::title)),
                    notes.schema([TextInput::new(Note::body)]).into(),
                ]),
            ])])])
            .with_migrations(migrations())
            .create();
        app.scope(async || {
            app.post(METHODS)
                .json(common::submit(json!({
                    "title": "Article", "notes": ["new"], "notes.new.body": "Created",
                })))
                .await;
            assert_eq!(Note::query().count().await.expect("count"), 0);
        })
        .await;
    }
}

#[laravel::test]
async fn retained_relationships_keep_record_ownership_and_scope_slot_and_body_subjects_independently()
 {
    let policy =
        ModelPersistence::<Note>::new().authorize_using(|context: Context, _| async move {
            assert_eq!(
                context.parent_subject::<Article>()?.expect("owner").title,
                "Original"
            );
            Ok(())
        });
    let notes = Repeater::new("notes")
        .relationship(Article::notes)
        .relationship_persistence(policy)
        .hidden(|context: Context| async move {
            assert_eq!(
                TextEntry::new("plan").resolve_state(&context).await?,
                "Owner"
            );
            Ok(false)
        })
        .schema(|context: Context| async move {
            assert_eq!(context.subject::<Note>()?.expect("note").body, "Note");
            let policy = ModelPersistence::<Annotation>::new().authorize_using(
                |context: Context, _| async move {
                    assert_eq!(
                        context.parent_subject::<Note>()?.expect("owner").body,
                        "Note"
                    );
                    Ok(())
                },
            );
            let annotation = Section::new("Annotation")
                .state_path("annotation")
                .relationship(Note::annotation)
                .relationship_persistence(policy)
                .hidden(|context: Context| async move {
                    assert_eq!(
                        context
                            .subject::<Annotation>()?
                            .expect("annotation")
                            .note_id,
                        context.parent_subject::<Note>()?.expect("owner").id
                    );
                    Ok(false)
                })
                .after_header(|context: Context| async move {
                    assert!(context.subject::<Annotation>()?.is_some());
                    Ok(Schema::new([TextEntry::new("plan")]).subject(json!({"plan": "Header"})))
                })
                .schema(|context: Context| async move {
                    assert!(context.subject::<Annotation>()?.is_some());
                    let editor = Section::new("Editor").schema(|context: Context| async move {
                        assert_eq!(
                            TextEntry::new("plan").resolve_state(&context).await?,
                            "Body"
                        );
                        assert!(context.parent_subject::<Annotation>()?.is_some());
                        Ok([TextInput::new(Annotation::content)])
                    });
                    Ok(Schema::new([editor]).subject(json!({"plan": "Body"})))
                });
            Ok(Schema::new([annotation]).subject(json!({"plan": "Item"})))
        });
    let schema =
        Schema::new([Section::new("Notes").schema([notes])]).subject(json!({"plan": "Owner"}));
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema(schema);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();

    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await.expect("article");
        let note = article.notes().create().body("Note").await.expect("note");
        note.annotation().create().content("Stored").await.expect("annotation");

        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({"notes": ["0"], "notes.0._record": note.id, "notes.0.annotation.content": "Stored"}),
        ).equals("page.schema.0.schema.0.schema.0.schema.0.schema.0.schema.0.schema.0.props.state", "Header");
        app.post(METHODS).json(common::submit(json!({
            "notes": ["0"], "notes.0._record": note.id, "notes.0.annotation.content": "Updated"
        }))).await.assert_submitted();
        assert_eq!(Annotation::query().first_or_fail().await.expect("annotation").content, "Updated");
        app.post(METHODS).json(common::submit(json!({"notes": []}))).await.assert_submitted();
        assert_eq!(Annotation::query().count().await.expect("annotations"), 0);
    }).await;
}

#[laravel::test]
async fn type_only_item_schemas_keep_each_related_record_as_their_parent_when_loading() {
    let notes =
        Repeater::new("notes")
            .relationship(Article::notes)
            .schema(|context: Context| async move {
                let note_id = context.subject::<Note>()?.expect("note").id;
                let editor = Section::new("Editor").schema(move |context: Context| async move {
                    assert_eq!(
                        context.parent_subject::<Note>()?.expect("owner").id,
                        note_id
                    );
                    Ok([TextInput::new(Note::body)])
                });
                Ok(Schema::new([editor]).subject(Subject::of::<Annotation>()))
            });
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema([notes]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();

    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let first = article.notes().create().body("First").await.expect("first");
        let second = article
            .notes()
            .create()
            .body("Second")
            .await
            .expect("second");

        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({
                "notes": ["0", "1"],
                "notes.0._record": first.id, "notes.0.body": "First",
                "notes.1._record": second.id, "notes.1.body": "Second"
            }),
        );
    })
    .await;
}

#[laravel::test]
async fn hidden_relationship_repeaters_fill_from_stored_rows_without_exposing_them_to_the_browser()
{
    let filled = Arc::new(AtomicBool::new(false));
    let filling = Arc::clone(&filled);
    let notes = Repeater::new("notes")
        .relationship(Article::notes)
        .hidden(true)
        .submitted_when_hidden(|_: Context| async { Ok(true) })
        .schema(|_: Context| async {
            let annotations = Repeater::new("annotations")
                .relationship(Note::annotations)
                .schema(|_: Context| async {
                    Ok(Schema::new([TextInput::new(Annotation::content)]))
                });
            let details = Section::new("Details").schema(|_: Context| async {
                Err::<Schema, _>(laravel::Error::msg("the hidden section schema ran"))
            });
            Ok(Schema::new((
                TextInput::new(Note::body),
                annotations,
                details,
            )))
        })
        .fill_using(move |_, rows| {
            assert_eq!(rows[0]["body"], "First");
            assert_eq!(rows[1]["body"], "Second");
            assert_eq!(rows[0]["annotations"][0]["content"], "Stored");
            filling.store(true, Ordering::SeqCst);
            async move { Ok(rows) }
        });
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema([notes]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();

    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let first = article.notes().create().body("First").await.expect("first");
        article
            .notes()
            .create()
            .body("Second")
            .await
            .expect("second");
        first
            .annotations()
            .create()
            .content("Stored")
            .await
            .expect("annotation");

        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.state", json!({}))
            .equals("page.schema.0.schema.0.hidden", true)
            .missing("page.schema.0.schema.0.schema");
        assert!(filled.load(Ordering::SeqCst));
    })
    .await;
}

#[laravel::test]
async fn loading_a_newly_revealed_relationship_defers_field_previews() {
    let discussion = Section::new("Discussion").schema(|context: Context| async move {
        if context.get_string("title").as_deref() != Some("Edited") {
            return Ok(Vec::new());
        }
        let notes = Repeater::new("notes")
            .relationship(Article::notes)
            .hidden(true)
            .submitted_when_hidden(true)
            .schema(|context: Context| async move {
                let preview = TextEntry::new("/title").default("Pending");
                assert_eq!(preview.resolve_state(&context).await?, "Pending");
                Ok(Schema::new([TextInput::new(Note::body)]))
            });
        Ok(vec![Component::from(notes)])
    });
    let summary = TextEntry::new("summary")
        .state(|context: Context| async move { Ok(context.get("notes.0.body")) });
    let schema = Schema::new((
        TextInput::new(Article::title).live(true),
        discussion,
        summary,
    ))
    .from_state(true);
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema(schema);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();

    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        article.notes().create().body("Stored").await.expect("note");
        app.post(METHODS)
            .json(common::update("title", &json!({"title": "Edited"})))
            .await
            .assert_ok()
            .assert_json_path("schema.2.props.state", "Stored");
    })
    .await;
}

#[laravel::test]
async fn persistence_loads_fixed_hidden_slots_without_resolving_dynamic_slots_across_relationships()
{
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let witnesses = Arc::new(AtomicU64::new(0));
    let witnessing = Arc::clone(&witnesses);
    let dynamic = |_: Context| async {
        Err::<Vec<Component>, _>(laravel::Error::msg("a hidden dynamic slot ran"))
    };
    let summary = TextInput::new(Details::summary).submitted_when_hidden(true);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema((
                Section::new("Billing")
                    .key("billing")
                    .hidden(true)
                    .after_header([TextInput::new("headline")
                        .attribute(Article::title)
                        .submitted_when_hidden(true)])
                    .footer(dynamic)
                    .schema([Section::new("Details")
                        .key("details")
                        .state_path("details")
                        .relationship(Article::details)
                        .after_header([summary])
                        .footer(dynamic)]),
                filament::schemas::Text::new("Witness").content(move |context: Context| {
                    let witnesses = Arc::clone(&witnessing);
                    async move {
                        assert_eq!(
                            context.get_string("afterHeader.headline").as_deref(),
                            Some("Trusted title")
                        );
                        assert_eq!(
                            context.get_string("details.afterHeader.summary").as_deref(),
                            Some("Trusted summary")
                        );
                        witnesses.fetch_add(1, Ordering::SeqCst);
                        Ok("Loaded".to_owned())
                    }
                }),
            )),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Trusted title")
            .owner("Trusted")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        article
            .details()
            .create()
            .summary("Trusted summary")
            .await
            .expect("details");
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.state", json!({}));
        app.post(METHODS)
            .json(common::submit(json!({
                "afterHeader.headline": "Forged title", "details.afterHeader.summary": "Forged summary"
            })))
            .await
            .assert_submitted();
        assert!(witnesses.load(Ordering::SeqCst) > 0);
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Trusted title"
        );
        assert_eq!(
            Details::query()
                .first()
                .await
                .expect("query")
                .expect("details")
                .summary,
            "Trusted summary"
        );
    })
    .await;
}

fn fields(details_disabled: Arc<AtomicBool>, deny_delete: Arc<AtomicBool>) -> Vec<Component> {
    vec![
        TextInput::new("headline")
            .attribute(Article::title)
            .required(true)
            .into(),
        Section::new("Details")
            .state_path("details")
            .relationship(Article::details)
            .schema([
                TextInput::new(Details::summary).disabled(move |context: Context| {
                    let disabled = details_disabled.load(Ordering::SeqCst);
                    async move {
                        context.subject::<Details>()?;
                        context.parent_subject::<Article>()?;
                        Ok(disabled)
                    }
                }),
            ])
            .into(),
        Repeater::new("notes")
            .relationship(Article::notes)
            .relationship_persistence(ModelPersistence::<Note>::new().authorize_using(
                |context: Context, _| async move {
                    let parent = context
                        .parent_subject::<Article>()?
                        .expect("persisted parent");
                    assert_ne!(parent.id, 0);
                    Ok(())
                },
            ))
            .schema((
                TextInput::new(Note::body).required(true),
                Section::new("Annotation")
                    .state_path("annotation")
                    .relationship(Note::annotation)
                    .relationship_persistence(
                        ModelPersistence::<Annotation>::new().authorize_using(
                            move |context: Context, operation| {
                                let deny_delete = Arc::clone(&deny_delete);
                                async move {
                                    let parent =
                                        context.parent_subject::<Note>()?.expect("persisted note");
                                    assert_ne!(parent.id, 0);
                                    if operation == Operation::Delete
                                        && deny_delete.load(Ordering::SeqCst)
                                    {
                                        return Err(laravel::abort(403));
                                    }
                                    Ok(())
                                }
                            },
                        ),
                    )
                    .schema([TextInput::new(Annotation::content)]),
            ))
            .into(),
    ]
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one create/edit workflow checks isolation and rollback against the same records"
)]
async fn persistence_isolates_forms_and_atomically_saves_their_owned_trees() {
    let selected = Arc::new(AtomicU64::new(0));
    let deny_delete = Arc::new(AtomicBool::new(false));
    let details_disabled = Arc::new(AtomicBool::new(false));
    let created = Arc::clone(&selected);
    let editing = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("create")
            .persistence(mapping().after_save(move |context: Context| {
                let created = Arc::clone(&created);
                async move {
                    created.store(
                        context.subject::<Article>()?.expect("saved record").id,
                        Ordering::SeqCst,
                    );
                    Ok(())
                }
            }))
            .schema(fields(
                Arc::clone(&details_disabled),
                Arc::clone(&deny_delete),
            )),
        Form::new("edit")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .schema(fields(
                Arc::clone(&details_disabled),
                Arc::clone(&deny_delete),
            )),
        Form::new("sibling").persistence(mapping()).schema(fields(
            Arc::clone(&details_disabled),
            Arc::clone(&deny_delete),
        )),
        Form::new("data").schema([TextInput::new("headline")]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        app.post(METHODS)
            .json(common::submit_to(
                "create",
                json!({
                    "headline": "First", "owner": "forged", "details.summary": "Original",
                    "notes": ["browser-key"], "notes.browser-key._record": null, "notes.browser-key.body": "Keep me",
                    "notes.browser-key.annotation.content": "Nested"
                }),
            ))
            .await
            .assert_submitted();
        let id = selected.load(Ordering::SeqCst);
        let article = Article::find_or_fail(id).await.expect("article");
        assert_eq!(article.owner, "server");
        assert_eq!(Article::query().count().await.expect("count"), 1);
        let note = Note::query().first().await.expect("query").expect("note");
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.1.props.state.headline", "First")
            .equals("page.schema.2.props.state.headline", "");

        deny_delete.store(true, Ordering::SeqCst);
        app.post(METHODS)
            .json(common::submit_to("edit",
                json!({
                    "headline": "Must roll back", "details.summary": "Must roll back", "notes": []
                }),
            ))
            .await
            .assert_status(403);
        assert_eq!(Article::find_or_fail(id).await.expect("article").title, "First");
        assert_eq!(Annotation::query().count().await.expect("annotations"), 1);
        assert_eq!(
            Details::query().first().await.expect("query").expect("details").summary,
            "Original"
        );
        deny_delete.store(false, Ordering::SeqCst);
        details_disabled.store(true, Ordering::SeqCst);
        app.post(METHODS).json(common::submit_to("edit", json!({
        "headline": "Updated", "details.summary": "Must stay unchanged", "notes": ["existing", "new"],
        "notes.existing._record": note.id.to_string(), "notes.existing.body": "Edited", "notes.new.body": "Created",
        "notes.existing.annotation.content": "Edited annotation", "notes.new.annotation.content": "New annotation"
    }))).await.assert_submitted();
        assert_eq!(Article::query().count().await.expect("count"), 1);
        assert_eq!(Note::query().count().await.expect("count"), 2);
        assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Edited");
        assert_eq!(
            Details::query().first().await.expect("query").expect("details").summary,
            "Original"
        );

        app.post(METHODS).json(common::submit_to("sibling", json!({
            "headline": "Other root", "notes": ["foreign"], "notes.foreign.body": "Foreign", "notes.foreign.annotation.content": "Other annotation"
        }))).await.assert_submitted();
        let foreign = Note::query().filter(Note::body.eq("Foreign")).first().await.expect("query").expect("foreign note");
        app.post(METHODS)
            .json(common::submit_to("edit",
                json!({
                    "headline": "Invalid", "notes": ["a", "b"], "notes.a._record": note.id.to_string(),
                    "notes.a.body": "A", "notes.a.annotation.content": "A", "notes.b._record": note.id.to_string(), "notes.b.body": "B"
                }),
            ))
            .await
            .assert_errors(&["_record"]);
        app.post(METHODS)
            .json(common::submit_to("edit",
                json!({
                    "headline": "Invalid", "notes": ["a"], "notes.a._record": "99999", "notes.a.body": "A"
                }),
            ))
            .await
            .assert_status(404);
        app.post(METHODS).json(common::submit_to("edit", json!({
            "headline": "Invalid", "notes": ["a"], "notes.a._record": foreign.id.to_string(), "notes.a.body": "Stolen"
        }))).await.assert_status(404);
        assert_eq!(Article::find_or_fail(id).await.expect("article").title, "Updated");
        assert_eq!(Note::query().count().await.expect("count"), 3);
        app.post(METHODS)
            .json(common::submit_to("edit", json!({ "headline": "Final", "notes": [] })))
            .await
            .assert_submitted();
        assert_eq!(Note::query().count().await.expect("count"), 1);
        assert_eq!(Note::find_or_fail(foreign.id).await.expect("foreign note").body, "Foreign");
        assert_eq!(Annotation::query().count().await.expect("annotations"), 1);
        assert_eq!(Annotation::query().first().await.expect("query").expect("foreign annotation").note_id, foreign.id);
        app.post(METHODS)
            .json(common::submit_to("data", json!({ "headline": "Data only" })))
            .await
            .assert_submitted();
        assert_eq!(Article::query().count().await.expect("count"), 2);
    })
    .await;
}

#[laravel::test]
async fn a_rejected_handoff_after_persistence_does_not_invite_another_insert() {
    let editor = Form::new("editor")
        .persistence(mapping())
        .schema([TextInput::new(Article::title)]);
    let modal = Modal::new()
        .schema([editor])
        .apply_using("editor", |_, _: Value| async {
            Err::<(), _>(InvalidInput::new().with("title", "Unavailable.").into())
        });
    let outer = Modal::new().schema([Action::new("create").modal(modal)]);
    let app = common::configure([Panel::new("admin")
        .pages([Page::new("settings").content([Action::new("articles").modal(outer)])])])
    .with_migrations(migrations())
    .create();
    let apply = common::call(
        "create",
        "applySurface",
        json!({
            "surface":"modal", "key":"modal",
            "request":common::call("editor", "submit", json!({}), json!({"title":"Saved"}))
        }),
        json!({}),
    );
    app.post(METHODS)
        .json(common::call(
            "articles",
            "surface",
            json!({"surface":"modal", "key":"modal", "request":apply}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_exact_json(json!({"result":{"result":{"result":null,"savedWithoutReload":true}}}));
    app.assert_database_count("persisted_articles", 1).await;
}

#[laravel::test]
async fn persistent_modal_baselines_belong_to_their_full_surface_path() {
    let editor = Form::new("form")
        .protect_against_conflicts(true)
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema([TextInput::new(Article::title)]);
    let modal = Modal::new().key("shared").lazy(false).schema([editor]);
    let details = Form::new("details")
        .surface("edit", modal.clone())
        .surface("review", modal.clone());
    let summary = Form::new("summary").surface("edit", modal);
    let outer = Modal::new().lazy(false).schema([details, summary]);
    let actions = [
        Action::new("first").modal(outer.clone()),
        Action::new("second").modal(outer),
    ];
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content(actions)])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let response = app.get(PAGE).await;
        let page = response.assert_ok().assert_inertia();
        let baseline = page
            .prop("page.schema.0.surfaces.modal.content.schema.0.surfaces.edit.content.schema.0.props.editBaseline")
            .expect("preloaded edit baseline");
        let save = |action: &str, owner: &str, surface: &str| {
            let mut child = common::call("form", "submit", json!({}), json!({"title":"Edited"}));
            child["editBaseline"] = baseline.clone();
            let request = common::call(
                owner,
                "surface",
                json!({"surface":surface, "key":"shared", "request":child}),
                json!({}),
            );
            common::call(
                action,
                "surface",
                json!({"surface":"modal", "key":"modal", "request":request}),
                json!({}),
            )
        };
        for (action, owner, surface) in [
            ("second", "details", "edit"),
            ("first", "summary", "edit"),
            ("first", "details", "review"),
        ] {
            app.post(METHODS)
                .json(save(action, owner, surface))
                .await
                .assert_ok()
                .assert_json_path("result.result.conflict.reason", "reload");
        }
        let article = Article::query().first_or_fail().await.expect("article");
        assert_eq!(article.title, "Original");
        app.post(METHODS)
            .json(save("first", "details", "edit"))
            .await
            .assert_ok()
            .assert_json_path("result.result.submitted.state.title", "Edited");
        let article = Article::query().first_or_fail().await.expect("article");
        assert_eq!(article.title, "Edited");
    })
    .await;
}

#[laravel::test]
async fn a_mounted_form_reloads_new_related_record_selectors_before_the_next_save() {
    let editor = Form::new("editor")
        .protect_against_conflicts(true)
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema([Repeater::new("notes")
            .relationship(Article::notes)
            .schema([TextInput::new(Note::body)])]);
    let action = Action::new("edit").modal(Modal::new().close_after_submit(false).schema([editor]));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([action])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let prepared = app
            .post(METHODS)
            .json(common::call(
                "edit",
                "prepareSurface",
                json!({"surface":"modal"}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let save = |state: Value, baseline: &Value| {
            let mut request = common::call("editor", "submit", json!({}), state);
            request["editBaseline"] = baseline.clone();
            common::call(
                "edit",
                "surface",
                json!({
                    "surface":"modal", "key":"modal",
                    "request":request
                }),
                json!({}),
            )
        };
        let first = app
            .post(METHODS)
            .json(save(
                json!({"notes":["new"], "notes.new.body":"Original"}),
                &prepared["result"]["schema"][0]["props"]["editBaseline"],
            ))
            .await;
        let body = first.assert_ok().json();
        assert_eq!(body["result"]["completion"]["close"], false);
        let note = Note::query().first_or_fail().await.expect("saved note");
        let mut state = body["result"]["submitted"]["state"].clone();
        assert_eq!(state["notes.0._record"], note.id);
        state["notes.0.body"] = json!("Edited");

        let second = app
            .post(METHODS)
            .json(save(state, &body["result"]["submitted"]["editBaseline"]))
            .await;
        assert_eq!(
            second.assert_ok().json()["result"]["submitted"]["state"]["notes.0._record"],
            note.id
        );
        assert_eq!(Note::query().count().await.expect("count"), 1);
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("same note").body,
            "Edited"
        );
    })
    .await;
}

async fn save_note(context: Context, input: Value) -> laravel::Result<Note> {
    let body = input["body"].as_str().expect("body").to_owned();
    if let Some(record) = context.subject::<Note>()? {
        let mut record = (*record).clone();
        record.update().body(body).await?;
        Ok(record)
    } else {
        let parent = context.parent_subject::<Article>()?.expect("parent");
        parent.notes().create().body(body).await
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one clone workflow checks ownership, rollback and retry with the same records"
)]
async fn cloning_owned_rows_creates_new_children_through_authorized_writes() {
    for custom_save in [false, true] {
        let selected = Arc::new(AtomicU64::new(0));
        let deny_create = Arc::new(AtomicBool::new(true));
        let denial = Arc::clone(&deny_create);
        let mut policy = ModelPersistence::<Note>::new()
            .authorize_using(move |_, operation| {
                let denied = denial.load(Ordering::SeqCst) && operation == Operation::Create;
                async move {
                    if denied {
                        Err(laravel::abort(403))
                    } else {
                        Ok(())
                    }
                }
            })
            .mutate_data_before_create_using(|_, mut data| async move {
                let body = format!("{} copy", data["body"].as_str().expect("body"));
                data.insert("body".to_owned(), Value::String(body));
                Ok(data)
            });
        if custom_save {
            policy = policy.save_using(save_note);
        }
        let form = Form::new("settings")
            .subject(selected_article(&selected))
            .persistence(mapping())
            .schema((
                TextInput::new(Article::title),
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .relationship_persistence(policy)
                    .addable(false)
                    .cloneable(true)
                    .schema((
                        TextInput::new(Note::body),
                        Repeater::new("annotations")
                            .relationship(Note::annotations)
                            .schema([TextInput::new(Annotation::content)]),
                    )),
            ));
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
                .with_migrations(migrations())
                .create();
        app.scope(async || {
            let article = Article::create()
                .title("Original")
                .owner("server")
                .await
                .expect("article");
            selected.store(article.id, Ordering::SeqCst);
            let note = article.notes().create().body("First").await.expect("note");
            let child = note
                .annotations()
                .create()
                .content("Nested")
                .await
                .expect("child");
            let other = Article::create()
                .title("Other")
                .owner("other")
                .await
                .expect("other");
            let foreign = other
                .notes()
                .create()
                .body("Foreign")
                .await
                .expect("foreign");

            let response = app.get(PAGE).await;
            let page = response.assert_ok().assert_inertia();
            let state = page
                .prop("page.schema.0.props.state")
                .expect("state")
                .clone();
            let duplicate =
                |state| common::call("settings.notes", "clone", json!({"item": "0"}), state);
            let forged = common::holding(state.clone(), json!({"notes.0._record": foreign.id}));
            app.post(METHODS)
                .json(duplicate(forged))
                .await
                .assert_not_found();
            let response = app
                .post(METHODS)
                .json(duplicate(state.clone()))
                .await
                .assert_ok()
                .json();
            let changes = &response["state"];
            let copy = changes["notes"][1].as_str().expect("copy");
            let nested = changes[format!("notes.{copy}.annotations")][0]
                .as_str()
                .expect("nested");
            assert_ne!(copy, "0");
            assert_ne!(nested, "0");
            assert!(changes[format!("notes.{copy}._record")].is_null());
            assert!(changes[format!("notes.{copy}.annotations.{nested}._record")].is_null());
            assert_eq!(
                changes[format!("notes.{copy}.annotations.{nested}.content")],
                "Nested"
            );

            let mut state = common::holding(state, changes.clone());
            state["title"] = json!("Saved");
            let submit = common::submit(state);
            app.post(METHODS)
                .json(submit.clone())
                .await
                .assert_forbidden();
            assert_eq!(
                Article::find_or_fail(article.id)
                    .await
                    .expect("article")
                    .title,
                "Original"
            );
            assert_eq!(article.notes().count().await.expect("notes"), 1);

            deny_create.store(false, Ordering::SeqCst);
            app.post(METHODS).json(submit).await.assert_submitted();
            let created = article
                .notes()
                .filter(Note::id.ne(note.id))
                .first_or_fail()
                .await
                .expect("copy");
            assert_eq!(
                Note::find_or_fail(note.id).await.expect("original").body,
                "First"
            );
            assert_eq!(created.body, "First copy");
            let nested = created
                .annotations()
                .first_or_fail()
                .await
                .expect("new child");
            assert_ne!(nested.id, child.id);
            assert_eq!(nested.content, "Nested");
            assert_eq!(
                Annotation::find_or_fail(child.id)
                    .await
                    .expect("original")
                    .note_id,
                note.id
            );
        })
        .await;
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one save/reload workflow checks ordering and rollback against the same records"
)]
async fn persistence_retains_related_row_order_and_rolls_it_back_on_denial() {
    for custom_save in [false, true] {
        let selected = Arc::new(AtomicU64::new(0));
        let editing = Arc::clone(&selected);
        let deny_delete = Arc::new(AtomicBool::new(false));
        let denial = Arc::clone(&deny_delete);
        let mut policy = ModelPersistence::<Note>::new().authorize_using(move |_, operation| {
            let denied = denial.load(Ordering::SeqCst) && operation == Operation::Delete;
            async move {
                if denied {
                    Err(laravel::abort(403))
                } else {
                    Ok(())
                }
            }
        });
        if custom_save {
            policy = policy.save_using(save_note);
        }
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([
                Form::new("settings")
                    .subject(Subject::of::<Article>().resolve_using(move |_| {
                        let selected = editing.load(Ordering::SeqCst);
                        async move { Article::find_or_fail(selected).await }
                    }))
                    .persistence(mapping())
                    .schema((
                        TextInput::new(Article::title),
                        Repeater::new("notes")
                            .relationship(Article::notes)
                            .relationship_persistence(policy)
                            .order_column(Note::position)
                            .submit_using(|_, mut value: Value| async move {
                                value.as_array_mut().expect("submitted items").reverse();
                                Ok(value)
                            })
                            .schema([TextInput::new(Note::body), TextInput::new(Note::position)]),
                    )),
            ])])])
            .with_migrations(migrations())
            .create();
        app.scope(async || {
            let article = Article::create()
                .title("Original")
                .owner("server")
                .await
                .expect("article");
            selected.store(article.id, Ordering::SeqCst);
            let first = article
                .notes()
                .create()
                .body("First")
                .position(30)
                .await
                .expect("first");
            let second = article
                .notes()
                .create()
                .body("Second")
                .position(10)
                .await
                .expect("second");
            let removed = article
                .notes()
                .create()
                .body("Removed")
                .position(20)
                .await
                .expect("removed");
            let response = app.get(PAGE).await;
            let page = response.assert_ok().assert_inertia();
            let state = page.prop("page.schema.0.props.state").expect("state");
            assert_eq!(state["notes.0._record"], second.id);
            assert_eq!(state["notes.2._record"], first.id);
            page.equals(
                "page.schema.0.props.localItems",
                json!({"limit": 500, "fields": {"notes": {"limit": 100, "mode": "existing"}}}),
            );
            app.post(METHODS)
                .json(common::submit(json!({
                    "title": "Saved", "notes": ["second", "new", "first"],
                    "notes.first._record": first.id, "notes.first.body": "First edited", "notes.first.position": "99",
                    "notes.new.body": "New", "notes.new.position": "88",
                    "notes.second._record": second.id, "notes.second.body": "Second", "notes.second.position": "77"
                })))
                .await
                .assert_submitted();
            assert!(Note::query().find(removed.id).await.expect("query").is_none());
            let response = app.get(PAGE).await;
            let page = response.assert_ok().assert_inertia();
            let state = page.prop("page.schema.0.props.state").expect("state");
            assert_eq!(state["notes.0.body"], "First edited");
            assert_eq!(state["notes.1.body"], "New");
            assert_eq!(state["notes.2.body"], "Second");
            deny_delete.store(true, Ordering::SeqCst);
            app.post(METHODS)
                .json(common::submit(json!({
                    "title": "Must roll back", "notes": ["second", "first"],
                    "notes.second._record": second.id, "notes.second.body": "Second", "notes.second.position": "66",
                    "notes.first._record": first.id, "notes.first.body": "First", "notes.first.position": "55"
                })))
                .await
                .assert_status(403);
            assert_eq!(Article::find_or_fail(article.id).await.expect("article").title, "Saved");
            let notes = article
                .notes()
                .order_by(Note::position.asc())
                .get()
                .await
                .expect("notes");
            assert_eq!(
                notes.iter().map(|note| note.body.as_str()).collect::<Vec<_>>(),
                ["First edited", "New", "Second"]
            );
            assert_eq!(notes.iter().map(|note| note.position).collect::<Vec<_>>(), [1, 2, 3]);
        })
        .await;
    }
}

#[laravel::test]
async fn filtered_sibling_repeaters_only_delete_originally_matching_records() {
    for reverse in [false, true] {
        let selected = Arc::new(AtomicU64::new(0));
        let notes = |path, drafts| {
            Repeater::new(path)
                .relationship(Article::notes)
                .relationship_persistence(ModelPersistence::<Note>::new().modify_records_using(
                    move |records| {
                        records
                            .into_iter()
                            .filter(|note| (note.body == "Draft") == drafts)
                            .collect()
                    },
                ))
                .schema([TextInput::new(Note::body)])
        };
        let mut fields = [notes("drafts", true), notes("published", false)];
        if reverse {
            fields.reverse();
        }
        let form = Form::new("settings")
            .subject(selected_article(&selected))
            .persistence(mapping())
            .schema(fields);
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
                .with_migrations(migrations())
                .create();
        app.scope(async || {
            let article = Article::create()
                .title("Original")
                .owner("server")
                .await
                .expect("article");
            selected.store(article.id, Ordering::SeqCst);
            let draft = article.notes().create().body("Draft").await.expect("draft");
            article
                .notes()
                .create()
                .body("Removed")
                .await
                .expect("published");
            app.post(METHODS)
                .json(common::submit(json!({
                    "drafts": ["old", "new"], "drafts.old._record": draft.id,
                    "drafts.old.body": "Moved", "drafts.new.body": "New", "published": []
                })))
                .await
                .assert_submitted();
            let saved = article
                .notes()
                .order_by(Note::id.asc())
                .get()
                .await
                .expect("notes");
            assert_eq!(saved.len(), 2);
            assert_eq!(saved[0].id, draft.id);
            assert_eq!(saved[0].body, "Moved");
            assert_eq!(saved[1].body, "New");
        })
        .await;
    }
}

#[laravel::test]
async fn a_wrong_model_order_column_is_a_configuration_error() {
    let form = Form::new("settings")
        .persistence(mapping())
        .schema([Repeater::new("notes")
            .relationship(Article::notes)
            .order_column(Article::id)
            .schema([TextInput::new(Note::body)])]);
    let error =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create()
            .boot()
            .await
            .expect_err("wrong model");
    assert!(
        error
            .to_string()
            .contains("order_column() needs a column of the relationship's related model")
    );
}

#[laravel::test]
async fn persistence_rejects_primary_key_order_columns() {
    let form = Form::new("settings").persistence(mapping()).schema((
        TextInput::new(Article::title),
        Repeater::new("notes")
            .relationship(Article::notes)
            .order_column(Note::id)
            .schema([TextInput::new(Note::body)]),
    ));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        Note::create()
            .article_id(article.id)
            .body("Original")
            .await
            .expect("note");
        app.post(METHODS)
            .json(common::submit(
                json!({"title": "Invalid", "notes": ["new"], "notes.new.body": "Invalid"}),
            ))
            .await
            .assert_status(500);
        assert_eq!(Article::query().count().await.expect("articles"), 1);
        assert_eq!(
            Note::query().first_or_fail().await.expect("note").body,
            "Original"
        );
    })
    .await;
}

#[laravel::test]
async fn persistence_replaces_values_for_the_same_column_without_running_replaced_callbacks() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .persistence(
                ModelPersistence::<Article>::new()
                    .authorize_using(|_, _| async { Ok(()) })
                    .value(Article::owner, |_: Context| async {
                        Err::<String, _>(laravel::Error::msg("replaced value callback"))
                    })
                    .value(Article::title, "Superseded title".to_owned())
                    .value(Article::owner, "server".to_owned())
                    .value(Article::title, |_: Context| async {
                        Ok("Server title".to_owned())
                    }),
            )
            .schema([TextInput::new("headline").attribute(Article::title)]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        app.post(METHODS)
            .json(common::submit(
                json!({"headline": "Browser title", "owner": "forged"}),
            ))
            .await
            .assert_submitted();
        assert_eq!(Article::query().count().await.expect("count"), 1);
        let article = Article::query()
            .first()
            .await
            .expect("query")
            .expect("article");
        assert_eq!(article.owner, "server");
        assert_eq!(article.title, "Server title");
    })
    .await;
}

#[middleware]
async fn enclosing_transaction(request: Request, next: Next) -> laravel::Result<Response> {
    let rollback = request.header("x-rollback").is_some();
    db::default_connection()?
        .transaction(async |_| {
            let response = next.run(request).await;
            if rollback {
                return Err(laravel::abort(409));
            }
            Ok(response)
        })
        .await
}

#[laravel::test]
async fn a_failed_after_save_hook_does_not_invite_another_insert() {
    for deferred in [false, true] {
        let mut panel =
            Panel::new("admin").pages([Page::new("settings").content([Form::new("settings")
                .persistence(mapping().after_save(|_| async {
                    Err(io::Error::other("private continuation failure").into())
                }))
                .schema([TextInput::new(Article::title)])])]);
        if deferred {
            panel = panel.middleware(enclosing_transaction);
        }
        let app = common::configure([panel])
            .with_migrations(migrations())
            .create();
        app.scope(async || {
            let response = app
                .post(METHODS)
                .json(common::submit(json!({"title":"Saved"})))
                .await;
            assert_eq!(
                Article::query().count().await.expect("committed article"),
                1
            );
            if deferred {
                response.assert_submitted().assert_reported::<io::Error>();
            } else {
                response
                    .assert_ok()
                    .assert_exact_json(json!({"result":null,"savedWithoutReload":true}))
                    .assert_reported::<db::AfterCommitError>();
            }
        })
        .await;
    }
}

#[laravel::test]
async fn a_direct_form_reports_a_failed_after_save_hook_without_rolling_back_the_insert() {
    let form = Form::new("settings")
        .submit_directly(true)
        .persistence(mapping().after_save(|_| async {
            Err(InvalidInput::new().with("title", "Already saved.").into())
        }))
        .schema([TextInput::new(Article::title)]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.post(PAGE)
        .header("X-Filament-Form", "settings")
        .json(json!({"title":"Saved"}))
        .await
        .assert_status(500)
        .assert_reported::<db::AfterCommitError>();
    app.assert_database_count("persisted_articles", 1).await;
}

#[laravel::test]
async fn persistence_defers_continuation_until_the_outermost_commit() {
    let continued = Arc::new(AtomicU64::new(0));
    let continuation = Arc::clone(&continued);
    let app = common::configure([Panel::new("admin")
        .middleware(enclosing_transaction)
        .pages([Page::new("settings").content([Form::new("settings")
            .persistence(
                ModelPersistence::<Article>::new()
                    .authorize_using(|_, _| async { Ok(()) })
                    .value(Article::owner, "server".to_owned())
                    .after_save(move |context: Context| {
                        let continuation = Arc::clone(&continuation);
                        async move {
                            continuation.store(
                                context.subject::<Article>()?.expect("saved root").id,
                                Ordering::SeqCst,
                            );
                            Ok(())
                        }
                    }),
            )
            .schema([TextInput::new("headline").attribute(Article::title)])])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        for commit in [false, true] {
            let request = app
                .post(METHODS)
                .json(common::submit(json!({"headline": "Awaiting commit"})));
            if commit {
                request.await.assert_submitted();
            } else {
                request
                    .header("x-rollback", "true")
                    .await
                    .assert_status(409);
                assert_eq!(continued.load(Ordering::SeqCst), 0);
                assert_eq!(
                    Article::query()
                        .count()
                        .await
                        .expect("count after rollback"),
                    0
                );
            }
        }
        assert_ne!(continued.load(Ordering::SeqCst), 0);
        assert_eq!(Article::query().count().await.expect("count"), 1);
        Article::find_or_fail(continued.load(Ordering::SeqCst))
            .await
            .expect("committed root");
    })
    .await;
}

#[laravel::test]
async fn persistence_rejects_records_from_another_database_connection() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(|_| async {
                Article::query().connection("tenant").first_or_fail().await
            }))
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema([TextInput::new("headline").attribute(Article::title)]),
    ])])])
    .with_config(|config, _| {
        config.database.connections.insert(
            "tenant".to_owned(),
            ConnectionConfig::new("sqlite::memory:"),
        );
    })
    .create();
    app.scope(async || {
        db::connection("tenant")
            .expect("tenant connection")
            .schema()
            .create("persisted_articles", |table| {
                table.id();
                table.string("title");
                table.string("owner");
            })
            .await
            .expect("tenant articles");
        let original = Article::query()
            .connection("tenant")
            .create()
            .title("Tenant title")
            .owner("tenant")
            .await
            .expect("tenant article");
        app.post(METHODS)
            .json(common::submit(json!({"headline": "Outside transaction"})))
            .await
            .assert_status(500);
        assert_eq!(
            Article::query()
                .connection("tenant")
                .find_or_fail(original.id)
                .await
                .expect("tenant article")
                .title,
            "Tenant title"
        );
    })
    .await;
}

#[laravel::test]
async fn native_field_constructors_infer_typed_attributes_and_fill_without_submitting() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let options = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("edit")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema([Section::new("Editor").state_path("editor").schema((
                ApplicationField::new(Article::title),
                TextInput::new(Article::owner).submitted(false),
            ))]),
        Form::new("note")
            .persistence(ModelPersistence::<Note>::new().authorize_using(|_, _| async { Ok(()) }))
            .schema((
                Select::new(Note::article_id).options(move |_: Context| {
                    let selected = options.load(Ordering::SeqCst);
                    async move { Ok(vec![SelectOption::new(selected.to_string(), "Article")]) }
                }),
                TextInput::new(Note::body),
            )),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("Server owner")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({"editor.title": "Original", "editor.owner": "Server owner"}),
        );
        app.post(METHODS)
            .json(common::submit_to("edit", json!({
                "editor.title": "Changed", "editor.owner": "Forged", "owner": "Forged", "id": 999
            })))
            .await
            .assert_submitted();
        let changed = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(changed.title, "Changed");
        assert_eq!(changed.owner, "Server owner");
        app.post(METHODS)
            .json(common::submit_to(
                "note",
                json!({
                    "article_id": article.id.to_string(), "body": "Typed numeric assignment"
                }),
            ))
            .await
            .assert_submitted();
        let note = Note::query().first().await.expect("query").expect("note");
        assert_eq!(note.article_id, article.id);
        assert_eq!(note.body, "Typed numeric assignment");
    })
    .await;
}

#[laravel::test]
async fn persistence_freezes_the_validated_dynamic_schema_before_projection_and_transforms() {
    let requested = Arc::new(AtomicBool::new(false));
    let resolving = Arc::clone(&requested);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings").persistence(mapping()).schema((
            TextInput::new("driver").submitted(false),
            TextInput::new("mode").submit_using(|_, _| async { Ok(json!("hidden")) }),
            Section::new("Dynamic").schema(move |context: Context| {
                assert!(
                    resolving.load(Ordering::SeqCst),
                    "schemas must not run at startup"
                );
                async move {
                    Ok(
                        if context.get_string("driver").as_deref() == Some("shown")
                            && context.get_string("mode").as_deref() == Some("shown")
                        {
                            vec![TextInput::new(Article::title).required(true)]
                        } else {
                            Vec::new()
                        },
                    )
                }
            }),
            Repeater::new("notes").relationship(Article::notes).schema((
                TextInput::new("driver").submitted(false),
                Section::new("Per item").schema(|context: Context| async move {
                    context.subject::<Note>()?;
                    context.parent_subject::<Article>()?;
                    Ok(
                        if context.get_string("driver").as_deref() == Some("alias") {
                            [TextInput::new("caption")
                                .attribute(Note::body)
                                .required(true)]
                        } else {
                            [TextInput::new(Note::body).required(true)]
                        },
                    )
                }),
            )),
        )),
    ])])])
    .with_migrations(migrations())
    .create();
    requested.store(true, Ordering::SeqCst);
    app.scope(async || {
        app.post(METHODS).json(common::submit(json!({
            "driver": "shown", "mode": "shown", "title": "Validated branch", "notes": ["alias", "native"],
            "notes.alias.driver": "alias", "notes.alias.caption": "First", "notes.native.driver": "native", "notes.native.body": "Second"
        }))).await.assert_submitted();
        let article = Article::query().first().await.expect("query").expect("article");
        assert_eq!(article.title, "Validated branch");
        let notes = Note::query().order_by(Note::id.asc()).get().await.expect("notes");
        assert_eq!(notes.len(), 2);
        assert_eq!(notes[0].body, "First");
        assert_eq!(notes[1].body, "Second");
    }).await;
}

fn dynamic_notes(policy: Arc<AtomicBool>) -> Section {
    let notes = ModelPersistence::<Note>::new().authorize_using(move |_, operation| {
        let denied = policy.load(Ordering::SeqCst);
        async move {
            if denied && operation == Operation::Read {
                return Err(laravel::abort(403));
            }
            Ok(())
        }
    });
    let repeater = Repeater::new("notes")
        .relationship(Article::notes)
        .relationship_persistence(notes)
        .order_column(Note::position)
        .schema([TextInput::new(Note::body)
            .disabled(true)
            .fill_using(|_, body| async move {
                Ok(json!(body.as_str().expect("body").to_uppercase()))
            })])
        .submit_using(|_, items: Value| async move {
            assert_eq!(items, json!([]), "only deliberate clear submits notes");
            Ok(items)
        });
    Section::new("Editor")
        .subject(Subject::of::<Article>())
        .schema(move |context: Context| {
            let repeater = repeater.clone();
            async move {
                assert!(context.subject::<Article>()?.is_none());
                if context.get_string("mode").as_deref() != Some("show") {
                    return Ok(Vec::new());
                }
                Ok(vec![Component::from(repeater)])
            }
        })
}

#[laravel::test]
async fn revealing_an_owned_collection_loads_stored_rows_and_only_an_explicit_list_replaces_them() {
    let deny = Arc::new(AtomicBool::new(false));
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .protect_against_conflicts(true)
            .subject(
                Subject::of::<Article>()
                    .resolve_using(|_| async { Article::query().first_or_fail().await }),
            )
            .persistence(mapping())
            .schema((
                TextInput::new(Article::title),
                TextInput::new("mode")
                    .default("hide")
                    .live(true)
                    .submitted(false),
                dynamic_notes(Arc::clone(&deny)),
            )),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let opened = edit(&app).await;
        let last = article
            .notes()
            .create()
            .body("Last")
            .position(2)
            .await
            .expect("last");
        let first = article
            .notes()
            .create()
            .body("First")
            .position(1)
            .await
            .expect("first");
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({"title":"Original", "mode":"hide"}),
        );
        let unseen = opened(json!({"mode":"show", "title":"Original", "notes":[]}));
        let mut update = common::update("mode", &unseen["state"]);
        update["editBaseline"] = unseen["editBaseline"].clone();
        let response = app.post(METHODS).json(update).await.assert_ok().json();
        assert!(response.get("editBaseline").is_none());
        app.post(METHODS)
            .json(unseen)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(article.notes().count().await.expect("notes"), 2);

        let state = json!({"mode":"show", "title":"Edited"});
        let mut submit = edit(&app).await(state.clone());
        submit["updated"] = json!(["mode"]);
        submit["old"] = json!({"mode":"hide"});
        app.post(METHODS).json(submit).await.assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Edited"
        );
        assert_eq!(article.notes().count().await.expect("notes"), 2);

        deny.store(true, Ordering::SeqCst);
        app.post(METHODS)
            .json(common::update("mode", &state))
            .await
            .assert_status(403);
        deny.store(false, Ordering::SeqCst);
        let mut update = common::update("mode", &state);
        let mut clear = edit(&app).await(json!({"mode":"show", "title":"Edited", "notes":[]}));
        app.post(METHODS)
            .json(clear.clone())
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(article.notes().count().await.expect("notes"), 2);
        update["editBaseline"] = clear["editBaseline"].clone();
        let revealed = app.post(METHODS).json(update).await;
        revealed.assert_ok().assert_json_path(
            "state",
            json!({
                "notes":["0", "1"], "notes.0._record":first.id, "notes.0.body":"FIRST",
                "notes.1._record":last.id, "notes.1.body":"LAST"
            }),
        );
        clear["editBaseline"] = revealed.json()["editBaseline"].clone();
        app.post(METHODS).json(clear).await.assert_submitted();
        assert_eq!(article.notes().count().await.expect("notes"), 0);
    })
    .await;
}

#[laravel::test]
async fn a_helper_sharing_a_repeater_path_keeps_the_owned_rows_in_either_order() {
    for (helper_first, submit_helper) in
        [(true, false), (false, false), (true, true), (false, true)]
    {
        let editor = Section::new("Editor").schema(move |context: Context| async move {
            if context.get_string("mode").as_deref() != Some("show") {
                return Ok(Vec::new());
            }
            let mapped = Component::from(
                Repeater::new("notes")
                    .key("mapped")
                    .relationship(Article::notes)
                    .schema([TextInput::new(Note::body)]),
            );
            let helper = Component::from(
                Repeater::new("notes")
                    .key("helper")
                    .submitted(submit_helper)
                    .schema([TextInput::new("body").submitted(false)]),
            );
            Ok(if helper_first {
                vec![helper, mapped]
            } else {
                vec![mapped, helper]
            })
        });
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([
                Form::new("settings")
                    .subject(
                        Subject::of::<Article>()
                            .resolve_using(|_| async { Article::query().first_or_fail().await }),
                    )
                    .persistence(mapping())
                    .protect_against_conflicts(true)
                    .schema((TextInput::new("mode").live(true).submitted(false), editor)),
            ])])])
            .with_migrations(migrations())
            .create();
        app.scope(async || {
            let article = Article::create().title("Original").owner("server").await.expect("article");
            let note = article.notes().create().body("Saved").await.expect("note");
            let response = reveal(&app, "mode", &json!({"mode":"show"})).await;
            assert_eq!(response["state"], json!({
                "notes":["0"], "notes.0._record":note.id, "notes.0.body":"Saved"
            }));
            app.post(METHODS)
                .json(submit_revealed(&response, json!({
                    "mode":"show", "notes":["edited"], "notes.edited._record":note.id, "notes.edited.body":"Edited"
                })))
                .await
                .assert_submitted();
            assert_eq!(article.notes().count().await.expect("notes"), 1);
            assert_eq!(Note::find_or_fail(note.id).await.expect("same note").body, "Edited");
        }).await;
    }
}

#[derive(Clone, Copy)]
enum HiddenHelper {
    Before,
    After,
    Absent,
}

fn hook_reveal_app(placement: HiddenHelper) -> Application {
    let editor = Section::new("Editor").schema(|context: Context| async move {
        if context.get_string("mode").as_deref() != Some("show") {
            return Ok(Vec::new());
        }
        Ok(vec![Component::from(
            Repeater::new("notes")
                .key("mapped")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)]),
        )])
    });
    let helper = Repeater::new("notes")
        .key("helper")
        .hidden(true)
        .submitted(false)
        .schema([TextInput::new("body").default("Helper default")]);
    let mut fields = vec![
        Component::from(
            TextInput::new("mode")
                .default("hide")
                .live(true)
                .submitted(false),
        ),
        editor.into(),
        TextInput::new("trigger")
            .default("wait")
            .live(true)
            .submitted(false)
            .after_state_updated(|context: Context| async move {
                context.set("mode", "show");
                if context.get_string("trigger").as_deref() == Some("replace") {
                    context.set("notes", json!([{"body":"From hook"}]));
                } else if let Some(action @ ("rebuild" | "clear" | "write")) =
                    context.get_string("trigger").as_deref()
                {
                    let mut row = json!({"_record":context.get("notes.mine._record")});
                    if action == "clear" {
                        row["body"] = Value::Null;
                    } else if action == "write" {
                        row["body"] = json!("Written");
                    }
                    context.set("notes", json!({"mine":row}));
                }
                Ok(())
            })
            .into(),
    ];
    match placement {
        HiddenHelper::Before => fields.insert(1, helper.into()),
        HiddenHelper::After => fields.insert(2, helper.into()),
        HiddenHelper::Absent => {}
    }
    common::configure([
        Panel::new("admin").pages([Page::new("settings").content([Form::new("settings")
            .max_items_for_processing(1)
            .protect_against_conflicts(true)
            .subject(
                Subject::of::<Article>()
                    .resolve_using(|_| async { Article::query().first_or_fail().await }),
            )
            .persistence(mapping())
            .schema(fields)])]),
    ])
    .with_migrations(migrations())
    .create()
}

#[laravel::test]
async fn revealing_a_relationship_replaces_an_earlier_hidden_helpers_default_but_not_edits() {
    for placement in [HiddenHelper::Before, HiddenHelper::After] {
        let app = hook_reveal_app(placement);
        app.scope(async || {
            let article = Article::create()
                .title("Original")
                .owner("server")
                .await
                .expect("article");
            let note = article.notes().create().body("Saved").await.expect("note");
            let page = app.get(PAGE).await;
            assert_eq!(
                page.assert_ok()
                    .assert_inertia()
                    .prop("page.schema.0.props.state"),
                Some(&json!({"mode":"hide","trigger":"wait"}))
            );

            let state = json!({"mode":"show","trigger":"wait"});
            let selected = common::holding(
                state.clone(),
                json!({"notes":["mine"], "notes.mine._record":note.id}),
            );
            app.post(METHODS)
                .json(common::update("mode", &selected))
                .await
                .assert_ok()
                .assert_json_path("state", json!({"notes.mine.body":"Saved"}));
            let changes = reveal(&app, "mode", &state).await;
            assert_eq!(
                changes["state"],
                json!({
                    "notes":["0"], "notes.0._record":note.id, "notes.0.body":"Saved"
                })
            );
            let mut state = common::holding(state, changes["state"].clone());
            app.post(METHODS)
                .json(submit_revealed(&changes, state.clone()))
                .await
                .assert_submitted();
            assert_eq!(
                Note::find_or_fail(note.id).await.expect("same note").body,
                "Saved"
            );

            state["notes.0.body"] = json!("Edited");
            let changes = reveal(&app, "mode", &state).await;
            app.post(METHODS)
                .json(submit_revealed(&changes, state))
                .await
                .assert_submitted();
            assert_eq!(
                Note::find_or_fail(note.id).await.expect("same note").body,
                "Edited"
            );
            let response = reveal(&app, "mode", &json!({"mode":"show"})).await;
            let clear = submit_revealed(&response, json!({"mode":"show", "notes":[]}));
            app.post(METHODS).json(clear).await.assert_submitted();
            assert_eq!(article.notes().count().await.expect("notes"), 0);
        })
        .await;
    }
}

#[laravel::test]
async fn a_hook_rebuilding_the_same_row_keeps_omitted_edits_and_honors_explicit_writes() {
    let app = hook_reveal_app(HiddenHelper::Absent);
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let note = article.notes().create().body("Saved").await.expect("note");
        for (action, expected) in [
            ("write", json!("Written")),
            ("clear", Value::Null),
            ("rebuild", json!("Edited")),
        ] {
            let state = json!({
                "mode":"show", "trigger":action, "notes":["mine"],
                "notes.mine._record":note.id, "notes.mine.body":"Edited"
            });
            let response = app
                .post(METHODS)
                .json(common::update("trigger", &state))
                .await
                .assert_ok()
                .json();
            let body = response["state"]
                .get("notes.mine.body")
                .unwrap_or(&state["notes.mine.body"]);
            assert_eq!(body, &expected, "{action}");
        }
    })
    .await;
}

fn partial_write_app() -> Application {
    let editor = Section::new("Editor").schema(|context: Context| async move {
        if context.get_string("mode").as_deref() != Some("show") {
            return Ok(Vec::new());
        }
        Ok(vec![Component::from(
            Repeater::new("notes")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)]),
        )])
    });
    let trigger = TextInput::new("trigger")
        .live(true)
        .submitted(false)
        .after_state_updated(|context: Context| async move {
            context.set("mode", "show");
            let note = Note::query()
                .order_by(Note::id.asc())
                .first_or_fail()
                .await?;
            let row = json!({"_record":note.id});
            match context.get_string("trigger").as_deref() {
                Some("first") => context.set("notes.1.body", "Written"),
                Some("body") => context.set("notes.mine.body", "Written"),
                Some("add") => context.set("notes.added.body", "New note"),
                Some("row") => context.set("notes.mine", row),
                Some("replace") => context.set("notes", json!({"mine":row})),
                Some("clear") => context.set("notes", json!([])),
                _ => unreachable!(),
            }
            Ok(())
        });
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .protect_against_conflicts(true)
        .schema((TextInput::new("mode").submitted(false), trigger, editor));
    common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
        .with_migrations(migrations())
        .create()
}

#[laravel::test]
async fn writing_a_leaf_on_first_reveal_keeps_the_loaded_rows_and_selectors() {
    let app = partial_write_app();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await.expect("article");
        let first = article.notes().create().body("First").await.expect("first");
        let second = article.notes().create().body("Second").await.expect("second");
        let add = json!({"mode":"hide", "trigger":"add"});
        app.post(METHODS).json(common::update("trigger", &add)).await.assert_ok().assert_json_path("state", json!({
            "mode":"show", "notes":["0","1","added"], "notes.0._record":first.id, "notes.0.body":"First",
            "notes.1._record":second.id, "notes.1.body":"Second", "notes.added._record":null, "notes.added.body":"New note"
        }));

        let state = json!({"mode":"hide", "trigger":"first"});
        let response = reveal(&app, "trigger", &state).await;
        assert_eq!(response["state"], json!({
            "mode":"show", "notes":["0","1"], "notes.0._record":first.id, "notes.0.body":"First",
            "notes.1._record":second.id, "notes.1.body":"Written"
        }));
        let mut submit = submit_revealed(&response, state.clone());
        submit["updated"] = json!(["trigger"]);
        app.post(METHODS).json(submit).await.assert_submitted();
        assert_eq!(Note::find_or_fail(second.id).await.expect("second").body, "Second");
        app.post(METHODS).json(submit_revealed(&response, common::holding(state, response["state"].clone()))).await.assert_submitted();
        assert_eq!(article.notes().count().await.expect("notes"), 2);
        assert_eq!(Note::find_or_fail(first.id).await.expect("first").body, "First");
        assert_eq!(Note::find_or_fail(second.id).await.expect("second").body, "Written");
    }).await;
}

#[laravel::test]
async fn partial_writes_when_reopening_a_collection_keep_the_other_rows_and_their_edits() {
    let app = partial_write_app();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let mine = article.notes().create().body("Saved").await.expect("mine");
        let other = article.notes().create().body("Other").await.expect("other");
        for (action, changes) in [
            ("replace", json!({"mode":"show", "notes":["mine"]})),
            ("clear", json!({"mode":"show", "notes":[]})),
            ("body", json!({"mode":"show", "notes.mine.body":"Written"})),
            ("row", json!({"mode":"show"})),
            ("add", json!({"mode":"show", "notes":["other","mine","added"], "notes.added._record":null, "notes.added.body":"New note"})),
        ] {
            let state = json!({
                "mode":"hide", "trigger":action, "notes":["other","mine"],
                "notes.mine._record":mine.id, "notes.mine.body":"Edited",
                "notes.other._record":other.id, "notes.other.body":"Sibling edit"
            });
            let mut update = common::update("trigger", &state);
            update["editBaseline"] = edit(&app).await(state.clone())["editBaseline"].clone();
            let response = app.post(METHODS).json(update).await.assert_ok().json();
            assert_eq!(response["state"], changes, "{action}");
            if matches!(action, "replace" | "clear") {
                assert!(response.get("editBaseline").is_none());
            } else {
                assert!(response["editBaseline"].is_string());
                app.post(METHODS)
                    .json(submit_revealed(&response, common::holding(state, response["state"].clone())))
                    .await
                    .assert_submitted();
                let notes = article.notes().get().await.expect("notes");
                if action == "add" {
                    assert_eq!(notes.len(), 3);
                    assert!(notes.iter().any(|note| note.body == "New note"));
                } else {
                    assert_eq!(notes.len(), 2);
                }
                assert_eq!(
                    Note::find_or_fail(mine.id).await.expect("mine").body,
                    if action == "body" {
                        "Written"
                    } else {
                        "Edited"
                    }
                );
                assert_eq!(
                    Note::find_or_fail(other.id).await.expect("other").body,
                    "Sibling edit"
                );
            }
        }
    })
    .await;
}

#[laravel::test]
async fn a_hook_can_reveal_stored_rows_or_supply_its_own_in_place_of_a_hidden_helper() {
    for placement in [HiddenHelper::Before, HiddenHelper::After] {
        let app = hook_reveal_app(placement);
        app.scope(async || {
            let article = Article::create().title("Original").owner("server").await.expect("article");
            let note = article.notes().create().body("Saved").await.expect("note");
            let state = json!({"mode":"hide", "trigger":"reveal"});
            let response = app.post(METHODS).json(common::update("trigger", &state)).await.assert_ok().json();
            assert_eq!(response["state"], json!({
                "mode":"show", "notes":["0"], "notes.0._record":note.id, "notes.0.body":"Saved"
            }));
            app.post(METHODS).json(edit(&app).await(common::holding(state, response["state"].clone()))).await.assert_submitted();
            assert_eq!(Note::find_or_fail(note.id).await.expect("same note").body, "Saved");

            app.post(METHODS).json(common::update("trigger", &json!({"mode":"hide", "trigger":"replace"}))).await
                .assert_ok().assert_json_path("state", json!({
                    "mode":"show", "notes":["0"], "notes.0._record":null, "notes.0.body":"From hook"
                }));
        }).await;
    }
}

#[laravel::test]
async fn an_action_revealing_a_relationship_keeps_loaded_rows_instead_of_a_populated_helper() {
    let helper = Repeater::new("notes")
        .key("helper")
        .hidden(true)
        .submitted(false)
        .fill_using(|_, _| async { Ok(json!([{"body":"Template"}])) })
        .schema([TextInput::new("body")]);
    let editor = Section::new("Editor").schema(|context: Context| async move {
        if context.get("show") != "yes" {
            return Ok(Vec::new());
        }
        Ok(vec![Component::from(
            Repeater::new("notes")
                .key("mapped")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)]),
        )])
    });
    let reveal =
        Action::new("reveal").action(Method::write(|context, arguments: Value| async move {
            assert_eq!(context.get("notes.0.body"), "Template");
            context.set("show", "yes");
            if let Some(body) = arguments.get("body") {
                context.set("notes.0.body", body.clone());
            }
            Ok(())
        }));
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema((
            TextInput::new("show").submitted(false),
            helper,
            editor,
            reveal,
        ));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await.expect("article");
        let note = article.notes().create().body("Saved").await.expect("note");
        for (arguments, expected) in [(json!({}), "Saved"), (json!({"body":"Written"}), "Written")] {
            app.post(METHODS).json(common::call("settings.reveal", "action", arguments, json!({"show":"no"})))
                .await.assert_ok().assert_json_path("state", json!({
                    "show":"yes", "notes":["0"], "notes.0._record":note.id, "notes.0.body":expected
                }));
        }
    }).await;
}

#[laravel::test]
async fn a_hook_reopening_a_collection_keeps_the_browsers_edits_and_explicit_clear() {
    for placement in [
        HiddenHelper::Before,
        HiddenHelper::After,
        HiddenHelper::Absent,
    ] {
        let app = hook_reveal_app(placement);
        app.scope(async || {
            let article = Article::create()
                .title("Original")
                .owner("server")
                .await
                .expect("article");
            let note = article.notes().create().body("Saved").await.expect("note");
            for clear in [false, true] {
                let state = json!({"mode":"hide", "trigger":"reveal"});
                let shown = reveal(&app, "trigger", &state).await;
                let mut state = common::holding(state, shown["state"].clone());
                assert_eq!(state["notes.0._record"], note.id);
                if clear {
                    state["notes"] = json!([]);
                } else {
                    state["notes"] = json!(["custom"]);
                    state["notes.custom._record"] = json!(note.id);
                    state["notes.custom.body"] = json!("Edited");
                }
                state["mode"] = json!("hide");
                let mut hide = common::update("mode", &state);
                hide["editBaseline"] = shown["editBaseline"].clone();
                let hidden = app.post(METHODS).json(hide).await.assert_ok().json();
                assert!(hidden.get("state").is_none(), "{hidden}");
                state["trigger"] = json!(if clear { "again" } else { "reopen" });
                let mut update = common::update("trigger", &state);
                update["editBaseline"] = shown["editBaseline"].clone();
                let response = app.post(METHODS).json(update).await.assert_ok().json();
                assert_eq!(response["state"], json!({"mode":"show"}));
                assert!(response.get("editBaseline").is_none());
                let mapped = response["schema"]
                    .as_array()
                    .expect("form fields")
                    .iter()
                    .map(|field| &field["schema"][0])
                    .find(|field| field["key"] == "settings.mapped")
                    .expect("revealed repeater");
                if clear {
                    assert!(mapped.get("schema").is_none(), "{mapped}");
                } else {
                    assert_eq!(mapped["schema"][0]["key"], "settings.mapped.custom");
                    assert_eq!(
                        mapped["schema"][0]["schema"][0]["props"]["name"],
                        "notes.custom.body"
                    );
                }
                let state = common::holding(state, response["state"].clone());
                app.post(METHODS)
                    .json(submit_revealed(&shown, state))
                    .await
                    .assert_submitted();
                if clear {
                    assert_eq!(article.notes().count().await.expect("notes"), 0);
                } else {
                    assert_eq!(
                        Note::find_or_fail(note.id).await.expect("same note").body,
                        "Edited"
                    );
                }
            }
        })
        .await;
    }
}

#[laravel::test]
async fn adding_a_row_shared_with_a_hidden_helper_counts_once_towards_the_form_limit() {
    let app = hook_reveal_app(HiddenHelper::Before);
    app.scope(async || {
        Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let state = json!({"mode":"show", "trigger":"wait", "notes":[]});
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings.mapped",
                "add",
                json!({}),
                state.clone(),
            ))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            response["state"]["notes"].as_array().map(Vec::len),
            Some(1),
            "{response}"
        );
        let state = common::holding(state, response["state"].clone());
        let second = app
            .post(METHODS)
            .json(common::call("settings.mapped", "add", json!({}), state))
            .await
            .assert_ok()
            .json();
        assert!(second.get("state").is_none(), "{second}");
    })
    .await;
}

#[laravel::test]
async fn protected_attributes_use_the_owned_record_even_when_a_layout_changes_the_callback_subject()
{
    let other = Subject::of::<Note>().resolve_using(|_| async {
        Note::query()
            .filter(Note::body.eq("Other"))
            .first_or_fail()
            .await
    });
    let body = TextInput::new(Note::body)
        .disabled(true)
        .submitted_when_disabled(true)
        .fill_using(|context: Context, body| async move {
            assert_eq!(
                context.subject::<Note>()?.expect("layout subject").body,
                "Other"
            );
            Ok(body)
        });
    let notes = Repeater::new("notes")
        .relationship(Article::notes)
        .schema([Section::new("Wrapper").subject(other).schema([body])]);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(|_| async {
                Article::query()
                    .filter(Article::title.eq("Original"))
                    .first_or_fail()
                    .await
            }))
            .persistence(mapping())
            .schema((
                TextInput::new("mode").live(true).submitted(false),
                Section::new("Editor").schema(move |context: Context| {
                    let notes = notes.clone();
                    async move {
                        if context.get_string("mode").as_deref() != Some("show") {
                            return Ok(Vec::new());
                        }
                        Ok(vec![Component::from(notes)])
                    }
                }),
            )),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await.expect("article");
        let note = article.notes().create().body("Saved").await.expect("note");
        let other = Article::create().title("Other").owner("server").await.expect("other article");
        other.notes().create().body("Other").await.expect("other note");

        app.post(METHODS)
            .json(common::update("mode", &json!({"mode":"show"})))
            .await
            .assert_ok()
            .assert_json_path("state", json!({"notes":["0"],"notes.0._record":note.id,"notes.0.body":"Saved"}));
        app.post(METHODS)
            .json(common::submit(json!({"mode":"show","notes":["0"],"notes.0._record":note.id,"notes.0.body":"Forged"})))
            .await
            .assert_submitted();
        assert_eq!(Note::find_or_fail(note.id).await.expect("owned note").body, "Saved");
    }).await;
}

#[laravel::test]
async fn malformed_collection_keys_never_turn_into_a_request_to_delete_stored_rows() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(
                Subject::of::<Article>()
                    .resolve_using(|_| async { Article::query().first_or_fail().await }),
            )
            .persistence(mapping())
            .schema([
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .schema([TextInput::new(Note::body)]),
                Repeater::new("helpers")
                    .schema([TextInput::new("name")])
                    .submitted(false),
            ]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let note = article.notes().create().body("Keep").await.expect("note");
        for keys in [
            json!([null]),
            Value::Null,
            json!(""),
            json!({}),
            json!(["bad.key"]),
            json!(["a", "a"]),
            json!(["a", null]),
        ] {
            let state = json!({"notes":keys,"notes.a._record":note.id,"notes.a.body":"Changed"});
            let submitted = app.post(METHODS).json(common::submit(state.clone())).await;
            assert_eq!(article.notes().count().await.expect("notes"), 1, "{keys}");
            submitted.assert_status(422);
            app.post(METHODS)
                .json(common::update("notes", &state))
                .await
                .assert_status(422);
            app.post(METHODS)
                .json(common::submit(json!({"helpers":keys})))
                .await
                .assert_submitted();
        }
        assert_eq!(
            Note::find_or_fail(note.id)
                .await
                .expect("original note")
                .body,
            "Keep"
        );
    })
    .await;
}

#[laravel::test]
async fn revealing_a_nested_collection_keeps_edits_and_loads_only_missing_rows_for_each_parent() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .protect_against_conflicts(true)
            .subject(
                Subject::of::<Article>()
                    .resolve_using(|_| async { Article::query().first_or_fail().await }),
            )
            .persistence(mapping())
            .schema([Repeater::new("notes").relationship(Article::notes).schema(
                |context: Context| async move {
                    let mut fields = vec![Component::from(TextInput::new(Note::body).live(true))];
                    if context.get_string("body").as_deref() == Some("Edited") {
                        fields.push(
                            Section::new("Notes")
                                .subject(Subject::of::<String>())
                                .schema([Repeater::new("annotations")
                                    .relationship(Note::annotations)
                                    .schema([TextInput::new(Annotation::content)])])
                                .into(),
                        );
                    }
                    Ok(fields)
                },
            )]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await.expect("article");
        let first = article.notes().create().body("First").await.expect("first");
        let second = article.notes().create().body("Second").await.expect("second");
        let kept = first.annotations().create().content("Kept").await.expect("kept");
        let edited = second.annotations().create().content("Old").await.expect("edited");
        let mut state = json!({
            "notes":["other", "1"], "notes.other._record":second.id, "notes.other.body":"Edited",
            "notes.other.annotations":["mine"], "notes.other.annotations.mine._record":edited.id,
            "notes.other.annotations.mine.content":"New", "notes.1._record":first.id, "notes.1.body":"Edited"
        });
        let response = reveal(&app, "notes.1.body", &state).await;
        assert_eq!(response["state"], json!({
            "notes.1.annotations":["0"], "notes.1.annotations.0._record":kept.id, "notes.1.annotations.0.content":"Kept"
        }));
        state.as_object_mut().expect("state").extend(response["state"].as_object().expect("changes").clone());
        app.post(METHODS).json(submit_revealed(&response, state)).await.assert_submitted();
        assert_eq!(Annotation::find_or_fail(kept.id).await.expect("kept").content, "Kept");
        assert_eq!(Annotation::find_or_fail(edited.id).await.expect("edited").content, "New");
    }).await;
}

#[laravel::test]
async fn deleting_an_item_deletes_the_children_its_nested_relationship_query_filters_out() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .protect_against_conflicts(true)
            .subject(
                Subject::of::<Article>()
                    .resolve_using(|_| async { Article::query().first_or_fail().await }),
            )
            .persistence(mapping())
            .schema(
                [Repeater::new("notes").relationship(Article::notes).schema([
                    Component::from(TextInput::new(Note::body)),
                    Repeater::new("annotations")
                        .relationship(Note::annotations)
                        .deletable(false)
                        .relationship_persistence(
                            ModelPersistence::<Annotation>::new().modify_query_using(|query| {
                                query.filter(Annotation::content.ne("hidden"))
                            }),
                        )
                        .schema([TextInput::new(Annotation::content)])
                        .into(),
                ])],
            ),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let removed = article
            .notes()
            .create()
            .body("Removed")
            .await
            .expect("removed");
        let kept = article.notes().create().body("Kept").await.expect("kept");
        removed
            .annotations()
            .create()
            .content("shown")
            .await
            .expect("shown");
        let hidden = async |note: &Note| {
            note.annotations()
                .create()
                .content("hidden")
                .await
                .expect("hidden")
        };
        hidden(&removed).await;
        let other = hidden(&kept).await;
        app.post(METHODS)
            .json(edit(&app).await(json!({
                "notes": ["kept", "removed"],
                "notes.kept._record": kept.id, "notes.kept.body": "Kept",
                "notes.kept.annotations": [],
                "notes.removed._record": removed.id, "notes.removed.body": "Removed",
                "notes.removed.annotations": [],
            })))
            .await
            .assert_ok()
            .assert_json_path(
                "errors",
                json!({"notes.removed.annotations": "The items cannot be deleted."}),
            );
        let remove = json!({
            "notes": ["kept"], "notes.kept._record": kept.id, "notes.kept.body": "Kept",
            "notes.kept.annotations": [],
        });
        let stale = edit(&app).await(remove.clone());
        let added = hidden(&removed).await;
        app.post(METHODS)
            .json(stale)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert!(Annotation::find(added.id).await.expect("added").is_some());
        app.post(METHODS)
            .json(edit(&app).await(remove))
            .await
            .assert_submitted();
        let remaining: Vec<u64> = Annotation::query()
            .get()
            .await
            .expect("annotations")
            .into_iter()
            .map(|annotation| annotation.id)
            .collect();
        assert_eq!(remaining, [other.id]);
        assert!(Note::find(removed.id).await.expect("query").is_none());
    })
    .await;
}

#[laravel::test]
async fn reopening_a_nested_collection_keeps_drafts_only_for_the_same_parent_record() {
    let target = TextInput::new("target")
        .integer()
        .submitted(false)
        .live(true)
        .after_state_updated(|context: Context| async move {
            context.set("mode", "show");
            context.set("notes.mine._record", context.get("target"));
            Ok(())
        });
    let notes = Repeater::new("notes")
        .default_items(0_usize)
        .relationship(Article::notes)
        .schema(|context: Context| async move {
            if context.get_string("/mode").as_deref() != Some("show") {
                return Ok(Vec::new());
            }
            Ok(vec![
                Component::from(TextInput::new(Note::body).default("New")),
                Repeater::new("annotations")
                    .default_items(0_usize)
                    .relationship(Note::annotations)
                    .schema([TextInput::new(Annotation::content)])
                    .into(),
            ])
        });
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema((TextInput::new("mode").submitted(false), target, notes));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await.expect("article");
        let first = article.notes().create().body("First").await.expect("first");
        let second = article.notes().create().body("Second").await.expect("second");
        let saved = second.annotations().create().content("Saved").await.expect("annotation");
        let mut state = json!({
            "mode":"hide", "target":first.id, "notes":["mine"], "notes.mine._record":first.id,
            "notes.mine.body":"Draft", "notes.mine.annotations":["draft"],
            "notes.mine.annotations.draft._record":null, "notes.mine.annotations.draft.content":"Draft on first"
        });
        for (target, expected) in [(json!(first.id), json!(["draft"])), (Value::Null, json!([])), (json!(second.id), json!(["0"]))] {
            state["target"] = target;
            let response = app.post(METHODS).json(common::update("target", &state)).await.assert_ok().json();
            let held = common::holding(state.clone(), response["state"].clone());
            assert_eq!(held["notes.mine.annotations"], expected);
            if state["target"] == second.id {
                assert_eq!(held["notes.mine.annotations.0._record"], saved.id);
                assert_eq!(held["notes.mine.annotations.0.content"], "Saved");
                app.post(METHODS).json(common::submit(held)).await.assert_submitted();
                assert_eq!(Annotation::find_or_fail(saved.id).await.expect("annotation").content, "Saved");
            }
        }
    }).await;
}

#[laravel::test]
async fn writing_a_nested_leaf_after_replacing_a_row_keeps_the_selected_records_children() {
    let editor = Section::new("Editor").schema(|context: Context| async move {
        if context.get_string("mode").as_deref() != Some("show") {
            return Ok(Vec::new());
        }
        Ok(vec![Component::from(
            Repeater::new("notes").relationship(Article::notes).schema((
                TextInput::new(Note::body),
                Repeater::new("annotations")
                    .relationship(Note::annotations)
                    .schema([TextInput::new(Annotation::content)]),
            )),
        )])
    });
    let target = TextInput::new("target")
        .integer()
        .submitted(false)
        .live(true)
        .after_state_updated(|context: Context| async move {
            context.set("notes.mine", json!({"_record":context.get("target")}));
            if context.get_string("mode").as_deref() == Some("replace") {
                context.set("notes.mine.annotations", json!({"0":{"content":"Hook"}}));
            } else {
                context.set("notes.mine.annotations.0.content", "Hook");
            }
            context.set("mode", "show");
            Ok(())
        });
    let form = Form::new("settings")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .protect_against_conflicts(true)
        .schema((TextInput::new("mode").submitted(false), target, editor));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await.expect("article");
        let first = article.notes().create().body("First").await.expect("first");
        let second = article.notes().create().body("Second").await.expect("second");
        let alpha = second.annotations().create().content("Alpha").await.expect("alpha");
        let beta = second.annotations().create().content("Beta").await.expect("beta");
        let mut state = json!({
            "mode":"hide", "target":second.id, "notes":["mine"], "notes.mine._record":first.id,
            "notes.mine.body":"Old draft", "notes.mine.annotations":["draft"],
            "notes.mine.annotations.draft._record":null, "notes.mine.annotations.draft.content":"Old draft"
        });
        let shown = reveal(&app, "mode", &json!({"mode":"show"})).await;
        let mut update = common::update("target", &state);
        update["editBaseline"] = shown["editBaseline"].clone();
        let response = app.post(METHODS).json(update).await.assert_ok().json();
        let held = common::holding(state.clone(), response["state"].clone());
        assert_eq!(held["notes.mine.body"], "Second");
        assert_eq!(held["notes.mine.annotations"], json!(["0","1"]));
        assert_eq!(held["notes.mine.annotations.0._record"], alpha.id);
        assert_eq!(held["notes.mine.annotations.1._record"], beta.id);
        assert_eq!(held["notes.mine.annotations.0.content"], "Hook");
        assert_eq!(held["notes.mine.annotations.1.content"], "Beta");

        let mut visible = held;
        visible["notes.mine.annotations.0.content"] = json!("Alpha");
        visible["notes.mine.annotations.1.content"] = json!("Unsaved edit");
        let response = app.post(METHODS).json(common::update("target", &visible)).await.assert_ok().json();
        let updated = common::holding(visible, response["state"].clone());
        assert_eq!(updated["notes.mine.annotations.0.content"], "Hook");
        assert_eq!(updated["notes.mine.annotations.1.content"], "Unsaved edit");

        state["mode"] = json!("replace");
        let replacement = app.post(METHODS).json(common::update("target", &state)).await.assert_ok().json();
        assert_eq!(replacement["state"]["notes.mine.annotations"], json!(["0"]));
        assert_eq!(replacement["state"]["notes.mine.annotations.0._record"], Value::Null);

        state["mode"] = json!("hide");
        let mut submit = submit_revealed(&shown, state);
        submit["updated"] = json!(["target"]);
        app.post(METHODS).json(submit).await.assert_submitted();
        assert_eq!(second.annotations().count().await.expect("annotations"), 2);
        assert_eq!(Annotation::find_or_fail(alpha.id).await.expect("alpha").content, "Hook");
        assert_eq!(Annotation::find_or_fail(beta.id).await.expect("beta").content, "Beta");
    }).await;
}

#[laravel::test]
async fn related_dynamic_schemas_keep_root_helpers_and_original_item_contexts() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .schema((
                TextInput::new("mode").default("shown").submitted(false),
                Repeater::new("notes").relationship(Article::notes).schema(
                    |context: Context| async move {
                        let record = context.subject::<Note>()?;
                        assert!(
                            record.is_some(),
                            "existing selectors establish the child context"
                        );
                        context
                            .parent_subject::<Article>()?
                            .expect("owning article");
                        let mut components = vec![Component::from(
                            TextInput::new("driver").default("native").submitted(false),
                        )];
                        if context.get_string("../../mode").as_deref() == Some("shown") {
                            let field = if context.get_string("driver").as_deref() == Some("alias")
                            {
                                TextInput::new("caption").attribute(Note::body)
                            } else {
                                TextInput::new(Note::body)
                            };
                            components.push(field.required(true).into());
                        }
                        Ok(components)
                    },
                ),
            )),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let first = article
            .notes()
            .create()
            .body("First original")
            .await
            .expect("first note");
        let second = article
            .notes()
            .create()
            .body("Second original")
            .await
            .expect("second note");
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({
                "mode": "shown", "notes": ["0", "1"],
                "notes.0._record": first.id, "notes.0.driver": "native", "notes.0.body": "First original",
                "notes.1._record": second.id, "notes.1.driver": "native", "notes.1.body": "Second original"
            }),
        );
        app.post(METHODS)
            .json(common::submit(json!({
                "mode": "shown", "notes": ["second-browser-key", "first-browser-key"],
                "notes.second-browser-key._record": second.id.to_string(),
                "notes.second-browser-key.driver": "alias", "notes.second-browser-key.caption": "Second changed",
                "notes.first-browser-key._record": first.id,
                "notes.first-browser-key.driver": "native", "notes.first-browser-key.body": "First changed"
            })))
            .await
            .assert_submitted();
        assert_eq!(
            Note::find_or_fail(first.id).await.expect("first note").body,
            "First changed"
        );
        assert_eq!(
            Note::find_or_fail(second.id).await.expect("second note").body,
            "Second changed"
        );
    })
    .await;
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one deletion workflow verifies descendant authorization and transaction rollback"
)]
async fn omitted_items_reconstruct_native_values_and_defaults_before_recursive_deletion() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let denied = Arc::new(AtomicBool::new(true));
    let deleting = Arc::clone(&denied);
    let attempts = Arc::new(AtomicU64::new(0));
    let authorizing = Arc::clone(&attempts);
    let item = Schema::new((
        TextInput::new(Note::body).submitted(false),
        TextInput::new("kind").default("threaded").submitted(false),
        Section::new("Thread")
            .hidden(true)
            .after_header(move |context: Context| {
                let denied = Arc::clone(&deleting);
                let attempts = Arc::clone(&authorizing);
                async move {
                    assert_eq!(context.item_key(), None);
                    assert_eq!(context.item_index(), None);
                    if context.get_string("../../mode").as_deref() != Some("shown")
                        || context.get_string("kind").as_deref() != Some("threaded")
                        || context.get_string("body").as_deref() != Some("Stored thread")
                    {
                        return Ok(Vec::new());
                    }
                    Ok(vec![
                        Section::new("Annotation")
                            .state_path("annotation")
                            .relationship(Note::annotation)
                            .relationship_persistence(
                                ModelPersistence::<Annotation>::new().authorize_using(
                                    move |context: Context, operation| {
                                        let denied = Arc::clone(&denied);
                                        let attempts = Arc::clone(&attempts);
                                        async move {
                                            context.parent_subject::<Note>()?.expect("owning note");
                                            if operation == Operation::Delete {
                                                assert_eq!(
                                                    context
                                                        .get_string("../../../../mode")
                                                        .as_deref(),
                                                    Some("shown")
                                                );
                                                attempts.fetch_add(1, Ordering::SeqCst);
                                                if denied.load(Ordering::SeqCst) {
                                                    return Err(laravel::abort(403));
                                                }
                                            }
                                            Ok(())
                                        }
                                    },
                                ),
                            )
                            .schema([TextInput::new(Annotation::content)]),
                    ])
                }
            }),
    ));
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .protect_against_conflicts(true)
            .schema((
                TextInput::new(Article::title),
                TextInput::new("mode").default("shown").submitted(false),
                Repeater::new("notes").relationship(Article::notes).schema(
                    move |context: Context| {
                        assert!(context.item_key().is_some());
                        assert_eq!(context.item_index(), Some(0));
                        let item = item.clone();
                        async move { Ok(item) }
                    },
                ),
            )),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let note = article
            .notes()
            .create()
            .body("Stored thread")
            .await
            .expect("note");
        let mut annotation = note
            .annotation()
            .create()
            .content("Owned descendant")
            .await
            .expect("annotation");
        app.post(METHODS)
            .json(edit(&app).await(json!({
                "title": "Must roll back", "mode": "shown", "notes": []
            })))
            .await
            .assert_status(403);
        assert_eq!(attempts.load(Ordering::SeqCst), 1);
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Original"
        );
        assert_eq!(Note::query().count().await.expect("notes"), 1);
        assert_eq!(Annotation::query().count().await.expect("annotations"), 1);
        denied.store(false, Ordering::SeqCst);
        let clear = json!({"title": "Committed", "mode": "shown", "notes": []});
        let stale = edit(&app).await(clear.clone());
        annotation
            .update()
            .content("Concurrent edit")
            .await
            .expect("edit");
        app.post(METHODS)
            .json(stale)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(attempts.load(Ordering::SeqCst), 1);
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Original"
        );
        assert_eq!(Note::query().count().await.expect("notes"), 1);
        assert_eq!(
            Annotation::find_or_fail(annotation.id)
                .await
                .expect("annotation")
                .content,
            "Concurrent edit"
        );

        app.post(METHODS)
            .json(edit(&app).await(clear))
            .await
            .assert_submitted();
        assert_eq!(attempts.load(Ordering::SeqCst), 2);
        assert_eq!(Note::query().count().await.expect("notes"), 0);
        assert_eq!(Annotation::query().count().await.expect("annotations"), 0);
    })
    .await;
}

#[laravel::test]
async fn repeater_delete_guards_use_the_related_record_and_parent_for_rendering_and_methods() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .deletable(|context: Context| async move {
                    let record = context.subject::<Note>()?.expect("related note");
                    let parent = context
                        .parent_subject::<Article>()?
                        .expect("owning article");
                    assert_eq!(record.article_id, parent.id);
                    assert_eq!(parent.title, "Article");
                    Ok(record.body != "Locked")
                })
                .schema([TextInput::new(Note::body)])]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Article")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let locked = article
            .notes()
            .create()
            .body("Locked")
            .await
            .expect("locked note");
        let open = article
            .notes()
            .create()
            .body("Open")
            .await
            .expect("open note");
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.schema.0.schema.0.props.deletable", false)
            .equals("page.schema.0.schema.0.schema.1.props.deletable", true);

        let state = json!({
            "notes": ["open-browser", "locked-browser"],
            "notes.open-browser._record": open.id, "notes.open-browser.body": "Locked",
            "notes.locked-browser._record": locked.id, "notes.locked-browser.body": "Open"
        });
        let denied = app
            .post(METHODS)
            .json(common::call(
                "settings.notes",
                "delete",
                json!({ "item": "locked-browser" }),
                state.clone(),
            ))
            .await
            .assert_ok()
            .json();
        assert!(denied.get("state").is_none(), "{denied}");
        let allowed = app
            .post(METHODS)
            .json(common::call(
                "settings.notes",
                "delete",
                json!({ "item": "open-browser" }),
                state,
            ))
            .await
            .assert_ok()
            .assert_json_path("state", json!({ "notes": ["locked-browser"] }))
            .json();
        let items = allowed["nodes"]["settings.notes"]["schema"]
            .as_array()
            .expect("remaining notes");
        assert_eq!(items.len(), 1);
        assert_eq!(items[0]["key"], "settings.notes.locked-browser");
        assert_eq!(items[0]["props"]["deletable"], false);
    })
    .await;
}

#[laravel::test]
async fn saving_rejects_dropping_an_item_deletable_protects_or_reordering_past_reorderable_false() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(selected_article(&editing))
            .persistence(mapping())
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .order_column(Note::position)
                .deletable(
                    |context: Context| async move { Ok(context.get("body") != json!("locked")) },
                )
                .reorderable(false)
                .schema([TextInput::new(Note::body)])]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Article")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let mut notes = Vec::new();
        for (position, body) in [(1, "locked"), (2, "first"), (3, "second")] {
            notes.push(
                article
                    .notes()
                    .create()
                    .body(body)
                    .position(position)
                    .await
                    .expect("note"),
            );
        }
        let [locked, first, second] = &notes[..] else {
            unreachable!()
        };
        let submit = |records: &[&Note]| {
            let mut state = json!({ "notes": records.iter().map(|note| note.body.clone()).collect::<Vec<_>>() });
            for note in records {
                state[format!("notes.{}._record", note.body)] = json!(note.id);
                state[format!("notes.{}.body", note.body)] = json!(note.body);
            }
            app.post(METHODS).json(common::submit(state))
        };
        let bodies = async || {
            article
                .notes()
                .order_by(Note::position.asc())
                .get()
                .await
                .expect("notes")
                .into_iter()
                .map(|note| note.body)
                .collect::<Vec<_>>()
        };

        submit(&[first, second])
            .await
            .assert_ok()
            .assert_json_path("errors.notes", json!("The items cannot be deleted."));
        submit(&[locked, second, first])
            .await
            .assert_ok()
            .assert_json_path("errors.notes", json!("The items cannot be reordered."));
        assert_eq!(bodies().await, ["locked", "first", "second"]);

        submit(&[locked, second]).await.assert_submitted();
        assert_eq!(bodies().await, ["locked", "second"]);
    })
    .await;
}

#[laravel::test]
async fn collection_transforms_can_reorder_items_with_dynamic_schemas() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings").persistence(mapping()).schema((
            TextInput::new(Article::title),
            Repeater::new("notes")
                .relationship(Article::notes)
                .schema([Section::new("Dynamic")
                    .schema(|_: Context| async { Ok([TextInput::new(Note::body)]) })])
                .submit_using(|_, mut value: Value| async move {
                    value.as_array_mut().expect("submitted items").reverse();
                    Ok(value)
                }),
        )),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        app.post(METHODS)
            .json(common::submit(json!({
                "title": "Transformed", "notes": ["first", "second"],
                "notes.first.body": "First", "notes.second.body": "Second"
            })))
            .await
            .assert_submitted();
        let notes = Note::query()
            .order_by(Note::id.asc())
            .get()
            .await
            .expect("notes");
        assert_eq!(notes.len(), 2);
        assert_eq!(notes[0].body, "Second");
        assert_eq!(notes[1].body, "First");
    })
    .await;
}

#[laravel::test]
async fn transform_created_item_schemas_receive_their_own_key_and_submitted_index() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .schema(|context: Context| async move {
                    assert!(context.item_key().is_some());
                    let name = if context.item_index() == Some(1) {
                        "second"
                    } else {
                        "first"
                    };
                    Ok([TextInput::new(name).attribute(Note::body)])
                })
                .submit_using(|_, mut value: Value| async move {
                    value
                        .as_array_mut()
                        .expect("submitted items")
                        .push(json!({"second": "Created"}));
                    Ok(value)
                })]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let existing = article
            .notes()
            .create()
            .body("Original")
            .await
            .expect("note");
        app.post(METHODS)
            .json(common::submit(json!({
                "notes": ["kept"], "notes.kept._record": existing.id, "notes.kept.first": "Updated"
            })))
            .await
            .assert_submitted();
        let notes = article
            .notes()
            .order_by(Note::id.asc())
            .get()
            .await
            .expect("notes");
        assert_eq!(
            notes
                .iter()
                .map(|note| note.body.as_str())
                .collect::<Vec<_>>(),
            ["Updated", "Created"]
        );
    })
    .await;
}

#[laravel::test]
async fn hidden_relationship_transforms_require_field_opt_ins_for_created_items() {
    let notes = Repeater::new("notes")
        .default_items(0_usize)
        .relationship(Article::notes)
        .hidden(true)
        .submitted_when_hidden(true)
        .schema(|_: Context| async {
            Ok(Schema::new([
                TextInput::new(Note::body).submitted_when_hidden(true),
                TextInput::new(Note::position),
            ]))
        })
        .submit_using(|_, _| async { Ok(json!([{"body": "Created", "position": 42}])) });
    let form = Form::new("settings")
        .persistence(mapping())
        .schema((TextInput::new(Article::title), notes));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();

    app.scope(async || {
        app.post(METHODS)
            .json(common::submit(json!({"title": "Article", "notes": []})))
            .await
            .assert_submitted();
        let note = Note::query().first_or_fail().await.expect("created note");
        assert_eq!(note.body, "Created");
        assert_eq!(note.position, 0);
    })
    .await;
}

#[laravel::test]
async fn transform_created_items_never_borrow_an_existing_records_dynamic_schema() {
    let selected = Arc::new(AtomicU64::new(0));
    let creation_count = Arc::new(AtomicU64::new(0));
    let authorizing = Arc::clone(&creation_count);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(selected_article(&selected))
            .persistence(mapping())
            .schema((
                TextInput::new("mode").default("shown").submitted(false),
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .relationship_persistence(ModelPersistence::<Note>::new().authorize_using(
                        move |context: Context, operation| {
                            let creates = Arc::clone(&authorizing);
                            async move {
                                context
                                    .parent_subject::<Article>()?
                                    .expect("owning article");
                                if operation == Operation::Create {
                                    assert!(context.subject::<Note>()?.is_none());
                                    creates.fetch_add(1, Ordering::SeqCst);
                                }
                                Ok(())
                            }
                        },
                    ))
                    .schema((
                        TextInput::new("kind").default("plain").submitted(false),
                        Section::new("Dynamic").schema(|context: Context| async move {
                            if context.get_string("../../mode").as_deref() != Some("shown") {
                                return Ok(Vec::new());
                            }
                            let field = if context.get_string("kind").as_deref() == Some("alt") {
                                TextInput::new("note").attribute(Note::body)
                            } else {
                                TextInput::new(Note::body)
                            };
                            Ok(vec![field])
                        }),
                    ))
                    .submit_using(|_, mut value: Value| async move {
                        value.as_array_mut().expect("submitted items").insert(
                            0,
                            json!({
                                "_record": null, "body": "Plain", "note": "Injected"
                            }),
                        );
                        Ok(value)
                    }),
            )),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let existing = article
            .notes()
            .create()
            .body("Original note")
            .await
            .expect("note");
        app.post(METHODS)
            .json(common::submit(json!({
                "mode": "shown", "notes": ["existing"], "notes.existing._record": existing.id,
                "notes.existing.kind": "alt", "notes.existing.note": "Existing changed"
            })))
            .await
            .assert_submitted();
        assert_eq!(
            Note::find_or_fail(existing.id)
                .await
                .expect("existing note")
                .body,
            "Existing changed"
        );
        let created = article
            .notes()
            .filter(Note::id.ne(existing.id))
            .first_or_fail()
            .await
            .expect("created note");
        assert_eq!(created.body, "Plain");
        assert_eq!(creation_count.load(Ordering::SeqCst), 1);
    })
    .await;
}

#[laravel::test]
async fn string_only_helpers_do_not_make_an_unsubmitted_native_attribute_writable() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema([
                TextInput::new(Article::title),
                TextInput::new(Article::owner)
                    .key("loaded-owner")
                    .submitted(false),
                TextInput::new("owner").key("helper-owner"),
            ]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("Stored owner")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({
                "title": "Original", "owner": "Stored owner"
            }),
        );
        app.post(METHODS)
            .json(common::submit(json!({
                "title": "Changed", "owner": "Submitted helper"
            })))
            .await
            .assert_submitted();
        let saved = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(saved.title, "Changed");
        assert_eq!(saved.owner, "Stored owner");
    })
    .await;
}

#[laravel::test]
async fn primary_keys_can_fill_when_the_field_is_not_submitted() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .schema([
                TextInput::new(Article::id).submitted(false),
                TextInput::new(Article::title),
            ]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({
                "id": article.id.to_string(), "title": "Original"
            }),
        );
        app.post(METHODS)
            .json(common::submit(json!({"id": "999", "title": "Changed"})))
            .await
            .assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Changed"
        );
        assert_eq!(Article::query().count().await.expect("articles"), 1);
    })
    .await;
}

#[laravel::test]
async fn relationships_beneath_plain_collections_fail_before_subject_or_writing() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .persistence(mapping())
            .schema([
                Repeater::new("groups").schema([Section::new("Dynamic").schema(
                    |_: Context| async {
                        Ok([Section::new("Details")
                            .state_path("details")
                            .relationship(Article::details)
                            .schema([TextInput::new(Details::summary)])])
                    },
                )]),
            ]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        app.post(METHODS)
            .json(common::submit(json!({
                "groups": ["one"], "groups.one.details.summary": "Must not write"
            })))
            .await
            .assert_status(500);
        assert_eq!(Article::query().count().await.expect("articles"), 0);
        assert_eq!(Details::query().count().await.expect("details"), 0);
    })
    .await;
}

#[laravel::test]
async fn persistence_rejects_wrong_model_columns_and_primary_key_writes() {
    for field in [
        TextInput::new(Details::summary),
        TextInput::new(Article::id),
    ] {
        let app = common::configure([Panel::new("admin").pages([Page::new("settings")
            .content([Form::new("settings").persistence(mapping()).schema([field])])])])
        .with_migrations(migrations())
        .create();
        app.scope(async || {
            app.post(METHODS)
                .json(common::submit(
                    json!({ "summary": "Wrong model", "id": "3" }),
                ))
                .await
                .assert_status(500);
            assert_eq!(Article::query().count().await.expect("count"), 0);
        })
        .await;
    }
}

type UniqueCase = (
    &'static str,
    Box<dyn Fn(TextInput, Arc<AtomicU64>) -> TextInput>,
    // Whether "Mine", the subject's own title, then "Taken", another record's, pass.
    [bool; 2],
);

fn unique_cases() -> [UniqueCase; 7] {
    [
        (
            "default",
            Box::new(|field, _| field.unique(Article::title)),
            [true, false],
        ),
        (
            "ignore record off",
            Box::new(|field, _| field.unique(Article::title).unique_ignore_record(false)),
            [false, false],
        ),
        (
            "default off",
            Box::new(|field, _| {
                field
                    .unique(Article::title)
                    .unique_validation_ignores_record_by_default(false)
            }),
            [false, false],
        ),
        (
            "ignore record wins over the default, in either order",
            Box::new(|field, _| {
                field
                    .unique_ignore_record(true)
                    .unique_validation_ignores_record_by_default(false)
                    .unique(Article::title)
            }),
            [true, false],
        ),
        (
            "ignorable replaces the subject",
            Box::new(|field, taken| {
                field
                    .unique(Article::title)
                    .unique_ignorable(move |_context: Context| {
                        let taken = taken.load(Ordering::SeqCst);
                        async move { Article::find(taken).await }
                    })
            }),
            [false, true],
        ),
        (
            "modify rule before unique",
            Box::new(|field, _| {
                field
                    .unique_modify_rule_using(|_context, rule| async move {
                        Ok(rule.filter(Article::owner.ne("Other".to_owned())))
                    })
                    .unique(Article::title)
            }),
            [true, true],
        ),
        (
            "unique again replaces the column",
            Box::new(|field, _| field.unique(Article::title).unique(Article::owner)),
            [true, true],
        ),
    ]
}

#[laravel::test]
async fn unique_ignores_the_record_that_its_settings_choose() {
    for (case, configure, passes) in unique_cases() {
        let selected = Arc::new(AtomicU64::new(0));
        let editing = Arc::clone(&selected);
        let taken_id = Arc::new(AtomicU64::new(0));
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([
                Form::new("settings")
                    .subject(Subject::of::<Article>().resolve_using(move |_| {
                        let selected = editing.load(Ordering::SeqCst);
                        async move { Article::find_or_fail(selected).await }
                    }))
                    .persistence(mapping())
                    .schema([configure(
                        TextInput::new(Article::title),
                        Arc::clone(&taken_id),
                    )]),
            ])])])
            .with_migrations(migrations())
            .create();
        app.scope(async || {
            let taken = Article::create()
                .title("Taken")
                .owner("Other")
                .await
                .expect("article");
            taken_id.store(taken.id, Ordering::SeqCst);
            let article = Article::create()
                .title("Mine")
                .owner("Trusted")
                .await
                .expect("article");
            selected.store(article.id, Ordering::SeqCst);

            for (title, passes) in ["Mine", "Taken"].into_iter().zip(passes) {
                let errors = app
                    .post(METHODS)
                    .json(common::submit(json!({ "title": title })))
                    .await
                    .assert_ok()
                    .json()["errors"]
                    .clone();
                let expected = if passes {
                    Value::Null
                } else {
                    json!({ "title": "The title has already been taken." })
                };
                assert_eq!(errors, expected, "{case}: {title}");
            }
        })
        .await;
    }
}

#[laravel::test]
async fn unique_rejects_an_ignorable_of_another_model() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .persistence(mapping())
            .schema([TextInput::new(Article::title)
                .unique(Article::title)
                .unique_ignorable(|_context: Context| async move { Ok(None::<Details>) })]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        app.post(METHODS)
            .json(common::submit(json!({ "title": "New" })))
            .await
            .assert_status(500);
    })
    .await;
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one form exercises every hook on a repeater and a section"
)]
async fn relationship_hooks_mutate_data_and_filter_records_for_a_repeater_and_a_section() {
    let events = Arc::new(Mutex::new(Vec::new()));
    let log = |event: &'static str| {
        let events = Arc::clone(&events);
        move |context: Context, _: serde_json::Map<String, Value>| {
            let events = Arc::clone(&events);
            async move {
                // A section's context holds a `Details`, which `subject::<Note>()` rejects.
                let text = match context.subject::<Note>() {
                    Ok(note) => note.expect("note").body.clone(),
                    Err(_) => context
                        .subject::<Details>()?
                        .expect("details")
                        .summary
                        .clone(),
                };
                events
                    .lock()
                    .expect("events")
                    .push(format!("{event} {text}"));
                Ok(())
            }
        }
    };
    let deleted = Arc::clone(&events);
    let suffix = |suffix: &'static str| {
        move |_: Context, mut data: serde_json::Map<String, Value>| async move {
            let body = format!("{}{suffix}", data["body"].as_str().unwrap_or_default());
            data.insert("body".to_owned(), Value::String(body));
            Ok(data)
        }
    };
    let notes = ModelPersistence::<Note>::new()
        .modify_query_using(|query| query.filter(Note::body.ne("hidden")))
        .modify_records_using(|records: Vec<Note>| {
            records
                .into_iter()
                .rev()
                .filter(|record| record.body != "skipped")
                .collect()
        })
        .mutate_data_before_fill_using(|_, mut data| async move {
            let body = data["body"].as_str().unwrap_or_default().to_uppercase();
            data.insert("body".to_owned(), Value::String(body));
            Ok(data)
        })
        .mutate_data_before_create_using(suffix(" (new)"))
        .mutate_data_before_save_using(suffix(" (edited)"))
        .after_create(log("created"))
        .after_update(log("updated"))
        .after_delete(move |context| {
            let deleted = Arc::clone(&deleted);
            async move {
                let body = context.subject::<Note>()?.expect("note").body.clone();
                deleted
                    .lock()
                    .expect("events")
                    .push(format!("deleted {body}"));
                Ok(())
            }
        });
    let details = ModelPersistence::<Details>::new()
        .mutate_data_before_create_using(|_, mut data| async move {
            let summary = data["summary"]
                .as_str()
                .unwrap_or_default()
                .trim()
                .to_owned();
            data.insert("summary".to_owned(), Value::String(summary));
            Ok(data)
        })
        .after_create(log("created"));
    let selected = Arc::new(AtomicU64::new(0));
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(selected_article(&selected))
            .persistence(mapping())
            .schema([
                Component::from(TextInput::new(Article::title)),
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .relationship_persistence(notes)
                    .schema([TextInput::new(Note::body)])
                    .into(),
                Section::new("Details")
                    .key("details")
                    .relationship(Article::details)
                    .relationship_persistence(details)
                    .schema([TextInput::new(Details::summary)])
                    .into(),
            ]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let mut created = Vec::new();
        for body in ["first", "hidden", "removed", "skipped"] {
            created.push(article.notes().create().body(body).await.expect("note"));
        }
        let (first, removed, skipped) = (created[0].id, created[2].id, created[3].id);

        let response = app.get(PAGE).await;
        let page = response.assert_ok().assert_inertia();
        let state = page
            .prop("page.schema.0.props.state")
            .map(|state| serde_json::to_value(state).expect("state"))
            .expect("state");
        assert_eq!(state["notes"], json!(["0", "1"]));
        assert_eq!(state["notes.0._record"], json!(removed));
        assert_eq!(state["notes.0.body"], "REMOVED");
        assert_eq!(state["notes.1._record"], json!(first));
        assert_eq!(state["notes.1.body"], "FIRST");

        app.post(METHODS)
            .json(common::submit(json!({
                "title": "Saved",
                "notes": ["first", "new"],
                "notes.first._record": first,
                "notes.first.body": "First",
                "notes.new.body": "Second",
                "details.summary": " Summary ",
            })))
            .await
            .assert_submitted();

        let bodies: Vec<String> = Note::query()
            .order_by(Note::id.asc())
            .get()
            .await
            .expect("notes")
            .into_iter()
            .map(|note| note.body)
            .collect();
        assert_eq!(
            bodies,
            ["First (edited)", "hidden", "skipped", "Second (new)"]
        );
        assert_eq!(
            Details::query()
                .first()
                .await
                .expect("query")
                .expect("details")
                .summary,
            "Summary"
        );
        let mut events = events.lock().expect("events").clone();
        events.sort();
        assert_eq!(
            events,
            [
                "created Second (new)",
                "created Summary",
                "deleted removed",
                "updated First (edited)"
            ]
        );

        // A forged `_record` can't select a record that `modify_records_using()` hides.
        app.post(METHODS)
            .json(common::submit(json!({
                "title": "Forged",
                "notes": ["forged"],
                "notes.forged._record": skipped,
                "notes.forged.body": "Forged",
            })))
            .await
            .assert_status(404);
        assert_eq!(
            Note::find_or_fail(skipped).await.expect("skipped").body,
            "skipped"
        );
        assert_eq!(Note::query().count().await.expect("count"), 4);
    })
    .await;
}

#[laravel::test]
async fn a_failed_hook_or_later_denial_rolls_back_writes_and_hooks_without_running_after_save() {
    for failure in ["update", "create", "delete", "denied"] {
        let events = Arc::new(Mutex::new(Vec::new()));
        let hook = |event: &'static str| {
            let events = Arc::clone(&events);
            move |_: Context| {
                events.lock().expect("events").push(event);
                async move {
                    Article::create().title(event).owner("hook").await?;
                    if failure == event {
                        return Err(laravel::Error::msg("hook failed"));
                    }
                    Ok(())
                }
            }
        };
        let create = hook("create");
        let update = hook("update");
        let policy = ModelPersistence::<Note>::new()
            .authorize_using(move |_, operation| async move {
                if failure == "denied" && operation == Operation::Delete {
                    return Err(laravel::abort(403));
                }
                Ok(())
            })
            .after_update(move |context, _| update(context))
            .after_create(move |context, _| create(context))
            .after_delete(hook("delete"));
        let selected = Arc::new(AtomicU64::new(0));
        let form = Form::new("settings")
            .subject(selected_article(&selected))
            .persistence(mapping().after_save(hook("save")))
            .schema((
                TextInput::new(Article::title),
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .relationship_persistence(policy)
                    .schema([TextInput::new(Note::body)]),
            ));
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
                .with_migrations(migrations())
                .create();
        app.scope(async || {
            let article = Article::create()
                .title("Original")
                .owner("server")
                .await
                .expect("article");
            selected.store(article.id, Ordering::SeqCst);
            let kept = article.notes().create().body("Keep").await.expect("kept");
            article
                .notes()
                .create()
                .body("Remove")
                .await
                .expect("removed");
            app.post(METHODS)
                .json(common::submit(json!({
                    "title": "Changed", "notes": ["kept", "new"], "notes.kept._record": kept.id,
                    "notes.kept.body": "Updated", "notes.new.body": "New"
                })))
                .await
                .assert_status(if failure == "denied" { 403 } else { 500 });

            let expected: &[&str] = match failure {
                "update" => &["update"],
                "create" | "denied" => &["update", "create"],
                _ => &["update", "create", "delete"],
            };
            assert_eq!(events.lock().expect("events").as_slice(), expected);
            assert_eq!(Article::query().count().await.expect("articles"), 1);
            assert_eq!(
                Article::find_or_fail(article.id)
                    .await
                    .expect("article")
                    .title,
                "Original"
            );
            let notes = article
                .notes()
                .order_by(Note::id.asc())
                .get()
                .await
                .expect("notes");
            assert_eq!(
                notes
                    .iter()
                    .map(|note| note.body.as_str())
                    .collect::<Vec<_>>(),
                ["Keep", "Remove"]
            );
        })
        .await;
    }
}
