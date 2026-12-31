use std::collections::BTreeMap;

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{Form, Select, SelectOption, SelectOptions, TextInput, ToggleButtons};
use filament::schemas::{Component, Section};
use filament::{Color, Context, Heroicon, HtmlString, Page};
use serde::Deserialize;
use serde_json::{Value, json};

#[derive(Deserialize)]
struct Reviewer {
    name: String,
}

fn reviewers(context: &Context) -> laravel::Result<BTreeMap<String, String>> {
    Ok(context
        .request()
        .session()?
        .get("reviewers")
        .unwrap_or_else(|| {
            BTreeMap::from([
                ("1".to_owned(), "Ada Lovelace".to_owned()),
                ("2".to_owned(), "Alan Turing".to_owned()),
                ("3".to_owned(), "Grace Hopper".to_owned()),
            ])
        }))
}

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
                            "visibility": "public",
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
                    Component::from(Select::new("status").required(true).options([
                        SelectOption::new("draft", "Draft"),
                        SelectOption::new(
                            "review",
                            HtmlString::new("<strong>In review</strong> · Awaiting feedback"),
                        ),
                        SelectOption::new("published", "Published").disabled(true),
                    ])),
                    ToggleButtons::new("visibility")
                        .required(true)
                        .inline(true)
                        .options([
                            ("public", "Public"),
                            ("unlisted", "Unlisted"),
                            ("private", "Private"),
                        ])
                        .colors([
                            ("public", Color::Success),
                            ("unlisted", Color::Warning),
                            ("private", Color::Gray),
                        ])
                        .icons([
                            ("public", Heroicon::OutlinedGlobeAlt),
                            ("unlisted", Heroicon::OutlinedLink),
                            ("private", Heroicon::OutlinedLockClosed),
                        ])
                        .tooltips([("unlisted", "Only people with the link can find it.")])
                        .into(),
                    Select::new("country")
                        .required(true)
                        .live(true)
                        .options([("gb", "United Kingdom"), ("fr", "France")])
                        .into(),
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
                        ))
                        .into(),
                    Select::new("topics")
                        .multiple(true)
                        .default(["guides"])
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
                        )
                        .into(),
                    reviewer().into(),
                ])])])
}

fn reviewer() -> Select {
    Select::new("reviewer")
        .placeholder("Search for a reviewer")
        .loading_placeholder("Loading reviewers…")
        .searchable(true)
        .options(SelectOptions::remote(|context, search| async move {
            let Some(search) = search else {
                return Ok(Vec::new());
            };
            let search = search.to_lowercase();
            Ok(reviewers(&context)?
                .into_iter()
                .filter(|(_, name)| name.to_lowercase().contains(&search))
                .map(SelectOption::from)
                .collect())
        }))
        .get_option_labels_using(|context, values| async move {
            Ok(reviewers(&context)?
                .into_iter()
                .filter(|(id, _)| values.contains(id))
                .map(SelectOption::from)
                .collect())
        })
        .manage_option_form([TextInput::new("name").required(true).max_length(100)])
        .create_option_modal_heading("Add reviewer")
        .edit_option_modal_heading("Edit reviewer")
        .create_option_action(|action: Action| action.label("Add reviewer"))
        .edit_option_action(|action: Action| action.label("Edit reviewer"))
        .create_option_using(|context, data: Reviewer| async move {
            let mut people = reviewers(&context)?;
            let id = people.len() + 1;
            people.insert(id.to_string(), data.name);
            context.request().session()?.put("reviewers", people);
            Ok(id)
        })
        .fill_edit_option_action_form_using(|context, value| async move {
            Ok(json!({"name": reviewers(&context)?[&value]}))
        })
        .update_option_using(|context, value, data: Reviewer| async move {
            let mut people = reviewers(&context)?;
            people.insert(value, data.name);
            context.request().session()?.put("reviewers", people);
            Ok(())
        })
}
