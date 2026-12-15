use filament::expression::{state, when};
use filament::forms::{Form, Select, SelectOption};
use filament::schemas::Section;
use filament::{Context, Page};
use serde_json::{Value, json};

const PEOPLE: [(&str, &str); 3] = [
    ("1", "Ada Lovelace"),
    ("2", "Alan Turing"),
    ("3", "Grace Hopper"),
];

pub fn page() -> Page {
    Page::new("publishing")
        .title("Publishing")
        .content([Section::new("Publication settings")
            .description("Choose where your publication appears and who reviews it.")
            .schema([Form::new("publishing")
                .submit_action_label("Save publication")
                .fill_using(|context| async move {
                    let publication = context.request().session()?.get::<Value>("publication");
                    Ok(publication.unwrap_or_else(|| {
                        json!({
                            "status": "draft",
                            "country": "gb",
                            "city": "london",
                            "reviewer": "1",
                        })
                    }))
                })
                .submit_using(|context, data: Value| async move {
                    context.request().session()?.put("publication", data);
                    Ok(())
                })
                .schema([
                    Select::new("status").required(true).options([
                        SelectOption::new("draft", "Draft"),
                        SelectOption::new("review", "In review"),
                        SelectOption::new("published", "Published").disabled(true),
                    ]),
                    Select::new("country")
                        .required(true)
                        .live(true)
                        .options([("gb", "United Kingdom"), ("fr", "France")]),
                    Select::new("city")
                        .required(true)
                        .placeholder("Choose a city")
                        .options(when(
                            state("country").is("fr"),
                            vec![
                                SelectOption::new("paris", "Paris"),
                                SelectOption::new("lyon", "Lyon"),
                            ],
                            vec![
                                SelectOption::new("london", "London"),
                                SelectOption::new("edinburgh", "Edinburgh"),
                            ],
                        )),
                    Select::new("topics")
                        .multiple(true)
                        .default(["guides"])
                        .searchable(true)
                        .placeholder("Choose topics")
                        .options([
                            ("guides", "Guides"),
                            ("news", "News"),
                            ("releases", "Releases"),
                        ])
                        .disable_option_when(
                            |context: Context, value: String, _: String| async move {
                                Ok(value == "releases"
                                    && context.get_string("country").as_deref() == Some("fr"))
                            },
                        ),
                    Select::new("reviewer")
                        .placeholder("Search for a reviewer")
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
                ])])])
}
