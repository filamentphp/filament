use std::time::Duration;

use filament::actions::Action;
use filament::forms::{Form, TextInput};
use filament::schemas::{Chart, EmptyState, Method};
use filament::{Color, Context, Page};
use serde::de::IgnoredAny;
use serde_json::{Value, json};

pub(super) fn page() -> Page {
    Page::new("charts").register_navigation(false).content((
        Chart::new("bar")
            .heading("Orders")
            .description("This quarter")
            .collapsible(true)
            .data(json!({
                "labels": ["Jan", "Feb"],
                "datasets": [
                    {"label": "Paid", "data": [0, 17]},
                    {"label": "Pending", "data": [3, null], "backgroundColor": "blue"}
                ]
            }))
            .options(json!({
                "plugins": {"legend": {"display": false}},
                "scales": {"y": {"min": 0}}
            }))
            .max_height("18rem")
            .color(Color::Info)
            .lazy_loaded(false)
            .without_polling(),
        Chart::new("pie"),
        Form::new("editor").schema((
            TextInput::new("period").default("month"),
            Chart::new("line")
                .heading("Net sales")
                .lazy_loaded(true)
                .poll(Duration::from_secs(10))
                .data(|context: Context| async move {
                    Ok(if context.get_string("period").as_deref() == Some("year") {
                        json!({"labels": ["Jan", "Feb"], "datasets": [{"data": [3, 9]}]})
                    } else {
                        json!({})
                    })
                })
                .chart_assistive_content(|_: Context, data: Value| async move {
                    Ok(format!("Sales rose to {}", data["datasets"][0]["data"][1]))
                })
                .empty_state(
                    EmptyState::new("No sales").footer([Action::new("import").action(
                        Method::new(|_: Context, _: IgnoredAny| async { Ok("Imported") }),
                    )]),
                ),
        )),
    ))
}
