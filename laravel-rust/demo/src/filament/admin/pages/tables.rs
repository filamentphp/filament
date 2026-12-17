use filament::resources::filters::SelectFilter;
use filament::resources::{AttributeName, Record};
use filament::schemas::{Section, Text};
use filament::tables::{Column, Direction, ListOptions, Table, TextColumn};
use filament::{Context, Page};
use laravel::pagination::Paginator;
use laravel::session::Session;

use crate::models::Project;

const PROJECTS: [(&str, &str, &str); 5] = [
    ("p1", "Oak", "open"),
    ("p2", "Ash", "closed"),
    ("p3", "Elm", "open"),
    ("p4", "Fir", "closed"),
    ("p7", "Oak", "open"),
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
                .find(|(key, _, _)| Some(*key) == selected.as_deref())
                .map_or_else(
                    || "Select a project to open it.".to_owned(),
                    |(_, name, _)| format!("Selected project: {name}"),
                ))
        }),
        Table::new()
            .key("recent")
            .columns((
                TextColumn::new("name").sortable(true),
                StatusColumn::new("status"),
            ))
            .filters([SelectFilter::new("status")
                .options([("open", "Open"), ("closed", "Closed")])
                .into()])
            .default_sort("name")
            .paginated([2, 5])
            .records(load_projects)
            .record_url(
                |_, record| async move { Ok(format!("/admin/tables?project={}", record.key)) },
            ),
        Section::new("Your saved project").schema([Table::new()
            .resource_from_extension::<Project, Session>("projects")
            .list("saved")]),
    ))
}

async fn load_projects(
    _: Context,
    options: ListOptions,
) -> laravel::Result<Paginator<Record<String>>> {
    let mut projects = PROJECTS
        .into_iter()
        .filter(|(_, _, status)| {
            options
                .filters
                .get("status")
                .is_none_or(|value| value == status)
        })
        .collect::<Vec<_>>();
    projects.sort_by_key(|(key, name, _)| (*name, *key));
    if matches!(options.direction, Direction::Desc) {
        projects.reverse();
    }
    let total = projects.len() as u64;
    let rows = projects
        .into_iter()
        .skip(((options.page - 1) * options.per_page) as usize)
        .take(options.per_page as usize)
        .map(|(key, name, status)| Record {
            key: key.to_owned(),
            attributes: [
                ("name".to_owned(), name.into()),
                ("status".to_owned(), status.into()),
            ]
            .into_iter()
            .collect(),
        })
        .collect();
    Ok(Paginator::new(rows, total, options.per_page, options.page))
}
