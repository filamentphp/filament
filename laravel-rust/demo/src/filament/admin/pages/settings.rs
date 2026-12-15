use filament::expression::{case, state, switch, when};
use filament::forms::{Form, InputType, Repeater, Select, SelectOption, TextInput};
use filament::schemas::{Component, Section};
use filament::{Context, Page};
use laravel::cache;
use laravel::time::ToSpan;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::filament::rating::Rating;

/// The demo keeps its settings in the cache rather than a table of their own.
const CACHE_KEY: &str = "admin.settings";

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
    // A hidden field isn't submitted.
    #[serde(default)]
    contact_by: Option<String>,
    #[serde(default)]
    contact: Option<String>,
    #[serde(default)]
    agency: Option<String>,
    #[serde(default)]
    agency_contact: Option<String>,
    #[serde(default)]
    mail_authentication: Option<String>,
}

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
            contact_by: Some("email".to_owned()),
            contact: None,
            agency: None,
            agency_contact: None,
            mail_authentication: Some("password".to_owned()),
        }
    }
}

#[derive(Deserialize, Serialize)]
struct Member {
    name: Option<String>,
    role: Option<String>,
    #[serde(default)]
    links: Vec<Link>,
}

#[derive(Deserialize, Serialize)]
struct Link {
    url: Option<String>,
}

const COUNTRIES: [(&str, &str); 3] = [
    ("fr", "France"),
    ("gb", "United Kingdom"),
    ("us", "United States"),
];

const PEOPLE: [(&str, &str); 6] = [
    ("1", "Ada Lovelace"),
    ("2", "Alan Turing"),
    ("3", "Grace Hopper"),
    ("4", "Katherine Johnson"),
    ("5", "Linus Torvalds"),
    ("6", "Margaret Hamilton"),
];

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

    cities
        .iter()
        .map(|city| SelectOption::new(*city, *city))
        .collect()
}

pub fn page() -> Page {
    Page::new("settings")
        .title("Settings")
        .content([Form::new("settings")
            .fill_using(|_| load())
            .submit_using(|_, settings: Settings| save(settings))
            .schema([
                Section::new("General").schema([
                    Component::from(
                        TextInput::new("site_name")
                            .label("Site name")
                            .required(true)
                            .max_length(255),
                    ),
                    Component::from(
                        TextInput::new("support_email")
                            .label("Support email")
                            .email()
                            .helper_text("Customers reply to this address."),
                    ),
                    Component::from(
                        Rating::new("satisfaction")
                            .label("Satisfaction")
                            .helper_text("A custom field, which the demo app defines."),
                    ),
                ]),
                // The browser follows these expressions as the user types, without a request, and the
                // server applies the same rules when it validates.
                Section::new("Contact").schema([
                    Component::from(
                        Select::new("contact_by")
                            .label("Contact by")
                            .options([("email", "Email"), ("phone", "Phone")]),
                    ),
                    Component::from(
                        TextInput::new("contact")
                            .label(when(
                                state("contact_by").is("phone"),
                                "Phone number",
                                "Email address",
                            ))
                            .input_type(switch(
                                state("contact_by"),
                                InputType::Email,
                                [case("phone", InputType::Tel)],
                            ))
                            .required(state("contact_by").is_filled()),
                    ),
                    Component::from(
                        TextInput::new("agency")
                            .label("Agency")
                            .helper_text("Fill in to add its contact."),
                    ),
                    Component::from(
                        Section::new("Agency")
                            .visible(state("agency").is_filled())
                            .schema([Component::from(
                                TextInput::new("agency_contact")
                                    .label("Agency contact")
                                    .required(true),
                            )]),
                    ),
                ]),
                Section::new("Location").schema([
                    Select::new("country")
                        .label("Country")
                        .placeholder("Select a country")
                        .options(COUNTRIES)
                        .searchable(true)
                        .required(true)
                        .live(true)
                        .after_state_updated(|context| async move {
                            context.state().set("city", Value::Null);
                            Ok(())
                        }),
                    Select::new("city")
                        .label("City")
                        .placeholder("Select a city")
                        .options(|context: Context| async move {
                            Ok(cities(context.state().get_string("country").as_deref()))
                        })
                        .helper_text("The cities change with the country."),
                ]),
                Section::new("Ownership").schema([
                    Select::new("owner")
                        .label("Owner")
                        .placeholder("Search for a person")
                        .get_search_results_using(|_, search: String| async move {
                            let search = search.to_lowercase();

                            Ok(PEOPLE
                                .iter()
                                .filter(|(_, name)| name.to_lowercase().contains(&search))
                                .map(|(id, name)| SelectOption::new(*id, *name))
                                .collect())
                        })
                        .get_option_labels_using(|_, values: Vec<String>| async move {
                            Ok(PEOPLE
                                .iter()
                                .filter(|(id, _)| values.iter().any(|value| value == id))
                                .map(|(id, name)| SelectOption::new(*id, *name))
                                .collect())
                        }),
                    Select::new("tags")
                        .label("Tags")
                        .multiple(true)
                        .placeholder("Select tags")
                        .options([
                            ("news", "News"),
                            ("guides", "Guides"),
                            ("releases", "Releases"),
                        ])
                        .disable_option_when(
                            |context: Context, value: String, _: String| async move {
                                Ok(value == "releases"
                                    && context.get_string("country").as_deref() == Some("fr"))
                            },
                        ),
                ]),
                Section::new("Team").schema([Repeater::new("members")
                    .label("Members")
                    .add_action_label("Add member")
                    .schema([
                        Component::from(TextInput::new("name").label("Name").required(true)),
                        Component::from(
                            Select::new("role")
                                .label("Role")
                                .placeholder("Select a role")
                                .options([("admin", "Admin"), ("editor", "Editor")]),
                        ),
                        // A repeater inside each member's item.
                        Repeater::new("links")
                            .label("Links")
                            .add_action_label("Add link")
                            .schema([TextInput::new("url").label("URL").url().required(true)])
                            .into(),
                    ])]),
                Section::new("Billing")
                    .description(|context: Context| async move {
                        Ok(match context.get_string("billing_type").as_deref() {
                            Some("company") => "Billing a company.",
                            Some("person") => "Billing a person.",
                            _ => "The fields change with the billing type.",
                        }
                        .to_owned())
                    })
                    .key("billing")
                    .schema(|context: Context| async move {
                        let mut fields = vec![Component::from(
                            Select::new("billing_type")
                                .label("Billing type")
                                .placeholder("Select a billing type")
                                .options([("person", "Person"), ("company", "Company")])
                                .live(true),
                        )];

                        match context.get_string("billing_type").as_deref() {
                            Some("person") => fields.push(
                                TextInput::new("billing_name")
                                    .label("Full name")
                                    .required(true)
                                    .into(),
                            ),
                            Some("company") => fields.extend([
                                Component::from(
                                    TextInput::new("company_name")
                                        .label("Company name")
                                        .required(true),
                                ),
                                Component::from(TextInput::new("vat_number").label("VAT number")),
                            ]),
                            _ => {}
                        }

                        Ok(fields)
                    }),
                // The secret isn't one of the settings, so it's never filled back into the form or saved.
                Section::new("Mail server").schema([
                    Component::from(
                        Select::new("mail_authentication")
                            .label("Authentication")
                            .options([
                                ("password", "Password"),
                                ("token", "API token"),
                                ("none", "None"),
                            ]),
                    ),
                    Component::from(
                        TextInput::new("mail_secret")
                            .label("Secret")
                            .input_type(when(
                                state("mail_authentication").is("token"),
                                InputType::Text,
                                InputType::Password,
                            ))
                            .revealable(true)
                            .disabled(state("mail_authentication").is("none")),
                    ),
                ]),
            ])])
}
