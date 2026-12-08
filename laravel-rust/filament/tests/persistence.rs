//! Native root and owned-relationship persistence through the form HTTP API.
#![cfg(feature = "database")]

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};

use filament_laravel::forms::{Form, Repeater, TextInput};
use filament_laravel::persistence::{Operation, Persistence};
use filament_laravel::schema::Component;
use filament_laravel::{Context, Page, Panel};
use laravel::config::database::ConnectionConfig;
use laravel::db;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{HasMany, HasOne, model};
use laravel::testing::prelude::*;

use common::{METHODS, PAGE, Submission};

#[model(table = "persisted_articles")]
struct Article {
    id: u64,
    title: String,
    owner: String,
    #[has_one(foreign_key = "article_id")]
    details: HasOne<Details>,
    #[has_many(foreign_key = "article_id")]
    notes: HasMany<Note>,
}

#[model(table = "persisted_details")]
struct Details {
    id: u64,
    article_id: u64,
    summary: String,
}

#[model(table = "persisted_notes")]
struct Note {
    id: u64,
    article_id: u64,
    body: String,
    #[has_one(foreign_key = "note_id")]
    annotation: HasOne<Annotation>,
}

#[model(table = "persisted_annotations")]
struct Annotation {
    id: u64,
    note_id: u64,
    content: String,
}

fn mapping(deny_delete: Arc<AtomicBool>) -> Persistence<Article> {
    Persistence::new()
        .authorize_using(|_, _| async { Ok(()) })
        .attribute("headline", Article::title)
        .value(Article::owner, "server".to_owned())
        .has_one(
            "details",
            Article::details,
            Persistence::new()
                .authorize_using(|_, _| async { Ok(()) })
                .attribute("summary", Details::summary),
        )
        .has_many(
            "notes",
            Article::notes,
            Persistence::new()
                .attribute("body", Note::body)
                .authorize_using(|context: Context, _| async move {
                    let parent = context.parent_record::<Article>()?.expect("persisted parent");
                    assert_ne!(parent.id, 0);
                    Ok(())
                })
                .has_one(
                    "annotation",
                    Note::annotation,
                    Persistence::new()
                        .attribute("content", Annotation::content)
                        .authorize_using(move |context: Context, operation| {
                            let deny_delete = Arc::clone(&deny_delete);
                            async move {
                                let parent = context.parent_record::<Note>()?.expect("persisted note");
                                assert_ne!(parent.id, 0);
                                if operation == Operation::Delete && deny_delete.load(Ordering::SeqCst) {
                                    return Err(laravel::abort(403));
                                }
                                Ok(())
                            }
                        }),
                ),
        )
}

fn fields(details_disabled: Arc<AtomicBool>) -> Vec<Component> {
    vec![
        TextInput::new("headline").required(true).into(),
        TextInput::new("details.summary")
            .disabled(move |_: Context| {
                let disabled = details_disabled.load(Ordering::SeqCst);
                async move { Ok(disabled) }
            })
            .into(),
        Repeater::new("notes")
            .record_identity(true)
            .schema([
                TextInput::new("body").required(true),
                TextInput::new("annotation.content"),
            ])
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
    let app = common::app([Panel::new("admin").pages([Page::new("settings").schema([
        Form::new("create")
            .persistence(mapping(Arc::clone(&deny_delete)).after_save(move |context: Context| {
                let created = Arc::clone(&created);
                async move {
                    created.store(context.record::<Article>()?.expect("saved record").id, Ordering::SeqCst);
                    Ok(())
                }
            }))
            .schema(fields(Arc::clone(&details_disabled))),
        Form::new("edit")
            .persistence(mapping(Arc::clone(&deny_delete)).record_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .schema(fields(Arc::clone(&details_disabled))),
        Form::new("sibling")
            .persistence(mapping(Arc::clone(&deny_delete)))
            .schema(fields(Arc::clone(&details_disabled))),
        Form::new("data").schema([TextInput::new("headline")]),
    ])])]);
    app.scope(async || {
        let connection = db::default_connection().expect("connection");
        connection
            .schema()
            .create("persisted_articles", |table| {
                table.id();
                table.string("title");
                table.string("owner");
            })
            .await
            .expect("articles");
        connection
            .schema()
            .create("persisted_details", |table| {
                table.id();
                table.foreign_id("article_id").references("persisted_articles");
                table.string("summary");
            })
            .await
            .expect("details");
        connection
            .schema()
            .create("persisted_notes", |table| {
                table.id();
                table.foreign_id("article_id").references("persisted_articles");
                table.string("body");
            })
            .await
            .expect("notes");
        connection
            .schema()
            .create("persisted_annotations", |table| {
                table.id();
                table.foreign_id("note_id").references("persisted_notes");
                table.string("content");
            })
            .await
            .expect("annotations");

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
            .json(common::submit_to(
                "edit",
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
            .json(common::submit_to(
                "edit",
                json!({
                    "headline": "Invalid", "notes": ["a", "b"], "notes.a._record": note.id.to_string(),
                    "notes.a.body": "A", "notes.a.annotation.content": "A", "notes.b._record": note.id.to_string(), "notes.b.body": "B"
                }),
            ))
            .await
            .assert_errors(&["_record"]);
        app.post(METHODS)
            .json(common::submit_to(
                "edit",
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
async fn persistence_defers_continuation_until_the_outermost_commit() {
    let continued = Arc::new(AtomicU64::new(0));
    let continuation = Arc::clone(&continued);
    let app = common::app([Panel::new("admin")
        .middleware(enclosing_transaction)
        .pages([Page::new("settings").schema([Form::new("settings")
            .persistence(
                Persistence::<Article>::new()
                    .authorize_using(|_, _| async { Ok(()) })
                    .attribute("headline", Article::title)
                    .value(Article::owner, "server".to_owned())
                    .after_save(move |context: Context| {
                        let continuation = Arc::clone(&continuation);
                        async move {
                            continuation.store(context.record::<Article>()?.expect("saved root").id, Ordering::SeqCst);
                            Ok(())
                        }
                    }),
            )
            .schema([TextInput::new("headline")])])])]);
    app.scope(async || {
        let connection = db::default_connection().expect("connection");
        connection
            .schema()
            .create("persisted_articles", |table| {
                table.id();
                table.string("title");
                table.string("owner");
            })
            .await
            .expect("articles");
        for commit in [false, true] {
            let request = app
                .post(METHODS)
                .json(common::submit(json!({"headline": "Awaiting commit"})));
            if commit {
                request.await.assert_submitted();
            } else {
                request.header("x-rollback", "true").await.assert_status(409);
                assert_eq!(continued.load(Ordering::SeqCst), 0);
                assert_eq!(Article::query().count().await.expect("count after rollback"), 0);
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
    let app = common::configure([
        Panel::new("admin").pages([Page::new("settings").schema([Form::new("settings")
            .persistence(
                Persistence::<Article>::new()
                    .record_using(|_| async { Article::query().connection("tenant").first_or_fail().await })
                    .authorize_using(|_, _| async { Ok(()) })
                    .attribute("headline", Article::title),
            )
            .schema([TextInput::new("headline")])])]),
    ])
    .with_config(|config, _| {
        config
            .database
            .connections
            .insert("tenant".to_owned(), ConnectionConfig::new("sqlite::memory:"));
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
