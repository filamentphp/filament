use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::{ModelPersistence, Relationship};
use filament::schemas::{Component, Section, Text};
use filament::{Context, Page};
use laravel::OrAbort;
use laravel::auth::Authorizable;

use crate::models::{Post, PostNote, PostPolicy, User};

pub fn page() -> Page {
    Page::new("posts")
        .title("Post editor")
        .schema([
            Section::new("Your post").schema(|context: Context| async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                let continuation = format!("post_editor.{}", user.id);
                let selected = context.request().session()?.get::<u64>(&continuation);

                let mut persistence = ModelPersistence::<Post>::new()
                    .value(Post::user_id, |context: Context| async move {
                        Ok(context.request().user::<User>().await?.or_abort(401)?.id)
                    })
                    .authorize_using(|context: Context, _| async move {
                        let user = context.request().user::<User>().await?.or_abort(401)?;

                        if let Some(post) = context.subject::<Post>()? {
                            user.authorize(PostPolicy::update, &post).await?;
                        }

                        Ok(())
                    })
                    .after_save(move |context: Context| {
                        let continuation = continuation.clone();

                        async move {
                            let post = context.subject::<Post>()?.expect("saved post");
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
                        .submit_action_label("Save post")
                        .schema([
                            Component::from(
                                TextInput::new("headline")
                                    .attribute(Post::title)
                                    .required(true)
                                    .max_length(255),
                            ),
                            TextInput::new(Post::body).into(),
                            Text::new("")
                                .content(|context: Context| async move {
                                    Ok(context.subject::<Post>()?.map_or_else(
                                        || "No post has been created yet.".to_owned(),
                                        |post| format!("Editing post {}", post.id),
                                    ))
                                })
                                .into(),
                            Repeater::new("notes")
                                .relationship(
                                    Relationship::new(Post::notes).persistence(
                                        ModelPersistence::<PostNote>::new()
                                            .order_column(PostNote::position),
                                    ),
                                )
                                .schema([TextInput::new(PostNote::body)
                                    .label("Note")
                                    .required(true)])
                                .into(),
                        ])
                        .into(),
                ])
            }),
        ])
}
