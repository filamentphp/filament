use filament::expression::state;
use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::{ModelPersistence, Operation, Relationship};
use filament::schemas::{Component, Section, Text};
use filament::{Context, Page};

use crate::models::{Project, ProjectBrief, Task};

pub fn page() -> Page {
    Page::new("projects").title("Projects").schema([
        Section::new("Your project")
            .description("Create a project and its tasks. Changes are saved to the database for this browser session.")
            .schema(project_form),
    ])
}

async fn project_form(context: Context) -> laravel::Result<Vec<Component>> {
    let session = context.request().session()?;
    let owner = session.get::<String>("project-owner").unwrap_or_else(|| {
        let owner = laravel::str::random(40);
        session.put("project-owner", &owner);
        owner
    });
    let authorized_owner = owner.clone();
    let mut persistence = ModelPersistence::<Project>::new()
        .value(Project::owner, owner.clone())
        .authorize_using(move |context: Context, _| {
            let owner = authorized_owner.clone();
            async move {
                if context
                    .subject::<Project>()?
                    .is_some_and(|project| project.owner != owner)
                {
                    return Err(laravel::abort(403));
                }
                Ok(())
            }
        })
        .after_save(|context: Context| async move {
            let project = context.subject::<Project>()?.expect("saved project");
            context.request().session()?.put("project-id", project.id);
            Ok(())
        });

    if let Some(selected) = session.get::<u64>("project-id") {
        persistence = persistence.record_using(move |_: Context| {
            let owner = owner.clone();
            async move {
                let project = Project::query()
                    .filter(Project::owner.eq(owner))
                    .find_or_fail(selected)
                    .await?;
                Ok(project)
            }
        });
    }

    Ok(vec![
        Form::new("project")
            .persistence(persistence)
            .submit_action_label("Save project")
            .schema([
                Component::from(
                    TextInput::new(Project::name)
                        .label("Project name")
                        .required(true)
                        .max_length(100),
                ),
                Repeater::new("tasks")
                    .relationship(
                        Relationship::new(Project::tasks).persistence(
                            ModelPersistence::<Task>::new().order_column(Task::position),
                        ),
                    )
                    .add_action_label("Add task")
                    .item_limit(20)
                    .schema([TextInput::new(Task::name)
                        .label("Task name")
                        .required(true)
                        .max_length(100)])
                    .into(),
                project_brief().into(),
                Text::new("")
                    .content(|context: Context| async move {
                        Ok(context.subject::<Project>()?.map_or_else(
                            || "No project saved yet.".to_owned(),
                            |project| format!("Editing project {}", project.id),
                        ))
                    })
                    .into(),
            ])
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
        .relationship(Relationship::new(Project::brief).persistence(persistence))
        .relationship_condition(state("brief.summary").is_filled())
        .schema([
            Component::from(
                TextInput::new(ProjectBrief::summary)
                    .label("Brief summary")
                    .max_length(255),
            ),
            Text::new("")
                .content(|context: Context| async move {
                    Ok(if context
                        .subject::<ProjectBrief>()?
                        .is_some_and(|brief| brief.is_locked)
                    {
                        "This brief is locked against deletion."
                    } else {
                        "Only your project can load or change this brief."
                    }
                    .to_owned())
                })
                .into(),
        ])
}
