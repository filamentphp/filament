use filament_laravel::forms::{Form, Repeater, TextInput};
use filament_laravel::persistence::Persistence;
use filament_laravel::schema::{Component, Section, Text};
use filament_laravel::{Context, Page};
use laravel::OrAbort;
use laravel::auth::Authorizable;

use crate::models::{Post, PostNote, PostPolicy, User};

pub fn page() -> Page {
    Page::new("posts")
        .title("Post editor")
        .schema([Section::new("Your post").schema(|context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let continuation = format!("post_editor.{}", user.id);
            let selected = context.request().session()?.get::<u64>(&continuation);
            let mut persistence = Persistence::<Post>::new()
                .attribute("headline", Post::title)
                .attribute("body", Post::body)
                .value(Post::user_id, |context: Context| async move {
                    Ok(context.request().user::<User>().await?.or_abort(401)?.id)
                })
                .has_many(
                    "notes",
                    Post::notes,
                    Persistence::<PostNote>::new()
                        .attribute("body", PostNote::body)
                        .authorize_using(|context: Context, _| async move {
                            let user = context.request().user::<User>().await?.or_abort(401)?;
                            let post = context.parent_record::<Post>()?.expect("owning post");
                            user.authorize(PostPolicy::update, &post).await?;
                            Ok(())
                        }),
                )
                .authorize_using(|context: Context, _| async move {
                    let user = context.request().user::<User>().await?.or_abort(401)?;
                    if let Some(post) = context.record::<Post>()? {
                        user.authorize(PostPolicy::update, &post).await?;
                    }
                    Ok(())
                })
                .after_save(move |context: Context| {
                    let continuation = continuation.clone();
                    async move {
                        let post = context.record::<Post>()?.expect("saved post");
                        context.request().session()?.put(&continuation, post.id);
                        Ok(())
                    }
                });
            if let Some(selected) = selected {
                persistence = persistence.record_using(move |context: Context| async move {
                    let user = context.request().user::<User>().await?.or_abort(401)?;
                    let post = Post::query()
                        .filter(Post::user_id.eq(user.id))
                        .find_or_fail(selected)
                        .await?;
                    Ok(post)
                });
            }

            Ok(vec![
                Form::new("post")
                    .persistence(persistence)
                    .submit_label("Save post")
                    .schema([
                        Component::from(TextInput::new("headline").required(true).max_length(255)),
                        TextInput::new("body").into(),
                        Text::new("")
                            .content(|context: Context| async move {
                                Ok(context.record::<Post>()?.map_or_else(
                                    || "No post has been created yet.".to_owned(),
                                    |post| format!("Editing post {}", post.id),
                                ))
                            })
                            .into(),
                        Repeater::new("notes")
                            .record_identity(true)
                            .schema([TextInput::new("body").label("Note").required(true)])
                            .into(),
                    ])
                    .into(),
            ])
        })])
}
