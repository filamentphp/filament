use filament::expression::{state, when};
use filament::forms::TextInput;
use filament::infolists::TextEntry;
use filament::schemas::{Breakpoint, Fieldset, Text};
use filament::{Context, Page};

pub(super) fn page() -> Page {
    Page::new("fieldsets").content([super::recording(
        "fieldsets",
        vec![
            TextInput::new("mode").default("edit").live(true).into(),
            Fieldset::new("Replaced")
                .label(|context: Context| async move {
                    Ok(if context.get_string("/mode").as_deref() == Some("edit") {
                        "Contact"
                    } else {
                        "Updated contact"
                    }
                    .to_owned())
                })
                .contained(|context: Context| async move {
                    Ok(context.get_string("/mode").as_deref() == Some("edit"))
                })
                .key("contact")
                .state_path("contact")
                .columns([(Breakpoint::Default, 1), (Breakpoint::Md, 3)])
                .disabled(state("/mode").is("locked"))
                .hidden(state("/mode").is("hidden"))
                .schema((
                    TextInput::new("name").required(true).default("Ada"),
                    TextEntry::new("plan").state("Team"),
                    Fieldset::new(when(state("/mode").is("edit"), "Address", "Location"))
                        .key("address")
                        .state_path("address")
                        .contained(false)
                        .columns(1)
                        .schema([TextInput::new("city").required(true).default("Paris")]),
                ))
                .into(),
            Fieldset::new("Defaults")
                .key("defaults")
                .schema([Text::new("Default columns")])
                .into(),
            Fieldset::new("Server hidden")
                .key("secret")
                .hidden(true)
                .state_path("secret")
                .schema([TextInput::new("token").default("server")])
                .into(),
        ],
    )])
}
