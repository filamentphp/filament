use filament::actions::Action;
use filament::schemas::{EmptyState, HeadingLevel, Section};
use filament::{Color, Heroicon, IconSize, Page};

pub fn page() -> Page {
    Page::new("empty-states").title("Empty states").content((
        EmptyState::new("No projects yet")
            .key("projects")
            .description("Create your first project to start organizing tasks.")
            .icon(Heroicon::OutlinedFolderOpen)
            .footer([Action::new("createProject")
                .icon(Heroicon::Plus)
                .url("/admin/projects")]),
        EmptyState::new("No files attached")
            .key("files")
            .description("Upload photos or documents from your device.")
            .icon(Heroicon::OutlinedPhoto)
            .icon_color(Color::Indigo)
            .icon_size(IconSize::Medium)
            .compact(true)
            .footer([Action::new("uploadFiles").link().url("/admin/file-uploads")]),
        Section::new("Activity").schema([EmptyState::new("No recent activity")
            .heading_level(HeadingLevel::H3)
            .description("Updates will appear here when someone completes a task.")
            .icon(Heroicon::OutlinedClock)
            .icon_color(Color::Gray)
            .contained(false)]),
    ))
}
