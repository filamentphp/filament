use std::sync::{LazyLock, Mutex};

use filament::Page;
use filament::forms::{Form, FormState, Select, SelectOption, TextInput};
use filament::schema::Section;
use serde::{Deserialize, Serialize};

/// The demo keeps settings in memory, so they reset when it restarts.
static SETTINGS: LazyLock<Mutex<Settings>> = LazyLock::new(|| {
    Mutex::new(Settings {
        site_name: "Filament Demo".to_owned(),
        ..Settings::default()
    })
});

#[derive(Clone, Default, Deserialize, Serialize)]
pub struct Settings {
    site_name: String,
    support_email: Option<String>,
    country: Option<String>,
    city: Option<String>,
    owner: Option<String>,
    tags: Vec<String>,
}

const COUNTRIES: [(&str, &str); 3] = [("fr", "France"), ("gb", "United Kingdom"), ("us", "United States")];

const PEOPLE: [(&str, &str); 6] = [
    ("1", "Ada Lovelace"),
    ("2", "Alan Turing"),
    ("3", "Grace Hopper"),
    ("4", "Katherine Johnson"),
    ("5", "Linus Torvalds"),
    ("6", "Margaret Hamilton"),
];

fn cities(country: Option<&str>) -> Vec<SelectOption> {
    let cities: &[&str] = match country {
        Some("fr") => &["Lyon", "Marseille", "Paris"],
        Some("gb") => &["Edinburgh", "London", "Manchester"],
        Some("us") => &["Chicago", "New York", "San Francisco"],
        _ => &[],
    };

    cities.iter().map(|city| SelectOption::new(*city, *city)).collect()
}

pub fn page() -> Page {
    Page::make("settings").title("Settings").schema([Form::make("settings")
        .fill_using(|_| async { Ok(SETTINGS.lock().expect("settings lock").clone()) })
        .submit(|_, settings: Settings| async move {
            *SETTINGS.lock().expect("settings lock") = settings;
            Ok(())
        })
        .schema([
            Section::make("General").schema([
                TextInput::make("site_name")
                    .label("Site name")
                    .required()
                    .max_length(255),
                TextInput::make("support_email")
                    .label("Support email")
                    .email()
                    .helper_text("Customers reply to this address."),
            ]),
            Section::make("Location").schema([
                Select::make("country")
                    .label("Country")
                    .placeholder("Select a country")
                    .options(COUNTRIES)
                    .searchable()
                    .required(),
                Select::make("city")
                    .label("City")
                    .placeholder("Select a city")
                    .depends_on("country")
                    .options_using(|_, state: FormState| async move { Ok(cities(state.get_str("country"))) })
                    .helper_text("The cities change with the country."),
            ]),
            Section::make("Ownership").schema([
                Select::make("owner")
                    .label("Owner")
                    .placeholder("Search for a person")
                    .search_using(|_, _, search: String| async move {
                        let search = search.to_lowercase();

                        Ok(PEOPLE
                            .iter()
                            .filter(|(_, name)| name.to_lowercase().contains(&search))
                            .map(|(id, name)| SelectOption::new(*id, *name))
                            .collect())
                    })
                    .option_label_using(|_, _, id: String| async move {
                        Ok(PEOPLE
                            .iter()
                            .find(|(key, _)| *key == id)
                            .map(|(_, name)| (*name).to_owned()))
                    }),
                Select::make("tags")
                    .label("Tags")
                    .multiple()
                    .placeholder("Select tags")
                    .options([("news", "News"), ("guides", "Guides"), ("releases", "Releases")]),
            ]),
        ])])
}
