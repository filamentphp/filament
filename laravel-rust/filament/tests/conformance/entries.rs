use std::collections::BTreeMap;
use std::sync::Arc;

use filament::expression::{state, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{
    ColorEntry, Entry, IconEntry, ImageEntry, KeyValueEntry, RepeatableEntry, TextEntry,
};
use filament::schemas::{Breakpoint, Component, CustomComponent, Section, TableColumn};
use filament::support::state::LazyLoadedStateGroup;
use filament::{
    Alignment, Color, Context, FontFamily, FontWeight, Heroicon, HtmlString, IconPosition,
    IconSize, Page, Schema, TextSize,
};
use jiff::Timestamp;
use laravel::str::Str;
use serde_json::{Value, json};

use super::tables::{OrderAttribute, ShippingStatus};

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
            TextEntry::new("authors")
                .state(json!(["Ada", "Grace"]))
                .bulleted(state("city").is("York"))
                .limit_list(1)
                .expandable_limited_list(true)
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
        .below_label("Primary contact");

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

#[expect(
    clippy::too_many_lines,
    reason = "the entries follow the shared text fixture in order"
)]
pub(super) fn text() -> Page {
    let schema = Schema::new(vec![
        TextEntry::new("published_at").key("date").date(),
        TextEntry::new("published_at")
            .key("dateTime")
            .date_time()
            .date_time_format("%Y-%m-%d %H:%M")
            .timezone("America/New_York"),
        TextEntry::new("total")
            .numeric()
            .numeric_decimal_places(2)
            .color(Color::Success)
            .url("/totals"),
        TextEntry::new("total")
            .key("separators")
            .numeric()
            .numeric_decimal_places(2)
            .numeric_decimal_separator(",")
            .numeric_thousands_separator("."),
        TextEntry::new("price").money("eur").money_divide_by(100),
        TextEntry::new("bio")
            .limit(10)
            .prefix("By ")
            .suffix("!"),
        TextEntry::new("bio")
            .key("words")
            .words(3)
            .words_end(" (more)"),
        TextEntry::new("status")
            .format_state_using(|_, state: Value| async move {
                Ok(state.as_str().unwrap_or_default().upper_first())
            })
            .copyable(true)
            .copyable_state(|context: Context| async move {
                Ok(format!("#{}", context.entry_state().as_str().unwrap_or_default()))
            }),
        TextEntry::new("tags")
            .separator(",")
            .badge(true)
            .color(|context: Context| async move {
                Ok(if context.entry_state() == "red" {
                    Color::Danger
                } else {
                    Color::Gray
                })
            }),
        TextEntry::new("authors")
            .list_with_line_breaks(true)
            .limit_list(2)
            .url(|context: Context| async move {
                let author = context.entry_state().as_str().unwrap_or_default();
                Ok(format!("/authors/{}", author.to_lowercase()))
            }),
        TextEntry::new("authors")
            .key("expandable")
            .bulleted(true)
            .limit_list(3)
            .expandable_limited_list(true),
        TextEntry::new("authors").key("inline"),
        TextEntry::new("notes").markdown(true),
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
            .copy_message("Done"),
        TextEntry::new("none")
            .state(json!([]))
            .placeholder("None"),
        TextEntry::new("orders_count").counts("orders"),
        TextEntry::new("subtotal").sum("orders", "total").money("USD"),
        TextEntry::new("average").avg("orders", "total"),
        TextEntry::new("lowest").min("orders", "total"),
        TextEntry::new("highest").max("orders", "total"),
        TextEntry::new("returns_count").counts("returns").default(42),
        TextEntry::new("refunds").sum("returns", "total").placeholder("None"),
        TextEntry::new("invoices_count").counts("invoices").placeholder("Not loaded"),
        TextEntry::new("status")
            .key("rich")
            .limit(1)
            .copyable(true)
            .format_state_using(|_, state| async move {
                let status = state
                    .as_str()
                    .unwrap_or_default()
                    .replace('&', "&amp;")
                    .replace('<', "&lt;")
                    .replace('>', "&gt;");
                Ok(HtmlString::new(format!("<strong>{status}</strong>")))
            }),
        TextEntry::new("published_at")
            .key("zoned")
            .timezone("America/New_York")
            .time()
            .time_format("%H:%M")
            .date_time_tooltip()
            .date_time_tooltip_format("%Y-%m-%d %H:%M"),
    ])
    .subject(json!({
        "published_at": "2026-03-04 05:06:07", "price": 123_456, "total": 1234.5, "status": "draft",
        "bio": "The quick brown fox jumps over the lazy dog", "tags": "red,green", "notes": "**Bold**",
        "authors": ["Ada", "Grace", "Hedy", "Joan"],
        "orders": [{"total": 0}, {"total": -2}, {"total": "12.50"}, {"total": null}],
        "returns": []
    }));

    Page::new("text-entries").content(schema)
}

pub(super) fn dates() -> Page {
    let at = || TextEntry::new("at").timezone("America/New_York");
    let schema = Schema::new([
        at().key("date")
            .date()
            .date_time_tooltip()
            .date_time_tooltip_format("%B %Y %H:%M"),
        at().key("time")
            .time()
            .date_tooltip()
            .date_tooltip_format("%A %-d %B %Y"),
        at().key("combined")
            .date_time()
            .date_time_format("%-d %B %Y %H:%M")
            .time_tooltip()
            .time_tooltip_format("%H:%M"),
        TextEntry::new("earlier")
            .state(|_| async { Ok(json!(Timestamp::now().as_second() - 49 * 3600)) })
            .since()
            .since_tooltip(),
    ])
    .subject(json!({ "at": "2026-03-01T01:30:45Z" }));

    Page::new("date-entries").content(schema)
}

pub(super) fn icon() -> Page {
    let tracked = state("tracking").is_filled();
    let preview = Schema::new((
        TextInput::new("tracking"),
        IconEntry::new("tracking")
            .true_icon(when(tracked.clone(), Heroicon::Truck, Heroicon::Clock))
            .without_false_icon()
            .true_color(Color::Info)
            .false_color(Color::Warning)
            .boolean(tracked.clone())
            .size(when(
                tracked.clone(),
                IconSize::ExtraSmall,
                IconSize::TwoExtraLarge,
            )),
        IconEntry::new("checks")
            .state(when(tracked, "sent", ""))
            .default(json!([true, null, false]))
            .true_icon(Heroicon::CheckBadge)
            .true_color(Color::Info)
            .without_false_icon()
            .wrap(false)
            .list_with_line_breaks(true),
    ))
    .from_state(true);

    let schema = Schema::new((
        IconEntry::new("approved").boolean(true).default(true),
        IconEntry::new("archived")
            .boolean(|_| async { panic!("empty boolean") })
            .placeholder("Unknown")
            .empty_tooltip("Not checked")
            .url("/check")
            .icon(|_| async { panic!("empty icon") })
            .color(|_| async { panic!("empty color") })
            .size(|_| async { panic!("empty size") })
            .tooltip(|_| async { panic!("empty tooltip") }),
        IconEntry::new("published")
            .state(json!([null, " "]))
            .default(false)
            .false_icon(Heroicon::Clock)
            .false_color(Color::Warning),
        IconEntry::from_attribute(OrderAttribute::Status)
            .state(json!(ShippingStatus::Shipped))
            .size(IconSize::ExtraLarge),
        IconEntry::new("stages")
            .state(json!(["sent", "pending"]))
            .icon(|context: Context| async move {
                Ok(if context.entry_state() == "sent" {
                    Heroicon::Truck.into()
                } else {
                    Heroicon::Clock.into()
                })
            })
            .color(|context: Context| async move {
                Ok(if context.entry_state() == "sent" {
                    Color::Success
                } else {
                    Color::Warning
                })
            })
            .size(|context: Context| async move {
                Ok(if context.entry_state() == "sent" {
                    IconSize::Large
                } else {
                    IconSize::Small
                })
            })
            .tooltip(|context: Context| async move {
                Ok(context.entry_state().as_str().expect("stage").upper_first())
            })
            .url(|context: Context| async move {
                let stage = context.entry_state().as_str().expect("stage");
                Ok(format!("/orders/{stage}"))
            }),
        Form::new("preview").schema(preview),
    ))
    .subject(json!({"approved": false}));

    Page::new("icon-entries").content(schema)
}

pub(super) fn color() -> Page {
    let copy_color = |context: Context| async move {
        let color = context.entry_state().as_str().expect("color");
        Ok(format!("Color: {color}"))
    };
    let preview = Schema::new((
        TextInput::new("accent"),
        ColorEntry::new("accent")
            .default("rgb(4, 5, 6)")
            .copyable(state("accent").is_filled())
            .copyable_state(|_| async { panic!("removed copy state") })
            .without_copyable_state(),
        ColorEntry::new("accent")
            .default("#abc")
            .copyable(true)
            .copyable_state(copy_color),
        ColorEntry::new("accent")
            .placeholder("Not set")
            .copyable(true)
            .copyable_state(copy_color),
        ColorEntry::new("accent")
            .default("#123")
            .tooltip(copy_color),
        ColorEntry::new("accent")
            .default("#456")
            .copyable(|context: Context| async move { Ok(context.entry_state() == "#456") }),
    ))
    .from_state(true);

    let schema = Schema::new((
        ColorEntry::new("brand_color")
            .copyable(true)
            .copy_message(" "),
        ColorEntry::new("background")
            .placeholder("Not set")
            .empty_tooltip("No theme")
            .tooltip(|_| async { panic!("empty tooltip") })
            .copyable(|_| async { panic!("empty copyable") }),
        ColorEntry::new("overlay")
            .state(json!([]))
            .separator(",")
            .default("rgba(10, 20, 30, 0.5)")
            .align_end(),
        ColorEntry::new("gaps")
            .state(json!([null, " "]))
            .copyable(true)
            .copyable_state(copy_color),
        ColorEntry::new("palette")
            .state("#fff||hsl(210 50% 40%)")
            .separator("|")
            .wrap(false)
            .url("/theme")
            .tooltip(|context: Context| async move {
                Ok(match context.entry_state().as_str() {
                    Some("#fff") => "Light",
                    Some("") => "Unset",
                    _ => "Dark",
                }
                .to_owned())
            })
            .copyable(
                |context: Context| async move { Ok(context.entry_state() == "hsl(210 50% 40%)") },
            )
            .copyable_state(copy_color)
            .copy_message("Accent copied"),
        Form::new("preview").schema(preview),
    ))
    .subject(json!({"brand_color": "#123abc"}));

    Page::new("color-entries").content(schema)
}

pub(super) fn image() -> Page {
    let team = ["ada", "ben", "cy", "di"].map(|name| format!("https://example.com/{name}.jpg"));
    let person = |context: &Context| {
        let path = context.entry_state().as_str().expect("image");
        let name = path.rsplit('/').next().expect("name");
        name.strip_suffix(".jpg").unwrap_or(name).to_owned()
    };
    let schema = Schema::new((
        ImageEntry::new("photo")
            .alt("Our office")
            .image_height(64)
            .square(true)
            .tooltip("London")
            .url("/offices/london")
            .open_url_in_new_tab(true),
        ImageEntry::new("team")
            .circular(true)
            .stacked(true)
            .limit(2)
            .limited_remaining_text(true)
            .limited_remaining_text_tooltip(|context: Context| async move {
                let count = context.entry_state().as_array().map_or(0, Vec::len);
                Ok(format!("{count} people"))
            })
            .alt(move |context: Context| async move { Ok(person(&context)) })
            .extra_img_attributes([("loading", "lazy")])
            .merge_extra_img_attributes(move |context: Context| async move {
                Ok(BTreeMap::from([(
                    "data-person".to_owned(),
                    Value::String(person(&context)),
                )]))
            })
            .default_image_url(|_| async { panic!("unexpected default image callback") }),
        ImageEntry::new("logo")
            .default_image_url("/images/default-logo.svg")
            .alt("Default logo")
            .image_width("6rem"),
        ImageEntry::new("banner")
            .placeholder("No banner")
            .empty_tooltip("Upload a banner")
            .url("/banners")
            .wrap(false),
    ))
    .subject(json!({"photo": "https://example.com/office.jpg", "team": team, "logo": null}));

    Page::new("image-entries").content(schema)
}

pub(super) fn key_value() -> Page {
    let schema = Schema::new(vec![
        KeyValueEntry::new("meta"),
        KeyValueEntry::new("settings")
            .key_label("Property")
            .value_label(|context: Context| async move {
                let count = context.entry_state().as_array().map_or(0, Vec::len);
                Ok(format!("{count} settings"))
            })
            .inline_label(true)
            .url("/settings")
            .tooltip("All settings"),
        KeyValueEntry::new("missing")
            .default(json!({ "fallback": "yes" })),
        KeyValueEntry::new("empty")
            .placeholder("Nothing")
            .empty_tooltip("None yet"),
        KeyValueEntry::new("meta")
            .key("override")
            .state(|_| async { Ok(json!({ "a": "A", "b": "B" })) })
            .align_end(),
    ])
    .subject(json!({
        "meta": { "1": "one", "archived": false, "nested": { "mode": "dark/light", "sizes": [1.0, 2.5] }, "notes": null, "zero": 0 },
        "settings": [{ "key": "2", "value": "two" }, { "key": 1, "value": "one" }],
        "empty": {}
    }));

    Page::new("key-value-entries").content(schema)
}

pub(super) fn lazy() -> Page {
    let metrics = LazyLoadedStateGroup::new("metrics").state(
        |_: Context, _: BTreeMap<String, Context>| async {
            Ok(json!({ "rank": null, "flag": false, "score": 0 }))
        },
    );

    Page::new("lazy-entries")
        .register_navigation(false)
        .content((
            TextEntry::new("health")
                .lazy_loaded_state_group(metrics.clone())
                .lazy_loaded_state_key("score")
                .badge(true),
            TextEntry::new("flag").lazy_loaded_state_group(metrics.clone()),
            TextEntry::new("rank")
                .lazy_loaded_state_group(metrics)
                .placeholder("Unranked"),
            TextEntry::new("summary")
                .state("Ready")
                .lazy_loaded_state(true)
                .lazy_loaded_state(false),
            Form::new("editor").schema((
                TextInput::new("period").default("month"),
                TextEntry::new("report")
                    .state(|context: Context| async move {
                        Ok(json!(context.get_string("period").unwrap_or_default()))
                    })
                    .lazy_loaded_state(|context: Context| async move {
                        Ok(context.get_string("period").as_deref() != Some("none"))
                    }),
            )),
        ))
}

pub(super) fn repeatable() -> Page {
    let teams = RepeatableEntry::new("account.teams")
        .grid(2)
        .columns(2)
        .above_label("Our teams")
        .schema((
            TextEntry::new("name"),
            RepeatableEntry::new("members")
                .contained(false)
                .placeholder("Nobody")
                .schema([TextEntry::new("name")]),
        ));
    let form = Form::new("edit")
        .fill_using(|_| async { Ok(json!({"teams": [{"name": "Marketing"}]})) })
        .schema(
            Schema::new((
                Repeater::new("teams")
                    .default_items(0)
                    .label(when(state("teams").is_filled(), "Teams", "Groups"))
                    .partially_render_after_state_updated(true)
                    .table([TableColumn::new("Team").mark_as_required(true)])
                    .schema([TextInput::new("name").required(true)]),
                RepeatableEntry::new("teams")
                    .table([TableColumn::new("Team")])
                    .placeholder("Empty")
                    .schema([TextEntry::new("name")]),
            ))
            .from_state(true),
        );

    let conditional = Form::new("conditional").schema(
        Schema::new((
            Repeater::new("teams")
                .default_items(0)
                .schema([TextInput::new("name")]),
            Section::new("Directory").schema(|context: Context| async move {
                if context
                    .get("teams")
                    .as_object()
                    .is_some_and(|items| !items.is_empty())
                {
                    Ok(Schema::new([
                        RepeatableEntry::new("teams").schema([TextEntry::new("name")])
                    ]))
                } else {
                    Ok(Schema::new(["Empty"]))
                }
            }),
        ))
        .from_state(true),
    );

    let mixed = Form::new("mixed").schema((
        TextInput::new("owner")
            .disabled(true)
            .label(|_: Context| async { Ok("Owner".to_owned()) }),
        Repeater::new("contacts")
            .default_items(0)
            .schema([TextInput::new("name").default("New")]),
        Repeater::new("codes").default_items(0).schema([
            TextInput::new("code").default(|_: Context| async { Ok("Generated".to_owned()) })
        ]),
        Repeater::new("records")
            .default_items(0)
            .record_identity(true),
        Repeater::new("approvals")
            .default_items(0)
            .deletable(|_: Context| async { Ok(true) }),
        Repeater::new("steps")
            .default_items(0)
            .reorderable(|_: Context| async { Ok(true) }),
    ));

    let pinned = Form::new("pinned")
        .fill_using(|_| async { Ok(json!({"contacts": [{"name": "Ada"}]})) })
        .schema(
            Schema::new((
                Repeater::new("contacts")
                    .default_items(0)
                    .schema([TextInput::new("name")]),
                Repeater::new("teams")
                    .default_items(0)
                    .schema([TextInput::new("title")]),
                RepeatableEntry::new("teams").schema([TextEntry::new("/contacts.0.name")]),
            ))
            .from_state(true),
        );

    Page::new("repeatable-entries").content(
        Schema::new((teams, form, conditional, mixed, pinned)).subject(json!({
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
    let contacts = Schema::new((
        TextEntry::new("name").column_span_full(),
        TextEntry::new("region")
            .default("Local")
            .tooltip(|context: Context| async move {
                let region = context.entry_state().as_str().expect("region");
                Ok(format!("Region: {region}"))
            }),
        TextEntry::new("name").state("Override").inline_label(false),
        TextEntry::new("name").state("   ").placeholder("Unknown"),
        Entry::custom(
            "rating",
            CustomComponent::new("score", json!({"maximum": 5})),
        )
        .state(4),
        TextEntry::new("secret")
            .hidden(|_: Context| async { Ok(true) })
            .state(|_| async { Err(laravel::Error::msg("hidden state evaluated")) }),
    ))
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
