use std::future::ready;

use serde_json::{Value, json};

use super::{RichContent, TextColor};
use crate::expression::state;
use crate::forms::{Form, Select, TextInput, Toggle};
use crate::props::Prop;
use crate::schemas::Modal;
use crate::{Context, Width};

pub(super) fn grid() -> Modal {
    Modal::new()
        .heading("Grid")
        .width(Width::Large)
        .submit_action_label("Apply")
        .lazy(true)
        .schema(|_: Context| async {
            let two_columns = state("columns").is(2);
            let asymmetric = two_columns.clone().and(state("isAsymmetric").is_true());
            let preset = Select::new("preset")
                .label("Preset")
                .placeholder("None")
                .submitted(false)
                .live(true)
                .options([
                    ("two", "Two"),
                    ("three", "Three"),
                    ("four", "Four"),
                    ("five", "Five"),
                    ("two_start_third", "Two (Start Third)"),
                    ("two_end_third", "Two (End Third)"),
                    ("two_start_fourth", "Two (Start Fourth)"),
                    ("two_end_fourth", "Two (End Fourth)"),
                ])
                .after_state_updated(|context: Context| async move {
                    let (columns, start, end) = match context.get_string("preset").as_deref() {
                        Some("two") => (2, None, None),
                        Some("three") => (3, None, None),
                        Some("four") => (4, None, None),
                        Some("five") => (5, None, None),
                        Some("two_start_third") => (2, Some(1), Some(2)),
                        Some("two_end_third") => (2, Some(2), Some(1)),
                        Some("two_start_fourth") => (2, Some(1), Some(3)),
                        Some("two_end_fourth") => (2, Some(3), Some(1)),
                        _ => return Ok(()),
                    };
                    context.set("columns", columns);
                    context.set("isAsymmetric", start.is_some());
                    context.set("startSpan", json!(start));
                    context.set("endSpan", json!(end));
                    Ok(())
                });
            let fields = (
                preset,
                Select::new("fromBreakpoint")
                    .label("From breakpoint")
                    .default("lg")
                    .options([
                        ("default", "All"),
                        ("sm", "Small"),
                        ("md", "Medium"),
                        ("lg", "Large"),
                        ("xl", "Extra large"),
                        ("2xl", "Two extra large"),
                    ]),
                Toggle::new("isAsymmetric")
                    .label("Two asymmetric columns")
                    .column_span_full()
                    .visible(two_columns),
                TextInput::new("columns")
                    .integer()
                    .min_value(2)
                    .max_value(12)
                    .default("2")
                    .hidden(asymmetric.clone()),
                TextInput::new("startSpan")
                    .integer()
                    .min_value(1)
                    .max_value(12)
                    .visible(asymmetric.clone()),
                TextInput::new("endSpan")
                    .integer()
                    .min_value(1)
                    .max_value(12)
                    .visible(asymmetric),
            );
            Ok([Form::new("grid")
                .submit_action_label("")
                .columns(2)
                .schema(fields)])
        })
        .apply_using("grid", |_, data: Value| async move {
            let columns = if data["isAsymmetric"] == true {
                vec![
                    data["startSpan"].as_u64().unwrap_or(1),
                    data["endSpan"].as_u64().unwrap_or(1),
                ]
            } else {
                let count = data["columns"]
                    .as_u64()
                    .filter(|count| (2..=12).contains(count))
                    .unwrap_or(2);
                vec![1; usize::try_from(count).unwrap_or(2)]
            };
            Ok(json!({
                "columns": columns,
                "fromBreakpoint": data["fromBreakpoint"].as_str().unwrap_or("lg"),
            }))
        })
}

pub(super) fn text_color(
    content: RichContent,
    colors: Option<Prop<Vec<(String, TextColor)>>>,
    custom: Option<Prop<bool>>,
) -> Modal {
    Modal::new()
        .heading("Text color")
        .width(Width::Large)
        .submit_action_label("Apply")
        .lazy(true)
        .schema(move |context: Context| {
            let content = content.clone();
            let colors = colors.clone();
            let custom = custom.clone();
            async move {
                let colors = match colors {
                    Some(colors) => colors.resolve(&context).await?,
                    None => content.palette().to_vec(),
                };
                let custom = match custom {
                    Some(custom) => custom.resolve(&context).await?,
                    None => content.custom_colors,
                };
                let options: Vec<_> = colors
                    .into_iter()
                    .map(|(name, color)| (name, color.label))
                    .collect();
                let mut fill = json!({});
                if let Some(color) = context
                    .arguments()
                    .get("color")
                    .and_then(Value::as_str)
                    .filter(|color| !color.trim().is_empty())
                {
                    if options.iter().any(|(name, _)| name == color) {
                        fill["color"] = color.into();
                    } else if custom {
                        fill["customColor"] = color.into();
                    }
                }
                let visible: Prop<bool> = if custom {
                    state("color").is_blank().into()
                } else {
                    false.into()
                };
                Ok([Form::new("textColor")
                    .submit_action_label("")
                    .fill_using(move |_| ready(Ok(fill.clone())))
                    .schema((
                        Select::new("color")
                            .visible(!options.is_empty())
                            .options(options)
                            .native(false),
                        TextInput::new("customColor")
                            .placeholder("#0ea5e9")
                            .trim(true)
                            .hex_color()
                            .visible(visible),
                    ))])
            }
        })
        .apply_using("textColor", |_, data: Value| async move {
            Ok(json!({"color":data["color"].as_str().or_else(||data["customColor"].as_str())}))
        })
}
