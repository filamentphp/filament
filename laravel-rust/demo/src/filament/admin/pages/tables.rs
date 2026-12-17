use filament::resources::filters::SelectFilter;
use filament::resources::{AttributeName, Record};
use filament::schemas::{Section, Text};
use filament::tables::{Column, Direction, ListOptions, Table, TextColumn};
use filament::{Context, Page};
use laravel::pagination::Paginator;
use laravel::session::Session;

use crate::models::{Project, Task};

const PROJECTS: [(&str, &str, &str, &str); 11] = [
    ("p1", "Account migration", "open", "Platform"),
    ("p2", "Brand guidelines", "closed", "Design"),
    ("p3", "Customer portal", "open", "Product"),
    ("p4", "Design system", "open", "Design"),
    ("p5", "Email templates", "closed", "Marketing"),
    ("p6", "Help centre", "open", "Support"),
    ("p7", "Mobile checkout", "open", "Product"),
    ("p8", "Partner directory", "closed", "Marketing"),
    ("p9", "Mobile checkout", "open", "Platform"),
    ("p10", "Usage reports", "closed", "Platform"),
    ("p11", "Website refresh", "open", "Design"),
];

#[laravel::query]
struct Selection {
    project: Option<String>,
}

struct StatusColumn<A> {
    column: Column<A>,
}

impl<A> StatusColumn<A> {
    fn new(name: impl Into<AttributeName>) -> Self {
        Self {
            column: Column::custom(name, "status-column"),
        }
    }
}

filament::column_builders!(StatusColumn);

pub fn page() -> Page {
    Page::new("tables").title("Project tables").content((
        Text::new(|context: Context| async move {
            let selected = context.request().query::<Selection>().await?.project;
            Ok(PROJECTS
                .iter()
                .find(|(key, ..)| Some(*key) == selected.as_deref())
                .map_or_else(
                    || "Select a project to open it.".to_owned(),
                    |(_, name, ..)| format!("Selected project: {name}"),
                ))
        }),
        Table::new()
            .key("recent")
            .columns((
                TextColumn::new("name").sortable(true),
                StatusColumn::new("status"),
                TextColumn::new("team"),
            ))
            .filters([SelectFilter::new("status")
                .options([("open", "Open"), ("closed", "Closed")])
                .into()])
            .default_sort("name")
            .paginated([5, 10, 25])
            .default_pagination_page_option(5)
            .records(load_projects)
            .record_url(|_, record: Record<String>| async move {
                Ok(format!("/admin/tables?project={}", record.key))
            }),
        Section::new("Your saved project")
            .contained(false)
            .schema([Table::new()
                .resource_from_extension::<Project, Session>("projects")
                .list("saved")]),
        Section::new("Project tasks")
            .contained(false)
            .schema([Table::new()
                .key("tasks")
                .query(|context: Context| async move {
                    let session = context.request().session()?;
                    let project = Project::query()
                        .filter(Project::owner.is_in(session.get::<String>("project-owner")))
                        .filter(Project::id.is_in(session.get::<u64>("project-id")))
                        .select_column(Project::id);
                    Ok(Task::query().filter(Task::project_id.is_in(project)))
                })
                .columns([
                    TextColumn::new(Task::position),
                    TextColumn::new(Task::name).sortable(true),
                ])
                .default_sort(Task::position)
                .empty_state_heading("No tasks yet")]),
    ))
}

async fn load_projects(
    _: Context,
    options: ListOptions,
) -> laravel::Result<Paginator<Record<String>>> {
    let mut projects = PROJECTS
        .into_iter()
        .filter(|(_, _, status, _)| {
            options
                .filters
                .get("status")
                .is_none_or(|value| value == status)
        })
        .collect::<Vec<_>>();
    projects.sort_by_key(|(key, name, ..)| (*name, *key));
    if matches!(options.direction, Direction::Desc) {
        projects.reverse();
    }
    let total = projects.len() as u64;
    let rows = projects
        .into_iter()
        .skip(((options.page - 1) * options.per_page) as usize)
        .take(options.per_page as usize)
        .map(|(key, name, status, team)| Record {
            key: key.to_owned(),
            attributes: [
                ("name".to_owned(), name.into()),
                ("status".to_owned(), status.into()),
                ("team".to_owned(), team.into()),
            ]
            .into_iter()
            .collect(),
        })
        .collect();
    Ok(Paginator::new(rows, total, options.per_page, options.page))
}
