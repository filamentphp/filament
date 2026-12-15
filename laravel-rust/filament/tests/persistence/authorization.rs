use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};

use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::{ModelPersistence, Operation, Relationship};
use filament::schemas::{Component, Section};
use filament::{Context, Page, Panel, Subject};
use laravel::model::UpdateBuilder;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{Annotation, Article, Details, Note, common, mapping, migrations};
use common::{METHODS, PAGE, Submission};

fn owned_fields() -> Vec<Component> {
    vec![
        TextInput::new(Article::title).into(),
        Section::new("Details")
            .state_path("details")
            .relationship(Article::details)
            .schema([TextInput::new(Details::summary)])
            .into(),
        Repeater::new("notes")
            .relationship(Article::notes)
            .schema([
                Component::from(TextInput::new(Note::body)),
                Section::new("Annotation")
                    .state_path("annotation")
                    .relationship(Note::annotation)
                    .schema([TextInput::new(Annotation::content)])
                    .into(),
            ])
            .into(),
    ]
}

#[laravel::test]
async fn root_authorization_alone_allows_default_nested_creates_updates_and_recursive_deletes() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("create")
            .persistence(mapping())
            .schema(owned_fields()),
        Form::new("edit")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .schema(owned_fields()),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        app.post(METHODS)
            .json(common::submit_to(
                "create",
                json!({
                    "title": "Original", "details.summary": "Summary", "notes": ["new"],
                    "notes.new.body": "Note", "notes.new.annotation.content": "Singular"
                }),
            ))
            .await
            .assert_submitted();
        let article = Article::query().first_or_fail().await.expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let note = article.notes().first_or_fail().await.expect("note");
        let singular = note.annotation().first_or_fail().await.expect("annotation");
        app.get(PAGE).await.assert_ok();
        app.post(METHODS)
            .json(common::submit_to(
                "edit",
                json!({
                    "title": "Updated", "details.summary": "Updated summary", "notes": ["existing"],
                    "notes.existing._record": note.id, "notes.existing.body": "Updated note",
                    "notes.existing.annotation.content": "Updated singular"
                }),
            ))
            .await
            .assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Updated"
        );
        assert_eq!(
            article
                .details()
                .first_or_fail()
                .await
                .expect("details")
                .summary,
            "Updated summary"
        );
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Updated note"
        );
        assert_eq!(
            Annotation::find_or_fail(singular.id)
                .await
                .expect("singular")
                .content,
            "Updated singular"
        );
        app.post(METHODS)
            .json(common::submit_to(
                "edit",
                json!({"title": "Final", "details.summary": "Updated summary", "notes": []}),
            ))
            .await
            .assert_submitted();
        assert_eq!(Note::query().count().await.expect("notes"), 0);
        assert_eq!(Annotation::query().count().await.expect("annotations"), 0);
    })
    .await;
}

async fn custom_note_save(context: Context, input: Value) -> laravel::Result<Note> {
    let parent = context
        .parent_subject::<Article>()?
        .expect("owning article");
    let body = format!("Custom {}", input["body"].as_str().expect("body"));
    if let Some(record) = context.subject::<Note>()? {
        let mut record = (*record).clone();
        UpdateBuilder::new(&mut record)
            .set(Note::body, body)
            .await?;
        Ok(record)
    } else {
        parent.notes().create().body(body).await
    }
}

#[laravel::test]
async fn a_create_that_cannot_be_read_back_returns_only_the_save_confirmation() {
    let persistence = mapping().authorize_using(|_, operation| async move {
        match operation {
            Operation::Create => Ok(()),
            _ => Err(laravel::abort(403)),
        }
    });
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .persistence(persistence)
            .schema([TextInput::new(Article::title)]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        app.post(METHODS)
            .json(common::submit(json!({"title":"Created"})))
            .await
            .assert_ok()
            .assert_exact_json(json!({ "result": null, "savedWithoutReload": true }));
        assert_eq!(Article::query().count().await.expect("articles"), 1);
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
#[expect(
    clippy::too_many_lines,
    reason = "one create/edit boundary checks root read and write denials before allowing the custom child save"
)]
async fn root_denials_protect_all_descendant_writes_despite_permissive_custom_child_persistence() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let saves = Arc::new(AtomicU64::new(0));
    let saving = Arc::clone(&saves);
    let persistence = ModelPersistence::<Article>::new()
        .value(Article::owner, "server".to_owned())
        .authorize_using(|context: Context, operation| async move {
            context.subject::<Article>()?;
            assert!(context.parent_subject::<Article>()?.is_none());
            let denied = match operation {
                Operation::Read => "read",
                Operation::Create => "create",
                Operation::Update => "update",
                Operation::Delete => panic!("a form cannot delete its root"),
            };
            if context.request().header("x-deny") == Some(denied) {
                return Err(laravel::abort(403));
            }
            Ok(())
        });
    let child = ModelPersistence::<Note>::new()
        .authorize_using(|context: Context, _| async move {
            context.subject::<Note>()?;
            Ok(())
        })
        .save_using(move |context, input: Value| {
            saving.fetch_add(1, Ordering::SeqCst);
            custom_note_save(context, input)
        });
    let fields = vec![
        Component::from(TextInput::new(Article::title)),
        Repeater::new("notes")
            .relationship(Relationship::new(Article::notes).persistence(child))
            .schema([TextInput::new(Note::body)])
            .into(),
        Section::new("Details")
            .state_path("details")
            .relationship(Article::details)
            .schema([TextInput::new(Details::summary)])
            .into(),
    ];
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("create")
            .persistence(persistence.clone())
            .schema(fields.clone()),
        Form::new("edit")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(persistence)
            .schema(fields),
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
        let note = article.notes().create().body("Original note").await.expect("note");
        article
            .details()
            .create()
            .summary("Original summary")
            .await
            .expect("details");
        app.get(PAGE).header("x-deny", "read").await.assert_status(403);
        app.post(METHODS)
            .header("x-deny", "create")
            .json(common::submit_to(
                "create",
                json!({
                    "title": "Denied", "notes": ["new"], "notes.new.body": "Denied", "details.summary": "Denied"
                }),
            ))
            .await
            .assert_status(403);
        for values in [
            json!({"title": "Denied", "notes": ["existing", "new"],
                "notes.existing._record": note.id, "notes.existing.body": "Denied", "notes.new.body": "Denied",
                "details.summary": "Denied"}),
            json!({"title": "Denied", "notes": [], "details.summary": "Denied"}),
        ] {
            app.post(METHODS)
                .header("x-deny", "update")
                .json(common::submit_to("edit", values))
                .await
                .assert_status(403);
        }
        assert_eq!(saves.load(Ordering::SeqCst), 0);
        assert_eq!(Article::query().count().await.expect("articles"), 1);
        assert_eq!(
            Article::find_or_fail(article.id).await.expect("article").title,
            "Original"
        );
        assert_eq!(Note::query().count().await.expect("notes"), 1);
        assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Original note");
        assert_eq!(
            article.details().first_or_fail().await.expect("details").summary,
            "Original summary"
        );
        app.post(METHODS)
            .json(common::submit_to(
                "edit",
                json!({
                    "title": "Allowed", "notes": ["existing"], "notes.existing._record": note.id,
                    "notes.existing.body": "Allowed", "details.summary": "Allowed"
                }),
            ))
            .await
            .assert_submitted();
        assert_eq!(saves.load(Ordering::SeqCst), 1);
        assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Custom Allowed");
    })
    .await;
}

#[laravel::test]
async fn optional_child_checks_roll_back_root_and_sibling_writes_for_each_denied_operation() {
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
                Component::from(TextInput::new(Article::title)),
                Section::new("Details")
                    .state_path("details")
                    .relationship(Article::details)
                    .schema([TextInput::new(Details::summary)])
                    .into(),
                Repeater::new("notes")
                    .relationship(Relationship::new(Article::notes).persistence(
                        ModelPersistence::<Note>::new().authorize_using(
                            |context: Context, operation| async move {
                                let denied = match operation {
                                    Operation::Read => "read",
                                    Operation::Create => "create",
                                    Operation::Update => "update",
                                    Operation::Delete => "delete",
                                };
                                if context.request().header("x-deny") == Some(denied) {
                                    return Err(laravel::abort(403));
                                }
                                Ok(())
                            },
                        ),
                    ))
                    .schema([TextInput::new(Note::body)])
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
        let note = article.notes().create().body("Original note").await.expect("note");
        article
            .details()
            .create()
            .summary("Original summary")
            .await
            .expect("details");
        for (operation, values) in [
            (
                "read",
                json!({"notes": ["existing"], "notes.existing._record": note.id, "notes.existing.body": "Denied"}),
            ),
            ("create", json!({"notes": ["new"], "notes.new.body": "Denied"})),
            (
                "update",
                json!({"notes": ["existing"], "notes.existing._record": note.id, "notes.existing.body": "Denied"}),
            ),
            ("delete", json!({"notes": []})),
        ] {
            let mut values = values;
            values["title"] = json!("Must roll back");
            values["details.summary"] = json!("Must roll back");
            app.post(METHODS)
                .header("x-deny", operation)
                .json(common::submit(values))
                .await
                .assert_status(403);
            assert_eq!(
                Article::find_or_fail(article.id).await.expect("article").title,
                "Original"
            );
            assert_eq!(
                article.details().first_or_fail().await.expect("details").summary,
                "Original summary"
            );
            assert_eq!(Note::query().count().await.expect("notes"), 1);
            assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Original note");
        }
    })
    .await;
}

#[laravel::test]
async fn child_custom_saves_without_an_authorizer_do_not_grant_reused_or_standalone_root_policies()
{
    let child = ModelPersistence::<Note>::new().save_using(custom_note_save);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Section::new("Editor").schema(move |context: Context| {
            let child = child.clone();
            async move {
                let form = match context.request().header("x-root") {
                    Some("reused") => Form::new("settings")
                        .persistence(child)
                        .schema([TextInput::new(Note::body)]),
                    Some("standalone") => Form::new("settings")
                        .persistence(ModelPersistence::<Article>::new())
                        .schema([TextInput::new(Article::title)]),
                    _ => Form::new("settings").persistence(mapping()).schema([
                        Component::from(TextInput::new(Article::title)),
                        Repeater::new("notes")
                            .relationship(Relationship::new(Article::notes).persistence(child))
                            .schema([TextInput::new(Note::body)])
                            .into(),
                        Section::new("Details")
                            .state_path("details")
                            .relationship(
                                Relationship::new(Article::details).persistence(
                                    ModelPersistence::new()
                                        .value(Details::summary, "Server summary".to_owned()),
                                ),
                            )
                            .schema([TextInput::new(Details::summary)])
                            .into(),
                    ]),
                };
                Ok(vec![form.into()])
            }
        }),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        for root in [None, Some("reused"), Some("standalone")] {
            let request = app.post(METHODS).json(common::submit(json!({
                "title": "Article", "body": "Not a root", "notes": ["new"], "notes.new.body": "Note",
                "details.summary": "Forged"
            })));
            if let Some(root) = root {
                request
                    .header("x-root", root)
                    .await
                    .assert_status(500)
                    .assert_see("persistence requires explicit authorization");
            } else {
                request.await.assert_submitted();
            }
        }
        assert_eq!(Article::query().count().await.expect("articles"), 1);
        assert_eq!(Note::query().count().await.expect("notes"), 1);
        assert_eq!(Note::query().first_or_fail().await.expect("note").body, "Custom Note");
        assert_eq!(
            Details::query().first_or_fail().await.expect("details").summary,
            "Server summary"
        );
    })
    .await;
}

fn passive_relationship_app(editing: Arc<AtomicU64>) -> Application {
    common::configure([
        Panel::new("admin").pages([Page::new("settings").content([Form::new("settings")
            .subject(
                Subject::of::<Article>().resolve_using(move |context: Context| {
                    let selected = editing.load(Ordering::SeqCst);
                    async move {
                        if context.request().header("x-deny-root").is_some() {
                            return Err(laravel::abort(403));
                        }
                        Article::find_or_fail(selected).await
                    }
                }),
            )
            .submit_using(|context: Context, _: Value| async move {
                context
                    .subject::<Article>()?
                    .expect("application-resolved root");
                Ok(())
            })
            .schema([
                Component::from(TextInput::new(Article::title)),
                Section::new("Ordinary")
                    .key("ordinary")
                    .state_path("ordinary")
                    .relationship(Article::details)
                    .schema([TextInput::new(Details::summary).placeholder(
                        |context: Context| async move {
                            let parent = context
                                .parent_subject::<Article>()?
                                .expect("owning article");
                            let record = context
                                .subject::<Details>()?
                                .expect("related context without persistence");
                            assert_eq!(record.article_id, parent.id);
                            Ok(record.summary.clone())
                        },
                    )])
                    .into(),
                Section::new("Checked")
                    .key("checked")
                    .state_path("checked")
                    .relationship(Relationship::new(Article::details).persistence(
                        ModelPersistence::<Details>::new().authorize_using(
                            |context: Context, operation| async move {
                                assert_eq!(operation, Operation::Read);
                                if context.request().header("x-deny-child").is_some() {
                                    return Err(laravel::abort(403));
                                }
                                Ok(())
                            },
                        ),
                    ))
                    .schema([TextInput::new(Details::summary)])
                    .into(),
            ])])]),
    ])
    .with_migrations(migrations())
    .create()
}

#[laravel::test]
async fn passive_relationships_scope_callbacks_without_automatic_filling_writes_or_root_authorization()
 {
    let selected = Arc::new(AtomicU64::new(0));
    let app = passive_relationship_app(Arc::clone(&selected));

    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        selected.store(article.id, Ordering::SeqCst);
        article
            .details()
            .create()
            .summary("Original summary")
            .await
            .expect("details");
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals(
                "page.schema.0.props.state",
                json!({"title": "", "ordinary.summary": "", "checked.summary": ""}),
            )
            .equals("page.schema.0.schema.1.schema.0.props.placeholder", "Original summary");
        app.get(PAGE).header("x-deny-root", "yes").await.assert_status(403);
        app.get(PAGE).header("x-deny-child", "yes").await.assert_status(403);
        app.post(METHODS)
            .json(common::submit(json!({
                "title": "Not persisted", "ordinary.summary": "Not persisted", "checked.summary": "Not persisted"
            })))
            .await
            .assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id).await.expect("article").title,
            "Original"
        );
        assert_eq!(
            article.details().first_or_fail().await.expect("details").summary,
            "Original summary"
        );
    })
    .await;
}
