use std::time::Duration;

use filament::actions::{Action, ActionGroup};
use filament::expression::state;
use filament::forms::{Form, Repeater, TextInput};
use filament::notifications::Notification;
use filament::persistence::{ModelPersistence, Operation};
use filament::schemas::{Component, Section, TableColumn, Text, Timeline};
use filament::{Color, Context, Heroicon, Page, Subject};
use laravel::OrAbort;

use crate::models::{Project, ProjectBrief, Task, User};

pub fn page(shared_project_id: Option<u64>, history: Timeline) -> Page {
    let mut sections = Vec::new();
    if let Some(id) = shared_project_id {
        sections.push(
            Section::new("")
                .contained(false)
                .schema(move |_| async move {
                    let Some(project) = Project::query()
                        .use_write_connection()
                        .filter(Project::organization_id.is_null())
                        .find(id)
                        .await?
                    else {
                        return Ok(Vec::new());
                    };
                    let name = project.name.clone();
                    Ok(vec![
                        Section::new("Shared project")
                            .key("summary")
                            .subject(Subject::of::<Project>().resolve_using(move |_| {
                                let project = project.clone();
                                async move { Ok(project) }
                            }))
                            .realtime(true)
                            .schema([Text::new(name)]),
                    ])
                }),
        );
    }
    sections.push(
        Section::new("Your project")
            .description("Create a project and its tasks. Changes are saved to the database for this browser session.")
            .schema(move |context| project_form(context, shared_project_id, history.clone())),
    );
    Page::new("projects").title("Projects").content(sections)
}

async fn project_form(
    context: Context,
    shared_project_id: Option<u64>,
    history: Timeline,
) -> laravel::Result<Vec<Component>> {
    let session = context.request().session()?;
    let owner = session.get::<String>("project-owner").unwrap_or_else(|| {
        let owner = laravel::str::random(40);
        session.put("project-owner", &owner);
        owner
    });
    let authorized_owner = owner.clone();
    let persistence = ModelPersistence::<Project>::new()
        .value(Project::owner, owner.clone())
        .authorize_using(move |context: Context, _| {
            let owner = authorized_owner.clone();
            async move {
                if context.subject::<Project>()?.is_some_and(|project| {
                    project.organization_id.is_some() || project.owner != owner
                }) {
                    return Err(laravel::abort(403));
                }
                Ok(())
            }
        })
        .after_save(|context: Context| async move {
            let project = context.subject::<Project>()?.expect("saved project");
            context.request().session()?.put("project-id", project.id);
            Ok(())
        })
        .after_create(|context: Context, _| async move {
            let project = context.subject::<Project>()?.expect("created project");
            let user = context.request().user::<User>().await?.or_abort(401)?;
            Notification::new()
                .title("New project")
                .icon(Heroicon::OutlinedFolder)
                .body(format!("{} is ready for its tasks.", project.name))
                .actions([Action::new("view").url("/admin/projects")])
                .send_to_database(&user, &context)
                .await
        });

    let selected = match session.get::<u64>("project-id") {
        Some(id) => Some(id),
        None => {
            let ids = Project::query()
                .filter(Project::organization_id.is_null())
                .filter(Project::owner.eq(owner.clone()))
                .limit(2)
                .pluck(Project::id)
                .await?;
            match ids.as_slice() {
                [] => None,
                [id] => Some(*id),
                _ => return Err(laravel::abort(404)),
            }
        }
    };
    let mut subject = Subject::of::<Project>();
    if let Some(selected) = selected {
        subject = subject.resolve_using(move |_: Context| {
            let owner = owner.clone();
            async move {
                let project = Project::query()
                    .use_write_connection()
                    .filter(Project::organization_id.is_null())
                    .filter(Project::owner.eq(owner))
                    .find_or_fail(selected)
                    .await?;
                Ok(project)
            }
        });
    }

    Ok(vec![
        Form::new("project")
            .subject(subject)
            .persistence(persistence)
            .protect_against_conflicts(true)
            .realtime(move |context: Context| async move {
                Ok(context
                    .subject::<Project>()?
                    .is_some_and(|project| Some(project.id) == shared_project_id))
            })
            .submit_action(false)
            .schema((
                TextInput::new(Project::name)
                    .label("Project name")
                    .required(true)
                    .max_length(100),
                Repeater::new("tasks")
                    .relationship(Project::tasks)
                    .order_column(Task::position)
                    .table([TableColumn::new("Task name").mark_as_required(true)])
                    .compact(true)
                    .cloneable(true)
                    .reorderable_with_buttons(true)
                    .add_action_label("Add task")
                    .max_items_for_processing(20)
                    .schema([TextInput::new(Task::name)
                        .label("Task name")
                        .required(true)
                        .max_length(100)]),
                project_brief(),
                Text::new(|context: Context| async move {
                    Ok(context.subject::<Project>()?.map_or_else(
                        || "No project saved yet.".to_owned(),
                        |project| format!("Editing project {}", project.id),
                    ))
                })
                .key("savedProject")
                .poll(Duration::from_secs(10)),
                Text::new(|context: Context| async move {
                    let saved_tasks = match context.subject::<Project>()? {
                        Some(project) => project.tasks().count().await?,
                        None => 0,
                    };
                    Ok(format!("Saved tasks: {saved_tasks}"))
                })
                .key("savedTasks")
                .poll(Duration::from_secs(10)),
                ActionGroup::new("actions").without_dropdown().actions([
                    Action::new("save").label("Save project").submit(),
                    Action::new("refresh")
                        .label("Refresh")
                        .icon(Heroicon::ArrowPath)
                        .color(Color::Gray)
                        .hidden(|context: Context| async move {
                            Ok(context.subject::<Project>()?.is_none())
                        })
                        .refresh(),
                ]),
                history,
            ))
            .into(),
    ])
}

fn project_brief() -> Section {
    let persistence = ModelPersistence::<ProjectBrief>::new().authorize_using(
        |context: Context, operation| async move {
            if operation == Operation::Delete
                && context
                    .subject::<ProjectBrief>()?
                    .is_some_and(|brief| brief.is_locked)
            {
                return Err(laravel::abort(403));
            }
            Ok(())
        },
    );

    Section::new("Project brief")
        .description("Optional. Clear the summary and save to remove the brief.")
        .state_path("brief")
        .relationship(Project::brief)
        .relationship_persistence(persistence)
        .relationship_condition(state("brief.summary").is_filled())
        .schema((
            TextInput::new(ProjectBrief::summary)
                .label("Brief summary")
                .max_length(255),
            Text::new(|context: Context| async move {
                Ok(if context
                    .subject::<ProjectBrief>()?
                    .is_some_and(|brief| brief.is_locked)
                {
                    "This brief is locked against deletion."
                } else {
                    "Only your project can load or change this brief."
                }
                .to_owned())
            }),
        ))
}
