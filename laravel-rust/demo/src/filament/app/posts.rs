use filament::actions::Action;
use filament::forms::{
    Form, MentionProvider, MergeTagValue, Repeater, RichContent, RichContentCustomBlock,
    RichEditor, TextInput, Textarea, ToolbarButtonGroup,
};
use filament::infolists::TextEntry;
use filament::persistence::ModelPersistence;
use filament::schemas::{Section, Text};
use filament::{Context, Heroicon, Page, Subject, Upload};
use laravel::OrAbort;
use laravel::auth::Authorizable;
use serde_json::{Value, json};

use crate::filament::signed_url;
use crate::models::{Post, PostNote, PostPolicy, User};

struct QuoteBlock;

impl RichContentCustomBlock for QuoteBlock {
    fn id(&self) -> &str {
        "quote"
    }

    fn icon(&self) -> Option<String> {
        Heroicon::OutlinedChatBubbleLeftRight.into()
    }

    fn configure_editor_action(&self, action: Action) -> Action {
        action.schema((
            Textarea::new("quote").required(true).max_length(500),
            TextInput::new("author").required(true).max_length(100),
        ))
    }

    fn to_preview_html(&self, config: &Value) -> Option<String> {
        self.to_html(config, &json!({}))
    }

    fn should_apply_prose_styling_to_preview(&self, _: &Value) -> bool {
        true
    }

    fn to_html(&self, config: &Value, _: &Value) -> Option<String> {
        let text = |name: &str| {
            config[name]
                .as_str()
                .unwrap_or_default()
                .replace('&', "&amp;")
                .replace('<', "&lt;")
                .replace('>', "&gt;")
        };
        let quote = text("quote").replace('\n', "<br>\n");
        let author = text("author");
        Some(format!(
            "<blockquote><p>{quote}</p><cite>{author}</cite></blockquote>"
        ))
    }
}

fn post_images(user_id: u64) -> Upload {
    Upload::new("post-images")
        .disk("local")
        .directory(format!("post-images/{user_id}"))
        .max_size(2048)
        .resolve_existing_using(move |_, reference| async move {
            let Some((name, "jpg" | "png")) = reference.split_once('.') else {
                return Ok(None);
            };
            Ok(
                (name.len() == 40 && name.bytes().all(|byte| byte.is_ascii_alphanumeric()))
                    .then(|| format!("post-images/{user_id}/{reference}")),
            )
        })
        .preview_url_using(signed_url)
}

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

                let content = RichContent::new()
                    .custom_text_colors(true)
                    .custom_blocks([QuoteBlock.group("Editorial")])
                    .merge_tags([
                        ("author", MergeTagValue::from(user.name.clone())),
                        (
                            "year",
                            MergeTagValue::from(|| laravel::now().year().to_string()),
                        ),
                    ])
                    .merge_tag_labels([("author", "Author name"), ("year", "Current year")])
                    .mentions([MentionProvider::new("@").items([
                        ("ada", "Ada Brooks"),
                        ("lin", "Lin Chen"),
                        ("sam", "Sam Rivera"),
                    ])])
                    .upload(post_images(user.id));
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
                                .save_uploaded_file_attachment_using(
                                    |context, reference| async move {
                                        let path =
                                            context.current_upload()?.store(&reference).await?;
                                        Ok(path.rsplit('/').next().or_abort(500)?.to_owned())
                                    },
                                )
                                .resizable_images(true)
                                .searchable_custom_blocks(true)
                                .placeholder("Write your post…")
                                .sticky_toolbar(true)
                                .toolbar_buttons(vec![
                                    [style].into(),
                                    ["bold", "italic", "underline", "textColor", "link"].into(),
                                    ["alignStart", "alignCenter", "alignEnd"].into(),
                                    ["blockquote", "bulletList", "orderedList"].into(),
                                    [
                                        "details",
                                        "grid",
                                        "table",
                                        "attachFiles",
                                        "customBlocks",
                                        "mergeTags",
                                    ]
                                    .into(),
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
