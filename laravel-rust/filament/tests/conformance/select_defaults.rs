use filament::expression::{state, when};
use filament::forms::{Form, Repeater, Select, SelectOption, TextInput};
use filament::schema::{Component, Section};
use filament::{Context, Page};
use serde_json::json;

use super::recording;

pub fn page() -> Page {
    let options = || [("a", "A"), ("b", "B")];
    let with_default = |name| Select::new(name).multiple(true).options(options()).default(["b", "a"]);
    let form = recording(
        "form",
        vec![
            TextInput::new("mode").default("multiple").live(true).into(),
            Select::new("fixed")
                .multiple(true)
                .options(options())
                .default(|_| async { Err::<Vec<String>, _>(laravel::Error::msg("replaced default ran")) })
                .default(["b", "a", "b"])
                .fill_using(|_, value| async move {
                    if value != json!(["b", "a", "b"]) {
                        return Err(laravel::Error::msg("expected raw default choices"));
                    }
                    Ok(value)
                })
                .into(),
            Select::new("derived")
                .multiple(true)
                .options(options())
                .default(["b"])
                .default(|context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("multiple") {
                        vec!["a".to_owned(), "b".to_owned()]
                    } else {
                        vec!["b".to_owned()]
                    })
                })
                .into(),
            with_default("null").into(),
            with_default("empty").into(),
            with_default("filled").into(),
            Select::new("mode_choice")
                .multiple(state("mode").is_not("single"))
                .options(options())
                .default(["b", "a"])
                .into(),
            Select::new("single")
                .options(options())
                .default(when(
                    state("mode").is("multiple"),
                    vec!["b".to_owned(), "a".to_owned()],
                    vec!["a".to_owned()],
                ))
                .into(),
            Select::new("scalar")
                .multiple(true)
                .options(options())
                .default("b")
                .into(),
            Select::new("remote")
                .multiple(true)
                .default(["2", "1"])
                .search_options_using(|_, _| async { Ok(Vec::new()) })
                .resolve_options_using(|_, values: Vec<String>| async move {
                    Ok(values
                        .into_iter()
                        .filter(|value| matches!(value.as_str(), "1" | "2"))
                        .map(|value| SelectOption::new(value.clone(), format!("Person {value}")))
                        .collect::<Vec<_>>())
                })
                .into(),
            rows().into(),
            Section::new("Extra")
                .key("extra")
                .schema(|context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("extra") {
                        vec![
                            Select::new("introduced")
                                .multiple(true)
                                .options([("a", "A"), ("b", "B")])
                                .default(|context: Context| async move {
                                    Ok(if context.get_string("single").as_deref() == Some("a") {
                                        vec!["a", "b"]
                                    } else {
                                        vec!["b"]
                                    })
                                })
                                .into(),
                        ]
                    } else {
                        Vec::new()
                    })
                })
                .into(),
        ],
    )
    .fill_using(|_| async {
        Ok(json!({
            "null": null, "empty": [], "filled": ["a"],
            "rows": [{"tags": null}, {}, {"tags": []}]
        }))
    });

    Page::new("select-defaults").schema([Component::from(form), invalid().into()])
}

pub fn edges() -> Page {
    let identity = |_: Context, value| async move { Ok(value) };
    Page::new("select-default-edges").schema([Form::new("conversion")
        .fill_using(|_| async { Ok(json!({"filled": ["", "b"], "loaded_null": null, "loaded_empty": []})) })
        .schema(vec![
            Select::new("plain").default(["", "b"]),
            Select::new("identity").default(["", "b"]).fill_using(identity),
            Select::new("filled"),
            Select::new("implicit")
                .multiple(true)
                .fill_using(|_, value| async move {
                    if value != json!([]) {
                        return Err(laravel::Error::msg("expected implicit empty choices"));
                    }
                    Ok(json!(["b"]))
                }),
            Select::new("loaded_null")
                .multiple(true)
                .fill_using(|_, value| async move {
                    if !value.is_null() {
                        return Err(laravel::Error::msg("expected raw null"));
                    }
                    Ok(value)
                }),
            Select::new("loaded_empty").multiple(true).fill_using(identity),
            Select::new("scalar_expression").default(when(state("flag").is_true(), "b", "a")),
            Select::new("list_expression")
                .multiple(true)
                .default(when(state("flag").is_true(), vec!["b"], vec!["a"])),
        ])])
}

fn rows() -> Repeater {
    Repeater::new("rows").schema([
        Component::from(TextInput::new("name").default("b")),
        Select::new("tags")
            .multiple(true)
            .options([("a", "A"), ("b", "B")])
            .default(|context: Context| async move {
                Ok(vec![context.get_string("name").unwrap_or_default(), "a".to_owned()])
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
            .default(|_| async { Ok(vec!["missing".to_owned()]) })
            .options([("a", "A"), ("b", "B")]),
        Select::new("remote")
            .multiple(true)
            .default(["missing"])
            .search_options_using(|_, _| async { Ok(Vec::new()) })
            .resolve_options_using(|_, _| async { Ok(Vec::new()) }),
    ])
}
