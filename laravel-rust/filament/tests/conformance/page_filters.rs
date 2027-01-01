use filament::forms::{Select, TextInput};
use filament::schemas::{Chart, Stat};
use filament::{Context, Page};
use serde_json::json;

pub(super) fn page() -> Page {
    Page::new("page-filters")
        .register_navigation(false)
        .filters_form((
            Select::new("region")
                .options([("north", "North"), ("south", "South")])
                .default("north")
                .required(true),
            TextInput::new("minimum").integer().min_value(0),
        ))
        .content((
            Stat::new("Region", |context: Context| async move {
                let filters = context.page_filters().await?;
                Ok(filters
                    .get("region")
                    .and_then(|region| region.as_str())
                    .unwrap_or("all")
                    .to_owned())
            }),
            Chart::new("bar")
                .heading("Orders")
                .filters([("week", "Last week"), ("month", "Last month")])
                .filter("week")
                .data(|context: Context| async move {
                    Ok(json!({"datasets": [{"label": context.chart_filter(), "data": [1]}]}))
                }),
            Stat::new("South only", 1)
                .key("south")
                .visible(|context: Context| async move {
                    let filters = context.page_filters().await?;
                    Ok(filters.get("region").and_then(|region| region.as_str()) == Some("south"))
                }),
        ))
}
