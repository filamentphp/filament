use filament::Page;
use filament::schemas::CollaborationCenter;

pub fn page() -> Page {
    Page::new("collaboration-center")
        .title("Collaboration center")
        .content([CollaborationCenter::new()])
}
