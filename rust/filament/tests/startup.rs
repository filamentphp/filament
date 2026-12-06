//! The checks that stop an app with a misconfigured panel from starting.

mod common;

use filament::forms::{Form, Select, SelectOption, TextInput};
use filament::schema::Component;
use filament::{Page, Panel};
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
        Panel::make("admin").pages([Page::make("settings").schema([Form::make("settings").schema([
            Component::from(
                Select::make("country")
                    .options([("fr", "France")])
                    .live()
                    .partially_render_components_after_state_updated(["city", "preview"]),
            ),
            Select::make("city").into(),
            Component::new("preview", json!({})).key("preview"),
            Select::make("owner")
                .search_using(|_, _| async { Ok(Vec::<SelectOption>::new()) })
                .option_label_using(|_, _| async { Ok(None) })
                .into(),
        ])])]),
    ])
    .create()
    .boot()
    .await
    .expect("booting succeeds");
}

#[laravel::test]
async fn a_misconfigured_panel_reports_every_problem_once_with_its_location() {
    let settings = Form::make("settings").schema([
        Component::from(Select::make("owner").search_using(|_, _| async { Ok(Vec::<SelectOption>::new()) })),
        Select::make("city")
            .live()
            .partially_render_components_after_state_updated(["country", "region"])
            .into(),
        TextInput::make("country").into(),
        Component::new("preview", json!({})).key("owner"),
        Component::new("preview", json!({}))
            .key("country")
            .method("refresh", |_: filament::Context, _: serde::de::IgnoredAny| async {
                Ok(())
            }),
        Select::make("tags").multiple().default("news").into(),
        TextInput::make("owner").into(),
        Select::make("status")
            .option_label_using(|_, _| async { Ok(None) })
            .into(),
    ]);
    let error = boot_error(Panel::make("admin").pages([Page::make("settings").schema([settings])])).await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs option_label_using(), which labels and validates chosen values"#,
            r#"panel "admin", page "settings", form "settings", field "city": partially_render_components_after_state_updated() names "region", which isn't a component in the form"#,
            r#"panel "admin", page "settings", form "settings", field "tags": it has default(), which a multiple select doesn't support"#,
            r#"panel "admin", page "settings", form "settings", field "status": it has option_label_using() without search_using(), which is the only kind of select that uses it"#,
            r#"panel "admin", page "settings": more than one component has the key "settings.owner", so give one of them another key()"#,
            r#"panel "admin", page "settings": more than one component has the key "settings.country", so give one of them another key()"#,
        ]
        .join("\n"),
    );
}

#[laravel::test]
async fn a_selects_problems_are_listed_in_order() {
    let settings = Form::make("settings").schema([Select::make("tags")
        .multiple()
        .default("news")
        .partially_render_components_after_state_updated(["country"])
        .search_using(|_, _| async { Ok(Vec::<SelectOption>::new()) })]);
    let error = boot_error(Panel::make("admin").pages([Page::make("settings").schema([settings])])).await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings", form "settings", field "tags": it searches the server, so it needs option_label_using(), which labels and validates chosen values"#,
            r#"panel "admin", page "settings", form "settings", field "tags": it has default(), which a multiple select doesn't support"#,
            r#"panel "admin", page "settings", form "settings", field "tags": partially_render_components_after_state_updated() names "country", which isn't a component in the form"#,
        ]
        .join("\n"),
    );
}

#[laravel::test]
async fn a_repeated_slug_or_key_is_reported_once() {
    let form = || {
        Form::make("settings")
            .schema([Select::make("owner").search_using(|_, _| async { Ok(Vec::<SelectOption>::new()) })])
    };
    let page = move || Page::make("settings").schema([form(), form()]);
    let error = boot_error(Panel::make("admin").pages([page(), page(), page()])).await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs option_label_using(), which labels and validates chosen values"#,
            r#"panel "admin", page "settings": more than one component has the key "settings", so give one of them another key()"#,
            r#"panel "admin", page "settings": another page in the panel has the same slug"#,
        ]
        .join("\n"),
    );
}

#[laravel::test]
async fn a_component_with_methods_needs_a_key_that_addresses_only_it() {
    let greeter = |key: &str| {
        Component::new("greeter", serde_json::json!({}))
            .key(key)
            .method("greet", |_, _: serde::de::IgnoredAny| async { Ok(()) })
    };
    let error = boot_error(
        Panel::make("admin").pages([Page::make("settings").schema([
            greeter(""),
            // Outside the form, `city` doesn't clash with the form's city.
            greeter("city"),
            Form::make("settings")
                .schema([
                    Component::from(Select::make("city")),
                    filament::schema::Section::make("Inside")
                        .schema([greeter("city")])
                        .into(),
                ])
                .into(),
            greeter("settings.city"),
        ])]),
    )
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
async fn a_field_cant_hold_the_state_of_another() {
    let error = boot_error(
        Panel::make("admin").pages([Page::make("settings").schema([Form::make("settings").schema([
            Component::from(TextInput::make("address")),
            filament::schema::Section::make("Address")
                .key("billing")
                .state_path("address")
                .schema([TextInput::make("city")])
                .into(),
            // Fields with different keys may share a state path, and a path that only starts
            // with another's text is its own.
            TextInput::make("address_line").into(),
            TextInput::make("city").key("other_city").into(),
            TextInput::make("city").into(),
        ])])]),
    )
    .await;

    assert_eq!(
        error,
        r#"panel "admin", page "settings", form "settings", field "address": the field "address.city" is inside its state path, so their values would replace each other"#,
    );
}

#[laravel::test]
async fn a_form_needs_a_key_and_a_repeated_key_is_reported_once() {
    let error = boot_error(Panel::make("admin").pages([Page::make("settings").schema([
        Form::make("").schema([TextInput::make("name")]),
        Form::make("settings").schema([TextInput::make("name")]),
        Form::make("settings").schema([TextInput::make("name")]),
        Form::make("settings").schema([TextInput::make("name")]),
    ])]))
    .await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings": a "form" component has methods, so it needs key(), which addresses them"#,
            r#"panel "admin", page "settings": more than one component has the key "settings", so give one of them another key()"#,
        ]
        .join("\n"),
    );
}
