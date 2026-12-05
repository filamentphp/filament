use filament::Page;
use filament::schema::{Section, Text};

pub fn page() -> Page {
    Page::make("settings")
        .title("Settings")
        .schema([Section::make("General").schema([Text::make("Settings will appear here.")])])
}
