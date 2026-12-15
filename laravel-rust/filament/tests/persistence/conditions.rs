use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};

use filament::expression::state;
use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::{ModelPersistence, Operation, Relationship};
use filament::props::Prop;
use filament::schemas::{Component, CustomComponent, Section};
use filament::{Context, Page, Panel, Subject};
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{Annotation, Article, Details, Note, common, mapping, migrations};
use common::{METHODS, PAGE, Submission};

#[laravel::test]
async fn duplicate_relationship_paths_are_rejected_independently_of_schema_order() {
    for reversed in [false, true] {
        let selected = Arc::new(AtomicU64::new(0));
        let editing = Arc::clone(&selected);
        let mut sections = vec![
            Section::new("First")
                .key("first")
                .state_path("details")
                .relationship(Article::details)
                .relationship_condition(false)
                .schema([TextInput::new(Details::summary)]),
            Section::new("Second")
                .key("second")
                .state_path("details")
                .relationship(Article::details)
                .schema([TextInput::new(Details::summary)]),
        ];
        if reversed {
            sections.reverse();
        }
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([
                Form::new("form")
                    .subject(Subject::of::<Article>().resolve_using(move |_| {
                        let identifier = editing.load(Ordering::SeqCst);
                        async move { Article::find_or_fail(identifier).await }
                    }))
                    .persistence(mapping())
                    .schema(sections),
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
            let details = article
                .details()
                .create()
                .summary("Original")
                .await
                .expect("details");
            app.post(METHODS)
                .json(common::submit_to(
                    "form",
                    json!({"details.summary": "Typed"}),
                ))
                .await
                .assert_status(500);
            assert_eq!(Details::query().count().await.expect("details"), 1);
            assert_eq!(
                Details::find_or_fail(details.id)
                    .await
                    .expect("original details")
                    .summary,
                "Original"
            );
        })
        .await;
    }
}

#[laravel::test]
async fn hidden_relationship_alternates_fail_before_creating_any_records() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("create").persistence(mapping()).schema([
            Component::from(TextInput::new(Article::title)),
            TextInput::new("mode").submitted(false).into(),
            Section::new("First")
                .key("first")
                .state_path("details")
                .relationship(Article::details)
                .hidden(state("mode").is_not("a"))
                .schema([TextInput::new(Details::summary)])
                .into(),
            Section::new("Second")
                .key("second")
                .state_path("details")
                .relationship(Article::details)
                .hidden(state("mode").is_not("b"))
                .schema([TextInput::new(Details::summary)])
                .into(),
        ]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        for mode in ["a", "b"] {
            app.post(METHODS)
                .json(common::submit_to(
                    "create",
                    json!({"title": "Article", "mode": mode, "details.summary": "Typed"}),
                ))
                .await
                .assert_status(500);
            assert_eq!(Article::query().count().await.expect("articles"), 0);
            assert_eq!(Details::query().count().await.expect("details"), 0);
        }
    })
    .await;
}

#[laravel::test]
async fn singular_conditions_accept_fixed_values_and_expressions_on_public_components() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("fixed").persistence(mapping()).schema([
            Component::from(TextInput::new(Article::title)),
            CustomComponent::new("section", ())
                .state_path("details")
                .relationship_condition(|_: Context| async { Err(laravel::abort(500)) })
                .relationship_condition(false)
                .relationship(
                    Relationship::new(Article::details).persistence(
                        ModelPersistence::<Details>::new()
                            .authorize_using(|_, _| async { Err(laravel::abort(403)) }),
                    ),
                )
                .schema([TextInput::new(Details::summary)])
                .into(),
        ]),
        Form::new("expression").persistence(mapping()).schema([
            Component::from(TextInput::new(Article::title)),
            TextInput::new("keep").submitted(false).into(),
            Section::new("Details")
                .state_path("details")
                .relationship(Article::details)
                .relationship_condition(false)
                .relationship_condition(state("keep").is("yes"))
                .schema([TextInput::new(Details::summary)])
                .into(),
        ]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        app.get(PAGE).await.assert_ok();
        for (form, keep) in [
            ("fixed", "yes"),
            ("expression", "yes"),
            ("expression", "no"),
        ] {
            app.post(METHODS)
                .json(common::submit_to(
                    form,
                    json!({"title": "Article", "keep": keep, "details.summary": "Summary"}),
                ))
                .await
                .assert_submitted();
        }
        assert_eq!(Article::query().count().await.expect("articles"), 3);
        assert_eq!(Details::query().count().await.expect("details"), 1);
        assert_eq!(
            Details::query()
                .first_or_fail()
                .await
                .expect("details")
                .summary,
            "Summary"
        );
    })
    .await;
}

#[laravel::test]
async fn condition_callbacks_read_server_only_helpers_before_new_owners_exist_but_expressions_do_not()
 {
    let calls = Arc::new(AtomicU64::new(0));
    let deciding = Arc::clone(&calls);
    let callback: Prop<bool> = Prop::from(move |context: Context| {
        deciding.fetch_add(1, Ordering::SeqCst);
        async move {
            assert!(context.parent_subject::<Article>()?.is_none());
            assert!(context.subject::<Details>()?.is_none());
            Ok(context.get_string("driver").as_deref() == Some("yes"))
        }
    });
    let forms = [
        ("callback", callback),
        ("expression", state("driver").is("yes").into()),
    ]
    .map(|(key, condition)| {
        Form::new(key).persistence(mapping()).schema([
            Component::from(TextInput::new(Article::title)),
            TextInput::new("driver")
                .default("yes")
                .hidden(true)
                .submitted(false)
                .into(),
            Section::new("Details")
                .state_path("details")
                .relationship(Relationship::new(Article::details).persistence(
                    ModelPersistence::<Details>::new().authorize_using(
                        |context: Context, operation| async move {
                            if operation == Operation::Create {
                                let parent = context
                                    .parent_subject::<Article>()?
                                    .expect("saved owner in write authorization");
                                assert_ne!(parent.id, 0);
                                assert!(context.subject::<Details>()?.is_none());
                            }
                            Ok(())
                        },
                    ),
                ))
                .relationship_condition(condition)
                .schema([TextInput::new(Details::summary)])
                .into(),
        ])
    });
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content(forms)])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        app.get(PAGE).await.assert_ok();
        assert_eq!(calls.load(Ordering::SeqCst), 0);
        for form in ["callback", "expression"] {
            app.post(METHODS)
                .json(common::submit_to(
                    form,
                    json!({"title": "Article", "driver": "forged", "details.summary": "Summary"}),
                ))
                .await
                .assert_submitted();
        }
        assert_eq!(Article::query().count().await.expect("articles"), 2);
        assert_eq!(Details::query().count().await.expect("details"), 1);
        let details = Details::query().first_or_fail().await.expect("details");
        assert_eq!(details.summary, "Summary");
        assert_eq!(calls.load(Ordering::SeqCst), 1);
    })
    .await;
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one edit workflow checks read, validation, exclusion, transforms and deletion against the same owned row"
)]
async fn singular_conditions_use_validated_full_source_only_for_submitted_relationships() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let calls = Arc::new(AtomicU64::new(0));
    let deciding = Arc::clone(&calls);
    let transformed = Arc::new(AtomicBool::new(false));
    let transforming = Arc::clone(&transformed);
    let checking_transform = Arc::clone(&transformed);
    let excluded = Arc::new(AtomicBool::new(false));
    let excluding = Arc::clone(&excluded);
    let disabled = Arc::new(AtomicBool::new(false));
    let disabling = Arc::clone(&disabled);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .schema([
                Component::from(
                    TextInput::new(Article::title).submit_using(move |_, _: Value| {
                        transforming.store(true, Ordering::SeqCst);
                        async { Ok(json!("Transformed")) }
                    }),
                ),
                TextInput::new("mode")
                    .default("drop")
                    .submitted(false)
                    .into(),
                Section::new("Details")
                    .state_path("details")
                    .relationship(Article::details)
                    .relationship_condition(move |context: Context| {
                        let calls = Arc::clone(&deciding);
                        let transformed = Arc::clone(&checking_transform);
                        async move {
                            calls.fetch_add(1, Ordering::SeqCst);
                            assert!(
                                !transformed.load(Ordering::SeqCst),
                                "conditions run before field transforms"
                            );
                            assert_eq!(context.get_string("title").as_deref(), Some("Submitted"));
                            let parent = context
                                .parent_subject::<Article>()?
                                .expect("owning article");
                            if let Some(record) = context.subject::<Details>()? {
                                assert_eq!(record.article_id, parent.id);
                            }
                            if context.get_string("mode").as_deref() == Some("error") {
                                return Err(laravel::abort(403));
                            }
                            Ok(context.get_string("mode").as_deref() == Some("keep"))
                        }
                    })
                    .schema(move |context: Context| {
                        let excluded = Arc::clone(&excluding);
                        let disabled = Arc::clone(&disabling);
                        async move {
                            if context.get_string("mode").as_deref() == Some("absent") {
                                return Ok(Vec::new());
                            }
                            Ok(vec![
                                TextInput::new(Details::summary)
                                    .required(true)
                                    .submitted(move |_: Context| {
                                        let submitted = !excluded.load(Ordering::SeqCst);
                                        async move { Ok(submitted) }
                                    })
                                    .disabled(move |_: Context| {
                                        let disabled = disabled.load(Ordering::SeqCst);
                                        async move { Ok(disabled) }
                                    })
                                    .into(),
                            ])
                        }
                    })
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
        article
            .details()
            .create()
            .summary("Original")
            .await
            .expect("details");
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({"title": "Original", "mode": "drop", "details.summary": "Original"}),
        );
        assert_eq!(
            calls.load(Ordering::SeqCst),
            0,
            "loading never evaluates the condition"
        );
        app.post(METHODS)
            .json(common::submit(
                json!({"title": "Submitted", "mode": "drop", "details.summary": ""}),
            ))
            .await
            .assert_errors(&["details.summary"]);
        assert_eq!(calls.load(Ordering::SeqCst), 0);
        assert!(!transformed.load(Ordering::SeqCst));
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Original"
        );
        for (mode, exclude, disable, summary, expected, count) in [
            ("absent", false, false, "Ignored", Some("Original"), 0),
            ("drop", true, false, "Ignored", Some("Original"), 0),
            ("drop", false, true, "Ignored", Some("Original"), 0),
            ("keep", false, false, "Updated", Some("Updated"), 1),
            ("drop", false, false, "Ignored", None, 2),
            ("drop", false, false, "Ignored", None, 3),
        ] {
            excluded.store(exclude, Ordering::SeqCst);
            disabled.store(disable, Ordering::SeqCst);
            transformed.store(false, Ordering::SeqCst);
            app.post(METHODS)
                .json(common::submit(
                    json!({"title": "Submitted", "mode": mode, "details.summary": summary}),
                ))
                .await
                .assert_submitted();
            assert_eq!(
                article
                    .details()
                    .first()
                    .await
                    .expect("details")
                    .map(|record| record.summary),
                expected.map(str::to_owned)
            );
            assert_eq!(
                Article::find_or_fail(article.id)
                    .await
                    .expect("article")
                    .title,
                "Transformed"
            );
            assert_eq!(calls.load(Ordering::SeqCst), count);
        }
        transformed.store(false, Ordering::SeqCst);
        app.post(METHODS)
            .json(common::submit(
                json!({"title": "Submitted", "mode": "error", "details.summary": "Ignored"}),
            ))
            .await
            .assert_status(403);
        assert!(!transformed.load(Ordering::SeqCst));
        assert_eq!(Details::query().count().await.expect("details"), 0);
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Transformed"
        );
    })
    .await;
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one recursive deletion checks parent and descendant denials and rollback before the successful retry"
)]
async fn false_singular_conditions_recursively_authorize_deletion_and_roll_back_denials() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let deny_note = Arc::new(AtomicBool::new(true));
    let checking_note = Arc::clone(&deny_note);
    let deny_annotation = Arc::new(AtomicBool::new(false));
    let checking_annotation = Arc::clone(&deny_annotation);
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            }))
            .persistence(mapping())
            .schema([
                Component::from(TextInput::new(Article::title)),
                Section::new("Featured note")
                    .state_path("featured")
                    .relationship(Relationship::new(Article::featured_note).persistence(
                        ModelPersistence::<Note>::new().authorize_using(
                            move |context: Context, operation| {
                                let denied = deny_note.load(Ordering::SeqCst);
                                async move {
                                    context
                                        .parent_subject::<Article>()?
                                        .expect("owning article");
                                    if operation == Operation::Delete && denied {
                                        return Err(laravel::abort(403));
                                    }
                                    Ok(())
                                }
                            },
                        ),
                    ))
                    .relationship_condition(false)
                    .schema([
                        Component::from(TextInput::new(Note::body)),
                        Section::new("Annotation")
                            .state_path("annotation")
                            .relationship(Relationship::new(Note::annotation).persistence(
                                ModelPersistence::<Annotation>::new().authorize_using(
                                    move |context: Context, operation| {
                                        let denied = deny_annotation.load(Ordering::SeqCst);
                                        async move {
                                            context.parent_subject::<Note>()?.expect("owning note");
                                            if operation == Operation::Delete && denied {
                                                return Err(laravel::abort(403));
                                            }
                                            Ok(())
                                        }
                                    },
                                ),
                            ))
                            .relationship_condition(|_: Context| async { Err(laravel::abort(500)) })
                            .schema([TextInput::new(Annotation::content)])
                            .into(),
                    ])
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
        note.annotation()
            .create()
            .content("Original annotation")
            .await
            .expect("annotation");
        app.get(PAGE).await.assert_ok().assert_inertia().equals(
            "page.schema.0.props.state",
            json!({"title": "Original", "featured.body": "Original note", "featured.annotation.content": "Original annotation"}),
        );
        for (deny_parent, deny_child) in [(true, false), (false, true), (false, false)] {
            checking_note.store(deny_parent, Ordering::SeqCst);
            checking_annotation.store(deny_child, Ordering::SeqCst);
            let response = app
                .post(METHODS)
                .json(common::submit(json!({
                    "title": "Updated", "featured.body": "Ignored", "featured.annotation.content": "Ignored"
                })))
                .await;
            if deny_parent || deny_child {
                response.assert_status(403);
                assert_eq!(
                    Article::find_or_fail(article.id).await.expect("article").title,
                    "Original"
                );
                assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Original note");
                assert_eq!(
                    Annotation::query().first_or_fail().await.expect("annotation").content,
                    "Original annotation"
                );
            } else {
                response.assert_submitted();
                assert_eq!(
                    Article::find_or_fail(article.id).await.expect("article").title,
                    "Updated"
                );
                assert_eq!(Note::query().count().await.expect("notes"), 0);
                assert_eq!(Annotation::query().count().await.expect("annotations"), 0);
            }
        }
    })
    .await;
}

#[laravel::test]
async fn deleting_a_nested_singular_record_resolves_its_schema_beside_its_own_siblings() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .subject(
                Subject::of::<Article>()
                    .resolve_using(|_| async { Article::query().first_or_fail().await }),
            )
            .persistence(mapping())
            .schema([Section::new("Editor").state_path("editor").schema([
                Component::from(TextInput::new("mode").submitted(false)),
                Section::new("Featured note")
                    .state_path("featured")
                    .relationship(Article::featured_note)
                    .relationship_condition(false)
                    .schema(|context: Context| async move {
                        let mut fields = vec![Component::from(TextInput::new(Note::body))];
                        if context.get_string("mode").as_deref() == Some("annotated") {
                            fields.push(
                                Section::new("Annotation")
                                    .state_path("annotation")
                                    .relationship(Note::annotation)
                                    .schema([TextInput::new(Annotation::content)])
                                    .into(),
                            );
                        }
                        Ok(fields)
                    })
                    .into(),
            ])]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create()
            .title("Original")
            .owner("server")
            .await
            .expect("article");
        let note = article
            .notes()
            .create()
            .body("Original note")
            .await
            .expect("note");
        note.annotation()
            .create()
            .content("Original annotation")
            .await
            .expect("annotation");

        app.post(METHODS)
            .json(common::submit(json!({
                "editor.mode": "annotated", "editor.featured.body": "Ignored",
                "editor.featured.annotation.content": "Ignored"
            })))
            .await
            .assert_submitted();
        assert_eq!(Note::query().count().await.expect("notes"), 0);
        assert_eq!(Annotation::query().count().await.expect("annotations"), 0);
    })
    .await;
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one transformed collection keeps the original item identities while checking fallback defaults and exclusions"
)]
async fn singular_conditions_keep_item_scopes_and_identity_across_collection_transforms() {
    let selected = Arc::new(AtomicU64::new(0));
    let editing = Arc::clone(&selected);
    let calls = Arc::new(AtomicU64::new(0));
    let deciding = Arc::clone(&calls);
    let app = common::configure([
        Panel::new("admin").pages([Page::new("settings").content([Form::new("settings")
            .subject(Subject::of::<Article>().resolve_using(move |_| {
                let selected = editing.load(Ordering::SeqCst);
                async move { Article::find_or_fail(selected).await }
            })).persistence(mapping())
            .schema([
                Component::from(TextInput::new("mode").default("allow").submitted(false)),
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .schema([
                        Component::from(TextInput::new(Note::body)),
                        TextInput::new(Note::article_id).submitted(false).into(),
                        TextInput::new("keep").default("no").submitted(false).into(),
                        Repeater::new("excluded_annotations")
                            .relationship(Relationship::new(Note::annotations).persistence(
                                ModelPersistence::<Annotation>::new().authorize_using(|_, operation| async move {
                                    if operation != Operation::Read {
                                        return Err(laravel::abort(403));
                                    }
                                    Ok(())
                                }),
                            ))
                            .submitted(false)
                            .schema([TextInput::new(Annotation::content)])
                            .into(),
                        Section::new("Annotation")
                            .state_path("annotation")
                            .relationship(Note::annotation)
                            .relationship_condition(move |context: Context| {
                                deciding.fetch_add(1, Ordering::SeqCst);
                                async move {
                                    assert_eq!(context.get_string("../../mode").as_deref(), Some("allow"));
                                    let note = context.parent_subject::<Note>()?;
                                    if let Some(annotation) = context.subject::<Annotation>()? {
                                        assert_eq!(annotation.note_id, note.expect("owning note").id);
                                        assert!(context.get_string("body").expect("source body").starts_with("Edited"));
                                    } else {
                                        assert!(note.is_none(), "a new item has a nullable owning record scope");
                                        assert_eq!(context.get_string("body").as_deref(), Some("Added"));
                                        assert_eq!(context.get_string("keep").as_deref(), Some("no"));
                                    }
                                    Ok(context.get_string("keep").as_deref() == Some("yes"))
                                }
                            })
                            .schema([
                                TextInput::new(Annotation::content).submitted(|context: Context| async move {
                                    Ok(context.get_string("../body").as_deref() != Some("Added excluded"))
                                }),
                            ])
                            .into(),
                    ])
                    .submit_using(|_, mut value: Value| async move {
                        let items = value.as_array_mut().expect("submitted items");
                        items.reverse();
                        for item in &mut *items {
                            item["keep"] = json!("yes");
                        }
                        items.insert(
                            0,
                            json!({
                                "_record": null, "body": "Added", "article_id": 99999,
                                "annotation": {"content": "Must not create"},
                                "excluded_annotations": [{"content": "Must not create"}]
                            }),
                        );
                        items.push(
                            json!({"_record": null, "body": "Added excluded", "annotation": {"content": "Excluded"}}),
                        );
                        Ok(value)
                    })
                    .into(),
            ])])]),
    ])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        let article = Article::create().title("Original").owner("server").await.expect("article");
        selected.store(article.id, Ordering::SeqCst);
        let first = article.notes().create().body("First").await.expect("first note");
        let second = article.notes().create().body("Second").await.expect("second note");
        let kept = first.annotation().create().content("First annotation").await.expect("first annotation");
        second.annotation().create().content("Second annotation").await.expect("second annotation");
        app.post(METHODS).json(common::submit(json!({
            "mode": "allow", "notes": ["second-browser-key", "first-browser-key"],
            "notes.second-browser-key._record": second.id, "notes.second-browser-key.body": "Edited second",
            "notes.second-browser-key.keep": "no", "notes.second-browser-key.annotation.content": "Must delete",
            "notes.first-browser-key._record": first.id.to_string(), "notes.first-browser-key.body": "Edited first",
            "notes.first-browser-key.keep": "yes", "notes.first-browser-key.annotation.content": "Updated first annotation"
        }))).await.assert_submitted();
        assert_eq!(Note::query().count().await.expect("notes"), 4);
        assert_eq!(Annotation::query().count().await.expect("annotations"), 1);
        assert_eq!(Annotation::find_or_fail(kept.id).await.expect("kept annotation").content, "Updated first annotation");
        assert_eq!(Note::find_or_fail(first.id).await.expect("first note").body, "Edited first");
        assert_eq!(Note::find_or_fail(second.id).await.expect("second note").body, "Edited second");
        assert_eq!(Note::query().filter(Note::article_id.eq(article.id)).count().await.expect("owned notes"), 4);
        assert_eq!(calls.load(Ordering::SeqCst), 3, "validated items freeze once; only the added row uses reconstructed defaults");
    }).await;
}
