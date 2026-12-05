//! The checks that stop an app with a misconfigured panel from starting.

mod common;

use filament::forms::{Form, Select, SelectOption, TextInput};
use filament::schema::Component;
use filament::{Page, Panel};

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
            Component::from(Select::make("country").options([("fr", "France")])),
            Select::make("city").depends_on("country").into(),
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
        Select::make("city").depends_on("country").depends_on("region").into(),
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
            r#"panel "admin", page "settings", form "settings", field "city": depends_on() names "country", which isn't a field in the form"#,
            r#"panel "admin", page "settings", form "settings", field "city": depends_on() names "region", which isn't a field in the form"#,
            r#"panel "admin", page "settings", form "settings", field "tags": it has default(), which a multiple select doesn't support"#,
            r#"panel "admin", page "settings", form "settings", field "owner": another field in the form has the same name"#,
            r#"panel "admin", page "settings", form "settings", field "status": it has option_label_using() without search_using(), which is the only kind of select that uses it"#,
        ]
        .join("\n"),
    );
}

#[laravel::test]
async fn a_selects_problems_are_listed_in_order() {
    let settings = Form::make("settings").schema([Select::make("tags")
        .multiple()
        .default("news")
        .depends_on("country")
        .search_using(|_, _| async { Ok(Vec::<SelectOption>::new()) })]);
    let error = boot_error(Panel::make("admin").pages([Page::make("settings").schema([settings])])).await;

    assert_eq!(
        error,
        [
            r#"panel "admin", page "settings", form "settings", field "tags": it searches the server, so it needs option_label_using(), which labels and validates chosen values"#,
            r#"panel "admin", page "settings", form "settings", field "tags": depends_on() names "country", which isn't a field in the form"#,
            r#"panel "admin", page "settings", form "settings", field "tags": it has default(), which a multiple select doesn't support"#,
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
            r#"panel "admin", page "settings", form "settings": another form on the page has the same key"#,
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
            r#"panel "admin", page "settings": more than one component has the address "settings.city""#,
        ]
        .join("\n"),
    );
}
