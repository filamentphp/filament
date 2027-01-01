//! The checks that stop an app with a misconfigured panel from starting.

use crate::common;

use std::future::Ready;
use std::time::Duration;

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{Form, Repeater, Select, SelectOption, SelectOptions, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::{
    Breakpoint, Callout, Component, CustomComponent, EmptyState, Section, Span, Text,
};
use filament::tables::{Table, TextColumn};
use filament::{Context, Page, Panel, Schema};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::json;

/// The startup error of an app with `panel`, after laravel's prefix naming the provider.
async fn boot_error(panel: Panel) -> String {
    common::configure([panel])
        .create()
        .boot()
        .await
        .expect_err("booting fails")
        .to_string()
        .strip_prefix("booting `filament::panel::Panel` failed: ")
        .expect("the error names the provider")
        .to_owned()
}

#[laravel::test]
async fn a_well_configured_panel_boots() {
    common::configure([
        Panel::new("admin").pages(
            [
                Page::new("settings").content([Form::new("settings").schema((
                    Select::new("country")
                        .options([("fr", "France")])
                        .live(true)
                        .partially_render_components_after_state_updated(["city", "preview"]),
                    Select::new("city"),
                    CustomComponent::new("preview", json!({})).key("preview"),
                    Select::new("owner")
                        .searchable(true)
                        .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
                        .get_option_labels_using(|_, _| async { Ok(Vec::new()) }),
                ))]),
            ],
        ),
    ])
    .create()
    .boot()
    .await
    .expect("booting succeeds");
}

#[test]
#[should_panic(expected = "schema columns must be positive")]
fn schema_columns_must_be_positive() {
    let _ = Schema::default().columns(0);
}

#[test]
#[should_panic(expected = "schema columns must be positive")]
fn every_responsive_column_count_must_be_positive() {
    let _ = Schema::default().columns([(Breakpoint::Sm, 2), (Breakpoint::Xl, 0)]);
}

#[test]
#[should_panic(expected = "schema columns must be positive")]
fn repeater_item_columns_must_be_positive() {
    let _ = Repeater::new("rows").columns(0);
}

#[test]
#[should_panic(expected = "at least one breakpoint")]
fn responsive_columns_cannot_be_empty() {
    let _ = Schema::default().columns([]);
}

#[test]
#[should_panic(expected = "column spans must be positive")]
fn column_spans_must_be_positive() {
    let _ = TextInput::new("name").column_span(0);
}

#[test]
#[should_panic(expected = "column spans must be positive")]
fn every_responsive_column_span_must_be_positive() {
    let _ = Section::new("Details").column_span([
        (Breakpoint::Sm, Span::Full),
        (Breakpoint::Xl, Span::Count(0)),
    ]);
}

#[test]
#[should_panic(expected = "at least one breakpoint")]
fn responsive_column_spans_cannot_be_empty() {
    let _ = Form::new("settings").column_span([]);
}

#[test]
fn table_column_spans_require_nonempty_positive_counts_or_full() {
    let column = || TextColumn::<Context>::new("name");
    let _ = column().column_span([(Breakpoint::Md, Span::Full)]);
    assert!(std::panic::catch_unwind(|| column().column_span(0)).is_err());
    assert!(std::panic::catch_unwind(|| column().column_span([])).is_err());
    assert!(
        std::panic::catch_unwind(|| column().column_span([(Breakpoint::Md, Span::Count(0))]))
            .is_err()
    );
}

#[laravel::test]
async fn partial_render_targets_inside_dynamic_items_are_deferred_without_running_callbacks() {
    let dynamic = |name| {
        Repeater::new(name).schema(|_: Context| async {
            Err::<Schema, _>(laravel::Error::msg("item schemas must not run at startup"))
        })
    };

    for (target, repeater) in [
        ("rows.stable.name", dynamic("rows")),
        (
            "rows.stable.cells.0.name",
            Repeater::new("rows").simple(dynamic("cells")),
        ),
        (
            "rows.stable.cells.0.name",
            Repeater::new("rows").schema([dynamic("cells")]),
        ),
    ] {
        common::configure([Panel::new("admin").pages([Page::new("settings").content([
            Form::new("settings").schema((
                TextInput::new("trigger")
                    .live(true)
                    .partially_render_components_after_state_updated([target]),
                repeater,
            )),
        ])])])
        .create()
        .boot()
        .await
        .expect("dynamic targets are checked at runtime");
    }
}

#[laravel::test]
async fn dynamic_affix_targets_are_deferred_even_alongside_fixed_actions() {
    let email = TextInput::new("email").suffix_action(|_: Context| async {
        Err::<Action, _>(laravel::Error::msg("actions must not run at startup"))
    });
    for field in [email.clone(), email.suffix_action(Action::new("edit"))] {
        common::form_app(
            Form::new("settings").schema([
                TextInput::new("trigger")
                    .live(true)
                    .partially_render_components_after_state_updated([
                        "email.@suffixActions.inspect",
                    ]),
                field,
            ]),
        )
        .boot()
        .await
        .expect("dynamic targets are checked at runtime");
    }
}

#[laravel::test]
async fn dynamic_items_do_not_allow_partial_render_targets_outside_their_scope() {
    for target in [
        "rows.stable.cells_extra.0.name",
        "rows.stable.extra.cells.0.name",
        "other.stable.cells.0.name",
    ] {
        let error = boot_error(
            Panel::new("admin").pages([Page::new("settings").content([Form::new("settings")
                .schema((
                    TextInput::new("trigger")
                        .live(true)
                        .partially_render_components_after_state_updated([target]),
                    Repeater::new("rows").simple(Repeater::new("cells").schema(
                        |_: Context| async {
                            Err::<Schema, _>(laravel::Error::msg(
                                "item schemas must not run at startup",
                            ))
                        },
                    )),
                ))])]),
        )
        .await;

        assert!(
            error.contains("partially_render_components_after_state_updated() names"),
            "{error}"
        );
    }
}

#[test]
fn slot_names_reject_invalid_addresses() {
    for name in ["", "1header", "header.note", "../header", "héader"] {
        assert!(
            std::panic::catch_unwind(|| Section::new("Billing").slot(name, Schema::default()))
                .is_err()
        );
    }
}

#[laravel::test]
async fn slots_retain_startup_checks_without_evaluating_callbacks() {
    let error = boot_error(
        Panel::new("admin").pages([Page::new("settings").content([Section::new("Billing")
            .key("billing")
            .after_header([
                Text::new("First").key("same"),
                Text::new("Second").key("same"),
            ])
            .footer(|_: Context| async {
                Err::<Schema, _>(laravel::Error::msg("slot callback ran at startup"))
            })])]),
    )
    .await;
    assert!(error.contains("billing.afterHeader.same"), "{error}");
    assert!(!error.contains("slot callback ran"), "{error}");
}

#[laravel::test]
async fn section_slot_removers_drop_only_their_own_slot() {
    let invalid = || {
        Section::new("Billing")
            .key("billing")
            .after_label([
                Text::new("First").key("same"),
                Text::new("Second").key("same"),
            ])
            .below_content([Text::new("Kept")])
    };
    let panel =
        |section: Section| Panel::new("admin").pages([Page::new("settings").content([section])]);

    let error = boot_error(panel(invalid().without_below_content())).await;
    assert!(error.contains("billing.afterLabel.same"), "{error}");

    common::configure([panel(invalid().without_after_label())])
        .create()
        .boot()
        .await
        .expect("the removed after-label slot no longer fails startup");
}

#[laravel::test]
async fn a_fixed_table_empty_state_cannot_bind_nested_fields_to_the_surrounding_form() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(|_, _| async { Ok(Vec::new()) })
        .empty_state(Section::new("Details").schema([TextInput::new("note").hidden(true)]));
    let form = Form::new("settings").schema([table]);
    let error =
        boot_error(Panel::new("admin").pages([Page::new("settings").content([form])])).await;
    assert!(
        error.contains("field [note] cannot bind to the surrounding form"),
        "{error}"
    );
}

#[laravel::test]
async fn a_fixed_table_empty_state_cannot_nest_an_inline_form() {
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(|_, _| async { Ok(Vec::new()) })
        .empty_state(Section::new("Details").schema([Form::new("create")]));
    let form = Form::new("settings").schema([table]);
    let error =
        boot_error(Panel::new("admin").pages([Page::new("settings").content([form])])).await;
    assert!(
        error.contains("cannot nest a form inside another form"),
        "{error}"
    );
}

#[test]
#[should_panic(expected = "empty-state does not support child schemas")]
fn an_empty_state_rejects_children_outside_its_footer() {
    let _ = Component::from(
        EmptyState::new("No results").schema([TextInput::new("note").required(true)]),
    );
}

#[test]
#[should_panic(expected = "empty-state does not support child schemas")]
fn an_empty_state_rejects_slots_other_than_its_footer() {
    let _ = Component::from(
        EmptyState::new("No results")
            .footer("Try again")
            .slot("header", [TextInput::new("note").required(true)]),
    );
}

#[test]
#[should_panic(expected = "callout does not support child schemas")]
fn a_callout_rejects_children_outside_its_footer_and_controls() {
    let _ = Component::from(Callout::new("Note").schema([TextInput::new("note").required(true)]));
}

#[test]
#[should_panic(expected = "callout does not support child schemas")]
fn a_callout_rejects_slots_other_than_its_footer_and_controls() {
    let _ = Component::from(
        Callout::new("Note")
            .footer("Try again")
            .controls("2 GB")
            .slot("header", [TextInput::new("note").required(true)]),
    );
}

#[test]
#[should_panic(expected = "text does not support child schemas")]
fn text_rejects_named_slots() {
    let _ = Component::from(Text::new("Summary").slot("header", [TextInput::new("unseen")]));
}

#[test]
#[should_panic(expected = "text does not support child schemas")]
fn text_rejects_nonempty_child_schemas() {
    let _ =
        Component::from(Text::new("Summary").schema([TextInput::new("invisible").required(true)]));
}

#[test]
#[should_panic(expected = "text does not support child schemas")]
fn text_rejects_a_layout_on_an_empty_schema() {
    let _ = Component::from(Text::new("Summary").schema(Schema::default().columns(2)));
}

#[test]
#[should_panic(expected = "text does not support child schemas")]
fn text_rejects_child_columns_even_at_the_default() {
    let _ = Component::from(Text::new("Summary").columns(1));
}

#[test]
#[should_panic(expected = "text does not support child schemas")]
fn text_rejects_a_child_gap_even_at_the_default() {
    let _ = Component::from(Text::new("Summary").gap(true));
}

#[test]
#[should_panic(expected = "text does not support child schemas")]
fn text_rejects_schema_callbacks_without_running_them() {
    let _ = Component::from(Text::new("Summary").schema(
        |_: Context| -> Ready<laravel::Result<Schema>> {
            panic!("text schema callback must not execute")
        },
    ));
}

#[laravel::test]
async fn a_section_needs_a_key_or_a_fixed_heading_to_persist_whether_it_is_collapsed() {
    let persisting = [
        Section::new(|_: Context| async { Ok("Billing".to_owned()) })
            .collapsible(true)
            .persist_collapsed(true),
        Section::new("Billing")
            .key("")
            .persist_collapsed(state("mode").is("closed")),
        Section::new("").persist_collapsed(|_: Context| async { Ok(false) }),
    ];
    for section in persisting {
        let error =
            boot_error(Panel::new("admin").pages([Page::new("settings").content([section])])).await;
        assert!(
            error.contains("it persists its collapsed state, so it needs key() or a fixed heading"),
            "{error}"
        );
    }

    common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Section::new("Billing")
            .collapsible(true)
            .persist_collapsed(true),
        Section::new(|_: Context| async { Ok("Shipping".to_owned()) })
            .key("shipping")
            .persist_collapsed(true),
        Section::new("Notes")
            .persist_collapsed(true)
            .persist_collapsed(false),
    ])])])
    .create()
    .boot()
    .await
    .expect("keyed and non-persisting sections boot");
}

#[laravel::test]
async fn schema_values_and_typed_shorthand_boot_without_running_schema_callbacks() {
    let fields = Schema::new([TextInput::new("name")]).columns(2);
    let dynamic = Section::new("Dynamic")
        .schema([TextInput::new("replaced")])
        .schema(|_: Context| async {
            Err::<Schema, _>(laravel::Error::msg(
                "schema callbacks must not execute at startup",
            ))
        });
    let vector_dynamic = CustomComponent::new("card", ()).schema(|_: Context| async {
        Err::<Vec<Component>, _>(laravel::Error::msg(
            "vector schema callbacks must not execute at startup",
        ))
    });
    common::configure([Panel::new("admin").pages([
        Page::new("settings").content(
            Schema::new((
                Form::new("first").schema(fields.clone()),
                Form::new("second").schema((
                    Repeater::new("items").schema(fields),
                    dynamic,
                    vector_dynamic,
                    Section::new("Fixed again")
                        .schema(|_: Context| async {
                            Err::<Schema, _>(laravel::Error::msg(
                                "replaced callbacks must not execute",
                            ))
                        })
                        .schema(vec![TextInput::new("fixed")]),
                )),
            ))
            .columns(2),
        ),
        Page::new("vector").content(vec![Form::new("third").schema([TextInput::new("name")])]),
        Page::new("empty-text").content([Text::new("Summary").schema(Schema::default())]),
    ])])
    .create()
    .boot()
    .await
    .expect("fixed schema wrappers preserve startup traversal and callbacks stay lazy");
}

#[laravel::test]
async fn a_misconfigured_panel_reports_every_problem_once_with_its_location() {
    let settings = Form::new("settings").schema([
        Component::from(
            Select::new("owner")
                .searchable(true)
                .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) })),
        ),
        Select::new("city")
            .live(true)
            .partially_render_components_after_state_updated(["country", "region"])
            .into(),
        TextInput::new("country").into(),
        CustomComponent::new("preview", json!({}))
            .key("owner")
            .into(),
        CustomComponent::new("preview", json!({}))
            .key("country")
            .method("refresh", |_: Context, _: IgnoredAny| async { Ok(()) })
            .into(),
        Select::new("tags").multiple(true).default("news").into(),
        TextInput::new("owner").into(),
        Select::new("status")
            .get_option_labels_using(|_, _| async { Ok(Vec::new()) })
            .into(),
        Select::new("narrow").options_limit(0).into(),
        Select::new("empty").multiple(true).max_items(0).into(),
        Select::new("crossed")
            .multiple(true)
            .min_items(3)
            .max_items(2)
            .into(),
        Select::new("dynamic")
            .search_debounce(when(
                state("city").is("Paris"),
                Duration::ZERO,
                Duration::from_secs(1),
            ))
            .into(),
        TextInput::new("phone").tel().tel_regex("(").into(),
        TextInput::new("trimmed")
            .trim(filament::expression::state("mode").is("on"))
            .into(),
        TextInput::new("pulse")
            .live_on_blur(state("mode").is("on"))
            .into(),
        TextInput::new("title").max_items_for_processing(5).into(),
        Repeater::new("members").max_items_for_processing(5).into(),
        Repeater::new("crew").delete_action(false).into(),
        Repeater::new("tangled").min_items(3).max_items(2).into(),
    ]);
    let error =
        boot_error(Panel::new("admin").pages([Page::new("settings").content([settings])])).await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings", form "settings", field "owner": a select must configure remote options() and get_option_labels_using() together; the label callback validates chosen values"#,
            r#"panel "admin", page "settings", form "settings", field "city": partially_render_components_after_state_updated() names "region", which isn't a component in the form"#,
            r#"panel "admin", page "settings", form "settings", field "status": a select must configure remote options() and get_option_labels_using() together; the label callback validates chosen values"#,
            r#"panel "admin", page "settings", form "settings", field "narrow": options_limit() must be a positive integer"#,
            r#"panel "admin", page "settings", form "settings", field "empty": its max_items() is 0; leave it unset for no maximum"#,
            r#"panel "admin", page "settings", form "settings", field "crossed": its min_items() is greater than its max_items()"#,
            r#"panel "admin", page "settings", form "settings", field "dynamic": search_debounce() takes a duration or a closure, not an expression"#,
            r#"panel "admin", page "settings", form "settings", field "phone": its tel_regex() isn't a valid pattern: unclosed group"#,
            r#"panel "admin", page "settings", form "settings", field "trimmed": trim() takes a fixed value or a closure, not an expression"#,
            r#"panel "admin", page "settings", form "settings", field "pulse": live(), live_on_blur() and live_debounce() take fixed values or closures, not expressions"#,
            r#"panel "admin", page "settings", form "settings", field "title": max_items_for_processing() only applies to a field with items, such as a repeater"#,
            r#"panel "admin", page "settings", form "settings", field "crew": its delete_action() is false, which can't remove the button; use deletable(false) to hide it, or true to restore the default"#,
            r#"panel "admin", page "settings", form "settings", field "tangled": its min_items() is greater than its max_items()"#,
            r#"panel "admin", page "settings": more than one component has the key "settings.owner", so give one of them another key()"#,
            r#"panel "admin", page "settings": more than one component has the key "settings.country", so give one of them another key()"#,
        ]
        .join("\n"),
    );
}

#[laravel::test]
async fn a_selects_problems_are_listed_in_order() {
    let settings = Form::new("settings").schema([Select::new("tags")
        .multiple(true)
        .default("news")
        .partially_render_components_after_state_updated(["country"])
        .searchable(true)
        .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))]);
    let error =
        boot_error(Panel::new("admin").pages([Page::new("settings").content([settings])])).await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings", form "settings", field "tags": a select must configure remote options() and get_option_labels_using() together; the label callback validates chosen values"#,
            r#"panel "admin", page "settings", form "settings", field "tags": partially_render_components_after_state_updated() names "country", which isn't a component in the form"#,
        ]
        .join("\n"),
    );
}

#[laravel::test]
async fn a_select_option_group_cannot_contain_a_group() {
    let settings =
        Form::new("settings").schema([Select::new("status").options([SelectOption::group(
            "Outer",
            [SelectOption::group("Inner", [("a", "A")])],
        )])]);
    let error =
        boot_error(Panel::new("admin").pages([Page::new("settings").content([settings])])).await;

    assert_eq!(
        error,
        r#"panel "admin", page "settings", form "settings", field "status": its options() has a group inside a group; groups cannot contain groups"#,
    );
}

#[laravel::test]
async fn a_repeated_slug_or_key_is_reported_once() {
    let form = || {
        Form::new("settings").schema([Select::new("owner")
            .searchable(true)
            .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))])
    };
    let page = move || Page::new("settings").content([form(), form()]);
    let error = boot_error(Panel::new("admin").pages([page(), page(), page()])).await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings", form "settings", field "owner": a select must configure remote options() and get_option_labels_using() together; the label callback validates chosen values"#,
            r#"panel "admin", page "settings": more than one component has the key "settings", so give one of them another key()"#,
            r#"panel "admin", page "settings": another page in the panel has the same slug"#,
        ]
        .join("\n"),
    );
}

#[laravel::test]
async fn two_panels_cannot_have_the_same_id() {
    let error = common::configure([Panel::new("admin"), Panel::new("admin").path("backend")])
        .create()
        .boot()
        .await
        .expect_err("booting fails")
        .to_string();

    assert!(
        error.ends_with(r#"panel "admin": another panel has the same ID"#),
        "{error}"
    );
}

#[laravel::test]
async fn a_component_with_methods_needs_a_key_that_addresses_only_it() {
    let greeter = |key: &str| -> Component {
        CustomComponent::new("greeter", json!({}))
            .key(key)
            .method("greet", |_, _: IgnoredAny| async { Ok(()) })
            .into()
    };
    let error = boot_error(Panel::new("admin").pages([Page::new("settings").content((
        greeter(""),
        // Outside the form, `city` doesn't clash with the form's city.
        greeter("city"),
        Form::new("settings").schema((
            Select::new("city"),
            Section::new("Inside").schema([greeter("city")]),
        )),
        greeter("settings.city"),
    ))]))
    .await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings": a "greeter" component has methods, so it needs key(), which addresses them"#,
            r#"panel "admin", page "settings": more than one component has the key "settings.city", so give one of them another key()"#,
        ]
        .join("\n"),
    );
}

#[laravel::test]
async fn derived_fields_require_their_own_path_and_cannot_be_collections() {
    let form = Form::new("settings").schema((
        TextInput::new("slug").key("preview"),
        TextInput::new("slug").derive_using(|_| async { Ok("slug") }),
        Repeater::new("lines")
            .schema([TextInput::new("name")])
            .derive_using(|_| async { Ok(json!([])) }),
    ));
    let error =
        boot_error(Panel::new("admin").pages([Page::new("settings").content([form])])).await;
    assert!(
        error.contains("a derived field needs its own state path"),
        "{error}"
    );
    assert!(
        error.contains("use derive_using() on fields inside an item"),
        "{error}"
    );
}

#[laravel::test]
async fn a_field_cant_hold_the_state_of_another() {
    let error =
        boot_error(
            Panel::new("admin").pages([Page::new("settings").content([Form::new("settings")
                .schema((
                    TextInput::new("address"),
                    Section::new("Address")
                        .key("billing")
                        .state_path("address")
                        .schema([TextInput::new("city")]),
                    // Fields with different keys may share a state path, and a path that only starts
                    // with another's text is its own.
                    TextInput::new("address_line"),
                    TextInput::new("city").key("other_city"),
                    TextInput::new("city"),
                ))])]),
        )
        .await;

    assert_eq!(
        error,
        r#"panel "admin", page "settings", form "settings", field "address": the field "address.city" is inside its state path, so their values would replace each other"#,
    );
}

#[laravel::test]
async fn a_form_without_a_key_is_reported() {
    let error =
        boot_error(Panel::new("admin").pages([
            Page::new("settings").content([Form::new("").schema([TextInput::new("name")])]),
        ]))
        .await;

    assert_eq!(
        error,
        r#"panel "admin", page "settings": a form needs a key"#
    );
}

#[laravel::test]
async fn forms_with_the_same_key_are_reported_once() {
    let form = || Form::new("settings").schema([TextInput::new("name")]);
    let error = boot_error(Panel::new("admin").pages([Page::new("settings").content([
        form(),
        form(),
        form(),
    ])]))
    .await;

    assert_eq!(
        error,
        r#"panel "admin", page "settings": more than one component has the key "settings", so give one of them another key()"#,
    );
}

#[laravel::test]
async fn a_simple_repeater_with_record_identity_is_reported() {
    let settings = Form::new("settings").schema([Repeater::new("emails")
        .simple(TextInput::new("email"))
        .record_identity(true)]);
    let error =
        boot_error(Panel::new("admin").pages([Page::new("settings").content([settings])])).await;

    assert_eq!(
        error,
        r#"panel "admin", page "settings", form "settings", field "emails": it has simple() with relationship() or record_identity(), which need items that are objects"#,
    );
}

#[laravel::test]
async fn text_entry_settings_the_server_resolves_reject_expressions() {
    let wide = || state("wide").is_true();
    for (entry, problem) in vec![
        (
            TextEntry::new("bio").line_clamp(when(wide(), 1_usize, 2)),
            "line_clamp() takes a count or a closure",
        ),
        (
            TextEntry::new("bio").prefix(when(wide(), "A", "B")),
            "prefix() takes text or a closure",
        ),
        (
            TextEntry::new("bio")
                .limit(10)
                .limit_end(when(wide(), "…", "...")),
            "limit_end() take values or closures",
        ),
        (
            TextEntry::new("at")
                .date()
                .date_format(when(wide(), "%Y".to_owned(), "%y".to_owned())),
            "date formats take text or a closure",
        ),
        (
            TextEntry::new("at").since_tooltip().timezone(when(
                wide(),
                "UTC".to_owned(),
                "Asia/Tokyo".to_owned(),
            )),
            "timezone() takes text or a closure",
        ),
        (
            TextEntry::new("price").money(when(wide(), "eur", "usd")),
            "money() takes text or a closure",
        ),
        (
            TextEntry::new("price")
                .numeric()
                .numeric_locale(when(wide(), "en", "de")),
            "numeric settings take values or closures",
        ),
        (
            TextEntry::new("price")
                .money("EUR")
                .money_locale(when(wide(), "en", "de")),
            "money settings take values or closures",
        ),
        (
            TextEntry::new("count").counts(when(wide(), "orders", "returns")),
            "a relationship summary takes names or closures",
        ),
        (
            TextEntry::new("total").sum("orders", when(wide(), "total", "price")),
            "a relationship summary takes names or closures",
        ),
    ] {
        let page = Page::new("settings").content(Schema::new([entry]));
        let error = boot_error(Panel::new("admin").pages([page])).await;
        assert!(error.contains(problem), "{error}");
    }

    let page =
        Page::new("settings").content(Schema::new([Section::new("Bio").schema(|_| async {
            Ok(vec![Component::from(TextEntry::new("bio").html(when(
                state("rich").is_true(),
                true,
                false,
            )))])
        })]));
    common::app([Panel::new("admin").pages([page])])
        .get(common::PAGE)
        .await
        .assert_server_error();
}
