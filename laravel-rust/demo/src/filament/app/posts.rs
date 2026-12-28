use filament::forms::{Form, Repeater, RichContent, RichEditor, TextInput, ToolbarButtonGroup};
use filament::infolists::TextEntry;
use filament::persistence::ModelPersistence;
use filament::schemas::{Section, Text};
use filament::{Context, Page, Subject};
use laravel::OrAbort;
use laravel::auth::Authorizable;
use serde_json::json;

use crate::models::{Post, PostNote, PostPolicy, User};

pub fn page() -> Page {
    Page::new("posts")
        .title("Post editor")
        .content([
            Section::new("Your post").schema(|context: Context| async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                let continuation = format!("post_editor.{}", user.id);
                let selected = context.request().session()?.get::<u64>(&continuation);

                let persistence = ModelPersistence::<Post>::new()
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

                let mut subject = Subject::of::<Post>();
                if let Some(selected) = selected {
                    subject = subject.resolve_using(move |context: Context| async move {
                        let user = context.request().user::<User>().await?.or_abort(401)?;
                        let post = Post::query()
                            .filter(Post::user_id.eq(user.id))
                            .find_or_fail(selected)
                            .await?;
                        Ok(post)
                    });
                }

                let content = RichContent::new().custom_text_colors(true);
                let style = ToolbarButtonGroup::new("Paragraph style")
                    .buttons(["paragraph", "h2", "h3", "h4"])
                    .textual_buttons(true);

                Ok(vec![
                    Form::new("post")
                        .subject(subject)
                        .persistence(persistence)
                        .submit_action_label("Save post")
                        .schema((
                            TextInput::new("headline")
                                .attribute(Post::title)
                                .required(true)
                                .max_length(255),
                            RichEditor::new(Post::body)
                                .rich_content(&content)
                                .placeholder("Write your post…")
                                .sticky_toolbar(true)
                                .toolbar_buttons(vec![
                                    [style].into(),
                                    ["bold", "italic", "underline", "textColor", "link"].into(),
                                    ["alignStart", "alignCenter", "alignEnd"].into(),
                                    ["blockquote", "bulletList", "orderedList"].into(),
                                    ["details", "grid", "table"].into(),
                                    ["undo", "redo"].into(),
                                ]),
                            Text::new(|context: Context| async move {
                                Ok(context.subject::<Post>()?.map_or_else(
                                    || "No post has been created yet.".to_owned(),
                                    |post| format!("Editing post {}", post.id),
                                ))
                            }),
                            Repeater::new("notes")
                                .relationship(Post::notes)
                                .order_column(PostNote::position)
                                .schema([TextInput::new(PostNote::body)
                                    .label("Note")
                                    .required(true)]),
                            TextEntry::new("savedBody")
                                .label("Saved post")
                                .state(|context: Context| async move {
                                    let post = context.subject::<Post>()?;
                                    Ok(json!(post.as_ref().and_then(|post| post.body.as_deref())))
                                })
                                .rich_content(content),
                        )),
                ])
            }),
        ])
}
