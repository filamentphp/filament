use filament::Page;
use filament::forms::{Form, Select, SelectOption, TextInput};
use filament::schema::Section;
use laravel::cache;
use laravel::time::ToSpan;
use serde::{Deserialize, Serialize};
use serde_json::Value;

/// The demo keeps its settings in the cache rather than a table of their own.
const CACHE_KEY: &str = "settings";

#[derive(Deserialize, Serialize)]
struct Settings {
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

impl Default for Settings {
    fn default() -> Self {
        Self {
            site_name: "Filament Demo".to_owned(),
            support_email: None,
            country: None,
            city: None,
            owner: None,
            tags: Vec::new(),
        }
    }
}

async fn load() -> laravel::Result<Settings> {
    Ok(cache::get(CACHE_KEY).await?.unwrap_or_default())
}

async fn save(settings: Settings) -> laravel::Result<()> {
    cache::put(CACHE_KEY, settings, 10.years()).await
}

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
        .fill_using(|_| load())
        .submit(|_, settings: Settings| save(settings))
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
                    .required()
                    .live()
                    .after_state_updated(|context| async move {
                        context.state().set("city", Value::Null);
                        Ok(())
                    }),
                Select::make("city")
                    .label("City")
                    .placeholder("Select a city")
                    .options_using(|context| async move { Ok(cities(context.state().get_str("country").as_deref())) })
                    .helper_text("The cities change with the country."),
            ]),
            Section::make("Ownership").schema([
                Select::make("owner")
                    .label("Owner")
                    .placeholder("Search for a person")
                    .search_using(|_, search: String| async move {
                        let search = search.to_lowercase();

                        Ok(PEOPLE
                            .iter()
                            .filter(|(_, name)| name.to_lowercase().contains(&search))
                            .map(|(id, name)| SelectOption::new(*id, *name))
                            .collect())
                    })
                    .option_label_using(|_, id: String| async move {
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
