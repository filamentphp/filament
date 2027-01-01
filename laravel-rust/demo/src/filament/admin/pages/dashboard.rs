use std::collections::HashMap;

use filament::expression::{state, when};
use filament::forms::{DatePicker, Form, Select};
use filament::schemas::{Breakpoint, Chart, Section, Stat, Text};
use filament::tables::FiltersLayout;
use filament::{Color, Context, FontWeight, Heroicon, Page, TextSize};
use laravel::db::{Builder, col};
use laravel::model::Model;
use laravel::time::civil::Date;
use laravel::time::{ToSpan, today};
use serde_json::{Value, json};

use crate::models::{Project, Task};

pub fn page() -> Page {
    Page::new("dashboard")
        .title("Dashboard")
        .filters_form((
            DatePicker::new("startDate").label("From"),
            DatePicker::new("endDate").label("Until"),
        ))
        .filters_layout(FiltersLayout::Modal)
        .content((
            Section::new("Welcome")
                .description("Your workspace, built with Laravel Rust.")
                .schema([Text::new(
                    "Choose a page from the navigation to get started.",
                )]),
            Section::new("Workspace activity")
                .description("Stats and charts follow the page filters.")
                .contained(false)
                .columns([(Breakpoint::Md, 2)])
                .schema([
                    Stat::new("Projects", |context: Context| async move {
                        created_within_filters::<Project>(&context).await?.count().await
                    })
                    .icon(Heroicon::OutlinedFolder)
                    .numeric(),
                    Stat::new("Tasks", |context: Context| async move {
                        created_within_filters::<Task>(&context).await?.count().await
                    })
                    .numeric()
                    .suffix(" total")
                    .color(Color::Success),
                ]),
            Chart::new("bar")
                .heading("New tasks")
                .description("Tasks created each month")
                .filters([("6", "Last 6 months"), ("12", "Last 12 months")])
                .filter("6")
                .data(|context: Context| async move {
                    let count: i32 = context
                        .chart_filter()
                        .and_then(|filter| filter.parse().ok())
                        .unwrap_or(6);
                    let first = today().first_of_month();
                    let months = (0..count)
                        .rev()
                        .map(|ago| first.checked_sub(ago.months()))
                        .collect::<Result<Vec<Date>, _>>()?;
                    let mut totals = HashMap::new();
                    for task in created_within_filters::<Task>(&context)
                        .await?
                        .filter(col("created_at").date().ge(months[0]))
                        .get()
                        .await?
                    {
                        *totals
                            .entry(task.created_at.strftime("%Y-%m").to_string())
                            .or_insert(0) += 1;
                    }
                    let labels: Vec<String> = months
                        .iter()
                        .map(|date| date.strftime("%b %Y").to_string())
                        .collect();
                    let data: Vec<i32> = months
                        .iter()
                        .map(|date| {
                            let month = date.strftime("%Y-%m").to_string();
                            totals.get(&month).copied().unwrap_or(0)
                        })
                        .collect();

                    Ok(json!({
                        "labels": labels,
                        "datasets": [{ "label": "Tasks", "data": data }],
                    }))
                }),
            Section::new("Publication status")
                .description("Text styling follows form values without a server request.")
                .schema([Form::new("publication")
                    .fill_using(|context| async move {
                        let publication = context
                            .request()
                            .session()?
                            .get::<Value>("dashboard-publication");
                        Ok(publication.unwrap_or_else(|| json!({})))
                    })
                    .submit_using(|context, data: Value| async move {
                        context
                            .request()
                            .session()?
                            .put("dashboard-publication", data);
                        Ok(())
                    })
                    .schema((
                        Select::new("status")
                            .options([
                                ("draft", "Draft"),
                                ("published", "Published"),
                                ("hidden", "Hidden"),
                            ])
                            .default("draft"),
                        Text::new(when(
                            state("status").is("published"),
                            "Ready for readers",
                            "Not published yet",
                        ))
                        .color(when(
                            state("status").is("published"),
                            Color::Success,
                            Color::Warning,
                        ))
                        .size(when(
                            state("status").is("published"),
                            TextSize::Large,
                            TextSize::Small,
                        ))
                        .weight(when(
                            state("status").is("published"),
                            FontWeight::SemiBold,
                            FontWeight::Normal,
                        ))
                        .badge(state("status").is("published"))
                        .hidden(state("status").is("hidden")),
                    ))]),
            Section::new("Text presentation")
                .description("Semantic colors work for ordinary text and passive badges.")
                .schema([
                    Text::new("Neutral").badge(true),
                    Text::new("Primary").color(Color::Primary).badge(true),
                    Text::new("Published").color(Color::Success).badge(true),
                    Text::new("Information").color(Color::Info).badge(true),
                    Text::new("Needs review").color(Color::Warning).badge(true),
                    Text::new("Changes required")
                        .color(Color::Danger)
                        .badge(true),
                    Text::new("Extra small").size(TextSize::ExtraSmall),
                    Text::new("Small (default)").size(TextSize::Small),
                    Text::new("Medium")
                        .size(TextSize::Medium)
                        .weight(FontWeight::Medium),
                    Text::new("Large")
                        .size(TextSize::Large)
                        .weight(FontWeight::SemiBold),
                    Text::new("Extra large")
                        .size(TextSize::ExtraLarge)
                        .weight(FontWeight::Bold),
                    Text::new(
                        "Awaiting editorial approval before this article is published to all readers.",
                    )
                    .color(Color::Warning)
                    .badge(true),
                ]),
    ))
}

async fn created_within_filters<M: Model>(context: &Context) -> laravel::Result<Builder<M>> {
    let filters = context.page_filters().await?;
    let mut query = context.new_query::<M>()?;
    if let Some(date) = filters.get("startDate").and_then(Value::as_str) {
        query = query.filter(col("created_at").date().ge(date.parse::<Date>()?));
    }
    if let Some(date) = filters.get("endDate").and_then(Value::as_str) {
        query = query.filter(col("created_at").date().le(date.parse::<Date>()?));
    }
    Ok(query)
}
