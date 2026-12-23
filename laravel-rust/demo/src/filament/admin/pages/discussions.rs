use filament::collaboration::Discussion;
use filament::forms::BoxFuture;
use filament::schemas::{Section, Timeline, TimelineEntry, TimelinePage, TimelineSource};
use filament::{Context, Page, Subject};
use laravel::OrAbort;
use serde_json::Map;

use crate::models::{ProjectTemplate, User};

pub fn page() -> Page {
    let participate = |_: Context, participant: User| async move { Ok(participant.is_admin) };
    let search = |context: Context, _: User, search: String| async move {
        context
            .new_query::<User>()?
            .filter(User::is_admin.eq(true) & User::name.contains(search))
            .order_by(User::name.asc())
            .limit(20)
            .get()
            .await
    };
    let sources: Vec<Box<dyn TimelineSource>> = vec![
        Discussion::for_record::<ProjectTemplate>()
            .authorize_using(participate)
            .mentionable_users_using(search)
            .into(),
        TemplateActivity.into(),
    ];

    Page::new("discussions").content([
        Section::new("Project planning")
            .description("Discuss priorities across all projects.")
            .schema([Timeline::new()
                .key("planning")
                .sources([Discussion::for_page()
                    .authorize_using(participate)
                    .mentionable_users_using(search)])]),
        Section::new(|context: Context| async move {
            Ok(context
                .subject::<ProjectTemplate>()?
                .or_abort(404)?
                .name
                .clone())
        })
        .subject(
            Subject::of::<ProjectTemplate>().resolve_using(|context| async move {
                context
                    .new_query::<ProjectTemplate>()?
                    .filter(ProjectTemplate::name.eq("Product launch"))
                    .first_or_fail()
                    .await
            }),
        )
        .description("Discuss this project template alongside its activity.")
        .schema([Timeline::new().key("template").sources(sources)]),
    ])
}

#[derive(Debug)]
struct TemplateActivity;

impl TimelineSource for TemplateActivity {
    fn key(&self) -> &str {
        "creation"
    }

    fn kind(&self) -> &str {
        "text"
    }

    fn page<'a>(
        &'a self,
        context: &'a Context,
        _: Option<&'a str>,
        _: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async move {
            let Some(template) = context.subject::<ProjectTemplate>()? else {
                return Ok(None);
            };
            if context
                .request()
                .user::<User>()
                .await?
                .is_none_or(|user| user.email_verified_at.is_none())
            {
                return Ok(None);
            }
            Ok(Some(TimelinePage {
                entries: vec![TimelineEntry {
                    id: "created".to_owned(),
                    occurred_at: format!("{:.6}", template.created_at),
                    data: Map::from_iter([("text".to_owned(), "Project template created.".into())]),
                }],
                ..TimelinePage::default()
            }))
        })
    }
}
