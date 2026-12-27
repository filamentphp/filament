use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::schemas::{Tab, Tabs};
use filament::{Color, Context, Heroicon, IconPosition, Page, Schema};

pub(super) fn page() -> Page {
    Page::new("tabs").content([Form::new("edit").schema([Tabs::new("Settings")
        .id("account-settings")
        .persist_tab(true)
        .persist_tab_in_query_string_key("settings")
        .active_tab(2)
        .vertical(true)
        .scrollable(false)
        .contained(false)
        .activate_tab_on_focus(true)
        .tabs([
            Tab::new("Profile")
                .id("profile-panel")
                .extra_attributes([("id", "profile-header")])
                .columns(2)
                .icon(Heroicon::OutlinedUser)
                .icon_position(IconPosition::After)
                .badge(0)
                .schema([TextInput::new("name").default("Ada")]),
            Tab::new("Billing")
                .key("billing")
                .badge(|context: Context| async move { Ok(context.get("name")) })
                .badge_color(|_: Context, badge: Option<String>| async move {
                    Ok(if badge.as_deref() == Some("Grace") {
                        Color::Success
                    } else {
                        Color::Warning
                    })
                })
                .badge_icon(Heroicon::OutlinedCheck)
                .badge_icon_position(IconPosition::After)
                .badge_tooltip(when(state("name").is("Grace"), "Account owner", "Member"))
                .lazy_loaded_badge(true)
                .schema(Schema::new([TextInput::new("email").required(true)]).lazy_loaded(true)),
            Tab::new("Stats").key("project.stats").lazy_loaded(true),
            Tab::new("Secret")
                .hidden(true)
                .badge("Private")
                .lazy_loaded_badge(true),
        ])])])
}
