use std::sync::Arc;

use filament::expression::{state, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{Entry, RepeatableEntry, TextEntry};
use filament::schemas::{Breakpoint, Component, CustomComponent, Section, TableColumn, Text};
use filament::{
    Alignment, Color, Context, FontFamily, FontWeight, IconPosition, Page, Schema, TextSize,
};
use laravel::str::Str;
use serde_json::{Value, json};

pub(super) fn page() -> Page {
    let received = Arc::default();
    let form = super::recording_into(
        "edit",
        vec![
            TextInput::new("city").into(),
            TextEntry::new("summary")
                .state(|context: Context| async move {
                    let city = context.get_string("city").unwrap_or_default();
                    Ok(json!(format!("City: {city}")))
                })
                .label(when(state("city").is("York"), "Office", "Location"))
                .into(),
            preview().into(),
        ],
        Arc::clone(&received),
    )
    .fill_using(move |_| {
        let values = received.lock().expect("lock").clone();
        async move { Ok(values.unwrap_or_else(|| json!({ "city": "Bath" }))) }
    });

    let customer = TextEntry::new("customer.contacts.0.display_name")
        .key("customer")
        .default(|_| async { Err(laravel::Error::msg("unused default evaluated")) })
        .inline_label(true)
        .alignment(Alignment::End)
        .tooltip(|context: Context| async move {
            let name = context.entry_state().as_str().expect("customer");
            Ok(format!("Customer: {name}"))
        })
        .url("/customers/42")
        .open_url_in_new_tab(true)
        .slot("belowLabel", [Text::new("Primary contact")]);

    let schema = Schema::new([
        Component::from(customer),
        TextEntry::new("count")
            .state(0)
            .default(9)
            .placeholder("Unknown")
            .hidden_label(true)
            .into(),
        TextEntry::new("enabled").state(false).default(true).into(),
        TextEntry::new("plan")
            .state(Value::Null)
            .default("Standard")
            .tooltip(|context: Context| async move {
                let plan = context.entry_state().as_str().expect("plan");
                Ok(format!("Plan: {plan}"))
            })
            .into(),
        TextEntry::new("missing").placeholder("Not provided").into(),
        TextEntry::new("secret")
            .key("secret")
            .hidden(true)
            .state(|_| async { Err(laravel::Error::msg("hidden state evaluated")) })
            .slot("belowContent", |_| async {
                Err::<Vec<Component>, _>(laravel::Error::msg("hidden slot evaluated"))
            })
            .into(),
        Entry::custom(
            "rating",
            CustomComponent::new("score", json!({"maximum": 5})),
        )
        .state(4)
        .into(),
        TextEntry::new("boundary")
            .state(9_007_199_254_740_991_i64)
            .into(),
        TextEntry::new("identifier")
            .state(9_007_199_254_740_993_u64)
            .into(),
        TextEntry::new("negative")
            .default(-9_007_199_254_740_993_i64)
            .into(),
        form.into(),
        account().into(),
        TextEntry::new("name").into(),
        TextEntry::new("account.contacts.00.name").into(),
        TextEntry::new("missing")
            .state("")
            .default("  ")
            .placeholder("Unknown")
            .into(),
        TextEntry::new("code").state("0").default("other").into(),
        breakdown().into(),
    ])
    .subject(json!({
        "customer": {"contacts": [{"display_name": "Ada"}], "secret": "Private"},
        "plan": "Private",
        "account": {"contacts": [{"name": "Ada", "region": "  ", "secret": "Private"}]},
        "name": "Root",
        "secret": "Private"
    }));

    Page::new("entries").content(schema)
}

pub(super) fn text() -> Page {
    let schema = Schema::new([
        Component::from(
            TextEntry::new("published_at")
                .key("date")
                .date(),
        ),
        TextEntry::new("published_at")
            .key("dateTime")
            .date_time()
            .date_time_format("%Y-%m-%d %H:%M")
            .timezone("America/New_York")
            .into(),
        TextEntry::new("total")
            .numeric()
            .numeric_decimal_places(2)
            .color(Color::Success)
            .url("/totals")
            .into(),
        TextEntry::new("total")
            .key("separators")
            .numeric()
            .numeric_decimal_places(2)
            .numeric_decimal_separator(",")
            .numeric_thousands_separator(".")
            .into(),
        TextEntry::new("price").money("eur").money_divide_by(100).into(),
        TextEntry::new("bio")
            .limit(10)
            .prefix("By ")
            .suffix("!")
            .into(),
        TextEntry::new("bio")
            .key("words")
            .words(3)
            .words_end(" (more)")
            .into(),
        TextEntry::new("status")
            .format_state_using(|_, state: Value| async move {
                Ok(state.as_str().unwrap_or_default().upper_first())
            })
            .copyable(true)
            .copyable_state(|context: Context| async move {
                Ok(format!("#{}", context.entry_state().as_str().unwrap_or_default()))
            })
            .into(),
        TextEntry::new("tags")
            .separator(",")
            .badge(true)
            .color(|context: Context| async move {
                Ok(Some(if context.entry_state() == "red" {
                    Color::Danger
                } else {
                    Color::Gray
                }))
            })
            .into(),
        TextEntry::new("authors")
            .list_with_line_breaks(true)
            .limit_list(2)
            .url(|context: Context| async move {
                let author = context.entry_state().as_str().unwrap_or_default();
                Ok(format!("/authors/{}", author.to_lowercase()))
            })
            .into(),
        TextEntry::new("authors")
            .key("expandable")
            .bulleted(true)
            .limit_list(3)
            .expandable_limited_list(true)
            .into(),
        TextEntry::new("authors").key("inline").into(),
        TextEntry::new("notes").markdown(true).into(),
        TextEntry::new("status")
            .key("styled")
            .color(Color::Primary)
            .icon("heroicon-o-check")
            .icon_color(Color::Success)
            .icon_position(IconPosition::After)
            .size(TextSize::Large)
            .weight(FontWeight::Bold)
            .font_family(FontFamily::Mono)
            .line_clamp(2)
            .wrap(false)
            .copyable(true)
            .copy_message("Done")
            .copy_message_duration(500)
            .into(),
        TextEntry::new("none")
            .state(json!([]))
            .placeholder("None")
            .into(),
    ])
    .subject(json!({
        "published_at": "2026-03-04 05:06:07", "price": 123_456, "total": 1234.5, "status": "draft",
        "bio": "The quick brown fox jumps over the lazy dog", "tags": "red,green", "notes": "**Bold**",
        "authors": ["Ada", "Grace", "Hedy", "Joan"]
    }));

    Page::new("text-entries").content(schema)
}

pub(super) fn repeatable() -> Page {
    let teams = RepeatableEntry::new("account.teams")
        .grid(2)
        .columns(2)
        .schema([
            Component::from(TextEntry::new("name")),
            RepeatableEntry::new("members")
                .contained(false)
                .placeholder("Nobody")
                .schema([TextEntry::new("name")])
                .into(),
        ]);
    let form = Form::new("edit")
        .fill_using(|_| async { Ok(json!({"teams": [{"name": "Marketing"}]})) })
        .schema(
            Schema::new([
                Component::from(
                    Repeater::new("teams")
                        .label(when(state("teams").is_filled(), "Teams", "Groups"))
                        .partially_render_after_state_updated(true)
                        .table([TableColumn::new("Team").mark_as_required(true)])
                        .schema([TextInput::new("name").required(true)]),
                ),
                RepeatableEntry::new("teams")
                    .table([TableColumn::new("Team")])
                    .placeholder("Empty")
                    .schema([TextEntry::new("name")])
                    .into(),
            ])
            .from_state(true),
        );

    let conditional = Form::new("conditional").schema(
        Schema::new([
            Component::from(Repeater::new("teams").schema([TextInput::new("name")])),
            Section::new("Directory")
                .schema(|context: Context| async move {
                    if context
                        .get("teams")
                        .as_object()
                        .is_some_and(|items| !items.is_empty())
                    {
                        Ok(vec![
                            RepeatableEntry::new("teams")
                                .schema([TextEntry::new("name")])
                                .into(),
                        ])
                    } else {
                        Ok(vec![Text::new("Empty").into()])
                    }
                })
                .into(),
        ])
        .from_state(true),
    );

    let mixed = Form::new("mixed").schema([
        Component::from(
            TextInput::new("owner")
                .disabled(true)
                .label(|_: Context| async { Ok("Owner".to_owned()) }),
        ),
        Repeater::new("contacts")
            .schema([TextInput::new("name").default("New")])
            .into(),
        Repeater::new("codes")
            .schema([
                TextInput::new("code").default(|_: Context| async { Ok("Generated".to_owned()) })
            ])
            .into(),
        Repeater::new("records").record_identity(true).into(),
        Repeater::new("approvals")
            .deletable(|_: Context| async { Ok(true) })
            .into(),
        Repeater::new("steps")
            .reorderable(|_: Context| async { Ok(true) })
            .into(),
    ]);

    let pinned = Form::new("pinned")
        .fill_using(|_| async { Ok(json!({"contacts": [{"name": "Ada"}]})) })
        .schema(
            Schema::new([
                Component::from(Repeater::new("contacts").schema([TextInput::new("name")])),
                Repeater::new("teams")
                    .schema([TextInput::new("title")])
                    .into(),
                RepeatableEntry::new("teams")
                    .schema([TextEntry::new("/contacts.0.name")])
                    .into(),
            ])
            .from_state(true),
        );

    Page::new("repeatable-entries").content(
        Schema::new([Component::from(teams), form.into(), conditional.into(), mixed.into(), pinned.into()]).subject(json!({
            "account": {"teams": [
                {"name": "Design", "private": "secret", "members": [{"name": "Ada"}, {"name": "Grace"}]},
                {"name": "Sales", "members": []}
            ]}
        })),
    )
}

fn breakdown() -> Section {
    let total = TextEntry::new("total").tooltip(|context: Context| async move {
        let breakdown = context.subject::<Value>()?.expect("breakdown");
        let parent = context.parent_subject::<Value>()?.expect("parent");
        let name = parent["name"].as_str().expect("name");
        Ok(format!("{name}: {}", breakdown["total"]))
    });

    Section::new("Breakdown")
        .state_path("summary")
        .schema(Schema::new([total]).subject(json!({"total": 42})))
}

fn preview() -> Section {
    let entries = Schema::new([
        TextEntry::new("city"),
        TextEntry::new("city").default("Unknown"),
        TextEntry::new("city").state("Original"),
        TextEntry::new("summary").placeholder("Missing"),
        TextEntry::new("delivery")
            .state(when(state("city").is("York"), "Local", ""))
            .default(when(state("city").is("Bath"), "Courier", "Standard")),
    ])
    .from_state(true);

    Section::new("Preview").schema(entries)
}

fn account() -> Section {
    let contacts = Schema::new([
        Component::from(TextEntry::new("name").column_span_full()),
        TextEntry::new("region")
            .default("Local")
            .tooltip(|context: Context| async move {
                let region = context.entry_state().as_str().expect("region");
                Ok(format!("Region: {region}"))
            })
            .into(),
        TextEntry::new("name")
            .state("Override")
            .inline_label(false)
            .into(),
        TextEntry::new("name")
            .state("   ")
            .placeholder("Unknown")
            .into(),
        Entry::custom(
            "rating",
            CustomComponent::new("score", json!({"maximum": 5})),
        )
        .state(4)
        .into(),
        TextEntry::new("secret")
            .hidden(|_: Context| async { Ok(true) })
            .state(|_| async { Err(laravel::Error::msg("hidden state evaluated")) })
            .into(),
    ])
    .columns([(Breakpoint::Md, 2)])
    .dense(true);

    Section::new("Account")
        .key("account")
        .state_path("account")
        .schema(
            Schema::new([Section::new("Contacts")
                .state_path("contacts.0")
                .schema(contacts)])
            .inline_label(true),
        )
}
