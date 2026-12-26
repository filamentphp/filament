use std::sync::{Arc, Mutex};

use filament::forms::{Form, TextInput};
use filament::persistence::{ModelPersistence, Operation};
use filament::schemas::{Component, Section, Text};
use filament::{Context, Page, Subject};
use laravel::db::{self, values};
use laravel::model::model;
use serde::{Deserialize, Serialize};

db::migrations!(pub(super) fn migrations = "tests/fixtures/persistence");

#[model(table = "persisted_articles")]
pub(super) struct Article {
    pub(super) id: u64,
    pub(super) title: String,
    pub(super) owner: String,
}

pub(super) async fn seed() -> laravel::Result<()> {
    db::table("persisted_articles")
        .insert(values! { id: 7, title: "Original", owner: "not for the browser" })
        .await?;
    Ok(())
}

#[derive(Deserialize)]
struct Input {
    headline: String,
}

#[derive(Clone, Deserialize, Serialize)]
struct Project {
    headline: String,
    summary: String,
}

pub(super) fn manual_edit() -> Page {
    let project = Arc::new(Mutex::new(Project {
        headline: "Original".to_owned(),
        summary: "Initial".to_owned(),
    }));
    let read = Arc::clone(&project);
    Page::new("manual-edit").content([Form::new("project")
        .subject(Subject::of::<Project>().resolve_using(move |_| {
            let project = read.lock().expect("project").clone();
            async move { Ok(project) }
        }))
        .subject_key("projects.7")
        .protect_against_conflicts(true)
        .fill_using(|context| async move { Ok(context.subject::<Project>()?.as_deref().cloned()) })
        .schema([TextInput::new("headline"), TextInput::new("summary")])
        .submit_using(move |_, data: Project| {
            *project.lock().expect("project") = data;
            async { Ok(()) }
        })])
}

fn mapping() -> ModelPersistence<Article> {
    ModelPersistence::new()
        .authorize_using(|context: Context, _: Operation| async move {
            if context.request().header("x-persistence-access") == Some("denied") {
                return Err(laravel::abort(403));
            }
            Ok(())
        })
        .save_using(|context: Context, input: Input| async move {
            if let Some(article) = context.subject::<Article>()? {
                let mut article = Article::clone(&article);
                article.update().title(input.headline).await?;
                return Ok(article);
            }
            db::table("persisted_articles")
                .insert(values! { id: 10, title: input.headline, owner: "not for the browser" })
                .await?;
            Article::find_or_fail(10).await
        })
}

fn fields() -> Vec<Component> {
    vec![
        TextInput::new("headline")
            .attribute(Article::title)
            .required(true)
            .into(),
        Text::new(|context: Context| async move {
            Ok(context
                .subject::<Article>()?
                .map_or_else(|| "new".to_owned(), |record| record.id.to_string()))
        })
        .into(),
    ]
}

pub(super) fn page() -> Page {
    let article =
        Subject::of::<Article>().resolve_using(|_| async { Article::find_or_fail(7).await });
    Page::new("persistence").content([
        Form::new("create").persistence(mapping()).schema(fields()),
        Form::new("edit")
            .subject(article.clone())
            .persistence(mapping())
            .protect_against_conflicts(true)
            .schema(fields()),
        Form::new("details")
            .subject(article)
            .persistence(mapping())
            .protect_against_conflicts(true)
            .schema((
                TextInput::new("mode").submitted(false),
                TextInput::new("confirmation")
                    .required(true)
                    .live(true)
                    .submitted(false),
                Section::new("Details").schema(|context: Context| async move {
                    if context.get_string("mode").as_deref() == Some("edit") {
                        return Ok(vec![TextInput::new("headline").attribute(Article::title)]);
                    }
                    Ok(Vec::new())
                }),
            )),
        Form::new("direct")
            .submit_directly(true)
            .persistence(mapping())
            .schema(fields()),
    ])
}
