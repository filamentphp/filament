use std::future::ready;

use serde_json::{Value, json};

use super::{RichContent, TextColor};
use crate::expression::state;
use crate::forms::{ColorPicker, Form, Select, TextInput, Toggle};
use crate::localization;
use crate::props::Prop;
use crate::schemas::Modal;
use crate::{Context, Width};

pub(super) fn modal(action: &str) -> Modal {
    Modal::new()
        .heading(Prop::translated(format!(
            "filament-forms::components.rich_editor.actions.{action}.modal.heading"
        )))
        .width(Width::Large)
        .submit_action_label(Prop::translated(
            "filament-forms::components.rich_editor.actions.apply.label",
        ))
        .lazy(true)
}

pub(super) fn form_text(action: &str, key: &str) -> String {
    localization::get(&format!(
        "filament-forms::components.rich_editor.actions.{action}.modal.form.{key}"
    ))
}

pub(super) fn attach_files(resizable_images: Prop<bool>) -> Modal {
    modal("attach_files")
        .schema(move |context: Context| {
            let resizable_images = resizable_images.clone();
            async move {
                let resizable = resizable_images.resolve(&context).await?;
                Ok([Form::new("attachFiles")
                    .submit_action_label("")
                    .fill_using(|context| async move {
                        let arguments = context.arguments();
                        Ok(json!({
                            "alt": arguments.get("alt").and_then(Value::as_str).unwrap_or_default(),
                            "width": arguments.get("width").and_then(Value::as_i64),
                        }))
                    })
                    .schema([
                        TextInput::new("alt")
                            .label(form_text("attach_files", "alt.label"))
                            .max_length(1000)
                            .autofocus(true),
                        TextInput::new("width")
                            .label(form_text("attach_files", "width.label"))
                            .integer()
                            .min_value(1)
                            .max_value(10_000)
                            .visible(resizable),
                    ])])
            }
        })
        .apply_using("attachFiles", |_, data: Value| async move { Ok(data) })
}

pub(super) fn grid() -> Modal {
    modal("grid")
        .schema(|_: Context| async {
            let two_columns = state("columns").is(2);
            let asymmetric = two_columns.clone().and(state("isAsymmetric").is_true());
            let preset = Select::new("preset")
                .label(form_text("grid", "preset.label"))
                .placeholder(form_text("grid", "preset.placeholder"))
                .submitted(false)
                .live(true)
                .options(
                    [
                        "two",
                        "three",
                        "four",
                        "five",
                        "two_start_third",
                        "two_end_third",
                        "two_start_fourth",
                        "two_end_fourth",
                    ]
                    .map(|value| (value, form_text("grid", &format!("preset.options.{value}")))),
                )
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
                    .label(form_text("grid", "from_breakpoint.label"))
                    .default("lg")
                    .options(["default", "sm", "md", "lg", "xl", "2xl"].map(|value| {
                        (
                            value,
                            form_text("grid", &format!("from_breakpoint.options.{value}")),
                        )
                    })),
                Toggle::new("isAsymmetric")
                    .label(form_text("grid", "is_asymmetric.label"))
                    .column_span_full()
                    .visible(two_columns),
                TextInput::new("columns")
                    .label(form_text("grid", "columns.label"))
                    .integer()
                    .min_value(2)
                    .max_value(12)
                    .default("2")
                    .hidden(asymmetric.clone()),
                TextInput::new("startSpan")
                    .label(form_text("grid", "start_span.label"))
                    .integer()
                    .min_value(1)
                    .max_value(12)
                    .visible(asymmetric.clone()),
                TextInput::new("endSpan")
                    .label(form_text("grid", "end_span.label"))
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
    modal("text_color")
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
                    .map(|(name, color)| color.into_option(&name))
                    .collect();
                let mut fill = json!({});
                if let Some(color) = context
                    .arguments()
                    .get("color")
                    .and_then(Value::as_str)
                    .filter(|color| !color.trim().is_empty())
                {
                    if options.iter().any(|option| option.value() == color) {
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
                            .label(form_text("text_color", "color.label"))
                            .visible(!options.is_empty())
                            .options(options)
                            .native(false),
                        ColorPicker::new("customColor")
                            .label(form_text("text_color", "custom_color.label"))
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
