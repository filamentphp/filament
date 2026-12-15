use filament::expression::{state, when};
use filament::forms::{Form, Select};
use filament::schemas::{Component, Section, Text};
use filament::{Color, FontWeight, Page, TextSize};
use serde_json::{Value, json};

pub fn page() -> Page {
    Page::new("dashboard").title("Dashboard").content([
        Component::from(
            Section::new("Welcome")
                .description("Your workspace, built with Laravel Rust.")
                .schema([Text::new(
                    "Choose a page from the navigation to get started.",
                )]),
        ),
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
                .schema([
                    Component::from(
                        Select::new("status")
                            .options([
                                ("draft", "Draft"),
                                ("published", "Published"),
                                ("hidden", "Hidden"),
                            ])
                            .default("draft"),
                    ),
                    Text::new("")
                        .content(when(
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
                        .hidden(state("status").is("hidden"))
                        .into(),
                ])])
            .into(),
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
            ])
            .into(),
    ])
}
