use filament_laravel::forms::{Form, TextInput};
use filament_laravel::persistence::{Operation, Persistence};
use filament_laravel::schema::{Component, Text};
use filament_laravel::{Context, Page};
use laravel::model::model;
use serde::Deserialize;

#[model]
#[derive(Default)]
struct Article {
    id: u64,
    title: String,
    secret: String,
}

#[derive(Deserialize)]
struct Input {
    headline: String,
}

fn mapping() -> Persistence<Article> {
    Persistence::new()
        .authorize_using(|context: Context, _: Operation| async move {
            if context.request().header("x-persistence-access") == Some("denied") {
                return Err(laravel::abort(403));
            }
            Ok(())
        })
        // The shared fixture checks custom-write and binding protocol semantics;
        // `tests/persistence.rs` exercises real native database writes.
        .save(|context: Context, input: Input| async move {
            Ok(Article {
                id: context.record::<Article>()?.map_or(10, |record| record.id),
                title: input.headline,
                secret: "not for the browser".to_owned(),
                ..Default::default()
            })
        })
}

fn fields() -> Vec<Component> {
    vec![
        TextInput::new("headline")
            .attribute(Article::title)
            .required(true)
            .into(),
        Text::new("")
            .content(|context: Context| async move {
                Ok(context
                    .record::<Article>()?
                    .map_or_else(|| "new".to_owned(), |record| record.id.to_string()))
            })
            .into(),
    ]
}

pub(super) fn page() -> Page {
    Page::new("persistence").schema([
        Form::new("create").persistence(mapping()).schema(fields()),
        Form::new("edit")
            .persistence(mapping().record_using(|_| async {
                Ok(Article {
                    id: 7,
                    title: "Original".to_owned(),
                    secret: "not for the browser".to_owned(),
                    ..Default::default()
                })
            }))
            .schema(fields()),
    ])
}
