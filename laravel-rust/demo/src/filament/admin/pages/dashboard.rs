use filament::expression::{state, when};
use filament::forms::{Form, Select};
use filament::schemas::{Breakpoint, Section, Stat, Text};
use filament::{Color, Context, FontWeight, Heroicon, IconPosition, Page, TextSize};
use serde_json::{Value, json};

use crate::models::{Project, Task};

pub fn page() -> Page {
    Page::new("dashboard").title("Dashboard").content([
        Section::new("Welcome")
            .description("Your workspace, built with Laravel Rust.")
            .schema([Text::new(
                "Choose a page from the navigation to get started.",
            )]),
        Section::new("This month")
            .description("Stats load their values on each request.")
            .contained(false)
            .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 4)])
            .schema([
                Stat::new("Projects", |context: Context| async move {
                    Ok(context.new_query::<Project>()?.count().await?)
                })
                .icon(Heroicon::OutlinedFolder)
                .numeric(),
                Stat::new("Tasks", |context: Context| async move {
                    Ok(context.new_query::<Task>()?.count().await?)
                })
                .numeric()
                .suffix(" total")
                .chart([4, 6, 5, 9, 8, 12])
                .color(Color::Success),
                Stat::new("Refunds", 0)
                    .money("usd")
                    .description("3% fewer than last month")
                    .description_icon(Heroicon::ArrowTrendingDown)
                    .description_icon_position(IconPosition::Before)
                    .chart([9, 7, 8, 4, 3, 2])
                    .color(Color::Success),
                Stat::new("Satisfaction", ()).suffix("%"),
            ]),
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
    ])
}
