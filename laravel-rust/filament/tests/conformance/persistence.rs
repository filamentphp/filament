use filament::forms::{Form, TextInput};
use filament::persistence::{ModelPersistence, Operation};
use filament::schemas::{Component, Text};
use filament::{Context, Page, Subject};
use laravel::db::{self, values};
use laravel::model::model;
use serde::Deserialize;

db::migrations!(pub(super) fn migrations = "tests/fixtures/persistence");

#[model(table = "persisted_articles")]
struct Article {
    id: u64,
    title: String,
    owner: String,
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
    Page::new("persistence").content([
        Form::new("create").persistence(mapping()).schema(fields()),
        Form::new("edit")
            .subject(
                Subject::of::<Article>()
                    .resolve_using(|_| async { Article::find_or_fail(7).await }),
            )
            .persistence(mapping())
            .schema(fields()),
    ])
}
