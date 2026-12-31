use filament::forms::{CheckboxList, Form, TextInput};
use filament::persistence::ModelPersistence;
use filament::schemas::{Breakpoint, Component, Section, Text};
use filament::{Context, Page, Panel, Schema, Subject};
use laravel::str::Str;
use laravel::{OrAbort, lang};

use super::project_views::ProjectAttribute;
use crate::models::{Organization, Project, ProjectBrief, ProjectTemplate, User};

#[laravel::query]
struct Selection {
    project: Option<String>,
}

pub fn page(panel: Panel<User, Organization>) -> Page {
    Page::new("projects").content([
        Section::new(|context: Context| async move {
            Ok(context.tenant::<Organization>()?.slug.headline())
        })
        .description("Only this organization can see the project and its brief.")
        .schema(project_form),
        Section::new("Shared templates")
            .description("These templates are available to every organization.")
            .schema([Text::new(move |context: Context| {
                let panel = panel.clone();
                async move {
                    let user = context.request().user::<User>().await?.or_abort(401)?;
                    let templates = panel
                        .resource::<ProjectTemplate, User>("project-templates")?
                        .paginate(&user)
                        .await?;
                    Ok(templates
                        .items()
                        .iter()
                        .filter_map(|template| template.attributes["name"].as_str())
                        .collect::<Vec<_>>()
                        .join(" · "))
                }
            })]),
    ])
}

async fn project_form(context: Context) -> laravel::Result<Vec<Component>> {
    let owner = context
        .request()
        .user::<User>()
        .await?
        .or_abort(401)?
        .id
        .to_string();
    let projects = context.new_query::<Project>()?;
    let project = match context.request().query::<Selection>().await?.project {
        Some(id) => Some(
            projects
                .filter(Project::owner.eq(owner.clone()))
                .find_or_fail(id.parse::<u64>().ok().or_abort(404)?)
                .await?,
        ),
        None => projects.first().await?,
    };
    let mut subject = Subject::of::<Project>();
    if let Some(project) = project {
        subject = subject.resolve_using(move |_| {
            let project = project.clone();
            async move { Ok(project) }
        });
    }
    let persistence = ModelPersistence::<Project>::new()
        .value(Project::owner, owner.clone())
        .authorize_using(move |context: Context, _| {
            let owner = owner.clone();
            async move {
                if let Some(project) = context.subject::<Project>()? {
                    if project.owner != owner {
                        return Err(laravel::abort(403));
                    }
                } else {
                    let user = context.request().user::<User>().await?.or_abort(401)?;
                    context
                        .resource::<Project, User>("projects")?
                        .authorize_create(&user)
                        .await?;
                }
                Ok(())
            }
        });

    Ok(vec![
        Form::new("project")
            .subject(subject)
            .persistence(persistence)
            .submit_action_label("Save project")
            .schema(context.resource::<Project, User>("projects")?.get_form())
            .into(),
    ])
}

pub(super) fn schema() -> Schema {
    Schema::new((
        TextInput::new(Project::name)
            .label("Project name")
            .required(true)
            .max_length(100),
        brief(),
        CheckboxList::from_attribute(ProjectAttribute::Labels)
            .helper_text(|_: Context| async {
                Ok(lang::get!("Urgent is set by the on-call team."))
            })
            .disable_option_when(|_, value, _| async move { Ok(value == "urgent") })
            .searchable(true)
            .bulk_toggleable(true)
            .columns(4),
        CheckboxList::new("templates")
            .label(|_: Context| async { Ok(lang::get!("Templates")) })
            .relationship(Project::templates, ProjectTemplate::name)
            // Every template is shared across workspaces.
            .authorize_option_using(|_, _: ProjectTemplate| async { Ok(true) })
            .columns([(Breakpoint::Md, 3)]),
    ))
}

pub(super) fn brief() -> Section {
    Section::new("")
        .state_path("brief")
        .relationship(Project::brief)
        .contained(false)
        .schema([TextInput::new(ProjectBrief::summary)
            .label("Brief summary")
            .required(true)
            .max_length(255)])
}
