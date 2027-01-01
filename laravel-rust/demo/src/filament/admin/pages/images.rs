use filament::infolists::ImageEntry;
use filament::schemas::Section;
use filament::{Context, Page, Schema};
use laravel::str::Str;
use serde_json::{Value, json};

const TEAM: [(&str, &str); 6] = [
    ("ada", "Ada Brooks"),
    ("lin", "Lin Chen"),
    ("sam", "Sam Rivera"),
    ("noor", "Noor Haddad"),
    ("eli", "Eli Kovacs"),
    ("mia", "Mia Okafor"),
];

const DEFAULT_IMAGE: &str = "data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20480%20270%22%3E%3Crect%20width%3D%22480%22%20height%3D%22270%22%20fill%3D%22%23e5e7eb%22%2F%3E%3Cpath%20d%3D%22M190%20170l40-50%2030%2035%2020-20%2040%2035z%22%20fill%3D%22%239ca3af%22%2F%3E%3Ccircle%20cx%3D%22300%22%20cy%3D%22100%22%20r%3D%2216%22%20fill%3D%22%239ca3af%22%2F%3E%3C%2Fsvg%3E";

pub fn page() -> Page {
    let members: Vec<String> = TEAM
        .iter()
        .map(|(person, _)| format!("team/{person}.svg"))
        .collect();

    Page::new("images").title("Images").content((
        Section::new("Office")
            .description("A private file, shown through a temporary URL.")
            .columns(2)
            .schema(
                Schema::new((
                    ImageEntry::new("photo")
                        .label("Headquarters")
                        .disk("images")
                        .alt("Our London office")
                        .image_height("10rem")
                        .tooltip("London, opened in 2019"),
                    ImageEntry::new("missing")
                        .label("Branch office")
                        .state("offices/paris.svg")
                        .disk("images")
                        .alt("No photo of the Paris office yet")
                        .image_height("10rem")
                        .default_image_url(DEFAULT_IMAGE),
                ))
                .subject(json!({ "photo": "offices/london.svg" })),
            ),
        Section::new("Team")
            .description("Avatars stacked with a limit. Hover over or use Tab to check each name.")
            .columns(2)
            .schema((
                ImageEntry::new("lead")
                    .label("Team lead")
                    .state("team/ada.svg")
                    .disk("images")
                    .alt(|context: Context| async move { Ok(name(context.entry_state())) })
                    .image_size(40)
                    .circular(true),
                ImageEntry::new("members")
                    .state(json!(members))
                    .disk("images")
                    .alt(|context: Context| async move { Ok(name(context.entry_state())) })
                    .tooltip(|context: Context| async move { Ok(name(context.entry_state())) })
                    .circular(true)
                    .stacked(true)
                    .limit(4)
                    .limited_remaining_text(true)
                    .limited_remaining_text_tooltip(|context: Context| async move {
                        let hidden = context
                            .entry_state()
                            .as_array()
                            .into_iter()
                            .flatten()
                            .skip(4);
                        Ok(hidden.map(name).collect::<Vec<_>>().join(", "))
                    }),
            )),
        Section::new("Offices").columns(2).schema((
            ImageEntry::new("gallery")
                .state(json!([
                    "offices/london.svg",
                    "offices/lisbon.svg",
                    "offices/tokyo.svg"
                ]))
                .disk("images")
                .alt(|context: Context| async move {
                    let office = context
                        .entry_state()
                        .as_str()
                        .and_then(|path| path.strip_prefix("offices/"))
                        .and_then(|file| file.strip_suffix(".svg"))
                        .unwrap_or_default();
                    Ok(format!("Our {} office", office.upper_first()))
                })
                .square(true)
                .image_height(80)
                .limit(2)
                .limited_remaining_text(true),
            ImageEntry::new("banner")
                .placeholder("No banner uploaded")
                .empty_tooltip("Upload a banner from the site settings"),
        )),
    ))
}

/// The colleague whose avatar is at the path `state`.
pub(super) fn name(state: &Value) -> String {
    let person = state
        .as_str()
        .and_then(|path| path.strip_prefix("team/"))
        .and_then(|file| file.strip_suffix(".svg"));
    TEAM.iter()
        .find(|(key, _)| Some(*key) == person)
        .map_or("Colleague", |(_, name)| name)
        .to_owned()
}
