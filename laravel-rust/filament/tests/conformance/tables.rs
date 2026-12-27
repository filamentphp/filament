use filament::Page;
use filament::resources::{AttributeName, Record};
use filament::tables::{Column, Table, TextColumn};
use laravel::pagination::Paginator;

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

pub(super) fn live_tasks() -> Page {
    Page::new("live-tasks").content([Table::new()
        .key("tasks")
        .subject_key("tasks.7")
        .realtime(true)
        .columns([TextColumn::new("name")])
        .paginated([1])
        .records(|_, options| async move {
            let rows = if options.page == 1 {
                vec![Record::new("a".to_owned(), [("name", "Review".into())])]
            } else {
                Vec::new()
            };
            Ok(Paginator::new(rows, 1, 1, options.page))
        })])
}

pub(super) fn page() -> Page {
    Page::new("tables").title("Tables").content([Table::new()
        .key("recent")
        .columns((
            TextColumn::new("name").label("Project"),
            StatusColumn::new("status").label(""),
            TextColumn::new("owner.name").state("Ada"),
            TextColumn::new("tasks_count").state(2),
        ))
        .records(|_, _| async {
            Ok(vec![Record::new(
                "p7".to_owned(),
                [("name", "Oak".into()), ("status", "open".into())],
            )])
        })
        .record_url(
            |_, record: Record<String>| async move { Ok(format!("/projects/{}", record.key)) },
        )])
}
