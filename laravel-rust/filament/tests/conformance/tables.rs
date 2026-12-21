use filament::Page;
use filament::resources::{AttributeName, Record};
use filament::tables::{Column, Table, TextColumn};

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

pub(super) fn page() -> Page {
    Page::new("tables").title("Tables").content([Table::new()
        .key("recent")
        .columns((TextColumn::new("name"), StatusColumn::new("status")))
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
