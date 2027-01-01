use std::collections::BTreeMap;

use filament::actions::Action;
use filament::forms::Select;
use filament::query_builder::TextConstraint;
use filament::resources::filters::{QueryBuilder, SelectFilter};
use filament::resources::{AttributeName, Record, Resource};
use filament::schemas::{Method, Section, Text};
use filament::tables::{
    ColorColumn, Column, ColumnGroup, Direction, IconColumn, ImageColumn, ListOptions,
    SelectColumn, Table, TextColumn,
};
use filament::{Color, Context, Page};
use laravel::OrAbort;
use laravel::pagination::Paginator;
use laravel::session::Session;
use serde::Deserialize;
use serde_json::{Value, json};

use super::images::name;
use crate::models::{Project, Task};

/// The session key of the statuses changed from the table, by project key.
const STATUSES: &str = "project-statuses";

/// The session key of the priorities changed from the table, by project key.
const PRIORITIES: &str = "project-priorities";

const PROJECTS: [(&str, &str, &str, &str, &str, bool, &str); 11] = [
    (
        "p1",
        "Account migration",
        "open",
        "Platform",
        "high",
        true,
        "#6366f1",
    ),
    (
        "p2",
        "Brand guidelines",
        "closed",
        "Design",
        "low",
        false,
        "#ec4899",
    ),
    (
        "p3",
        "Customer portal",
        "open",
        "Product",
        "high",
        true,
        "#0ea5e9",
    ),
    (
        "p4",
        "Design system",
        "open",
        "Design",
        "normal",
        false,
        "#ec4899",
    ),
    (
        "p5",
        "Email templates",
        "closed",
        "Marketing",
        "low",
        false,
        "rgb(245 158 11)",
    ),
    (
        "p6",
        "Help centre",
        "open",
        "Support",
        "normal",
        false,
        "#10b981",
    ),
    (
        "p7",
        "Mobile checkout",
        "open",
        "Product",
        "high",
        true,
        "#0ea5e9",
    ),
    (
        "p8",
        "Partner directory",
        "closed",
        "Marketing",
        "low",
        false,
        "rgb(245 158 11)",
    ),
    (
        "p9",
        "Mobile checkout",
        "open",
        "Platform",
        "normal",
        false,
        "#6366f1",
    ),
    (
        "p10",
        "Usage reports",
        "closed",
        "Platform",
        "low",
        false,
        "hsl(239 84% 67%)",
    ),
    (
        "p11",
        "Website refresh",
        "open",
        "Design",
        "normal",
        false,
        "#ec4899",
    ),
];

/// Each project's lead and contributors, whose avatars are private files on the demo's `images`
/// disk.
const PEOPLE: [(&str, &str, &[&str]); 11] = [
    ("p1", "ada", &["lin", "sam", "noor", "eli", "mia"]),
    ("p2", "lin", &["mia"]),
    ("p3", "sam", &["ada", "noor", "eli"]),
    ("p4", "noor", &["lin", "mia", "sam", "ada"]),
    ("p5", "eli", &[]),
    ("p6", "mia", &["sam", "ada"]),
    ("p7", "ada", &["eli", "noor", "lin", "sam"]),
    ("p8", "lin", &["eli"]),
    ("p9", "sam", &["mia", "ada", "lin", "noor", "eli"]),
    ("p10", "noor", &[]),
    ("p11", "eli", &["ada", "mia"]),
];

#[laravel::query]
struct Selection {
    project: Option<String>,
}

#[derive(Deserialize)]
struct StatusChange {
    status: String,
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

pub fn page(projects: &Resource<Project, Session>) -> Page {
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
                TextColumn::new("name").sortable(true).searchable(true),
                StatusColumn::new("status")
                    .toggleable(true)
                    .action(change_status()),
                TextColumn::new("team")
                    .toggleable(true)
                    .searchable(true)
                    .searchable_is_individual(true)
                    .url("/admin/teams"),
                SelectColumn::new("priority")
                    .options([("low", "Low"), ("normal", "Normal"), ("high", "High")])
                    .native(false)
                    .selectable_placeholder(false)
                    .update_state_using(|context, state: String| async move {
                        let record = context.subject::<Record<String>>()?.or_abort(404)?;
                        let session = context.request().session()?;
                        let mut priorities = session
                            .get::<BTreeMap<String, String>>(PRIORITIES)
                            .unwrap_or_default();
                        priorities.insert(record.key.clone(), state);
                        session.put(PRIORITIES, priorities);
                        Ok(())
                    })
                    .toggleable(true),
                IconColumn::new("pinned")
                    .false_color(Color::Gray)
                    .toggleable(true),
                ColorColumn::new("color")
                    .toggleable(true)
                    .copyable(true)
                    .copy_message("Color copied"),
                ImageColumn::new("lead")
                    .disk("images")
                    .circular(true)
                    .alt(colleague)
                    .tooltip(colleague)
                    .toggleable(true),
                ImageColumn::new("contributors")
                    .disk("images")
                    .circular(true)
                    .stacked(true)
                    .limit(3)
                    .limited_remaining_text(true)
                    .limited_remaining_text_tooltip(|context: Context| async move {
                        let hidden = context
                            .column_state()
                            .as_array()
                            .into_iter()
                            .flatten()
                            .skip(3);
                        Ok(hidden.map(name).collect::<Vec<_>>().join(", "))
                    })
                    .alt(colleague)
                    .tooltip(colleague)
                    .placeholder("No contributors")
                    .toggleable(true),
            ))
            .reorderable_columns(true)
            .search_placeholder("Search projects and teams")
            .filters(
                [SelectFilter::new("status").options([("open", "Open"), ("closed", "Closed")])],
            )
            .sort("team_then_name")
            .default_sort("name")
            .paginated([5, 10, 25])
            .default_pagination_page_option(5)
            .records(load_projects)
            .record_url(|_, record: Record<String>| async move {
                Ok(format!("/admin/tables?project={}", record.key))
            })
            .record_color(|_, record: Record<String>| async move {
                Ok(is_closed(&record).then_some(Color::Success))
            })
            .record_description(|_, record: Record<String>| async move {
                Ok(is_closed(&record).then(|| "Closed project".to_owned()))
            })
            .striped(true),
        Section::new("Invoices")
            .contained(false)
            .schema([Table::new()
                .key("invoices")
                .columns((
                    TextColumn::new("number"),
                    TextColumn::new("status").badge(true).width("1%"),
                    ColumnGroup::new("Amounts")
                        .columns([
                            TextColumn::new("subtotal").money("EUR").align_end(),
                            TextColumn::new("tax")
                                .money("EUR")
                                .align_end()
                                .toggleable(true),
                            TextColumn::new("total").money("EUR").align_end(),
                        ])
                        .align_center(),
                    TextColumn::new("risk")
                        .label("Risk score")
                        .align_center()
                        .wrap_header(true)
                        .header_tooltip("From 0 (safe) to 100 (likely to default)"),
                    TextColumn::new("notes").grow(true).wrap(true),
                ))
                .reorderable_columns(true)
                .records(|_, _| async {
                    let invoices = [
                        ("inv-1", json!({"number": "INV-1001", "status": "Paid", "subtotal": 1200, "tax": 240, "total": 1440, "risk": 4, "notes": "Annual licence renewal"})),
                        ("inv-2", json!({"number": "INV-1002", "status": "Overdue", "subtotal": 80.5, "tax": 16.1, "total": 96.6, "risk": 71, "notes": "Second reminder sent; the customer asked to pay in two instalments"})),
                        ("inv-3", json!({"number": "INV-1003", "status": "Draft", "subtotal": 15000, "tax": 3000, "total": 18000, "risk": 22, "notes": null})),
                    ];
                    Ok(Vec::from(invoices.map(|(key, attributes)| {
                        Record::new(key.to_owned(), attributes.as_object().cloned().unwrap_or_default())
                    })))
                })]),
        Section::new("Your saved project")
            .contained(false)
            .schema([projects.get_table_for_list_from_extension("saved")]),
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
                .filters([QueryBuilder::new()
                    .constraints([TextConstraint::new(Task::name).nullable(true)])])
                .reorderable(Task::position)
                .default_sort(Task::position)
                .empty_state_heading("No tasks yet")]),
    ))
}

fn is_closed(record: &Record<String>) -> bool {
    record.attributes.get("status").and_then(Value::as_str) == Some("closed")
}

fn change_status() -> Action {
    Action::new("changeStatus")
        .schema([Select::new("status")
            .options([("open", "Open"), ("closed", "Closed")])
            .required(true)])
        .fill_form(|context: Context| async move {
            let record = context.subject::<Record<String>>()?.or_abort(404)?;
            Ok(json!({"status": record.attributes.get("status")}))
        })
        .action(Method::write(
            |context: Context, data: StatusChange| async move {
                let record = context.subject::<Record<String>>()?.or_abort(404)?;
                let session = context.request().session()?;
                let mut statuses = session
                    .get::<BTreeMap<String, String>>(STATUSES)
                    .unwrap_or_default();
                statuses.insert(record.key.clone(), data.status);
                session.put(STATUSES, statuses);
                Ok(())
            },
        ))
        .success_notification_title("Status updated")
}

async fn load_projects(
    context: Context,
    options: ListOptions,
) -> laravel::Result<Paginator<Record<String>>> {
    let session = context.request().session()?;
    let statuses = session
        .get::<BTreeMap<String, String>>(STATUSES)
        .unwrap_or_default();
    let priorities = session
        .get::<BTreeMap<String, String>>(PRIORITIES)
        .unwrap_or_default();
    let mut projects = PROJECTS
        .into_iter()
        .map(|(key, name, status, team, priority, pinned, color)| {
            let status = statuses.get(key).map_or(status, String::as_str);
            let priority = priorities.get(key).map_or(priority, String::as_str);
            (key, name, status, team, priority, pinned, color)
        })
        .filter(|(_, name, _, team, ..)| {
            let name = name.to_lowercase();
            let team = team.to_lowercase();
            options.search_words.iter().all(|word| {
                let word = word.to_lowercase();
                name.contains(&word) || team.contains(&word)
            }) && options
                .column_search_words
                .get("team")
                .into_iter()
                .flatten()
                .all(|word| team.contains(&word.to_lowercase()))
        })
        .filter(|(_, _, status, ..)| {
            options
                .filters
                .get("status")
                .is_none_or(|value| value == status)
        })
        .collect::<Vec<_>>();
    if options.sort.as_deref() == Some("team_then_name") {
        projects.sort_by_key(|(key, name, _, team, ..)| (*team, *name, *key));
    } else {
        projects.sort_by_key(|(key, name, ..)| (*name, *key));
    }
    if matches!(options.direction, Direction::Desc) {
        projects.reverse();
    }
    let total = projects.len() as u64;
    let rows = projects
        .into_iter()
        .skip(((options.page - 1) * options.per_page) as usize)
        .take(options.per_page as usize)
        .map(|(key, name, status, team, priority, pinned, color)| {
            let (_, lead, contributors) = PEOPLE
                .into_iter()
                .find(|(project, ..)| *project == key)
                .unwrap_or_default();
            let contributors: Vec<_> = contributors.iter().copied().map(avatar).collect();
            Record::new(
                key.to_owned(),
                [
                    ("name", name.into()),
                    ("status", status.into()),
                    ("team", team.into()),
                    ("priority", priority.into()),
                    ("pinned", pinned.into()),
                    ("color", color.into()),
                    ("lead", avatar(lead).into()),
                    ("contributors", json!(contributors)),
                ],
            )
        })
        .collect();
    Ok(Paginator::new(rows, total, options.per_page, options.page))
}

/// The path of the person's avatar on the demo's private `images` disk.
fn avatar(person: &str) -> String {
    format!("team/{person}.svg")
}

/// The name of the person in the current avatar, for its alt text and tooltip.
async fn colleague(context: Context) -> laravel::Result<String> {
    Ok(name(context.column_state()))
}
