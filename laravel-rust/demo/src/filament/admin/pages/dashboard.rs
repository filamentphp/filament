use filament::Page;
use filament::schema::{Section, Text};

pub fn page() -> Page {
    Page::new("dashboard")
        .title("Dashboard")
        .schema([Section::new("Welcome")
            .description("This page is a schema the Laravel Rust backend sends.")
            .schema([Text::new(
                "Add pages to a panel with pages(), and content to a page with schema().",
            )])])
}
