use filament::Page;
use filament::schema::{Section, Text};

pub fn page() -> Page {
    Page::make("dashboard")
        .title("Dashboard")
        .schema([Section::make("Welcome")
            .description("This page is a schema the Rust backend sends.")
            .schema([Text::make(
                "Add pages to a panel with pages(), and content to a page with schema().",
            )])])
}
