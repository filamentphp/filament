//! Schema components: sections, text, and custom components.

use crate::common;

use std::borrow::Cow;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use filament::actions::{Action, ActionGroup};
use filament::expression::{case, state, switch, when};
use filament::forms::{Form, Repeater, Select, TextInput};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::props::{Prop, Props};
use filament::schemas::{
    Breakpoint, Callout as SchemaCallout, Center, Component, CustomComponent, DisplayItem,
    DisplayItems, EmptyState, Grid, GridSetting, Group, HeadingLevel, Section, Span, Text,
    UnorderedList,
};
use filament::{Context, Heroicon, HtmlString, IconSize, Page, Panel, Schema, Width};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::{Map, Value};

use crate::common::{METHODS, PAGE, Submission, Submitted};

fn app(schema: impl Into<Schema>) -> Application {
    common::app([Panel::new("admin").pages([Page::new("home").content(schema)])])
}

#[laravel::test]
async fn a_centered_schema_only_limits_its_width_when_configured() {
    let app = app([Form::new("project").schema((
        TextInput::new("layout").default("wide"),
        Center::new().schema(["Welcome"]),
        Center::new()
            .max_width(Width::Medium)
            .max_width(|context: Context| async move {
                Ok(if context.get("layout") == "wide" {
                    Width::Large
                } else {
                    Width::Small
                })
            }),
        Center::new().max_width(when(state("layout").is("wide"), Width::Large, Width::Small)),
        Center::new()
            .max_width(|_| async { Err(laravel::Error::msg("replaced width ran")) })
            .without_max_width(),
    ))]);

    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.1.props", json!({}))
        .equals("page.schema.0.schema.1.schema.0.props.content", "Welcome")
        .equals("page.schema.0.schema.2.props.maxWidth", "lg")
        .equals("page.schema.0.schema.3.props.maxWidth", "lg")
        .equals(
            "page.schema.0.schema.3.expressions.maxWidth",
            json!({ "if": [
                { "eq": [{ "state": "layout" }, { "value": "wide" }] },
                { "value": "lg" },
                { "value": "sm" },
            ] }),
        )
        .equals("page.schema.0.schema.4.props", json!({}));
}

#[laravel::test]
async fn a_section_and_text_render_with_their_props() {
    let app = app((
        Section::new("Welcome")
            .description("Start here.")
            .schema([Text::new("Hello")]),
        Section::new("Empty").description(""),
    ));

    app.get("/admin/home").await.assert_ok().assert_inertia().equals(
        "page.schema",
        json!([
            {
                "type": "section",
                "props": { "heading": "Welcome", "description": "Start here." },
                "schema": [{ "type": "text", "props": { "content": "Hello", "color": "gray", "size": null, "weight": null, "badge": false } }],
            },
            { "type": "section", "props": { "heading": "Empty", "description": null } },
        ]),
    );
}

#[laravel::test]
async fn a_section_infers_its_key_from_a_fixed_heading_only_when_it_needs_one() {
    let app = app((
        Section::new("Rate limiting").schema([Text::new("Plain").key("plain")]),
        Section::new("Billing")
            .after_header([Text::new("Summary").key("summary")])
            .schema([Text::new("Total").key("total")]),
        Section::new("Shipping").after_header([Text::new("Summary").key("summary")]),
        Section::new("Billing")
            .state_path("settings")
            .persist_collapsed(true),
        Section::new("Activity").lazy_loaded(true),
        Section::new("Activity")
            .state_path("recent")
            .schema(Schema::new(["Recent"]).lazy_loaded(true)),
        Section::new("Sales").poll(Duration::from_secs(10)),
        Section::new("Cart").key("cart").persist_collapsed(true),
        Section::new("Notes")
            .persist_collapsed(true)
            .persist_collapsed(false),
        Section::new("Callback")
            .heading(|_: Context| async { Ok("Callback".to_owned()) })
            .after_header(["Summary"]),
    ));

    app.get("/admin/home")
        .await
        .assert_ok()
        .assert_inertia()
        .missing("page.schema.0.key")
        .equals("page.schema.0.schema.0.key", "plain")
        .equals("page.schema.1.key", "billing::section")
        .equals("page.schema.1.schema.0.key", "billing::section.afterHeader")
        .equals(
            "page.schema.1.schema.0.schema.0.key",
            "billing::section.afterHeader.summary",
        )
        .equals("page.schema.1.schema.1.key", "billing::section.total")
        .equals(
            "page.schema.2.schema.0.schema.0.key",
            "shipping::section.afterHeader.summary",
        )
        .equals("page.schema.3.key", "billing::settings::section")
        .equals("page.schema.4.key", "activity::section")
        .equals("page.schema.5.key", "activity::recent::section")
        .equals("page.schema.6.key", "sales::section")
        .equals("page.schema.7.key", "cart")
        .missing("page.schema.8.key")
        .missing("page.schema.9.key")
        .equals("page.schema.9.schema.0.key", "afterHeader");
}

#[laravel::test]
async fn schemas_and_lists_keep_plain_text_html_and_components_in_order() {
    let items = || {
        (
            "<i>Plain</i>",
            "0".to_owned(),
            HtmlString::new("<strong>A &amp; B</strong>"),
            Text::new("Last").badge(true),
        )
    };
    let label = "Outside".to_owned();
    let response = app((
        &label,
        Section::new("Fixed").schema(items()),
        Section::new("Dynamic").schema(move |_| async move { Ok(items()) }),
        UnorderedList::new(items()),
        UnorderedList::new(move |_| async move { Ok(items()) }),
        UnorderedList::new([Cow::Borrowed("Borrowed")]),
    ))
    .get("/admin/home")
    .header("X-Inertia", "true")
    .await
    .assert_ok()
    .json();

    let schema = &response["props"]["page"]["schema"];
    assert_eq!(schema[0]["props"]["content"], "Outside");
    assert_eq!(schema[5]["schema"][0]["props"]["content"], "Borrowed");
    for index in 1..=4 {
        let children = &schema[index]["schema"];
        assert_eq!(children[0]["props"]["content"], "<i>Plain</i>");
        assert_eq!(children[1]["props"]["content"], "0");
        assert_eq!(
            children[2]["props"]["content"],
            json!({
                "html": "<strong>A &amp; B</strong>", "plain": "A & B"
            })
        );
        assert_eq!(children[3]["props"]["badge"], true);
    }
}

#[laravel::test]
async fn html_strings_serialize_the_original_markup_and_plain_text_in_custom_props() {
    let markup = concat!(
        "<h2>R&amp;D</h2><div>On<!-- note --><i>line</i></div>",
        "<template><div>ignored</div><template>nested</template></template>",
        "<script>let tag = '<template>';</script><style>b { color: red; }</style>",
        "<noscript>ignored</noscript><svg><title>ignored</title></svg><math><mi>x</mi></math>",
        "<table><tr><th>Due<td>&pound;10</table>Today<hr><ul><li>One<li>Two</ul>Done",
    );
    let plain = "R&D Online Due £10 Today One Two Done";
    let content = HtmlString::new(markup);
    assert_eq!(content.as_str(), markup);
    assert_eq!(content.plain(), plain);

    app([CustomComponent::new("summary", json!({ "title": content }))])
        .get("/admin/home")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.title",
            json!({ "html": markup, "plain": plain }),
        );
}

#[laravel::test]
async fn text_accepts_contextual_html_and_clears_it_with_an_empty_string() {
    let summary = Text::new(|context: Context| async move {
        let count = context.get("count").as_u64().unwrap_or_default();
        Ok(HtmlString::new(format!("<b>{count}</b> items")))
    });
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "count": 2 })) })
            .schema((
                TextInput::new("count").numeric(),
                summary.clone(),
                summary.content(""),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.1.props.content",
            json!({ "html": "<b>2</b> items", "plain": "2 items" }),
        )
        .equals("page.schema.0.schema.2.props.content", json!(""));
}

#[laravel::test]
async fn a_section_rejects_icon_sizes_its_icon_cannot_draw() {
    let section = |size: Prop<IconSize>| -> Vec<Component> {
        vec![
            Section::new("Billing")
                .icon(Heroicon::CreditCard)
                .icon_size(size)
                .into(),
        ]
    };

    for size in [
        Prop::from(IconSize::ExtraLarge),
        // The browser could reach the unsupported size, though the server's state doesn't.
        when(
            state("plan").is("pro"),
            IconSize::TwoExtraLarge,
            IconSize::Large,
        )
        .into(),
        Prop::from(|_: Context| async { Ok(IconSize::ExtraSmall) }),
    ] {
        app(section(size))
            .get("/admin/home")
            .await
            .assert_server_error();
    }

    app(section(
        when(state("plan").is("pro"), IconSize::Small, IconSize::Large).into(),
    ))
    .get("/admin/home")
    .await
    .assert_ok()
    .assert_inertia()
    .equals("page.schema.0.props.iconSize", "lg");
}

#[laravel::test]
async fn a_forms_own_condition_reads_a_repeater_as_its_item_keys() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "members": { "k1": {} } })) })
            .submit_action_label(when(state("members").is_in(["k1"]), "Save k1", "Save"))
            .schema([Repeater::new("members")]),
    );

    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.submitActionLabel", json!("Save k1"));
}

#[laravel::test]
async fn dynamic_slots_do_not_repeat_ancestor_visibility_callbacks_per_item() {
    let mut counts = Vec::new();
    for count in [1, 100] {
        let calls = Arc::new(AtomicUsize::new(0));
        let checking = Arc::clone(&calls);
        let rows: Map<String, Value> = (0..count)
            .map(|index| (format!("r{index}"), json!({"label": "Row"})))
            .collect();
        let app = common::form_app(
            Form::new("settings")
                .fill_using(move |_| {
                    let rows = rows.clone();
                    async move { Ok(json!({"rows": rows})) }
                })
                .schema([Section::new("Outer")
                    .hidden(move |_: Context| {
                        checking.fetch_add(1, Ordering::SeqCst);
                        async { Ok(false) }
                    })
                    .schema([Repeater::new("rows").schema([Section::new("Row")
                        .after_header(|_| async { Ok(vec![Component::from(Text::new("Summary"))]) })
                        .schema([TextInput::new("label")])])])]),
        );
        app.get(PAGE).await.assert_ok();
        counts.push(calls.load(Ordering::SeqCst));
    }
    assert_eq!(
        counts[1], counts[0],
        "visibility calls must not grow with item count"
    );
}

#[laravel::test]
async fn layout_and_button_labels_can_come_from_callbacks() {
    let plan = |context: Context| context.get_string("plan").unwrap_or_default();
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "plan": "pro", "members": [{}] })) })
            .submit_action_label(move |context: Context| async move {
                Ok(format!("Save {}", plan(context)))
            })
            .schema((
                TextInput::new("plan").live(true),
                Section::new("Plan")
                    .heading(move |context: Context| async move {
                        Ok(format!("The {} plan", plan(context)))
                    })
                    .description(|_| async { Ok(String::new()) })
                    .schema([Text::new(move |context: Context| async move {
                        Ok(format!("You're on {}.", plan(context)))
                    })]),
                Repeater::new("members").add_action_label(|context: Context| async move {
                    let count = context.get("members").as_object().map_or(0, Map::len);
                    Ok(format!("Add member {}", count + 1))
                }),
                // Empty text leaves the label it has by default.
                Repeater::new("guests").add_action_label(""),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.submitActionLabel", json!("Save pro"))
        .equals(
            "page.schema.0.schema.1.props",
            json!({ "heading": "The pro plan", "description": null }),
        )
        .equals(
            "page.schema.0.schema.1.schema.0.props.content",
            json!("You're on pro."),
        )
        .equals(
            "page.schema.0.schema.2.props.addActionLabel",
            json!("Add member 2"),
        )
        .equals(
            "page.schema.0.schema.3.props.addActionLabel",
            json!("Add to guests"),
        );

    let response = app
        .post(METHODS)
        .json(common::update(
            "plan",
            &json!({ "plan": "team", "members": ["0"] }),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["schema"][1]["props"]["heading"],
        json!("The team plan")
    );
    assert_eq!(
        response["schema"][1]["schema"][0]["props"]["content"],
        json!("You're on team.")
    );
}

#[laravel::test]
async fn a_custom_component_renders_its_props_and_children() {
    let app = app(vec![
        CustomComponent::new("card", json!({ "tone": "info" })).schema([Text::new("Inside")]),
    ]);

    app.get("/admin/home").await.assert_inertia().equals(
        "page.schema.0",
        json!({
            "type": "card",
            "props": { "tone": "info" },
            "schema": [{ "type": "text", "props": { "content": "Inside", "color": "gray", "size": null, "weight": null, "badge": false } }],
        }),
    );
}

#[laravel::test]
async fn custom_components_keep_their_own_disabled_props_and_expressions() {
    let app = common::form_app(Form::new("settings").schema((
        TextInput::new("title"),
        Section::new("Details").disabled(true).schema([
            CustomComponent::new("card", json!({"disabled": "custom"})),
            CustomComponent::new("preview", |context: Context| async move {
                let disabled: Prop<bool> = state("title").is("locked").into();
                Props::new().prop("disabled", &disabled, &context).await
            }),
        ]),
    )));

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.1.schema.0.props.disabled",
            json!("custom"),
        )
        .equals(
            "page.schema.0.schema.1.schema.1.props.disabled",
            json!(false),
        )
        .equals(
            "page.schema.0.schema.1.schema.1.expressions.disabled",
            json!({"eq": [{"state": "title"}, {"value": "locked"}]}),
        );
}

#[laravel::test]
async fn a_custom_component_renders_its_props_for_each_request_and_form() {
    let greeting = || -> Component {
        CustomComponent::new("greeting", |context: Context| async move {
            Ok(json!({ "path": context.request().path(), "name": context.state().get("name") }))
        })
        .into()
    };
    let app = app((
        greeting(),
        Form::new("profile")
            .fill_using(|_| async { Ok(json!({ "name": "Ada" })) })
            .schema((TextInput::new("name"), greeting())),
    ));

    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0",
            json!({ "type": "greeting", "props": { "path": "/admin/home", "name": null } }),
        )
        .equals(
            "page.schema.1.schema.1.props",
            json!({ "path": "/admin/home", "name": "Ada" }),
        );
}

#[laravel::test]
async fn custom_display_items_scope_children_without_exposing_keys_or_subjects() {
    let items = DisplayItems::new(
        "contact-card",
        [
            DisplayItem::new("private.a", json!({"name":"Ada", "notes":"private"})),
            DisplayItem::new("private/b", json!({"name":"Bea"})),
        ],
    );
    let directory = CustomComponent::new("directory", json!({"title":"Contacts"}))
        .key("people")
        .display_items(items)
        .schema(|context: Context| async move {
            let index = context.item_index().expect("item index");
            assert_eq!(context.item_key(), Some(["private.a", "private/b"][index]));
            Ok(Schema::new([TextEntry::new("name").key("name")]))
        });
    let response = app(vec![directory])
        .get("/admin/home")
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let directory = &response["props"]["page"]["schema"][0];
    assert_eq!(directory["props"], json!({"title":"Contacts"}));
    let items = &directory["schema"];
    assert_ne!(items[0]["key"], items[1]["key"]);
    for (index, name) in ["Ada", "Bea"].into_iter().enumerate() {
        let item = &items[index];
        assert_eq!(item["type"], "contact-card");
        let key = item["key"].as_str().expect("item key");
        assert!(key.starts_with("people."));
        assert_eq!(item["schema"][0]["key"], format!("{key}.name"));
        assert_eq!(item["schema"][0]["props"]["state"], name);
    }
    assert!(!directory.to_string().contains("private"));
}

#[laravel::test]
async fn custom_display_items_refresh_with_collection_writes_and_preview_only_declared_visible_fields()
 {
    let preview = CustomComponent::new("directory", ())
        .display_items(DisplayItems::new(
            "contact-card",
            |context: Context| async move { DisplayItem::from_state(&context, "people", 10) },
        ))
        .schema([
            TextEntry::new("name"),
            TextEntry::new("notes"),
            TextEntry::new("_record"),
        ]);
    let people = Repeater::new("people").record_identity(true).schema([
        TextInput::new("name"),
        TextInput::new("notes").hidden(true).default("private"),
    ]);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({"people": [{"_record": 2, "name": "Beatrice", "notes": "private"}]}))
            })
            .schema((people, preview)),
    );
    let response = app.post(METHODS).json(common::call(
        "settings.people", "reorder", json!({"items":["b","a"]}),
        json!({"people":["a","b"],"people.a.name":"Ada","people.b.name":"Bea","people.b._record":2})
    )).await.assert_ok().json();
    let items = &response["schema"][1]["schema"];
    assert_eq!(items[0]["schema"][0]["props"]["state"], "Bea");
    assert_eq!(items[1]["schema"][0]["props"]["state"], "Ada");
    assert_eq!(items[0]["schema"][1]["props"]["state"], Value::Null);
    assert_eq!(items[0]["schema"][2]["props"]["state"], Value::Null);
}

#[laravel::test]
async fn custom_display_items_reject_duplicate_keys_and_interactive_children() {
    let directory = CustomComponent::new("directory", ()).display_items(DisplayItems::new(
        "contact-card",
        [DisplayItem::new("first", ())],
    ));
    let method = CustomComponent::new("action", ())
        .key("action")
        .method("ping", |_: Context, _: IgnoredAny| async { Ok("pong") });
    let page = Page::new("home").content([directory.clone().schema([method])]);
    let error = common::configure([Panel::new("admin").pages([page])])
        .create()
        .boot()
        .await
        .expect_err("method in display item");
    assert!(error.to_string().contains("component methods"), "{error}");

    let interactive = directory
        .clone()
        .schema(|_: Context| async { Ok(Schema::new([TextInput::new("name")])) });
    let duplicates = directory.display_items(DisplayItems::new(
        "contact-card",
        [DisplayItem::new("same", ()), DisplayItem::new("same", ())],
    ));
    for invalid in [interactive, duplicates] {
        app(vec![invalid])
            .get("/admin/home")
            .await
            .assert_server_error();
    }
}

/// A section-like component built outside the crate, as an app's or a third-party crate's
/// would be: the shared builders from `component_builders!` and its props from its settings.
#[derive(Clone, Debug)]
struct Callout {
    component: CustomComponent,
    tone: Prop<String>,
}

filament::component_builders!(Callout);

impl Callout {
    fn new() -> Self {
        Self {
            component: CustomComponent::new("callout", ()),
            tone: Prop::fixed("info".to_owned()),
        }
    }

    fn tone(mut self, tone: impl Into<Prop<String>>) -> Self {
        self.tone = tone.into();
        self
    }
}

impl From<Callout> for Component {
    fn from(callout: Callout) -> Self {
        let Callout { component, tone } = callout;
        let fixed = tone.value().cloned();
        // Read the component's own settings, as PHP's `validate()` reads `getKey()`.
        let component = component.validate_using(move |component| match fixed.as_deref() {
            Some("") => Err(vec!["its tone() is empty".to_owned()]),
            Some("danger") if component.get_key().is_none() => {
                Err(vec!["a danger callout needs key()".to_owned()])
            }
            _ => Ok(()),
        });

        match tone.value() {
            Some(tone) => component.props(json!({ "tone": tone })),
            None => component.props(move |context: Context| {
                let tone = tone.clone();
                async move { Props::new().prop("tone", &tone, &context).await }
            }),
        }
        .into()
    }
}

#[laravel::test]
async fn a_component_built_outside_the_crate_reports_its_problems_at_startup_or_on_the_request_that_resolves_it()
 {
    let error = common::configure([Panel::new("admin").pages([Page::new("home").content((
        Callout::new().tone(""),
        Callout::new().key("keyed").tone(""),
        Callout::new().tone("info"),
        Callout::new().tone("danger"),
        Callout::new().key("alert").tone("danger"),
    ))])])
    .create()
    .boot()
    .await
    .expect_err("booting fails")
    .to_string();
    assert!(
        error.ends_with(
            "panel \"admin\", page \"home\": a \"callout\" component: its tone() is empty\n\
             panel \"admin\", page \"home\", component \"keyed\": its tone() is empty\n\
             panel \"admin\", page \"home\": a \"callout\" component: a danger callout needs key()"
        ),
        "{error}"
    );

    // A `schema()` callback's components aren't known at startup, so the request fails.
    let calls = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&calls);
    let app = app(vec![Section::new("Dynamic").schema(move |_: Context| {
        counted.fetch_add(1, Ordering::SeqCst);
        async { Ok(vec![Component::from(Callout::new().tone(""))]) }
    })]);
    app.get("/admin/home").await.assert_server_error();
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn a_component_built_outside_the_crate_gets_the_shared_builders_and_sets_its_props() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async { Ok(json!({ "alert": { "level": "high" } })) })
            .schema((
                Callout::new().key("fixed").schema([Text::new("Inside")]),
                Callout::new()
                    .key("followed")
                    .column_span_full()
                    .column_span(2)
                    .state_path("alert")
                    .tone(when(state("alert.level").is("high"), "danger", "info"))
                    .hidden(state("alert.level").is_blank())
                    .schema([TextInput::new("level")]),
                Callout::new().key("gone").hidden(true),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0",
            json!({
                "type": "callout",
                "key": "settings.fixed",
                "props": { "tone": "info" },
                "schema": [{ "type": "text", "props": { "content": "Inside", "color": "gray", "size": null, "weight": null, "badge": false } }],
            }),
        )
        .equals("page.schema.0.schema.1.key", json!("settings.followed"))
        .equals("page.schema.0.schema.1.columnSpan", json!({ "default": 1, "lg": 2 }))
        .equals("page.schema.0.schema.1.props", json!({ "tone": "danger" }))
        .equals(
            "page.schema.0.schema.1.expressions.tone",
            json!({ "if": [
                { "eq": [{ "state": "alert.level" }, { "value": "high" }] },
                { "value": "danger" },
                { "value": "info" },
            ] }),
        )
        .equals(
            "page.schema.0.schema.1.hiddenWhen",
            json!({ "not": { "filled": { "state": "alert.level" } } }),
        )
        .equals("page.schema.0.schema.1.schema.0.props.name", json!("alert.level"))
        .equals(
            "page.schema.0.schema.2",
            json!({ "type": "callout", "key": "settings.gone", "hidden": true, "props": {} }),
        );
}

#[laravel::test]
async fn grid_defaults_yield_to_explicit_columns_and_heading_overrides_survive() {
    let columns = [
        (Breakpoint::ContainerThreeXs, 1),
        (Breakpoint::ContainerSevenXl, 5),
        (Breakpoint::FallbackTwoXl, 4),
    ];
    let app = app(Schema::new((
        Grid::new().columns(columns),
        Grid::new().schema(Schema::default().columns(columns)),
        Grid::new()
            .columns(2)
            .columns(columns)
            .column_start(2)
            .column_order(-1),
        Grid::new().columns(GridSetting::without(Breakpoint::Lg)),
        Group::new(
            Schema::new((
                Section::new("Billing").heading_level(HeadingLevel::H2),
                SchemaCallout::new("Ready").heading_level(HeadingLevel::H2),
                EmptyState::new("No invoices").heading_level(HeadingLevel::H2),
                Section::new("Shipping"),
            ))
            .root_heading_level(7),
        ),
        Action::new("save").column_span(Span::Full).column_order(0),
        ActionGroup::new("more")
            .column_start(2)
            .grid_container(true),
    ))
    .root_heading_level(-1)
    .columns(|_| async { Ok(3) }));

    let columns = json!({"@3xs":1,"@7xl":5,"!@2xl":4});
    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals(
            "page.schemaLayout",
            json!({"columns":{"lg":3},"rootHeadingLevel":1}),
        )
        .equals("page.schema.0.schemaLayout.columns", columns.clone())
        .equals("page.schema.1.schemaLayout.columns", columns)
        .equals(
            "page.schema.2.schemaLayout.columns",
            json!({"lg":2,"@3xs":1,"@7xl":5,"!@2xl":4}),
        )
        .equals("page.schema.2.columnStart", json!({"lg":2}))
        .equals("page.schema.2.columnOrder", json!({"lg":-1}))
        .missing("page.schema.3.schemaLayout")
        .equals("page.schema.4.schemaLayout.rootHeadingLevel", 7)
        .equals("page.schema.4.schema.0.props.headingLevel", "h2")
        .equals("page.schema.4.schema.1.props.headingLevel", "h2")
        .equals("page.schema.4.schema.2.props.headingLevel", "h2")
        .missing("page.schema.4.schema.3.props.headingLevel")
        .equals("page.schema.5.columnSpan", json!({"default":1,"lg":"full"}))
        .equals("page.schema.5.columnOrder", json!({"lg":0}))
        .equals("page.schema.6.columnStart", json!({"lg":2}))
        .equals("page.schema.6.gridContainer", true);
}

#[laravel::test]
async fn grid_callbacks_see_later_defaults_in_isolation_and_only_run_for_visible_settings() {
    let calls = Arc::new(AtomicUsize::new(0));
    let called = Arc::clone(&calls);
    let app = common::form_app(
        Form::new("settings")
            .columns(|context: Context| async move {
                Ok(if context.get("address.mode") == "wide" {
                    3
                } else {
                    1
                })
            })
            .column_order(|context: Context| async move {
                Ok(if context.get("address.mode") == "wide" {
                    -1
                } else {
                    0
                })
            })
            .schema((
                Group::new(|_| async {
                    Ok([Grid::new().hidden(true).column_start(|_| async { Ok(0) })])
                }),
                Group::new((
                    CustomComponent::new("card", ())
                        .columns((Breakpoint::Md, |_| async { Ok(0) }))
                        .columns((Breakpoint::Md, move |context: Context| {
                            called.fetch_add(1, Ordering::SeqCst);
                            async move {
                                assert_eq!(context.get("mode"), "wide");
                                context.set("mode", "changed");
                                Ok(2)
                            }
                        }))
                        .columns(|context: Context| async move {
                            Ok(if context.get("mode") == "wide" { 3 } else { 1 })
                        })
                        .gap(|_| async { Ok(None) })
                        .dense(|context: Context| async move { Ok(context.get("mode") == "wide") })
                        .grid_container(|_| async {
                            Err::<bool, _>(laravel::Error::msg("replaced flag"))
                        })
                        .grid_container(false)
                        .schema(
                            Schema::default()
                                .columns(|_| async { Ok(0) })
                                .gap(true)
                                .dense(false),
                        ),
                    TextInput::new("mode").default("wide"),
                ))
                .state_path("address"),
            )),
    );
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schemaLayout.columns", json!({"lg":3}))
        .equals("page.schema.0.columnOrder", json!({"lg":-1}))
        .equals("page.schema.0.schema.0.schema.0.hidden", true)
        .missing("page.schema.0.schema.1.schema.0.gridContainer")
        .equals(
            "page.schema.0.schema.1.schema.0.schemaLayout",
            json!({"columns":{"md":2,"lg":3},"gap":"compact"}),
        );
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn grid_form_layout_follows_full_renders_and_the_refilled_draft_only_once() {
    let calls = Arc::new(AtomicUsize::new(0));
    let called = Arc::clone(&calls);
    let placed = Arc::clone(&calls);
    let app = common::form_app(
        Submitted::default()
            .form()
            .grid_container(move |context: Context| {
                placed.fetch_add(1, Ordering::SeqCst);
                async move { Ok(context.get("mode") == "compact") }
            })
            .column_start((Breakpoint::Md, |context: Context| async move {
                Ok((context.get("mode") == "compact").then_some(2))
            }))
            .schema(
                Schema::new([
                    TextInput::new("mode").default("compact").live(true),
                    TextInput::new("name")
                        .live(true)
                        .partially_render_after_state_updated(true),
                ])
                .dense(move |context: Context| {
                    called.fetch_add(1, Ordering::SeqCst);
                    async move { Ok(context.get("mode") == "compact") }
                }),
            ),
    );
    let state = json!({"mode":"wide", "name":"Ada"});
    app.post(METHODS)
        .json(common::update("name", &state))
        .await
        .assert_ok()
        .assert_json_missing_path("gridPlacement")
        .assert_json_missing_path("schemaLayout");
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    let response = app
        .post(METHODS)
        .json(common::update("mode", &state))
        .await
        .assert_ok()
        .json();
    assert_eq!(response.get("schemaLayout"), Some(&Value::Null));
    assert_eq!(response.get("gridPlacement"), Some(&Value::Null));
    assert_eq!(calls.load(Ordering::SeqCst), 2);
    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_ok()
        .assert_json_path("submitted.state.mode", "compact")
        .assert_json_path("schemaLayout.gap", "compact")
        .assert_json_path(
            "gridPlacement",
            json!({"columnStart":{"md":2},"gridContainer":true}),
        )
        .assert_json_missing_path("submitted.gridPlacement")
        .assert_json_missing_path("submitted.schemaLayout");
    assert_eq!(calls.load(Ordering::SeqCst), 4);
}

#[laravel::test]
async fn grid_static_overrides_omit_the_layout_from_form_updates() {
    let app = common::form_app(
        Form::new("settings")
            .columns(2)
            .gap(false)
            .column_span_full()
            .schema(
                Schema::new([TextInput::new("mode").live(true)])
                    .columns(|_| async { Ok(0) })
                    .dense(|_| async { Err::<bool, _>(laravel::Error::msg("no gap")) }),
            ),
    );
    app.post(METHODS)
        .json(common::update("mode", &json!({"mode":"wide"})))
        .await
        .assert_ok()
        .assert_json_path("schema.0.key", "settings.mode")
        .assert_json_missing_path("gridPlacement")
        .assert_json_missing_path("schemaLayout");
}

#[laravel::test]
async fn grid_rules_can_clear_a_breakpoint_without_losing_other_values() {
    let app = common::form_app(
        Form::new("settings").schema([
            TextInput::new("mode").default("wide"),
            TextInput::new("name")
                .column_start(when(
                    state("mode").is("wide"),
                    [(Breakpoint::Md, Some(2))],
                    [(Breakpoint::Md, None)],
                ))
                .column_span(switch(
                    state("mode"),
                    [(Breakpoint::Lg, None)],
                    [case("wide", [(Breakpoint::Lg, Some(Span::Full))])],
                ))
                .column_order([(Breakpoint::Md, 3), (Breakpoint::Lg, 1)])
                .column_order(|context: Context| async move {
                    Ok([
                        (Breakpoint::Md, None),
                        (
                            Breakpoint::Sm,
                            (context.get("mode") == "wide").then_some(-1),
                        ),
                    ])
                })
                .column_order((Breakpoint::Lg, |_| async { Ok(None) })),
        ]),
    );
    app.get(PAGE).await.assert_inertia()
        .equals("page.schema.0.schema.1.columnStart", json!([
            {"if":[{"eq":[{"state":"mode"},{"value":"wide"}]},{"value":{"md":2}},{"value":{"md":null}}]}
        ]))
        .equals("page.schema.0.schema.1.columnSpan", json!([
            {"switch":{"state":"mode"},"cases":[["wide",{"value":{"lg":"full"}}]],"otherwise":{"value":{"lg":null}}}
        ]))
        .equals("page.schema.0.schema.1.columnOrder", json!({"sm":-1}));
}

#[laravel::test]
async fn grid_spacing_can_defer_to_the_child_schema_again() {
    let app = common::form_app(
        Form::new("settings")
            .gap(false)
            .without_gap()
            .dense(false)
            .without_dense()
            .schema(
                Schema::new((
                    Group::new(Schema::default().gap(false))
                        .gap(true)
                        .without_gap(),
                    Repeater::new("people")
                        .default_items(1)
                        .gap(false)
                        .without_gap()
                        .dense(false)
                        .without_dense()
                        .schema(Schema::new([TextInput::new("name")]).dense(true)),
                    Grid::new()
                        .dense(|_| async { Ok(true) })
                        .without_dense()
                        .schema(
                            Schema::default()
                                .gap(false)
                                .without_gap()
                                .dense(true)
                                .without_dense(),
                        ),
                ))
                .dense(true),
            ),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schemaLayout.gap", "compact")
        .equals("page.schema.0.schema.0.schemaLayout.gap", "none")
        .equals(
            "page.schema.0.schema.1.schema.0.schemaLayout.gap",
            "compact",
        )
        .missing("page.schema.0.schema.2.schemaLayout.gap");
}

#[laravel::test]
async fn grid_callbacks_reuse_the_resolved_entry_state_and_collection() {
    let calls = Arc::new(AtomicUsize::new(0));
    let called = Arc::clone(&calls);
    let app = app((
        TextEntry::new("name")
            .state(move |_| {
                called.fetch_add(1, Ordering::SeqCst);
                async { Ok(json!("Ada")) }
            })
            .column_span(|context: Context| async move {
                Ok(context.entry_state().as_str().unwrap().len())
            })
            .grid_container(|context: Context| async move { Ok(context.entry_state() == "Ada") }),
        RepeatableEntry::new("people")
            .state(json!([{"name":"Ada"}, {"name":"Grace"}]))
            .column_order(|context: Context| async move {
                Ok(if context.entry_state().is_null() {
                    0
                } else {
                    2
                })
            })
            .columns(|context: Context| async move {
                Ok(context.entry_state().as_array().unwrap().len() + context.item_index().unwrap())
            })
            .schema([TextEntry::new("name")]),
    ));
    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals("page.schema.0.columnSpan", json!({"default":1,"lg":3}))
        .equals("page.schema.0.gridContainer", true)
        .equals("page.schema.1.columnOrder", json!({"lg":2}))
        .equals(
            "page.schema.1.schema.1.schemaLayout.columns",
            json!({"lg":3}),
        );
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn grid_expressions_keep_row_scope_and_order_while_callback_rows_stay_on_the_server() {
    let app = common::form_app(
        Form::new("settings").schema([
            Repeater::new("fixed")
                .default_items(0)
                .schema([Group::new([Grid::new()
                    .schema([TextInput::new("mode")])
                    .column_order(1)
                    .column_order(when(state("mode").is("wide"), -1, 0))
                    .column_order(GridSetting::without(Breakpoint::Lg))
                    .column_start(switch(
                        state("mode"),
                        [(Breakpoint::Lg, 1)],
                        [case("wide", [(Breakpoint::ContainerSm, 2)])],
                    ))
                    .column_span(when(state("mode").is("wide"), 2, 1))])]),
            Repeater::new("dynamic")
                .default_items(1)
                .dense(|_| async { Ok(true) })
                .schema(
                    Schema::new([TextInput::new("mode").default("wide")]).columns(
                        |context: Context| async move {
                            Ok(if context.get("mode") == "wide" { 2 } else { 1 })
                        },
                    ),
                ),
            Repeater::new("placement")
                .default_items(0)
                .schema([TextInput::new("city").column_start(|_| async { Ok(0) })]),
        ]),
    );
    app.get(PAGE).await.assert_inertia()
        .equals("page.schema.0.props.localItems.fields.fixed.mode", "create")
        .equals("page.schema.0.props.localItems.fields.dynamic.mode", "server")
        .equals("page.schema.0.props.localItems.fields.placement.mode", "server")
        .equals("page.schema.0.schema.1.schema.0.schemaLayout", json!({"columns":{"lg":2},"gap":"compact"}))
        .equals("page.schema.0.props.localItems.schema.0.schema.0.schema.0.schema.0.columnOrder", json!([
            {"if":[{"eq":[{"state":"fixed.__fi__.mode"},{"value":"wide"}]},{"value":{"lg":-1}},{"value":{"lg":0}}]},
            {"value":{"lg":null}}
        ]))
        .equals("page.schema.0.props.localItems.schema.0.schema.0.schema.0.schema.0.columnStart", json!([
            {"switch":{"state":"fixed.__fi__.mode"},"cases":[["wide",{"value":{"@sm":2}}]],"otherwise":{"value":{"lg":1}}}
        ]))
        .equals("page.schema.0.props.localItems.schema.0.schema.0.schema.0.schema.0.columnSpan.0.if.1.value", json!({"default":1,"lg":2}));
}

#[test]
#[should_panic(expected = "must be positive")]
fn grid_expressions_reject_invalid_branches_at_registration() {
    let _ = Grid::new().column_start(when(state("mode").is("wide"), 2, 0));
}

#[laravel::test]
async fn invalid_grid_callback_results_fail_at_render_time() {
    let app = app([Grid::new().column_start(|_| async { Ok(0) })]);
    app.get("/admin/home").await.assert_server_error();
}

#[laravel::test]
async fn layout_builders_merge_breakpoints_independently_of_spacing() {
    let layout = Schema::default()
        .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 4)])
        .dense(true);
    let app = app((
        CustomComponent::new("card", ())
            .column_span(3)
            .column_span([
                (Breakpoint::Sm, Span::Full),
                (Breakpoint::TwoXl, Span::Count(1)),
            ])
            .schema(
                layout
                    .clone()
                    .columns([(Breakpoint::Default, 2), (Breakpoint::Lg, 1)]),
            ),
        CustomComponent::new("card", ())
            .column_span_full()
            .column_span(1)
            .schema(layout.clone().columns(1).gap(false)),
        CustomComponent::new("card", ()).schema(layout.clone().gap(true).dense(false).columns(1)),
        CustomComponent::new("card", ()).schema(layout.gap(true).dense(false)),
    ));

    app.get("/admin/home").await.assert_inertia().equals(
        "page.schema",
        json!([
            {
                "type": "card", "props": {},
                "columnSpan": { "default": 1, "sm": "full", "lg": 3, "2xl": 1 },
                "schemaLayout": { "columns": { "default": 2, "md": 2, "lg": 1, "xl": 4 }, "gap": "compact" },
            },
            { "type": "card", "props": {}, "columnSpan": { "default": 1, "lg": 1 }, "schemaLayout": { "columns": { "md": 2, "lg": 1, "xl": 4 }, "gap": "none" } },
            { "type": "card", "props": {}, "schemaLayout": { "columns": { "md": 2, "lg": 1, "xl": 4 } } },
            { "type": "card", "props": {}, "schemaLayout": { "columns": { "md": 2, "xl": 4 } } },
        ]),
    );
}

#[laravel::test]
async fn direct_layout_settings_override_only_their_own_schema_setting_in_either_order() {
    let layout = Schema::default().columns(4).dense(true);
    let app = app((
        Section::new("Contact")
            .columns(3)
            .columns([(Breakpoint::Md, 2)])
            .schema(layout.clone()),
        CustomComponent::new("card", ())
            .schema(layout.clone())
            .gap(false),
        Callout::new()
            .columns(2)
            .gap(false)
            .columns(1)
            .schema(layout.clone())
            .gap(true)
            .dense(false),
        Form::new("settings").gap(false).schema(layout).columns(1),
    ));

    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schemaLayout",
            json!({ "columns": { "md": 2, "lg": 3 }, "gap": "compact" }),
        )
        .equals(
            "page.schema.1.schemaLayout",
            json!({ "columns": { "lg": 4 }, "gap": "none" }),
        )
        .equals(
            "page.schema.2",
            json!({ "type": "callout", "props": { "tone": "info" }, "schemaLayout": { "columns": { "lg": 1 } } }),
        )
        .equals("page.schema.3.schemaLayout", json!({ "columns": { "lg": 1 }, "gap": "none" }));
}

#[laravel::test]
async fn a_custom_components_builders_nest_keys_and_state_paths_and_hide_or_disable_it() {
    let app = common::form_app(
        Submitted::default().form().schema((
            CustomComponent::new("card", ())
                .key("card")
                .state_path("address")
                .schema([TextInput::new("city")]),
            CustomComponent::new("gone", ())
                .key("gone")
                .hidden(true)
                .method("ping", |_: Context, _: IgnoredAny| async { Ok("pong") }),
            CustomComponent::new("locked", ())
                .key("locked")
                .disabled(true)
                .write_method("fill", |context: Context, _: IgnoredAny| async move {
                    context.set("address.city", "Paris");
                    Ok(())
                }),
        )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.key", "settings.card")
        .equals("page.schema.0.schema.0.schema.0.key", "settings.card.city")
        .equals("page.schema.0.schema.0.schema.0.props.name", "address.city")
        .equals(
            "page.schema.0.schema.1",
            json!({ "type": "gone", "key": "settings.gone", "hidden": true, "props": {} }),
        );

    app.post(METHODS)
        .json(common::call(
            "settings.gone",
            "ping",
            json!({}),
            json!({ "address.city": "" }),
        ))
        .await
        .assert_not_found();
    app.post(METHODS)
        .json(common::call(
            "settings.locked",
            "fill",
            json!({}),
            json!({ "address.city": "" }),
        ))
        .await
        .assert_forbidden();
}

#[laravel::test]
async fn text_takes_the_shared_component_builders() {
    let app = app((
        Text::new("Secret").key("secret").hidden(true),
        Text::new("Shown").visible(false).visible(true),
        Text::new("Followed").hidden(state("plan").is("pro")),
    ));

    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0",
            json!({ "type": "text", "key": "secret", "hidden": true, "props": {} }),
        )
        .equals(
            "page.schema.1",
            json!({ "type": "text", "props": { "content": "Shown", "color": "gray", "size": null, "weight": null, "badge": false } }),
        )
        .equals(
            "page.schema.2.hiddenWhen",
            json!({ "eq": [{ "state": "plan" }, { "value": "pro" }] }),
        );
}

#[laravel::test]
async fn a_failing_custom_component_fails_the_page() {
    let app = app(vec![CustomComponent::new("broken", |_: Context| async {
        Err::<(), _>(laravel::abort(503))
    })]);

    app.get("/admin/home").await.assert_status(503);
}

#[laravel::test]
async fn a_form_inside_a_custom_component_renders_and_submits() {
    let app = app(vec![CustomComponent::new("card", json!({})).schema([
        Form::new("profile").schema([TextInput::new("name").required(true)]),
    ])]);

    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.type", "form")
        .equals("page.schema.0.schema.0.key", "profile")
        .equals("page.methodsUrl", "/admin/home");

    app.post("/admin/home")
        .json(common::submit_to("profile", json!({ "name": "" })))
        .await
        .assert_errors(&["name"]);
    app.post("/admin/home")
        .json(common::submit_to("profile", json!({ "name": "Ada" })))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn a_section_hides_or_disables_everything_inside_it() {
    let submitted = Submitted::default();
    let company = |context: Context| async move {
        Ok(context.get_string("type").as_deref() == Some("company"))
    };
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "plan": "free" })) })
            .schema((
                Select::new("type")
                    .options([("person", "Person"), ("company", "Company")])
                    .default("person"),
                Section::new("Company")
                    .key("company")
                    .visible(company)
                    .schema((
                        TextInput::new("vat").required(true),
                        Repeater::new("directors")
                            .required(true)
                            .schema([TextInput::new("name")]),
                    )),
                Section::new("Billing").disabled(true).schema((
                    TextInput::new("plan"),
                    Repeater::new("seats").schema([TextInput::new("email")]),
                )),
            )),
        Section::new("Hidden")
            .hidden(true)
            .schema([CustomComponent::new("shown", json!({}))
                .key("shown")
                .method("show", |_: Context, _: IgnoredAny| async { Ok("shown") })]),
    ))])]);

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.1",
            json!({ "type": "section", "key": "settings.company", "hidden": true, "props": {} }),
        )
        .equals("page.schema.0.schema.2.schema.0.props.disabled", true)
        .equals("page.schema.0.schema.2.schema.1.props.disabled", true)
        .equals("page.schema.1.hidden", true);

    // Neither a hidden section's fields nor a disabled one's are validated or submitted.
    let state = json!({ "type": "person", "vat": "", "directors": [], "plan": "pro", "seats": [] });
    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "type": "person" })));

    app.post(METHODS)
        .json(common::submit(common::holding(
            state,
            json!({ "type": "company" }),
        )))
        .await
        .assert_errors(&["vat", "directors"]);

    // Nothing inside a hidden component can be called, and a disabled one's writing methods
    // are refused.
    app.post(METHODS)
        .json(json!({ "component": "shown", "method": "show" }))
        .await
        .assert_not_found();
    app.post(METHODS)
        .json(json!({ "component": "settings.company.directors", "method": "add", "state": { "type": "person" } }))
        .await
        .assert_not_found();
    app.post(METHODS)
        .json(json!({ "component": "settings.seats", "method": "add", "state": { "type": "person" } }))
        .await
        .assert_status(403);
}

#[laravel::test]
async fn a_form_inside_a_disabled_component_is_disabled() {
    let submitted = Submitted::default();
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        Section::new("Locked").disabled(true).schema([submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "plan": "free" })) })
            .schema((
                TextInput::new("plan"),
                Repeater::new("seats").schema([TextInput::new("email")]),
            ))]),
    ])])]);

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.disabled", true);

    // It can't save, which would pass its handler none of its fields, or send changes.
    for method in ["submit", "afterStateUpdated"] {
        app.post(METHODS)
            .json(json!({ "component": "settings", "method": method, "state": { "plan": "pro", "seats": [] } }))
            .await
            .assert_status(403)
            .assert_see("This component is disabled.");
    }
    assert_eq!(submitted.get(), None);

    app.post(METHODS)
        .json(json!({ "component": "settings.seats", "method": "add", "state": { "plan": "free", "seats": [] } }))
        .await
        .assert_status(403);
}

#[laravel::test]
async fn a_schema_callback_changes_the_fields_with_the_forms_state() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "type": "person" })) })
            .schema((
                Select::new("type")
                    .options([("person", "Person"), ("company", "Company")])
                    .live(true),
                Section::new("Details")
                    .key("details")
                    .schema(|context: Context| async move {
                        Ok(match context.get_string("type").as_deref() {
                            Some("company") => vec![
                                Component::from(TextInput::new("company_name").required(true)),
                                Component::from(TextInput::new("vat").default("GB")),
                            ],
                            _ => vec![Component::from(TextInput::new("first_name").required(true))],
                        })
                    }),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({ "type": "person", "first_name": "" }),
        )
        .equals(
            "page.schema.0.schema.1.schema.0.key",
            "settings.details.first_name",
        );

    // A live change renders the new fields, and the browser gets their defaults.
    app.post(METHODS)
        .json(common::update(
            "type",
            &json!({ "type": "company", "first_name": "Ada" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "company_name": "", "vat": "GB" }))
        .assert_json_path("schema.1.schema.0.key", "settings.details.company_name")
        .assert_json_path("schema.1.schema.1.props.name", "vat");

    // A field that left the schema isn't validated or submitted.
    app.post(METHODS)
        .json(common::submit(
            json!({ "type": "company", "first_name": "", "company_name": "Acme", "vat": "GB1" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "type": "company", "company_name": "Acme", "vat": "GB1" }))
    );
    app.post(METHODS)
        .json(common::submit(json!({ "type": "company" })))
        .await
        .assert_errors(&["company_name"]);
}

#[laravel::test]
async fn rendering_reuses_the_schema_resolved_for_the_request() {
    let calls = Arc::new(AtomicUsize::new(0));
    let resolved = Arc::clone(&calls);
    let schema = Schema::new([Text::new("Inside")]).columns(2).dense(true);
    let app = app(vec![Section::new("Details").columns(3).schema(
        move |_: Context| {
            resolved.fetch_add(1, Ordering::SeqCst);
            let schema = schema.clone();
            async move { Ok(schema) }
        },
    )]);

    app.get("/admin/home")
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schemaLayout",
            json!({ "columns": { "lg": 3 }, "gap": "compact" }),
        );
    assert_eq!(calls.load(Ordering::SeqCst), 1);
    app.get("/admin/home").await.assert_ok();
    assert_eq!(calls.load(Ordering::SeqCst), 2);
}

#[laravel::test]
async fn two_components_a_schema_callback_returns_with_one_key_fail_the_request() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([CustomComponent::new("group", json!({}))
                .schema(|_| async { Ok([TextInput::new("name"), TextInput::new("name")]) })]),
    );

    app.post(METHODS)
        .json(common::submit(json!({})))
        .await
        .assert_server_error();
}

#[laravel::test]
async fn two_forms_with_the_same_dynamic_key_cannot_share_a_tree_or_submit_handler() {
    let submitted = Submitted::default();
    let app = app((
        submitted.form().schema([TextInput::new("title")]),
        Section::new("Details").schema(|_| async {
            Ok(vec![Component::from(
                Form::new("settings").schema([TextInput::new("name")]),
            )])
        }),
    ));

    app.get("/admin/home").await.assert_server_error();
    app.post("/admin/home")
        .json(common::submit(json!({ "title": "Draft" })))
        .await
        .assert_server_error();
    assert!(submitted.get().is_none());
}
