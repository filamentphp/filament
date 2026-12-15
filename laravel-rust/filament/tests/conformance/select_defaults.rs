use filament::expression::{state, when};
use filament::forms::{Form, Repeater, Select, SelectOption, TextInput};
use filament::schemas::{Component, Section};
use filament::{Context, Page};
use serde_json::json;

use super::recording;

const OPTIONS: [(&str, &str); 2] = [("a", "A"), ("b", "B")];

pub fn page() -> Page {
    Page::new("select-defaults").content([defaults(), fill(), reactive(), invalid()])
}

fn defaults() -> Form {
    recording(
        "form",
        vec![
            Select::new("fixed")
                .multiple(true)
                .options(OPTIONS)
                .default(|_| async {
                    Err::<Vec<String>, _>(laravel::Error::msg("replaced default ran"))
                })
                .default(["b", "a", "b"])
                .fill_using(|_, value| async move {
                    assert_eq!(value, json!(["b", "a", "b"]));
                    Ok(value)
                })
                .into(),
            Select::new("single")
                .options(OPTIONS)
                .default(["b", "a"])
                .into(),
            Select::new("derived")
                .multiple(true)
                .default(["b"])
                .default(|context: Context| async move {
                    Ok(vec![
                        "a".to_owned(),
                        context.get_string("single").unwrap_or_default(),
                    ])
                })
                .get_search_results_using(|_, _| async { Ok(Vec::new()) })
                .get_option_labels_using(|_, _| async {
                    Ok(OPTIONS.map(SelectOption::from).into())
                })
                .into(),
        ],
    )
}

fn fill() -> Form {
    let fill_empty_list = |_: Context, value| async move {
        Ok(if value == json!([]) {
            json!(["b"])
        } else {
            value
        })
    };
    Form::new("fill")
        .fill_using(|_| async {
            Ok(json!({
                "null": null, "empty": [], "filled": ["a"],
                "rows": [{"tags": null}, {}, {"tags": []}]
            }))
        })
        .schema([
            Component::from(
                Select::new("implicit")
                    .multiple(true)
                    .fill_using(fill_empty_list),
            ),
            Select::new("null")
                .multiple(true)
                .default(["b"])
                .fill_using(fill_empty_list)
                .into(),
            Select::new("empty").multiple(true).default(["b"]).into(),
            Select::new("filled").multiple(true).default(["b"]).into(),
            Select::new("blank").default(["", "b"]).into(),
            Select::new("scalar").multiple(true).default("b").into(),
            Repeater::new("rows")
                .schema([
                    Component::from(TextInput::new("name").default("b")),
                    Select::new("tags")
                        .multiple(true)
                        .options(OPTIONS)
                        .default(|context: Context| async move {
                            Ok(vec![
                                context.get_string("name").unwrap_or_default(),
                                "a".to_owned(),
                            ])
                        })
                        .into(),
                ])
                .into(),
        ])
}

fn reactive() -> Form {
    let multiple = state("mode").is("multiple");
    Form::new("reactive").schema([
        Component::from(TextInput::new("mode").default("multiple").live(true)),
        Select::new("first")
            .options(OPTIONS)
            .default(when(multiple.clone(), "b", "a"))
            .into(),
        Select::new("choice")
            .options(OPTIONS)
            .multiple(state("mode").is_not("single"))
            .default(when(multiple, vec!["b", "a"], vec!["b"]))
            .into(),
        Section::new("Extra")
            .key("extra")
            .schema(|context: Context| async move {
                if context.get_string("mode").as_deref() != Some("extra") {
                    return Ok(Vec::new());
                }
                Ok(vec![
                    Select::new("introduced")
                        .multiple(true)
                        .options(OPTIONS)
                        .default(|context: Context| async move {
                            Ok(vec![
                                context.get_string("first").unwrap_or_default(),
                                "b".to_owned(),
                            ])
                        })
                        .into(),
                ])
            })
            .into(),
    ])
}

fn invalid() -> Form {
    Form::new("invalid").schema([
        Select::new("disabled")
            .multiple(true)
            .default(["blocked"])
            .options([SelectOption::new("blocked", "Blocked").disabled(true)]),
        Select::new("unknown")
            .multiple(true)
            .default(|_| async { Ok(vec!["missing"]) })
            .options(OPTIONS),
        Select::new("remote")
            .multiple(true)
            .default(["missing"])
            .get_search_results_using(|_, _| async { Ok(Vec::new()) })
            .get_option_labels_using(|_, _| async { Ok(Vec::new()) }),
    ])
}
