use std::sync::Arc;

use filament::expression::{state, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{Entry, RepeatableEntry, TextEntry};
use filament::schemas::{Breakpoint, Component, CustomComponent, Section, TableColumn, Text};
use filament::{Alignment, Context, Page, Schema};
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
