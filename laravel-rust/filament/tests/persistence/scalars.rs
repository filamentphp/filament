use filament::forms::{Form, Repeater, TextInput};
use filament::schemas::{Component, CustomComponent, Section};
use filament::{Context, Page, Panel, Subject};
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{Article, Details, Note, common, edit, mapping, migrations, reveal, submit_revealed};
use common::{METHODS, Submission};

fn editor() -> Application {
    let visibility = Section::new("Visibility").schema(|context: Context| async move {
        if context.get_string("mode").as_deref() != Some("show") {
            return Ok(Vec::new());
        }
        Ok(vec![
            TextInput::new("display").default("full").submitted(false),
        ])
    });
    let fields = Section::new("Editor").schema(|context: Context| async move {
        if context.get_string("display").as_deref() != Some("full") {
            return Ok(Vec::<Component>::new());
        }
        Ok(vec![
            TextInput::new("headline")
                .attribute(Article::title)
                .default("Untitled")
                .fill_using(|_, value| async move {
                    Ok(json!(format!("Title: {}", value.as_str().expect("title"))))
                })
                .submit_using(|_, value| async move {
                    Ok(json!(
                        value
                            .as_str()
                            .expect("headline")
                            .trim_start_matches("Title: ")
                    ))
                })
                .into(),
            Section::new("Details")
                .state_path("details")
                .relationship(Article::details)
                .schema([TextInput::new(Details::subtitle).default("Fallback")])
                .into(),
        ])
    });
    let notes =
        Repeater::new("notes")
            .relationship(Article::notes)
            .schema(|context: Context| async move {
                if context.get_string("/mode").as_deref() != Some("show") {
                    return Ok(Vec::new());
                }
                Ok(vec![TextInput::new(Note::body).default("New note")])
            });
    let trigger = TextInput::new("trigger")
        .submitted(false)
        .live(true)
        .after_state_updated(|context: Context| async move {
            context.set("mode", "show");
            if context.get_string("trigger").as_deref() == Some("replace") {
                context.set("headline", "From hook");
            }
            Ok(())
        });
    let tool = CustomComponent::new("tool", json!({}))
        .key("tool")
        .write_method("open", |context: Context, _: Value| async move {
            context.set("mode", "show");
            Ok(())
        })
        .write_method("edit", |context: Context, arguments: Value| async move {
            context.set("mode", "show");
            context.set("headline", "From method");
            if let Some(record) = arguments.get("record") {
                context.set("notes.mine._record", record.clone());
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
        .schema((
            TextInput::new("mode")
                .default("hide")
                .submitted(false)
                .live(true),
            trigger,
            visibility,
            fields,
            notes,
            tool,
        ));
    common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
        .with_migrations(migrations())
        .create()
}

async fn seed() -> (Article, Details) {
    let article = Article::create()
        .title("Original")
        .owner("server")
        .await
        .expect("article");
    let details = article
        .details()
        .create()
        .summary("Summary")
        .await
        .expect("details");
    (article, details)
}

#[laravel::test]
async fn revealing_an_attribute_extends_the_original_edit_without_advancing_it_on_later_hooks() {
    let app = editor();
    app.scope(async || {
        let (mut article, _) = seed().await;
        let state = json!({"mode":"show", "trigger":"", "notes":[]});
        let mut reveal = common::update("mode", &state);
        let opening = edit(&app).await;
        reveal["editBaseline"] = opening(state.clone())["editBaseline"].clone();
        let response = app.post(METHODS).json(reveal).await.assert_ok().json();
        assert_eq!(response["state"]["headline"], "Title: Original");
        assert!(response["editBaseline"].is_string());
        let mut draft = common::holding(state, response["state"].clone());
        draft["headline"] = json!("Mine");
        article.update().title("Remote").await.expect("change");
        app.post(METHODS)
            .json(opening(draft.clone()))
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        let mut update = common::update("trigger", &draft);
        update["editBaseline"] = response["editBaseline"].clone();
        let hook = app.post(METHODS).json(update).await.assert_ok().json();
        let mut submit = common::submit(draft);
        submit["editBaseline"] = hook
            .get("editBaseline")
            .unwrap_or(&response["editBaseline"])
            .clone();
        app.post(METHODS)
            .json(submit)
            .await
            .assert_ok()
            .assert_json_path("conflict.fields.0.saved", "Title: Remote")
            .assert_json_path("conflict.fields.0.draft", "Mine");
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
async fn revealing_attributes_fills_the_authorized_records_before_defaults_on_update_and_submit() {
    let app = editor();
    app.scope(async || {
        let (article, details) = seed().await;
        let first = article.notes().create().body("First").await.expect("first");
        let second = article
            .notes()
            .create()
            .body("Second")
            .await
            .expect("second");
        let state = json!({
            "mode":"show", "trigger":"", "notes":["0", "fresh", "other"],
            "notes.0._record":second.id, "notes.fresh._record":null, "notes.other._record":first.id
        });
        let mut changes = json!({
            "display":"full", "headline":"Title: Original", "details.subtitle":null,
            "notes.0.body":"Second", "notes.fresh.body":"New note", "notes.other.body":"First"
        });
        app.post(METHODS)
            .json(common::update("mode", &state))
            .await
            .assert_ok()
            .assert_json_path("state", changes.clone());
        let mut hidden = state.clone();
        hidden["mode"] = json!("hide");
        hidden["trigger"] = json!("reveal");
        changes["mode"] = json!("show");
        app.post(METHODS)
            .json(common::update("trigger", &hidden))
            .await
            .assert_ok()
            .assert_json_path("state", changes);

        app.post(METHODS)
            .json(edit(&app).await(state))
            .await
            .assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "Original"
        );
        assert_eq!(
            Details::find_or_fail(details.id)
                .await
                .expect("details")
                .subtitle,
            None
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
            ["First", "Second", "New note"]
        );
    })
    .await;
}

#[laravel::test]
async fn a_method_revealing_an_attribute_through_a_sibling_default_keeps_the_retained_edit() {
    let app = editor();
    app.scope(async || {
        seed().await;
        let state = json!({"mode":"hide", "trigger":"", "notes":[], "headline":"Retained"});
        app.post(METHODS)
            .json(common::call("settings.tool", "open", json!({}), state))
            .await
            .assert_ok()
            .assert_json_path(
                "state",
                json!({"mode":"show", "display":"full", "details.subtitle":null}),
            );
    })
    .await;
}

#[laravel::test]
async fn reopening_attributes_keeps_retained_edits_and_null_unless_a_hook_or_method_writes_them() {
    let app = editor();
    app.scope(async || {
        let (article, details) = seed().await;
        let note = article.notes().create().body("Saved").await.expect("note");
        let mut state = json!({
            "mode":"show", "display":"full", "trigger":"", "headline":"Edited", "details.subtitle":"Subtitle",
            "notes":["mine"], "notes.mine._record":note.id, "notes.mine.body":"Saved"
        });
        let changes = reveal(&app, "mode", &state).await;
        app.post(METHODS)
            .json(submit_revealed(&changes, state.clone()))
            .await
            .assert_submitted();
        assert_eq!(
            Details::find_or_fail(details.id)
                .await
                .expect("details")
                .subtitle
                .as_deref(),
            Some("Subtitle")
        );

        state["mode"] = json!("hide");
        state["headline"] = json!("Retained");
        state["details.subtitle"] = Value::Null;
        state["notes.mine.body"] = json!("Changed");
        let hidden = app
            .post(METHODS)
            .json(common::update("mode", &state))
            .await
            .assert_ok()
            .json();
        assert!(hidden.get("state").is_none(), "{hidden}");
        let mut shown = state.clone();
        shown["mode"] = json!("show");
        let reopened = reveal(&app, "mode", &shown).await;
        assert!(reopened.get("state").is_none(), "{reopened}");
        state["trigger"] = json!("reopen");
        app.post(METHODS)
            .json(common::update("trigger", &state))
            .await
            .assert_ok()
            .assert_json_path("state", json!({"mode":"show"}));
        app.post(METHODS)
            .json(common::call(
                "settings.tool",
                "edit",
                json!({}),
                state.clone(),
            ))
            .await
            .assert_ok()
            .assert_json_path("state", json!({"mode":"show", "headline":"From method"}));
        app.post(METHODS)
            .json(common::call("settings.tool", "edit", json!({"record":null}), state.clone()))
            .await
            .assert_ok()
            .assert_json_path("state", json!({
                "mode":"show", "headline":"From method", "notes.mine._record":null, "notes.mine.body":"New note"
            }));
        state["trigger"] = json!("replace");
        let mut submit = submit_revealed(&reopened, state);
        submit["updated"] = json!(["trigger"]);
        app.post(METHODS).json(submit).await.assert_submitted();
        assert_eq!(
            Article::find_or_fail(article.id)
                .await
                .expect("article")
                .title,
            "From hook"
        );
        assert_eq!(
            Details::find_or_fail(details.id)
                .await
                .expect("details")
                .subtitle,
            None
        );
        assert_eq!(
            Note::find_or_fail(note.id).await.expect("note").body,
            "Changed"
        );
    })
    .await;
}
