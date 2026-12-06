use filament::Page;

use crate::filament::rating::Rating;
use filament::forms::{Form, Repeater, Select, SelectOption, TextInput};
use filament::schema::{Component, Section};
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
    #[serde(default)]
    members: Vec<Member>,
    #[serde(default)]
    billing_type: Option<String>,
    // Only the fields of the billing type are submitted.
    #[serde(default)]
    billing_name: Option<String>,
    #[serde(default)]
    company_name: Option<String>,
    #[serde(default)]
    vat_number: Option<String>,
    #[serde(default)]
    satisfaction: Option<u64>,
}

#[derive(Deserialize, Serialize)]
struct Member {
    name: Option<String>,
    role: Option<String>,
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
            members: Vec::new(),
            billing_type: None,
            billing_name: None,
            company_name: None,
            vat_number: None,
            satisfaction: None,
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
                Component::from(
                    TextInput::make("site_name")
                        .label("Site name")
                        .required()
                        .max_length(255),
                ),
                Component::from(
                    TextInput::make("support_email")
                        .label("Support email")
                        .email()
                        .helper_text("Customers reply to this address."),
                ),
                Component::from(
                    Rating::make("satisfaction")
                        .label("Satisfaction")
                        .helper_text("A custom field, which the demo app defines."),
                ),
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
                    .options_using(
                        |context| async move { Ok(cities(context.state().get_string("country").as_deref())) },
                    )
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
            Section::make("Team").schema([Repeater::make("members")
                .label("Members")
                .add_label("Add member")
                .schema([
                    Component::from(TextInput::make("name").label("Name").required()),
                    Component::from(
                        Select::make("role")
                            .label("Role")
                            .placeholder("Select a role")
                            .options([("admin", "Admin"), ("editor", "Editor")]),
                    ),
                ])]),
            Section::make("Billing")
                .description("The fields change with the billing type.")
                .key("billing")
                .schema_using(|context| async move {
                    let mut fields = vec![Component::from(
                        Select::make("billing_type")
                            .label("Billing type")
                            .placeholder("Select a billing type")
                            .options([("person", "Person"), ("company", "Company")])
                            .live(),
                    )];

                    match context.get_string("billing_type").as_deref() {
                        Some("person") => {
                            fields.push(TextInput::make("billing_name").label("Full name").required().into())
                        }
                        Some("company") => fields.extend([
                            Component::from(TextInput::make("company_name").label("Company name").required()),
                            Component::from(TextInput::make("vat_number").label("VAT number")),
                        ]),
                        _ => {}
                    }

                    Ok(fields)
                }),
        ])])
}
