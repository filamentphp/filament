use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};

use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::{ModelPersistence, Relationship};
use filament::schemas::{Component, Section};
use filament::{Context, Page, Panel};
use laravel::model::UpdateBuilder;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{Annotation, Article, Details, Note, common, mapping, migrations};
use common::{METHODS, PAGE, Submission};

struct RecoveryTree {
    article: Article,
    details: Details,
    notes: Vec<(Note, Annotation)>,
}

async fn seed_tree(title: &str) -> RecoveryTree {
    let article = Article::create()
        .title(title.to_owned())
        .owner("server".to_owned())
        .await
        .expect("article");
    let details = article
        .details()
        .create()
        .summary(title.to_owned())
        .await
        .expect("details");
    let mut notes = Vec::new();
    for _ in 0..2 {
        let note = article
            .notes()
            .create()
            .body(title.to_owned())
            .await
            .expect("note");
        let annotation = note
            .annotation()
            .create()
            .content(title.to_owned())
            .await
            .expect("annotation");
        notes.push((note, annotation));
    }
    RecoveryTree {
        article,
        details,
        notes,
    }
}

async fn assert_tree(tree: &RecoveryTree) {
    let article = Article::find_or_fail(tree.article.id)
        .await
        .expect("article");
    assert_eq!(article.title, tree.article.title);
    assert_eq!(article.owner, tree.article.owner);
    let details = Details::find_or_fail(tree.details.id)
        .await
        .expect("details");
    assert_eq!(details.article_id, article.id);
    assert_eq!(details.summary, tree.details.summary);
    for (note, annotation) in &tree.notes {
        let stored_note = Note::find_or_fail(note.id).await.expect("note");
        assert_eq!(stored_note.article_id, article.id);
        assert_eq!(stored_note.body, note.body);
        let stored_annotation = Annotation::find_or_fail(annotation.id)
            .await
            .expect("annotation");
        assert_eq!(stored_annotation.note_id, note.id);
        assert_eq!(stored_annotation.content, annotation.content);
    }
}

async fn assert_counts(roots: u64, notes: u64) {
    assert_eq!(Article::query().count().await.expect("articles"), roots);
    assert_eq!(Details::query().count().await.expect("details"), roots);
    assert_eq!(Note::query().count().await.expect("notes"), notes);
    assert_eq!(
        Annotation::query().count().await.expect("annotations"),
        notes
    );
}

fn owned_fields(details: ModelPersistence<Details>) -> Vec<Component> {
    vec![
        TextInput::new(Article::title).into(),
        Repeater::new("notes")
            .relationship(Article::notes)
            .schema([
                Component::from(TextInput::new(Note::body)),
                Section::new("")
                    .state_path("annotation")
                    .relationship(Note::annotation)
                    .schema([TextInput::new(Annotation::content)])
                    .into(),
            ])
            .into(),
        Section::new("")
            .state_path("details")
            .relationship(Relationship::new(Article::details).persistence(details))
            .schema([TextInput::new(Details::summary)])
            .into(),
    ]
}

async fn assert_pending_writes(context: &Context) {
    let parent = context
        .parent_subject::<Article>()
        .expect("parent type")
        .expect("owning article");
    assert_eq!(
        Article::find_or_fail(parent.id)
            .await
            .expect("written root")
            .title,
        "Updated"
    );
    let notes = parent.notes().get().await.expect("written notes");
    assert_eq!(notes.len(), 2);
    assert!(notes.iter().any(|note| note.body == "Updated"));
    assert!(notes.iter().any(|note| note.body == "Created"));
    let annotations = Annotation::query()
        .get()
        .await
        .expect("written annotations");
    assert_eq!(annotations.len(), 2);
    assert!(
        annotations
            .iter()
            .any(|annotation| annotation.content == "Updated")
    );
    assert!(
        annotations
            .iter()
            .any(|annotation| annotation.content == "Created")
    );
}

#[laravel::test]
async fn late_database_and_custom_save_failures_roll_back_the_whole_tree_and_allow_a_corrected_retry()
 {
    for custom_save in [false, true] {
        let selected = Arc::new(AtomicU64::new(0));
        let editing = Arc::clone(&selected);
        let failing = Arc::new(AtomicBool::new(true));
        let saving = Arc::clone(&failing);
        let after_save = Arc::new(AtomicU64::new(0));
        let continuation = Arc::clone(&after_save);
        let details = if custom_save {
            ModelPersistence::<Details>::new().save_using(move |context: Context, input: Value| {
                let failing = Arc::clone(&saving);
                async move {
                    assert_pending_writes(&context).await;
                    let mut record =
                        (*context.subject::<Details>()?.expect("existing details")).clone();
                    UpdateBuilder::new(&mut record)
                        .set(
                            Details::summary,
                            input["summary"].as_str().expect("summary").to_owned(),
                        )
                        .await?;
                    if failing.load(Ordering::SeqCst) {
                        return Err(laravel::Error::msg(
                            "custom details save failed after writing",
                        ));
                    }
                    Ok(record)
                }
            })
        } else {
            ModelPersistence::<Details>::new().value(
                Details::article_id,
                move |context: Context| {
                    let failing = Arc::clone(&saving);
                    async move {
                        assert_pending_writes(&context).await;
                        Ok(if failing.load(Ordering::SeqCst) {
                            999_999
                        } else {
                            context
                                .parent_subject::<Article>()?
                                .expect("owning article")
                                .id
                        })
                    }
                },
            )
        };
        let app = common::configure([Panel::new("admin").pages([Page::new("settings").schema([
            Form::new("edit")
                .persistence(
                    mapping()
                        .record_using(move |_| {
                            let selected = editing.load(Ordering::SeqCst);
                            async move { Article::find_or_fail(selected).await }
                        })
                        .after_save(move |_| {
                            continuation.fetch_add(1, Ordering::SeqCst);
                            async { Ok(()) }
                        }),
                )
                .schema(owned_fields(details)),
        ])])])
        .with_migrations(migrations())
        .create();
        app.scope(async || {
            let tree = seed_tree("Original").await;
            selected.store(tree.article.id, Ordering::SeqCst);
            let state = json!({
                "title": "Updated", "details.summary": "Updated", "notes": ["keep", "new"],
                "notes.keep._record": tree.notes[0].0.id, "notes.keep.body": "Updated", "notes.keep.annotation.content": "Updated",
                "notes.new.body": "Created", "notes.new.annotation.content": "Created"
            });
            let response = app.post(METHODS).json(common::submit_to("edit", state.clone())).await;
            response.assert_status(500);
            assert!(response.json().get("submitted").is_none());
            assert_eq!(after_save.load(Ordering::SeqCst), 0);
            assert_tree(&tree).await;
            assert_counts(1, 2).await;
            failing.store(false, Ordering::SeqCst);
            app.post(METHODS).json(common::submit_to("edit", state)).await.assert_submitted();
            assert_eq!(after_save.load(Ordering::SeqCst), 1);
            assert_counts(1, 2).await;
            let article = Article::find_or_fail(tree.article.id).await.expect("updated article");
            assert_eq!(article.title, "Updated");
            let details = article.details().first_or_fail().await.expect("updated details");
            assert_eq!(details.id, tree.details.id);
            assert_eq!(details.summary, "Updated");
            assert_eq!(Note::find_or_fail(tree.notes[0].0.id).await.expect("retained note").body, "Updated");
            assert_eq!(Annotation::find_or_fail(tree.notes[0].1.id).await.expect("retained annotation").content, "Updated");
            assert!(Note::find(tree.notes[1].0.id).await.expect("deleted note lookup").is_none());
            assert!(Annotation::find(tree.notes[1].1.id).await.expect("deleted annotation lookup").is_none());
            let created = article.notes().filter(Note::body.eq("Created")).first_or_fail().await.expect("created note");
            assert_eq!(created.annotation().first_or_fail().await.expect("created annotation").content, "Created");
        }).await;
    }
}

#[laravel::test]
async fn a_reused_persistent_form_rejects_stale_related_selectors_after_switching_existing_roots() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let after_save = Arc::new(AtomicU64::new(0));
    let continuation = Arc::clone(&after_save);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").schema([
        Form::new("edit")
            .persistence(
                mapping()
                    .record_using(move |_| {
                        let selected = editing.load(Ordering::SeqCst);
                        async move { Article::find_or_fail(selected).await }
                    })
                    .after_save(move |_| {
                        continuation.fetch_add(1, Ordering::SeqCst);
                        async { Ok(()) }
                    }),
            )
            .schema(owned_fields(ModelPersistence::new())),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let first = seed_tree("A").await;
        let second = seed_tree("B").await;
        for (index, tree) in [&first, &second].into_iter().enumerate() {
            selected.store(tree.article.id, Ordering::SeqCst);
            app.get(PAGE).await.assert_ok().assert_inertia().equals("page.schema.0.props.state", json!({
                "title": tree.article.title, "details.summary": tree.details.summary, "notes": ["0", "1"],
                "notes.0._record": tree.notes[0].0.id, "notes.0.body": tree.notes[0].0.body, "notes.0.annotation.content": tree.notes[0].1.content,
                "notes.1._record": tree.notes[1].0.id, "notes.1.body": tree.notes[1].0.body, "notes.1.annotation.content": tree.notes[1].1.content
            }));
            if index == 0 {
                app.post(METHODS).json(common::submit_to("edit", json!({
                    "title": "A", "details.summary": "A", "notes": ["first", "second"],
                    "notes.first._record": tree.notes[0].0.id, "notes.first.body": "A", "notes.first.annotation.content": "A",
                    "notes.second._record": tree.notes[1].0.id, "notes.second.body": "A", "notes.second.annotation.content": "A"
                }))).await.assert_submitted();
            }
        }
        assert_eq!(after_save.load(Ordering::SeqCst), 1);
        let mut state = json!({
            "title": "Invalid", "details.summary": "Invalid", "notes": ["stale"],
            "notes.stale._record": first.notes[0].0.id, "notes.stale.body": "Stolen", "notes.stale.annotation.content": "Stolen"
        });
        let response = app.post(METHODS).json(common::submit_to("edit", state.clone())).await;
        response.assert_status(404);
        assert!(response.json().get("submitted").is_none());
        assert_eq!(after_save.load(Ordering::SeqCst), 1);
        assert_tree(&first).await;
        assert_tree(&second).await;
        assert_counts(2, 4).await;
        state["title"] = json!("B updated");
        state["details.summary"] = json!("B updated");
        state["notes.stale._record"] = json!(second.notes[0].0.id);
        state["notes.stale.body"] = json!("B updated");
        state["notes.stale.annotation.content"] = json!("B updated");
        app.post(METHODS).json(common::submit_to("edit", state)).await.assert_submitted();
        assert_eq!(after_save.load(Ordering::SeqCst), 2);
        assert_tree(&first).await;
        assert_counts(2, 3).await;
        assert_eq!(Article::find_or_fail(second.article.id).await.expect("second article").title, "B updated");
        let details = Details::find_or_fail(second.details.id).await.expect("second details");
        assert_eq!(details.article_id, second.article.id);
        assert_eq!(details.summary, "B updated");
        let note = Note::find_or_fail(second.notes[0].0.id).await.expect("second note");
        assert_eq!(note.article_id, second.article.id);
        assert_eq!(note.body, "B updated");
        let annotation = Annotation::find_or_fail(second.notes[0].1.id).await.expect("second annotation");
        assert_eq!(annotation.note_id, note.id);
        assert_eq!(annotation.content, "B updated");
        assert!(Note::find(second.notes[1].0.id).await.expect("deleted note lookup").is_none());
        assert!(Annotation::find(second.notes[1].1.id).await.expect("deleted annotation lookup").is_none());
    }).await;
}
