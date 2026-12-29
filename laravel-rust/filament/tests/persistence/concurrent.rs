use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use filament::actions::Action;
use filament::expression::state;
use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::ModelPersistence;
use filament::schemas::{Component, Method, Modal, Section};
use filament::{Context, Page, Panel, Subject};
use laravel::Application;
use laravel::auth::{Authenticatable, RememberToken};
use laravel::db;
use laravel::hash::PasswordHash;
use laravel::model::{HasMany, model};
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::Value;

use super::{
    Annotation, Article, Attachment, Details, Note, common, edit, mapping, migrations, reveal,
    submit_revealed,
};
use common::{METHODS, PAGE, Submission};

#[derive(Clone, Default, Authenticatable)]
struct Editor {
    id: u64,
    password: Option<PasswordHash>,
    remember_token: Option<RememberToken>,
}

#[model(table = "articles")]
struct ArticleWithMetadata {
    id: u64,
    metadata: Value,
    #[has_many(foreign_key = "article_id")]
    notes: HasMany<Note>,
}

fn application(form: Form) -> Application {
    let form = form.protect_against_conflicts(true).subject(
        Subject::of::<Article>()
            .resolve_using(|_| async { Article::query().first_or_fail().await }),
    );
    common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
        .with_migrations(migrations())
        .create()
}

async fn article() -> Article {
    Article::create()
        .title("Original")
        .owner("Ada")
        .await
        .expect("article")
}

#[test]
#[should_panic(expected = "a form component key is required")]
fn a_section_save_rejects_a_blank_key_when_configured() {
    let _ = Action::new("save").save_form_component_only(" \t");
}

#[laravel::test]
async fn a_section_save_rejects_a_missing_fixed_target_at_startup() {
    let form =
        Form::new("settings").schema([Action::new("save").save_form_component_only("missing")]);
    let error = common::form_app(form)
        .boot()
        .await
        .expect_err("missing target");
    assert!(error.to_string().contains("settings.missing"), "{error}");
}

#[laravel::test]
async fn a_section_save_resolves_the_form_of_a_bound_modal_footer() {
    let modal = Modal::new()
        .schema([Form::new("editor").schema([TextInput::new("title")])])
        .extra_footer_actions([Action::new("saveTitle")
            .parent_form("editor")
            .save_form_component_only("title")]);
    let page = Page::new("settings").content([Action::new("edit").modal(modal)]);
    common::app([Panel::new("admin").pages([page])])
        .boot()
        .await
        .expect("valid footer target");
}

#[laravel::test]
async fn a_section_save_rolls_back_when_its_transactional_footer_action_halts() {
    let app = application(
        Form::new("settings")
            .persistence(mapping())
            .schema([Section::new("Content")
                .key("content")
                .schema([TextInput::new(Article::title)])
                .footer(
                    Action::new("save")
                        .save_form_component_only("content")
                        .database_transaction(true)
                        .after(|context| async move { Err(context.halt()) }),
                )]),
    );
    app.scope(async || {
        let article = article().await;
        let mut request = edit(&app).await(json!({"title":"Draft"}));
        request["component"] = json!("settings.content.footer.save");
        request["method"] = json!("action");
        let response = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Original"
        );
        assert_eq!(response["outcome"], "halt", "{response}");
        assert!(response.get("savedWithoutReload").is_none());
        assert!(response.get("savedPaths").is_none());
    })
    .await;
}

#[laravel::test]
async fn a_section_save_acknowledges_committed_changes_alongside_footer_feedback() {
    for (transaction, outcome) in [(true, "partialSuccess"), (false, "halt")] {
        let persistence =
            ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) });
        let app = application(
            Form::new("settings").persistence(persistence).schema((
                Section::new("Content")
                    .key("content")
                    .schema([
                        TextInput::new(Article::title).submit_using(|_, title| async move {
                            Ok(json!(title.as_str().expect("title").to_uppercase()))
                        }),
                    ])
                    .footer(
                        Action::new("save")
                            .save_form_component_only("content")
                            .database_transaction(transaction)
                            .after(move |context| async move {
                                if transaction {
                                    return context.partial_success("Check the attachment.");
                                }
                                assert_eq!(context.get("/owner"), "Still editing");
                                context.set("/owner", "Discard this change");
                                Err(context.halt_with_message("Check the attachment."))
                            }),
                    ),
                TextInput::new(Article::owner),
            )),
        );
        app.scope(async || {
            let article = article().await;
            let mut request = edit(&app).await(json!({"title":"Draft", "owner":"Still editing"}));
            request["component"] = json!("settings.content.footer.save");
            request["method"] = json!("action");
            let saved = app.post(METHODS).json(request).await.assert_ok().json();
            assert_eq!(saved["outcome"], outcome, "{saved}");
            assert_eq!(saved["message"], "Check the attachment.");
            assert_eq!(saved["savedPaths"], json!(["title"]));
            assert_eq!(saved["state"]["title"], "DRAFT");
            assert!(saved["state"].get("owner").is_none(), "{saved}");
            assert!(saved["editBaseline"].is_string());
            assert!(saved.get("savedWithoutReload").is_none());
            app.post(METHODS)
                .json(submit_revealed(
                    &saved,
                    json!({"title":"Next", "owner":"Still editing"}),
                ))
                .await
                .assert_submitted();
            assert_eq!(
                Article::find_or_fail(article.id)
                    .await
                    .expect("article")
                    .title,
                "NEXT"
            );
        })
        .await;
    }
}

#[laravel::test]
async fn a_section_save_reports_a_committed_write_if_the_after_save_hook_fails() {
    let app = application(
        Form::new("settings")
            .persistence(
                mapping().after_save(|_| async { Err(laravel::Error::msg("late failure")) }),
            )
            .schema((
                TextInput::new(Article::title),
                Action::new("save").save_form_component_only("title"),
            )),
    );
    app.scope(async || {
        let article = article().await;
        let mut request = edit(&app).await(json!({"title":"Committed"}));
        request["component"] = json!("settings.save");
        request["method"] = json!("action");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_exact_json(json!({"result":null, "savedWithoutReload":true}));
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Committed"
        );
    })
    .await;
}

#[laravel::test]
async fn a_section_save_validates_against_the_draft_despite_unrelated_membership_changes() {
    let persistence = ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) });
    let app = application(
        Form::new("settings").persistence(persistence).schema((
            Section::new("Delivery")
                .key("delivery")
                .schema([
                    TextInput::new(Article::title).required(|context: Context| async move {
                        Ok(context
                            .get("notes")
                            .as_object()
                            .is_some_and(serde_json::Map::is_empty))
                    }),
                ])
                .footer(Action::new("save").save_form_component_only("delivery")),
            Repeater::new("notes")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)]),
            Section::new("Details")
                .relationship(Article::details)
                .schema([TextInput::new(Details::summary)]),
        )),
    );
    app.scope(async || {
        let article = article().await;
        let mut request =
            edit(&app).await(json!({"title":"", "notes":[], "details.summary":"Draft"}));
        request["component"] = json!("settings.delivery.footer.save");
        request["method"] = json!("action");
        article.notes().create().body("Remote").await.expect("note");
        let mut forged = request.clone();
        forged["state"]["notes"] = json!(["other"]);
        forged["state"]["notes.other._record"] = json!(999);
        app.post(METHODS).json(forged).await.assert_status(404);
        let invalid = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        assert!(invalid["errors"]["title"].is_string(), "{invalid}");
        assert!(invalid.get("savedPaths").is_none());
        article
            .details()
            .create()
            .summary("Remote")
            .await
            .expect("details");
        request["state"]["title"] = json!("Reason");
        let saved = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(saved["savedPaths"], json!(["title"]), "{saved}");
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Reason"
        );
        assert_eq!(
            article
                .details()
                .first_or_fail()
                .await
                .expect("details")
                .summary,
            "Remote"
        );
        assert_eq!(article.notes().count().await.expect("notes"), 1);
    })
    .await;
}

#[laravel::test]
async fn a_section_save_creates_its_relationship_and_keeps_other_conflicts_detectable() {
    let persistence = ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) });
    let app = application(
        Form::new("settings").persistence(persistence).schema((
            Section::new("Content")
                .key("content")
                .schema((
                    TextInput::new(Article::title).required(true).submit_using(
                        |_, title| async move {
                            Ok(json!(title.as_str().expect("title").to_uppercase()))
                        },
                    ),
                    Section::new("Details")
                        .relationship(Article::details)
                        .schema([TextInput::new(Details::summary)]),
                ))
                .footer(Action::new("save").save_form_component_only("content")),
            TextInput::new(Article::owner).required(true),
            Repeater::new("notes")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)]),
        )),
    );
    app.scope(async || {
        let mut article = article().await;
        let note = article.notes().create().body("Keep").await.expect("note");
        let mut state =
            json!({"title":"Draft", "details.summary":"New", "owner":"Mine", "notes":[]});
        let mut request = edit(&app).await(state.clone());
        request["component"] = json!("settings.content.footer.save");
        request["method"] = json!("action");
        article.update().owner("Remote").await.expect("update");

        let saved = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(
            saved["savedPaths"],
            json!(["title", "details.summary"]),
            "{saved}"
        );
        assert_eq!(saved["state"]["title"], "DRAFT");
        assert!(saved["state"].get("owner").is_none());
        assert!(saved.get("submitted").is_none());
        let stored = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(stored.title, "DRAFT");
        assert_eq!(stored.owner, "Remote");
        assert_eq!(
            article
                .details()
                .first_or_fail()
                .await
                .expect("details")
                .summary,
            "New"
        );
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Keep"
        );

        state["title"] = json!("Another");
        state["details.summary"] = json!("Another summary");
        let next = submit_revealed(&saved, state);
        let conflict = app.post(METHODS).json(next).await.assert_ok().json();
        let fields = conflict["conflict"]["fields"].as_array().expect("conflict");
        assert_eq!(fields.len(), 1);
        assert_eq!(fields[0]["path"], "owner");
    })
    .await;
}

#[laravel::test]
async fn a_section_save_retries_only_the_selected_field_through_the_custom_writer() {
    let persistence = mapping().save_using(|context, input: Value| async move {
        if input["title"] == "Reserved" {
            return Err(InvalidInput::new().with("title", "Reserved title.").into());
        }
        assert_eq!(input, json!({"title":"Mine"}));
        let mut article = Article::clone(&context.subject::<Article>()?.expect("article"));
        article.update().title("Saved").await?;
        Ok(article)
    });
    let app = application(
        Form::new("settings").persistence(persistence).schema((
            TextInput::new(Article::title),
            TextInput::new(Article::owner)
                .required(true)
                .submit_using(|_, _| async { panic!("unrelated transform") }),
            Action::new("save").save_form_component_only("title"),
        )),
    );
    app.scope(async || {
        let mut article = article().await;
        let mut request = edit(&app).await(json!({"title":"Mine", "owner":""}));
        request["component"] = json!("settings.save");
        request["method"] = json!("action");
        let mut invalid = request.clone();
        invalid["state"]["title"] = json!("Reserved");
        let failed = app.post(METHODS).json(invalid).await.assert_ok().json();
        assert_eq!(failed["errors"], json!({"title":"Reserved title."}));
        assert_eq!(failed["validatedPaths"], json!(["title"]));
        assert!(failed.get("savedPaths").is_none());

        article.update().title("Remote").await.expect("update");
        let conflict = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        assert!(conflict.get("savedPaths").is_none());
        let field = &conflict["conflict"]["fields"][0];
        assert_eq!(field["path"], "title");
        assert_eq!(field["saved"], "Remote");
        request["resolutions"] = json!({"title":{"choice":"draft", "token":field["token"]}});
        let saved = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(saved["savedPaths"], json!(["title"]));
        assert_eq!(saved["state"]["title"], "Saved");
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .owner,
            "Ada"
        );
    })
    .await;
}

#[laravel::test]
async fn a_section_save_requires_targeting_the_whole_owned_collection() {
    let persistence = ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) });
    let app = application(
        Form::new("settings").persistence(persistence).schema((
            TextInput::new(Article::title).required(true),
            Repeater::new("notes")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body).required(true)]),
            Section::new("Notes").schema(|_: Context| async {
                Ok(vec![Component::from(
                    Action::new("item").save_form_component_only("notes.mine.body"),
                )])
            }),
            Action::new("save").save_form_component_only("notes"),
        )),
    );
    app.scope(async || {
        let article = article().await;
        let note = article.notes().create().body("Before").await.expect("note");
        article.notes().create().body("Remove").await.expect("other");
        let mut request = edit(&app).await(json!({"title":"", "notes":["mine"], "notes.mine._record":note.id, "notes.mine.body":"After"}));
        request["component"] = json!("settings.item");
        request["method"] = json!("action");
        app.post(METHODS).json(request.clone()).await.assert_status(422);
        assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Before");
        assert_eq!(article.notes().count().await.expect("notes"), 2);

        request["component"] = json!("settings.save");
        let saved = app.post(METHODS).json(request.clone()).await.assert_ok().json();
        assert_eq!(saved["savedPaths"], json!(["notes"]));
        assert_eq!(saved["validatedPaths"], json!(["notes", "notes.mine.body"]));
        assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "After");
        assert_eq!(article.notes().count().await.expect("notes"), 1);
        assert_eq!(Article::find_or_fail(article.id).await.expect("article").title, "Original");

        request["editBaseline"] = saved["editBaseline"].clone();
        request["state"]["notes.mine.body"] = json!("Again");
        app.post(METHODS).json(request).await.assert_ok().assert_json_path("savedPaths", json!(["notes"]));
        assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Again");
    }).await;
}

#[laravel::test]
async fn an_edit_baseline_has_room_without_increasing_the_form_data_limit() {
    let app = application(Form::new("settings").persistence(mapping()).schema([
        TextInput::new(Article::title),
        TextInput::new(Article::owner).submitted(false),
    ]));
    app.scope(async || {
        let mut article = article().await;
        let submit = edit(&app).await;
        let draft = |size| submit(json!({"title":"Draft", "owner":"x".repeat(size)}));
        article.update().title("Published").await.expect("update");
        let mut request = draft(512 * 1024 - 192);
        let conflict = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        assert_eq!(conflict["conflict"]["fields"][0]["saved"], "Published");
        request["resolutions"] =
            json!({"title":{"choice":"draft", "token":conflict["conflict"]["fields"][0]["token"]}});
        app.post(METHODS).json(request).await.assert_submitted();
        app.post(METHODS)
            .json(draft(512 * 1024))
            .await
            .assert_status(413);
    })
    .await;
}

#[laravel::test]
async fn another_authorized_editor_cannot_retry_a_conflict_on_the_same_record() {
    let updated = Arc::new(AtomicBool::new(false));
    let hook = Arc::clone(&updated);
    let form = Form::new("settings")
        .protect_against_conflicts(true)
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(mapping())
        .schema([
            TextInput::new(Article::title).after_state_updated(move |_: Context| {
                hook.store(true, Ordering::SeqCst);
                async { Ok(()) }
            }),
        ]);
    let panel = Panel::new("admin")
        .can_access_panel::<Editor>(true)
        .pages([Page::new("settings").content([form])]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        let article = article().await;
        let first = Editor {
            id: 1,
            ..Editor::default()
        };
        let second = Editor {
            id: 2,
            ..Editor::default()
        };
        let draft = async |editor: &Editor, title: &str| {
            let response = app.get(PAGE).acting_as(editor).await;
            let page = response.assert_ok().assert_inertia();
            let mut request = common::submit(json!({"title":title}));
            request["editBaseline"] = page
                .prop("page.schema.0.props.editBaseline")
                .expect("edit baseline")
                .clone();
            request
        };
        let mut request = draft(&first, "Mine").await;
        app.post(METHODS)
            .acting_as(&second)
            .json(draft(&second, "Remote").await)
            .await
            .assert_submitted();
        let response = app
            .post(METHODS)
            .acting_as(&first)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        let comparison = &response["conflict"]["fields"][0];
        assert_eq!(comparison["saved"], "Remote");
        let mut update = common::update("title", &request["state"]);
        update["editBaseline"] = request["editBaseline"].clone();
        request["resolutions"] = json!({"title":{"choice":"draft","token":comparison["token"]}});
        request["updated"] = json!(["title"]);

        for attempt in [update, request.clone()] {
            let refused = app
                .post(METHODS)
                .acting_as(&second)
                .json(attempt)
                .await
                .assert_ok()
                .json();
            assert_eq!(
                refused,
                json!({"result":null,"conflict":{"fields":[],"reason":"unavailable"}})
            );
            assert!(!updated.load(Ordering::SeqCst));
        }
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Remote"
        );
        app.post(METHODS)
            .acting_as(&first)
            .json(request)
            .await
            .assert_submitted();
        assert!(updated.load(Ordering::SeqCst));
    })
    .await;
}

#[laravel::test]
async fn validating_an_edit_for_preview_does_not_check_or_delete_a_relationship() {
    let app = application(
        Form::new("settings").persistence(mapping()).schema((
            TextInput::new(Article::title),
            Section::new("Details")
                .state_path("details")
                .relationship(Article::details)
                .relationship_condition(false)
                .schema([TextInput::new(Details::summary)]),
            Action::new("preview")
                .validate_parent_form(true)
                .action(Method::write(|context, _: Value| async move {
                    Ok(context.parent_data().cloned())
                })),
        )),
    );
    app.scope(async || {
        let article = article().await;
        let details = article
            .details()
            .create()
            .summary("Before")
            .await
            .expect("details");
        let mut request = edit(&app).await(json!({"title":"Draft", "details.summary":"Before"}));
        request["component"] = json!("settings.preview");
        request["method"] = json!("action");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("result.title", "Draft");
        assert_eq!(
            Details::find_or_fail(details.id)
                .await
                .expect("details")
                .summary,
            "Before"
        );
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Original"
        );
    })
    .await;
}

#[laravel::test]
async fn a_choice_expires_even_when_the_saved_value_reverts_to_the_original() {
    let app = application(
        Form::new("settings")
            .persistence(mapping())
            .schema([TextInput::new(Article::title).required(true)]),
    );
    app.scope(async || {
        let mut article = article().await;
        let mut request = edit(&app).await(json!({"title":"Mine"}));
        for expected in ["Changed", "Original", "Third"] {
            article.update().title(expected).await.expect("change");
            let response = app
                .post(METHODS)
                .json(request.clone())
                .await
                .assert_ok()
                .json();
            let comparison = &response["conflict"]["fields"][0];
            assert_eq!(comparison["saved"], expected);
            request["resolutions"] =
                json!({"title":{"choice":"draft","token":comparison["token"]}});
        }
        let mut retry = request.clone();
        retry["state"]["title"] = json!("Other");
        let response = app.post(METHODS).json(retry).await.assert_ok().json();
        assert_eq!(response["conflict"]["fields"][0]["draft"], "Other");
        app.post(METHODS).json(request).await.assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Mine"
        );
    })
    .await;
}

#[laravel::test]
async fn keeping_a_remote_change_preserves_storage_even_after_a_lossy_fill() {
    let persistence = ModelPersistence::<Article>::new()
        .authorize_using(|_, _| async { Ok(()) })
        .mutate_data_before_fill_using(|_, mut values| async move {
            if let Some(Value::String(title)) = values.get_mut("title") {
                title.make_ascii_uppercase();
            }
            Ok(values)
        });
    let app = application(Form::new("settings").persistence(persistence).schema([
        TextInput::new(Article::title),
        TextInput::new(Article::owner).required(true),
    ]));
    app.scope(async || {
        let mut article = article().await;
        let submit = edit(&app).await;
        article.update().title("original").await.expect("change");
        app.post(METHODS)
            .json(submit(json!({"title":"ORIGINAL","owner":"Grace"})))
            .await
            .assert_submitted();
        let saved = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(saved.title, "original");
        assert_eq!(saved.owner, "Grace");

        let mut request = edit(&app).await(json!({"title":"Mine","owner":""}));
        article.update().title("MiXeD").await.expect("change");
        let response = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        let comparison = &response["conflict"]["fields"][0];
        assert_eq!(comparison["saved"], "MIXED");
        request["resolutions"] = json!({"title":{"choice":"saved","token":comparison["token"]}});
        let invalid = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        assert!(invalid["errors"]["owner"].is_string());
        request["state"]["owner"] = json!("Lin");
        app.post(METHODS).json(request).await.assert_submitted();
        let saved = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(saved.title, "MiXeD");
        assert_eq!(saved.owner, "Lin");
    })
    .await;
}

#[derive(Deserialize)]
struct ArticleInput {
    title: String,
    owner: String,
}

#[laravel::test]
async fn a_custom_writer_can_keep_the_native_remote_value_from_its_subject_after_a_lossy_fill() {
    let persistence = mapping().save_using(|context, input: ArticleInput| async move {
        let mut article = Article::clone(&context.subject::<Article>()?.expect("article"));
        assert_eq!(input.title, "MIXED");
        assert_eq!(article.title, "MiXeD");
        article.update().owner(input.owner).await?;
        Ok(article)
    });
    let app = application(Form::new("settings").persistence(persistence).schema([
        TextInput::new(Article::title).fill_using(|_, title: Value| async move {
            Ok(json!(title.as_str().expect("title").to_uppercase()))
        }),
        TextInput::new(Article::owner),
    ]));
    app.scope(async || {
        let mut article = article().await;
        let request = edit(&app).await(json!({"title":"ORIGINAL","owner":"Mine"}));
        article.update().title("MiXeD").await.expect("change");
        app.post(METHODS).json(request).await.assert_submitted();
        let saved = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(saved.title, "MiXeD");
        assert_eq!(saved.owner, "Mine");
    })
    .await;
}

#[derive(Deserialize)]
struct TransformedInput {
    title: usize,
    notes: Vec<TransformedNote>,
}

#[derive(Deserialize)]
struct TransformedNote {
    body: usize,
    annotations: Vec<TransformedAnnotation>,
}

#[derive(Deserialize)]
struct TransformedAnnotation {
    content: usize,
}

#[laravel::test]
async fn a_typed_writer_receives_transformed_values_for_preserved_fields_and_adopted_rows() {
    let persistence = mapping().save_using(|context, input: TransformedInput| async move {
        assert_eq!(input.title, 6);
        assert_eq!(context.get("title"), json!(6));
        assert_eq!(input.notes.len(), 1);
        assert_eq!(input.notes[0].body, 5);
        assert_eq!(input.notes[0].annotations[0].content, 7);
        Ok(Article::clone(
            &context.subject::<Article>()?.expect("article"),
        ))
    });
    let length =
        |_: Context, value: Value| async move { Ok(json!(value.as_str().expect("text").len())) };
    let app = application(
        Form::new("settings").persistence(persistence).schema((
            TextInput::new(Article::title).submit_using(length),
            Repeater::new("notes").relationship(Article::notes).schema((
                TextInput::new(Note::body).submit_using(length),
                Repeater::new("annotations")
                    .relationship(Note::annotations)
                    .schema([TextInput::new(Annotation::content).submit_using(length)]),
            )),
        )),
    );
    app.scope(async || {
        let mut article = article().await;
        let request = edit(&app).await(json!({"title":"Original", "notes":[]}));
        article.update().title("Remote").await.expect("change");
        let note = article.notes().create().body("Added").await.expect("note");
        note.annotations()
            .create()
            .content("Comment")
            .await
            .expect("annotation");
        app.post(METHODS).json(request).await.assert_submitted();
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Added"
        );
    })
    .await;
}

#[laravel::test]
async fn a_default_reveals_raw_attributes_and_singular_relationships_for_comparison() {
    let app = application(Form::new("settings").persistence(mapping()).schema((
        TextInput::new("mode").default("edit").submitted(false),
        Section::new("Editor").schema(|context: Context| async move {
            if context.get_string("mode").as_deref() != Some("edit") {
                return Ok(Vec::<Component>::new());
            }
            Ok(vec![
                TextInput::new(Article::title)
                    .fill_using(|_, value| async move {
                        Ok(json!(value.as_str().expect("title").to_uppercase()))
                    })
                    .into(),
                Section::new("Details")
                    .relationship(Article::details)
                    .schema([TextInput::new(Details::summary)])
                    .into(),
            ])
        }),
    )));
    app.scope(async || {
        let mut article = article().await;
        article.update().title("Example").await.expect("title");
        let details = article
            .details()
            .create()
            .summary("Before")
            .await
            .expect("details");
        let page = app.get(PAGE).await;
        let form = page.assert_ok().assert_inertia();
        let state = form.prop("page.schema.0.props.state").expect("state");
        assert_eq!(state["title"], "EXAMPLE");
        assert_eq!(state["details.summary"], "Before");
        let mut request = common::submit(state.clone());
        request["editBaseline"] = form
            .prop("page.schema.0.props.editBaseline")
            .expect("baseline")
            .clone();
        request["state"]["details.summary"] = json!("Edited");
        article.update().title("example").await.expect("change");
        app.post(METHODS).json(request).await.assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "example"
        );
        assert_eq!(
            Details::find_or_fail(details.id)
                .await
                .expect("details")
                .summary,
            "Edited"
        );
        assert_eq!(article.details().count().await.expect("details"), 1);
    })
    .await;
}

#[laravel::test]
async fn a_merged_driver_can_exclude_a_repeater_and_its_conflicting_children() {
    let app = application(
        Form::new("settings").persistence(mapping()).schema((
            Repeater::new("notes")
                .relationship(Article::notes)
                .submitted(state("title").is("Original"))
                .schema([TextInput::new(Note::body)]),
            TextInput::new(Article::title),
        )),
    );
    app.scope(async || {
        let mut article = article().await;
        let mut note = article.notes().create().body("Before").await.expect("note");
        let request = edit(&app).await(json!({
            "title":"Original", "notes":["mine"], "notes.mine._record":note.id,
            "notes.mine.body":"Draft"
        }));
        article.update().title("Closed").await.expect("close");
        note.update().body("Remote").await.expect("change");
        app.post(METHODS).json(request).await.assert_submitted();
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Remote"
        );
    })
    .await;
}

#[laravel::test]
async fn concurrent_additions_only_conflict_when_the_repeater_submits() {
    for submitted in [true, false] {
        let app = application(
            Form::new("settings").persistence(mapping()).schema((
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .submitted(submitted)
                    .schema([TextInput::new(Note::body)]),
                TextInput::new(Article::title),
            )),
        );
        app.scope(async || {
            let article = article().await;
            let draft = edit(&app).await(
                json!({"title":"Edited", "notes":["new"], "notes.new.body":"Draft"}),
            );
            article.notes().create().body("Remote").await.expect("note");
            let response = app.post(METHODS).json(draft).await;
            if submitted {
                response
                    .assert_ok()
                    .assert_json_path("conflict.reason", "structure");
            } else {
                response.assert_submitted();
            }
            assert_eq!(article.notes().count().await.expect("notes"), 1);
        })
        .await;
    }
}

#[laravel::test]
async fn clearing_an_excluded_repeater_keeps_both_existing_and_concurrently_added_rows() {
    let app = application(
        Form::new("settings").persistence(mapping()).schema((
            Repeater::new("notes")
                .relationship(Article::notes)
                .submitted(false)
                .schema([TextInput::new(Note::body)]),
            TextInput::new(Article::title),
        )),
    );
    app.scope(async || {
        let article = article().await;
        let first = article.notes().create().body("First").await.expect("note");
        let clear = edit(&app).await(json!({"title":"Edited", "notes":[]}));
        let second = article.notes().create().body("Second").await.expect("note");

        app.post(METHODS).json(clear).await.assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Edited"
        );
        assert_eq!(article.notes().count().await.expect("notes"), 2);
        assert_eq!(
            Note::find_or_fail(first.id).await.expect("note").body,
            "First"
        );
        assert_eq!(
            Note::find_or_fail(second.id).await.expect("note").body,
            "Second"
        );
    })
    .await;
}

#[laravel::test]
async fn clearing_a_changed_repeater_only_conflicts_when_its_merged_driver_submits_it() {
    let app = application(
        Form::new("settings")
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema((
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .submitted(state("owner").is("Ada"))
                    .schema([TextInput::new(Note::body)]),
                TextInput::new(Article::title),
                TextInput::new(Article::owner),
            )),
    );
    app.scope(async || {
        let mut article = article().await;
        let mut note = article.notes().create().body("Before").await.expect("note");
        let clear = edit(&app).await(json!({"owner":"Ada", "title":"Edited", "notes":[]}));
        article.update().owner("Grace").await.expect("exclude");
        note.update().body("Remote").await.expect("change");
        app.post(METHODS).json(clear).await.assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Edited"
        );
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Remote"
        );

        let clear = edit(&app).await(json!({"owner":"Grace", "title":"Blocked", "notes":[]}));
        article.update().owner("Ada").await.expect("include");
        note.update().body("Newer").await.expect("change");
        app.post(METHODS)
            .json(clear)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Edited"
        );
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Newer"
        );
    })
    .await;
}

#[laravel::test]
async fn a_later_remote_change_can_enable_submission_of_an_earlier_conflicting_field() {
    let app = application(
        Form::new("settings")
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema([
                TextInput::new(Article::title).submitted(state("owner").is("Grace")),
                TextInput::new(Article::owner),
            ]),
    );
    app.scope(async || {
        let mut article = article().await;
        let submit = edit(&app).await;
        article
            .update()
            .title("Remote")
            .owner("Grace")
            .await
            .expect("change");
        let mut request = submit(json!({"title":"Mine","owner":"Lin"}));
        let response = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        let owner = &response["conflict"]["fields"][0];
        assert_eq!(owner["path"], "owner");
        request["resolutions"] = json!({"owner":{"choice":"saved","token":owner["token"]}});
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.fields.0.path", "title")
            .assert_json_path("conflict.fields.0.saved", "Remote");
        app.post(METHODS)
            .json(submit(json!({"title":"Mine","owner":"Ada"})))
            .await
            .assert_ok()
            .assert_json_path("conflict.fields.0.saved", "Remote");
        app.post(METHODS)
            .json(submit(json!({"title":"Original","owner":"Ada"})))
            .await
            .assert_submitted();
        let saved = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(saved.title, "Remote");
        assert_eq!(saved.owner, "Grace");
    })
    .await;
}

#[laravel::test]
async fn the_participating_field_at_a_shared_path_cannot_skip_comparison_or_switch_columns() {
    for different in [false, true] {
        let column = if different {
            Article::owner
        } else {
            Article::title
        };
        let app = application(
            Form::new("settings")
                .persistence(
                    ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
                )
                .schema([
                    TextInput::new(Article::title).submitted(false),
                    TextInput::new("title").attribute(column).key("copy"),
                ]),
        );
        app.scope(async || {
            let mut article = article().await;
            let request = edit(&app).await(json!({"title":"Mine"}));
            article.update().title("Remote").await.expect("change");
            let response = app.post(METHODS).json(request).await.assert_ok().json();
            if different {
                assert_eq!(response["conflict"]["reason"], "structure");
            } else {
                assert_eq!(response["conflict"]["fields"][0]["saved"], "Remote");
            }
            let saved = Article::find_or_fail(article.id).await.expect("article");
            assert_eq!(saved.title, "Remote");
            assert_eq!(saved.owner, "Ada");
            if different {
                let request = edit(&app).await(json!({"title":"Mine"}));
                article.update().owner("Grace").await.expect("change");
                app.post(METHODS)
                    .json(request)
                    .await
                    .assert_ok()
                    .assert_json_path("conflict.reason", "structure");
                let saved = Article::find_or_fail(article.id).await.expect("article");
                assert_eq!(saved.owner, "Grace");

                let fresh = edit(&app).await(json!({"title":"Mine"}));
                app.post(METHODS).json(fresh).await.assert_submitted();
                let saved = Article::find_or_fail(article.id).await.expect("article");
                assert_eq!(saved.title, "Remote");
                assert_eq!(saved.owner, "Mine");
            }
        })
        .await;
    }
}

#[laravel::test]
async fn a_shared_repeater_checks_changed_json_only_when_the_attribute_submits() {
    for (revealed, submit_attribute) in [(false, true), (true, true), (false, false), (true, false)]
    {
        let editor = Section::new("Editor").schema(move |context: Context| async move {
            if revealed && context.get_string("mode").as_deref() != Some("show") {
                return Ok(Vec::new());
            }
            let helper = Repeater::new("notes")
                .key("helper")
                .attribute(ArticleWithMetadata::metadata)
                .submitted(submit_attribute)
                .schema([TextInput::new("body")]);
            let mapped = Repeater::new("notes")
                .key("mapped")
                .relationship(ArticleWithMetadata::notes)
                .schema([TextInput::new(Note::body)]);
            Ok(if revealed {
                vec![helper, mapped]
            } else {
                vec![mapped, helper]
            })
        });
        let form = Form::new("settings")
            .protect_against_conflicts(true)
            .subject(
                Subject::of::<ArticleWithMetadata>().resolve_using(|_| async {
                    ArticleWithMetadata::query().first_or_fail().await
                }),
            )
            .persistence(
                ModelPersistence::<ArticleWithMetadata>::new()
                    .authorize_using(|_, _| async { Ok(()) }),
            )
            .schema((TextInput::new("mode").live(true).submitted(false), editor));
        let app = common::without_test_transaction([
            Panel::new("admin").pages([Page::new("settings").content([form])])
        ])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .create();
        app.scope(async || {
            let connection = db::default_connection().expect("connection");
            connection.schema().create("articles", |table| {
                table.id();
                table.json("metadata");
            }).await.expect("create articles");
            connection.schema().create("persisted_notes", |table| {
                table.id();
                table.big_integer("article_id");
                table.string("body");
                table.integer("position").default(0);
            }).await.expect("create notes");
            let mut article = ArticleWithMetadata::create().metadata(json!([])).await.expect("article");
            let note = article.notes().create().body("Stored").await.expect("note");
            let state = json!({"mode":"show", "notes":["row"], "notes.row._record":note.id, "notes.row.body":"Edited"});
            let request = if revealed {
                let response = reveal(&app, "mode", &json!({"mode":"show"})).await;
                assert_eq!(response["state"]["notes.0._record"], note.id);
                submit_revealed(&response, state)
            } else {
                edit(&app).await(state)
            };

            let remote = json!([{"body":"Remote"}]);
            article.update().metadata(remote.clone()).await.expect("change");
            if submit_attribute {
                app.post(METHODS).json(request.clone()).await.assert_ok().assert_json_path("conflict.reason", "structure");
                assert_eq!(ArticleWithMetadata::find_or_fail(article.id).await.expect("article").metadata, remote);
                assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Stored");
                article.update().metadata(json!([])).await.expect("restore");
            }

            app.post(METHODS).json(request).await.assert_submitted();
            assert_eq!(Note::find_or_fail(note.id).await.expect("note").body, "Edited");
            let saved = ArticleWithMetadata::find_or_fail(article.id).await.expect("article");
            assert_eq!(saved.metadata, if submit_attribute { json!([{"_record":note.id,"body":"Edited"}]) } else { remote });
        }).await;
    }
}

#[laravel::test]
async fn a_shared_path_checks_the_related_owner_that_only_fills_it() {
    let app = application(
        Form::new("settings").persistence(mapping()).schema((
            Section::new("Article")
                .state_path("shared")
                .schema([TextInput::new(Article::title)]),
            Section::new("Details")
                .state_path("shared")
                .relationship(Article::details)
                .schema([TextInput::new("title")
                    .key("copy")
                    .attribute(Details::summary)
                    .submitted(false)]),
        )),
    );
    app.scope(async || {
        let article = article().await;
        let mut details = article
            .details()
            .create()
            .summary("Original")
            .await
            .expect("details");
        let request = edit(&app).await(json!({"shared.title":"Mine"}));
        details.update().summary("Remote").await.expect("change");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Original"
        );
    })
    .await;
}

#[laravel::test]
async fn a_nested_relationship_cannot_mask_a_changed_child_at_the_same_path() {
    let app = application(
        Form::new("settings").persistence(mapping()).schema((
            TextInput::new(Article::title),
            Section::new("Article")
                .state_path("details")
                .schema([Section::new("Details")
                    .state_path("content")
                    .relationship(Article::details)
                    .relationship_condition(false)
                    .schema([TextInput::new(Details::summary)])]),
            Section::new("Note")
                .state_path("details")
                .relationship(Article::featured_note)
                .schema([Section::new("Annotation")
                    .state_path("content")
                    .relationship(Note::annotation)
                    .schema([TextInput::new(Annotation::content)])]),
        )),
    );
    app.scope(async || {
        let article = article().await;
        let mut details = article.details().create().summary("Original").await.expect("details");
        let note = article.notes().create().body("Note").await.expect("note");
        note.annotations().create().content("Annotation").await.expect("annotation");
        let state = json!({"title":"Mine", "details.content.summary":"Original", "details.content.content":"Annotation"});
        let request = edit(&app).await(state.clone());
        details.update().subtitle(Some("Remote".to_owned())).await.expect("change");
        app.post(METHODS).json(request).await.assert_ok().assert_json_path("conflict.reason", "structure");
        assert_eq!(Details::find_or_fail(details.id).await.expect("details").subtitle.as_deref(), Some("Remote"));

        let request = edit(&app).await(state);
        article.details().delete().await.expect("remove");
        app.post(METHODS).json(request).await.assert_ok().assert_json_path("conflict.reason", "structure");
        assert_eq!(Article::find_or_fail(article.id).await.expect("article").title, "Original");
    }).await;
}

#[laravel::test]
async fn a_live_reveal_at_a_shared_path_extends_only_the_new_relationship() {
    for (remove, hide) in [(false, true), (true, true), (false, false), (true, false)] {
        let app = shared_details_app(remove);
        app.scope(async || {
            let article = article().await;
            let mut details = article
                .details()
                .create()
                .summary("Original")
                .await
                .expect("details");
            let note = article.notes().create().body("Note").await.expect("note");
            let annotation = note
                .annotations()
                .create()
                .content("Annotation")
                .await
                .expect("annotation");
            let attachment = annotation
                .attachments()
                .create()
                .name("Original attachment")
                .await
                .expect("attachment");
            let initial = json!({"mode":"show", "details.content.summary":"Original"});
            let draft = if hide {
                json!({"mode":"hide", "details.content.summary":"Edited"})
            } else {
                json!({
                    "mode":"show", "details.content.summary":"Edited", "details.content.content":"Edited annotation",
                    "details.content.attachments":["attachment"],
                    "details.content.attachments.attachment._record":attachment.id,
                    "details.content.attachments.attachment.name":"Original attachment"
                })
            };
            if remove {
                let mut update = common::update("mode", &initial);
                update["editBaseline"] = edit(&app).await(initial.clone())["editBaseline"].clone();
                details
                    .update()
                    .subtitle(Some("Remote".to_owned()))
                    .await
                    .expect("change");
                let response = app.post(METHODS).json(update).await.assert_ok().json();
                app.post(METHODS)
                    .json(submit_revealed(&response, draft.clone()))
                    .await
                    .assert_ok()
                    .assert_json_path("conflict.reason", "structure");
                assert_eq!(
                    Details::find_or_fail(details.id)
                        .await
                        .expect("details")
                        .subtitle
                        .as_deref(),
                    Some("Remote")
                );
            }

            let response = reveal(&app, "mode", &initial).await;
            assert_eq!(response["state"]["details.content.content"], "Annotation");
            assert_eq!(response["state"]["details.content.attachments.0._record"], attachment.id);
            if hide {
                let mut update = common::update(
                    "mode", &json!({"mode":"hide", "details.content.summary":"Original"}),
                );
                update["editBaseline"] = response["editBaseline"].clone();
                let hidden = app.post(METHODS).json(update).await.assert_ok().json();
                assert!(hidden["editBaseline"].is_null());
            }
            app.post(METHODS)
                .json(submit_revealed(&response, draft))
                .await
                .assert_submitted();
            assert_eq!(
                Annotation::find_or_fail(annotation.id)
                    .await
                    .expect("annotation")
                    .content,
                if hide { "Annotation" } else { "Edited annotation" }
            );
            assert_eq!(
                Attachment::find_or_fail(attachment.id).await.expect("attachment").name,
                "Original attachment"
            );
            if remove {
                assert_eq!(article.details().count().await.expect("count"), 0);
            } else {
                assert_eq!(
                    Details::find_or_fail(details.id)
                        .await
                        .expect("details")
                        .summary,
                    "Edited"
                );
            }
        })
        .await;
    }
}

fn shared_details_app(remove: bool) -> Application {
    application(
        Form::new("settings").persistence(mapping()).schema((
            TextInput::new("mode").live(true).submitted(false),
            Section::new("Article")
                .state_path("details")
                .schema([Section::new("Details")
                    .state_path("content")
                    .relationship(Article::details)
                    .relationship_condition(!remove)
                    .schema([TextInput::new(Details::summary)])]),
            Section::new("Editor").schema(|context: Context| async move {
                if context.get_string("mode").as_deref() != Some("show") {
                    return Ok(Vec::new());
                }
                Ok(vec![
                    Section::new("Note")
                        .state_path("details")
                        .relationship(Article::featured_note)
                        .schema([Section::new("Annotation")
                            .state_path("content")
                            .relationship(Note::annotation)
                            .schema((
                                TextInput::new(Annotation::content),
                                Repeater::new("attachments")
                                    .relationship(Annotation::attachments)
                                    .schema([TextInput::new(Attachment::name)]),
                            ))]),
                ])
            }),
        )),
    )
}

#[laravel::test]
async fn hiding_a_real_descendant_does_not_let_a_conditional_delete_bypass_its_snapshot() {
    let app = application(
        Form::new("settings")
            .persistence(mapping().save_using(|_, _: Value| async { panic!("conflicting save") }))
            .schema((
                TextInput::new("mode").live(true).submitted(false),
                Section::new("Editor").schema(|context: Context| async move {
                    let annotation = Section::new("Annotation")
                        .relationship(Note::annotation)
                        .relationship_condition(false);
                    let annotation = if context.get_string("mode").as_deref() == Some("show") {
                        annotation.schema((
                            TextInput::new(Annotation::content),
                            Repeater::new("attachments")
                                .relationship(Annotation::attachments)
                                .schema([TextInput::new(Attachment::name)]),
                        ))
                    } else {
                        annotation.schema([TextInput::new(Annotation::content)])
                    };
                    Ok(vec![
                        Section::new("Note")
                            .relationship(Article::featured_note)
                            .schema([annotation]),
                    ])
                }),
            )),
    );
    app.scope(async || {
        let article = article().await;
        let note = article.notes().create().body("Note").await.expect("note");
        let annotation = note
            .annotations()
            .create()
            .content("Original")
            .await
            .expect("annotation");
        let mut attachment = annotation
            .attachments()
            .create()
            .name("Original")
            .await
            .expect("attachment");
        let shown = json!({"mode":"show", "featured_note.annotation.content":"Original"});
        let response = reveal(&app, "mode", &shown).await;
        assert_eq!(
            response["state"]["featured_note.annotation.attachments.0._record"],
            attachment.id
        );
        attachment.update().name("Remote").await.expect("change");
        let hidden = json!({"mode":"hide", "featured_note.annotation.content":"Original"});
        app.post(METHODS)
            .json(submit_revealed(&response, hidden))
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Attachment::find_or_fail(attachment.id)
                .await
                .expect("attachment")
                .name,
            "Remote"
        );
    })
    .await;
}

#[laravel::test]
async fn reopening_a_shared_relationship_checks_its_original_identity_and_value() {
    let app = shared_details_app(false);
    app.scope(async || {
        let article = article().await;
        article
            .details()
            .create()
            .summary("Original")
            .await
            .expect("details");
        let note = article.notes().create().body("Note").await.expect("note");
        let mut annotation = note
            .annotations()
            .create()
            .content("Original")
            .await
            .expect("annotation");
        let shown = json!({"mode":"show", "details.content.summary":"Original"});
        let response = reveal(&app, "mode", &shown).await;
        let hidden = json!({"mode":"hide", "details.content.summary":"Edited"});
        let mut update = common::update("mode", &hidden);
        update["editBaseline"] = response["editBaseline"].clone();
        app.post(METHODS).json(update).await.assert_ok();

        annotation.update().content("Remote").await.expect("change");
        let mut update = common::update("mode", &shown);
        update["editBaseline"] = response["editBaseline"].clone();
        let reopened = app.post(METHODS).json(update).await.assert_ok().json();
        assert!(reopened["editBaseline"].is_null());
        let draft = common::holding(shown, json!({"details.content.content":"Mine"}));
        let request = submit_revealed(&response, draft);
        app.post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .assert_json_path("conflict.fields.0.saved", "Remote");
        note.annotations().delete().await.expect("delete");
        app.post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        note.annotations()
            .create()
            .content("Original")
            .await
            .expect("replacement");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");

        article.details().delete().await.expect("delete");
        let request = submit_revealed(&response, hidden);
        app.post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        article
            .details()
            .create()
            .summary("Original")
            .await
            .expect("replacement");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
    })
    .await;
}

#[laravel::test]
async fn protected_conflicts_require_manual_recovery_without_returning_values() {
    for hidden in [false, true] {
        let title = TextInput::new(Article::title);
        let title = if hidden {
            title
                .hidden(state("owner").is("Grace"))
                .submitted_when_hidden(true)
        } else {
            title
                .disabled(state("owner").is("Grace"))
                .submitted_when_disabled(true)
        };
        let app = application(
            Form::new("settings")
                .persistence(
                    ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
                )
                .schema([title, TextInput::new(Article::owner)]),
        );
        app.scope(async || {
            let mut article = article().await;
            let request = edit(&app).await(json!({"title":"Mine", "owner":"Ada"}));
            article
                .update()
                .title("Sensitive")
                .owner("Grace")
                .await
                .expect("change");
            let response = app.post(METHODS).json(request).await.assert_ok().json();
            assert_eq!(
                response["conflict"],
                json!({"reason":"structure", "fields":[]})
            );
            assert!(!response.to_string().contains("Sensitive"));
        })
        .await;
    }
}

#[laravel::test]
async fn a_remote_driver_cannot_delete_a_singular_child_that_was_never_shown() {
    let app = application(
        Form::new("settings")
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema((
                TextInput::new(Article::owner),
                Section::new("Editor").schema(|context: Context| async move {
                    if context.get_string("owner").as_deref() != Some("Grace") {
                        return Ok(Vec::new());
                    }
                    Ok(vec![
                        Section::new("Details")
                            .relationship(Article::details)
                            .relationship_condition(false)
                            .schema([TextInput::new("helper").default("published")]),
                    ])
                }),
            )),
    );
    app.scope(async || {
        let mut article = article().await;
        let details = article
            .details()
            .create()
            .summary("Original")
            .await
            .expect("details");
        let request = edit(&app).await(json!({"owner":"Ada"}));
        article.update().owner("Grace").await.expect("change");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Details::find_or_fail(details.id)
                .await
                .expect("details")
                .summary,
            "Original"
        );
    })
    .await;
}

#[laravel::test]
async fn a_revealed_singular_subject_is_the_evidence_even_when_it_was_absent() {
    for exists in [true, false] {
        let changed = Arc::new(AtomicBool::new(false));
        let app = application(Form::new("settings").persistence(mapping()).schema((
            TextInput::new("mode").live(true).submitted(false),
            Section::new("Editor").schema(move |context: Context| {
                let changed = Arc::clone(&changed);
                async move {
                    if context.get_string("mode").as_deref() != Some("show") {
                        return Ok(Vec::new());
                    }
                    let summary = TextInput::new(Details::summary)
                        .default("Missing")
                        .fill_using(move |_, value| {
                            let changed = Arc::clone(&changed);
                            async move {
                                if !changed.swap(true, Ordering::SeqCst) {
                                    let article = Article::query().first_or_fail().await?;
                                    if exists {
                                        article
                                            .details()
                                            .first_or_fail()
                                            .await?
                                            .update()
                                            .summary("Remote")
                                            .await?;
                                    } else {
                                        article.details().create().summary("Remote").await?;
                                    }
                                }
                                Ok(value)
                            }
                        });
                    Ok(vec![
                        Section::new("Details")
                            .relationship(Article::details)
                            .schema([summary]),
                    ])
                }
            }),
        )));
        app.scope(async || {
            let article = article().await;
            if exists {
                article
                    .details()
                    .create()
                    .summary("Original")
                    .await
                    .expect("details");
            }
            let response = reveal(&app, "mode", &json!({"mode":"show"})).await;
            assert_eq!(
                response["state"]["details.summary"],
                if exists { "Original" } else { "Missing" }
            );
            let request =
                submit_revealed(&response, json!({"mode":"show", "details.summary":"Mine"}));
            let comparison = app.post(METHODS).json(request).await.assert_ok().json();
            if exists {
                assert_eq!(comparison["conflict"]["fields"][0]["saved"], "Remote");
            } else {
                assert_eq!(comparison["conflict"]["reason"], "structure");
            }
            assert_eq!(
                article
                    .details()
                    .first_or_fail()
                    .await
                    .expect("child")
                    .summary,
                "Remote"
            );
        })
        .await;
    }
}

#[laravel::test]
async fn the_merged_schema_recomputes_fixed_submission_flags_before_comparing_fields() {
    let app = application(
        Form::new("settings")
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema((
                Section::new("Editor").schema(|context: Context| async move {
                    let submits = context.get_string("owner").as_deref() == Some("Grace");
                    Ok(vec![TextInput::new(Article::title).submitted(submits)])
                }),
                TextInput::new(Article::owner),
            )),
    );
    app.scope(async || {
        let mut article = article().await;
        let submit = edit(&app).await;
        article
            .update()
            .title("Remote")
            .owner("Grace")
            .await
            .expect("change");
        let mut request = submit(json!({"title":"Mine", "owner":"Lin"}));
        let response = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        let owner = &response["conflict"]["fields"][0];
        assert_eq!(owner["path"], "owner");
        request["resolutions"] = json!({"owner":{"choice":"saved","token":owner["token"]}});
        for request in [request, submit(json!({"title":"Mine","owner":"Ada"}))] {
            app.post(METHODS)
                .json(request)
                .await
                .assert_ok()
                .assert_json_path("conflict.fields.0.saved", "Remote");
        }
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Remote"
        );
    })
    .await;
}

#[laravel::test]
async fn neither_a_draft_nor_a_remote_control_can_redirect_a_write_to_another_column() {
    let app = application(
        Form::new("settings")
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema((
                TextInput::new(Article::owner),
                Section::new("Editor").schema(|context: Context| async move {
                    let column = if context.get_string("owner").as_deref() == Some("Grace") {
                        Article::owner
                    } else {
                        Article::title
                    };
                    Ok(vec![TextInput::new("caption").attribute(column)])
                }),
            )),
    );
    app.scope(async || {
        let mut article = article().await;
        let submit = edit(&app).await;
        for owner in ["Grace", "Ada"] {
            if owner == "Ada" {
                article.update().owner("Grace").await.expect("change");
            }
            app.post(METHODS)
                .json(submit(json!({"owner":owner,"caption":"Mine"})))
                .await
                .assert_ok()
                .assert_json_path("conflict.reason", "structure");
        }
        let saved = Article::find_or_fail(article.id).await.expect("article");
        assert_eq!(saved.title, "Original");
        assert_eq!(saved.owner, "Grace");
    })
    .await;
}

#[laravel::test]
async fn revealing_an_unrelated_field_keeps_a_valid_choice_without_advancing_the_original() {
    let app = application(
        Form::new("settings")
            .persistence(
                ModelPersistence::<Article>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema((
                TextInput::new(Article::title),
                TextInput::new("mode").submitted(false).live(true),
                Section::new("Editor").schema(|context: Context| async move {
                    if context.get_string("mode").as_deref() == Some("show") {
                        return Ok(vec![TextInput::new(Article::owner)]);
                    }
                    Ok(Vec::new())
                }),
            )),
    );
    app.scope(async || {
        let mut article = article().await;
        let mut request = edit(&app).await(json!({"mode":"hide", "title":"Mine"}));
        article.update().title("Remote").await.expect("change");
        let response = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        let title = &response["conflict"]["fields"][0];
        assert_eq!(title["saved"], "Remote");
        request["state"]["mode"] = json!("show");
        let mut update = common::update("mode", &request["state"]);
        update["editBaseline"] = request["editBaseline"].clone();
        let revealed = app.post(METHODS).json(update).await.assert_ok().json();
        assert!(revealed["editBaseline"].is_string());
        request["editBaseline"] = revealed["editBaseline"].clone();
        request["state"]["owner"] = revealed["state"]["owner"].clone();
        app.post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .assert_json_path("conflict.fields.0.saved", "Remote");
        request["resolutions"] = json!({"title":{"choice":"draft","token":title["token"]}});
        app.post(METHODS).json(request).await.assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Mine"
        );
    })
    .await;
}

#[laravel::test]
async fn a_remote_addition_is_retained_without_running_child_writes_or_hooks() {
    let notes = ModelPersistence::<Note>::new()
        .mutate_data_before_save_using(|_, _| async { panic!("adopted mutation") })
        .save_using(|_, _: Value| async { panic!("adopted save") });
    let app = application(
        Form::new("settings").persistence(mapping()).schema((
            TextInput::new(Article::title),
            Repeater::new("notes")
                .relationship(Article::notes)
                .relationship_persistence(notes)
                .schema((
                    TextInput::new(Note::body).fill_using(|_, value| async move {
                        Ok(json!(value.as_str().expect("body").to_uppercase()))
                    }),
                    Repeater::new("annotations")
                        .relationship(Note::annotations)
                        .schema([TextInput::new(Annotation::content).fill_using(
                            |_, value| async move {
                                Ok(json!(value.as_str().expect("content").to_uppercase()))
                            },
                        )]),
                )),
        )),
    );
    app.scope(async || {
        let article = article().await;
        let request = edit(&app).await(json!({"title":"Mine", "notes":[]}));
        let note = article.notes().create().body("MiXeD").await.expect("note");
        let annotation = note
            .annotations()
            .create()
            .content("Original")
            .await
            .expect("annotation");
        app.post(METHODS).json(request).await.assert_submitted();
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "MiXeD"
        );
        assert_eq!(
            Annotation::find_or_fail(annotation.id)
                .await
                .expect("annotation")
                .content,
            "Original"
        );
    })
    .await;
}

#[laravel::test]
async fn a_fill_pass_cannot_certify_a_newer_version_of_the_child_than_the_one_it_displayed() {
    let changed = Arc::new(AtomicBool::new(false));
    let persistence = mapping().mutate_data_before_fill_using(move |_, data| {
        let changed = Arc::clone(&changed);
        async move {
            if !changed.swap(true, Ordering::SeqCst) {
                Note::query()
                    .first_or_fail()
                    .await?
                    .update()
                    .body("Remote")
                    .await?;
            }
            Ok(data)
        }
    });
    let app = application(
        Form::new("settings")
            .persistence(persistence)
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)])]),
    );
    app.scope(async || {
        let article = article().await;
        let note = article
            .notes()
            .create()
            .body("Original")
            .await
            .expect("note");
        let request = edit(&app).await(json!({"notes":[]}));
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Remote"
        );
    })
    .await;
}

#[laravel::test]
async fn a_live_reveal_compares_against_the_row_it_displayed_not_a_later_read() {
    let changed = Arc::new(AtomicBool::new(false));
    let notes = ModelPersistence::<Note>::new().mutate_data_before_fill_using(move |_, data| {
        let changed = Arc::clone(&changed);
        async move {
            if !changed.swap(true, Ordering::SeqCst) {
                Note::query()
                    .first_or_fail()
                    .await?
                    .update()
                    .body("Remote")
                    .await?;
            }
            Ok(data)
        }
    });
    let app = application(Form::new("settings").persistence(mapping()).schema((
        TextInput::new("mode").live(true).submitted(false),
        Section::new("Editor").schema(move |context: Context| {
            let notes = notes.clone();
            async move {
                if context.get_string("mode").as_deref() != Some("show") {
                    return Ok(Vec::new());
                }
                Ok(vec![
                    Repeater::new("notes")
                        .relationship(Article::notes)
                        .relationship_persistence(notes)
                        .schema([TextInput::new(Note::body)]),
                ])
            }
        }),
    )));
    app.scope(async || {
        let article = article().await;
        let note = article
            .notes()
            .create()
            .body("Original")
            .await
            .expect("note");
        let response = reveal(&app, "mode", &json!({"mode":"show"})).await;
        assert_eq!(response["state"]["notes.0.body"], "Original");
        let clear = submit_revealed(&response, json!({"mode":"show","notes":[]}));
        app.post(METHODS)
            .json(clear)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Remote"
        );
    })
    .await;
}

#[laravel::test]
async fn a_reveal_cannot_certify_a_new_child_under_a_locally_removed_parent() {
    for scenario in [
        "singular",
        "collection",
        "filtered",
        "mounted",
        "empty",
        "later",
    ] {
        let details = Section::new("Details").schema(move |context: Context| async move {
            let advanced = context.get_string("/mode").as_deref() == Some("advanced");
            if !advanced && scenario != "mounted" {
                return Ok(Vec::new());
            }
            let child = if scenario == "singular" {
                Component::from(
                    Section::new("Annotation")
                        .relationship(Note::annotation)
                        .schema([TextInput::new(Annotation::content).default("New")]),
                )
            } else {
                let mut annotations = Repeater::new("annotations")
                    .relationship(Note::annotations)
                    .schema([TextInput::new(Annotation::content)]);
                if matches!(scenario, "filtered" | "empty" | "later") {
                    annotations = annotations.relationship_persistence(
                        ModelPersistence::<Annotation>::new().modify_query_using(|query| {
                            query.filter(Annotation::content.ne("Remote"))
                        }),
                    );
                }
                Component::from(annotations)
            };
            let mut fields = vec![child];
            if scenario == "mounted" && advanced {
                fields.push(TextInput::new("helper").submitted(false).into());
            }
            Ok(fields)
        });
        let app = application(
            Form::new("settings").persistence(mapping()).schema((
                TextInput::new("mode").live(true).submitted(false),
                Repeater::new("notes")
                    .relationship(Article::notes)
                    .schema((TextInput::new(Note::body), details)),
            )),
        );
        app.scope(async || {
            let article = article().await;
            let kept = article.notes().create().body("A").await.expect("note");
            let removed = article.notes().create().body("B").await.expect("note");
            let state = json!({
                "mode":"advanced", "notes":["a"], "notes.a._record":kept.id, "notes.a.body":"A"
            });
            let mut submit = edit(&app).await(state.clone());
            let insert = async || {
                removed
                    .annotations()
                    .create()
                    .content("Remote")
                    .await
                    .expect("annotation")
            };
            let before = if matches!(scenario, "empty" | "later") {
                None
            } else {
                Some(insert().await)
            };
            let mut update = common::update("mode", &state);
            update["editBaseline"] = submit["editBaseline"].clone();
            let response = app.post(METHODS).json(update).await.assert_ok().json();
            let annotation = if let Some(annotation) = before {
                assert!(response.get("editBaseline").is_none());
                annotation
            } else {
                submit = submit_revealed(&response, state);
                if scenario == "empty" {
                    app.post(METHODS).json(submit).await.assert_submitted();
                    assert_eq!(Note::query().count().await.expect("notes"), 1);
                    return;
                }
                insert().await
            };
            app.post(METHODS)
                .json(submit)
                .await
                .assert_ok()
                .assert_json_path("conflict.reason", "structure");
            assert_eq!(
                Annotation::find_or_fail(annotation.id)
                    .await
                    .expect("annotation")
                    .content,
                "Remote"
            );
        })
        .await;
    }
}

#[laravel::test]
async fn a_save_mutation_cannot_remove_a_changed_child_before_a_custom_write() {
    let persistence = mapping()
        .mutate_data_before_save_using(|_, mut data| async move {
            data.insert("notes".to_owned(), json!([]));
            Ok(data)
        })
        .save_using(|_, _: Value| async { panic!("conflicting save") });
    let app = application(
        Form::new("settings")
            .persistence(persistence)
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)])]),
    );
    app.scope(async || {
        let article = article().await;
        let mut note = article
            .notes()
            .create()
            .body("Original")
            .await
            .expect("note");
        let request = edit(&app).await(
            json!({"notes":["mine"], "notes.mine._record":note.id, "notes.mine.body":"Original"}),
        );
        note.update().body("Remote").await.expect("change");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Remote"
        );
    })
    .await;
}

#[laravel::test]
async fn a_merged_driver_cannot_redirect_a_filtered_repeater_at_the_same_path() {
    let app = application(
        Form::new("settings")
            .persistence(mapping().save_using(|_, _: Value| async { panic!("conflicting save") }))
            .schema((
                TextInput::new(Article::title),
                Section::new("Details").schema(|context: Context| async move {
                    let body = if context.get_string("title").as_deref() == Some("Published") {
                        "Published"
                    } else {
                        "Draft"
                    };
                    Ok([Repeater::new("notes")
                        .relationship(Article::notes)
                        .relationship_persistence(
                            ModelPersistence::<Note>::new()
                                .modify_query_using(move |query| query.filter(Note::body.eq(body))),
                        )
                        .schema([TextInput::new(Note::body)])])
                }),
            )),
    );
    app.scope(async || {
        let mut article = article().await;
        for body in ["Draft", "Published"] {
            article.notes().create().body(body).await.expect("note");
        }
        let request = edit(&app).await(json!({"title":"Original", "notes":[]}));
        article.update().title("Published").await.expect("publish");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(article.notes().count().await.expect("notes"), 2);
    })
    .await;
}

#[laravel::test]
async fn removing_a_parent_checks_children_revealed_only_by_its_reconstructed_defaults() {
    let notes = Repeater::new("notes")
        .relationship(Article::notes)
        .relationship_persistence(
            ModelPersistence::<Note>::new().mutate_data_before_fill_using(
                |_, mut values| async move {
                    values.insert("kind".to_owned(), json!("plain"));
                    Ok(values)
                },
            ),
        )
        .schema(|context: Context| async move {
            let mut fields = vec![Component::from(
                TextInput::new("kind").default("threaded").submitted(false),
            )];
            if context.get_string("kind").as_deref() == Some("threaded") {
                fields.push(
                    Repeater::new("annotations")
                        .relationship(Note::annotations)
                        .schema([TextInput::new(Annotation::content)])
                        .into(),
                );
            }
            Ok(fields)
        });
    let app = application(Form::new("settings").persistence(mapping()).schema([notes]));
    app.scope(async || {
        let article = article().await;
        let note = article.notes().create().body("Thread").await.expect("note");
        let mut annotation = note
            .annotations()
            .create()
            .content("Before")
            .await
            .expect("annotation");
        let request = edit(&app).await(json!({"notes":[]}));
        annotation
            .update()
            .content("Changed")
            .await
            .expect("change");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(note.annotations().count().await.expect("annotations"), 1);
        app.post(METHODS)
            .json(edit(&app).await(json!({"notes":[]})))
            .await
            .assert_submitted();
        assert_eq!(note.annotations().count().await.expect("annotations"), 0);
    })
    .await;
}

#[laravel::test]
async fn deleting_a_parent_with_unverified_descendants_below_a_filter_stops_before_custom_writes() {
    let app = application(
        Form::new("settings")
            .persistence(mapping().save_using(|_, _: Value| async { panic!("unverified save") }))
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .schema([Repeater::new("annotations")
                    .relationship(Note::annotations)
                    .relationship_persistence(
                        ModelPersistence::<Annotation>::new().modify_query_using(|query| {
                            query.filter(Annotation::content.ne("hidden"))
                        }),
                    )
                    .schema([Repeater::new("attachments")
                        .relationship(Annotation::attachments)
                        .schema([TextInput::new(Attachment::name)])])])]),
    );
    app.scope(async || {
        let article = article().await;
        let note = article
            .notes()
            .create()
            .body("Original")
            .await
            .expect("note");
        let annotation = note
            .annotations()
            .create()
            .content("hidden")
            .await
            .expect("annotation");
        let mut attachment = annotation
            .attachments()
            .create()
            .name("Before")
            .await
            .expect("attachment");
        let request = edit(&app).await(json!({"notes":[]}));
        attachment.update().name("Changed").await.expect("change");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Attachment::find_or_fail(attachment.id)
                .await
                .expect("attachment")
                .name,
            "Changed"
        );
    })
    .await;
}

#[laravel::test]
async fn a_hidden_dynamic_item_schema_blocks_parent_removal_before_custom_writes() {
    let called = Arc::new(AtomicBool::new(false));
    let schema_called = Arc::clone(&called);
    let annotations = Repeater::new("annotations")
        .relationship(Note::annotations)
        .hidden(true)
        .schema(move |_: Context| {
            schema_called.store(true, Ordering::SeqCst);
            async {
                Ok([Repeater::new("attachments")
                    .relationship(Annotation::attachments)
                    .schema([TextInput::new(Attachment::name)])])
            }
        });
    let app = application(
        Form::new("settings")
            .persistence(mapping().save_using(|_, _: Value| async { panic!("unverified save") }))
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .schema([annotations])]),
    );
    app.scope(async || {
        let article = article().await;
        let note = article.notes().create().body("Keep").await.expect("note");
        let annotation = note
            .annotations()
            .create()
            .content("hidden")
            .await
            .expect("annotation");
        let request = edit(&app).await(json!({"notes":[]}));
        let attachment = annotation
            .attachments()
            .create()
            .name("New")
            .await
            .expect("attachment");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert!(!called.load(Ordering::SeqCst));
        Note::find_or_fail(note.id).await.expect("note");
        Annotation::find_or_fail(annotation.id)
            .await
            .expect("annotation");
        Attachment::find_or_fail(attachment.id)
            .await
            .expect("attachment");
    })
    .await;
}

#[laravel::test]
async fn a_repeater_transform_cannot_drop_a_changed_row() {
    let app = application(
        Form::new("settings")
            .persistence(mapping().save_using(|_, _: Value| async { panic!("conflicting save") }))
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .schema([TextInput::new(Note::body)])
                .submit_using(|_, _| async { Ok(json!([])) })]),
    );
    app.scope(async || {
        let article = article().await;
        let mut note = article.notes().create().body("Before").await.expect("note");
        let request = edit(&app).await(
            json!({"notes":["a"], "notes.a._record":note.id,"notes.a.body":"Before"}),
        );
        note.update().body("Changed").await.expect("change");
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Changed"
        );
    })
    .await;
}

#[laravel::test]
async fn generation_changes_invalidate_the_edit_and_password_conflicts_expose_no_values() {
    let app = application(
        Form::new("settings")
            .persistence(mapping().generation_using(|article| article.owner.clone()))
            .schema([TextInput::new(Article::title).password()]),
    );
    app.scope(async || {
        let mut article = article().await;
        let request = edit(&app).await(json!({"title":"Mine"}));
        article.update().title("Sensitive").await.expect("change");
        let response = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        let comparison = &response["conflict"]["fields"][0];
        assert_eq!(comparison["path"], "title");
        assert!(comparison["token"].is_string());
        assert!(comparison.get("draft").is_none());
        assert!(comparison.get("saved").is_none());
        article
            .update()
            .owner("Other generation")
            .await
            .expect("change");
        let response = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(response["conflict"]["reason"], "reload");
    })
    .await;
}

#[laravel::test]
async fn singular_membership_changes_and_conditional_deletion_conflict_before_custom_writes() {
    let app = application(
        Form::new("settings")
            .persistence(mapping().save_using(|_, _: Value| async { panic!("conflicting save") }))
            .schema((
                TextInput::new(Article::title),
                TextInput::new("mode").submitted(false),
                Section::new("Details")
                    .relationship(Article::details)
                    .relationship_condition(state("mode").is("keep"))
                    .schema([TextInput::new(Details::summary)]),
            )),
    );
    app.scope(async || {
        let article = article().await;
        let absent = edit(&app).await(json!({"title":"Mine","mode":"keep","details.summary":null}));
        let mut details = article
            .details()
            .create()
            .summary("Before")
            .await
            .expect("details");
        let response = app.post(METHODS).json(absent).await.assert_ok().json();
        assert_eq!(response["conflict"]["reason"], "structure");
        let submit = edit(&app).await;
        details.update().summary("After").await.expect("change");
        for mode in ["remove", "keep"] {
            if mode == "keep" {
                article.details().delete().await.expect("remove");
            }
            let request = submit(json!({"title":"Mine","mode":mode,"details.summary":"Before"}));
            let response = app.post(METHODS).json(request).await.assert_ok().json();
            assert_eq!(response["conflict"]["reason"], "structure");
        }
        assert_eq!(article.details().count().await.expect("count"), 0);
    })
    .await;
}

#[laravel::test]
async fn missing_rows_only_conflict_on_submit_under_their_original_parent() {
    let app = application(
        Form::new("settings")
            .persistence(mapping())
            .schema([Repeater::new("notes")
                .relationship(Article::notes)
                .schema([Section::new("Annotation")
                    .relationship(Note::annotation)
                    .schema([Repeater::new("attachments")
                        .relationship(Annotation::attachments)
                        .default_items(0)
                        .schema([TextInput::new(Attachment::name)])])])]),
    );
    app.scope(async || {
        let article = article().await;
        let first = article.notes().create().body("First").await.expect("note");
        let second = article.notes().create().body("Second").await.expect("note");
        let annotation = first
            .annotations()
            .create()
            .content("First")
            .await
            .expect("annotation");
        second
            .annotations()
            .create()
            .content("Second")
            .await
            .expect("annotation");
        let attachment = annotation
            .attachments()
            .create()
            .name("Original")
            .await
            .expect("attachment");
        let submit = edit(&app).await;
        let mut state = json!({
            "notes":["row"], "notes.row._record":second.id,
            "notes.row.annotation.attachments":["file"],
            "notes.row.annotation.attachments.file._record":attachment.id,
            "notes.row.annotation.attachments.file.name":"Edited"
        });
        app.post(METHODS)
            .json(submit(state.clone()))
            .await
            .assert_status(404);

        state["notes.row._record"] = json!(first.id);
        annotation.attachments().delete().await.expect("delete");
        let request = submit(state.clone());
        let mut update = common::update("notes.row.annotation.attachments.file.name", &state);
        update["editBaseline"] = request["editBaseline"].clone();
        app.post(METHODS).json(update).await.assert_status(404);
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
    })
    .await;
}

#[laravel::test]
async fn owned_rows_merge_by_record_key_and_conflicting_clears_or_missing_records_do_not_write() {
    let app = application(
        Form::new("settings").persistence(mapping()).schema((
            TextInput::new(Article::title),
            Repeater::new("notes")
                .relationship(Article::notes)
                .order_column(Note::position)
                .schema([TextInput::new(Note::body)]),
        )),
    );
    app.scope(async || {
        let article = article().await;
        let mut first = article
            .notes()
            .create()
            .body("First")
            .position(1)
            .await
            .expect("first");
        let mut second = article
            .notes()
            .create()
            .body("Second")
            .position(2)
            .await
            .expect("second");
        let submit = edit(&app).await;
        first.update().position(2).await.expect("reorder");
        second
            .update()
            .position(1)
            .body("Remote")
            .await
            .expect("reorder");
        article
            .notes()
            .create()
            .body("New")
            .position(3)
            .await
            .expect("new");
        let clear = submit(json!({"title":"Clear", "notes":[]}));
        let response = app.post(METHODS).json(clear).await.assert_ok().json();
        assert_eq!(response["conflict"]["reason"], "structure");
        let request = submit(json!({"title":"Mine", "notes":["a","b"],
            "notes.a._record":first.id,"notes.a.body":"Edited",
            "notes.b._record":second.id,"notes.b.body":"Second"}));
        let response = app
            .post(METHODS)
            .json(request)
            .await
            .assert_submitted()
            .json();
        let saved = &response["submitted"]["state"];
        assert_eq!(saved["notes.0.body"], "Remote");
        assert_eq!(saved["notes.1.body"], "Edited");
        assert_eq!(saved["notes.2.body"], "New");
        let mut draft = saved.clone();
        draft["title"] = json!("Not saved");
        draft["notes.0.body"] = json!("Stale");
        let request = edit(&app).await(draft);
        article.notes().delete().await.expect("remove");
        let response = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(response["conflict"]["reason"], "structure");
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Mine"
        );
    })
    .await;
}
