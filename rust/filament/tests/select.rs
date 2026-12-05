//! Selects: their options, labels, and rules.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use common::{FORM, PAGE, Submitted};
use filament::Context;
use filament::forms::{Form, Select, SelectOption};
use filament::schema::Component;
use laravel::testing::prelude::*;

fn cities(context: &Context) -> Vec<SelectOption> {
    match context.state().get_str("country").as_deref() {
        Some("fr") => vec![SelectOption::new("paris", "Paris")],
        Some("us") => vec![SelectOption::new("nyc", "New York")],
        _ => Vec::new(),
    }
}

#[laravel::test]
async fn a_select_sends_its_props_and_options() {
    let app = common::form_app(
        Form::make("settings")
            .fill_using(|_| async { Ok(json!({ "status": "draft" })) })
            .schema([Select::make("status")
                .placeholder("Pick one")
                .helper_text("")
                .searchable()
                .required()
                .options([
                    SelectOption::new("draft", "Draft"),
                    SelectOption::new("archived", "Archived").disabled(),
                ])]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0",
        json!({
            "type": "select",
            "key": "status",
            "props": {
                "name": "status",
                "afterStateUpdated": false,
                "label": "Status",
                "placeholder": "Pick one",
                "helperText": null,
                "required": true,
                "disabled": false,
                "multiple": false,
                "searchable": true,
                "searchesServer": false,
                "dependsOn": [],
                "options": [
                    { "value": "draft", "label": "Draft" },
                    { "value": "archived", "label": "Archived", "disabled": true },
                ],
                "optionLabels": { "draft": "Draft" },
            },
        }),
    );
}

#[laravel::test]
async fn a_select_accepts_only_its_enabled_options() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([Select::make("owner_id").options([
        SelectOption::new("draft", "Draft"),
        SelectOption::new("archived", "Archived").disabled(),
    ])]));

    for value in [json!("archived"), json!("other")] {
        app.post(FORM)
            .json(json!({ "owner_id": value }))
            .await
            .assert_status(422)
            .assert_json_path("errors.owner_id.0", "The selected owner id is invalid.");
    }

    app.post(FORM)
        .json(json!({ "owner_id": "draft" }))
        .await
        .assert_redirect();
    assert_eq!(submitted.get(), Some(json!({ "owner_id": "draft" })));
}

#[laravel::test]
async fn a_select_rejects_values_of_the_wrong_shape() {
    let app = common::form_app(Form::make("settings").schema([
        Component::from(Select::make("status").options([("1", "One")])),
        Select::make("tags").multiple().options([("1", "One")]).into(),
    ]));

    for (status, tags, invalid, valid) in [
        (json!(1), json!([]), "status", "tags"),
        (json!(["1"]), json!([]), "status", "tags"),
        (json!(null), json!("1"), "tags", "status"),
        (json!(null), json!([1]), "tags", "status"),
        (json!(null), json!(null), "tags", "status"),
    ] {
        app.post(FORM)
            .json(json!({ "status": status, "tags": tags }))
            .await
            .assert_status(422)
            .assert_invalid(&[invalid])
            .assert_valid(&[valid]);
    }
}

#[laravel::test]
async fn a_required_select_needs_a_choice() {
    let app = common::form_app(
        Form::make("settings").schema([
            Component::from(Select::make("status").required().options([("1", "One")])),
            Select::make("tags")
                .required()
                .multiple()
                .options([("1", "One")])
                .into(),
        ]),
    );

    app.post(FORM)
        .json(json!({ "status": null, "tags": [] }))
        .await
        .assert_status(422)
        .assert_json_path("errors.status.0", "The status field is required.")
        .assert_json_path("errors.tags.0", "The tags field is required.");
    app.post(FORM)
        .json(json!({ "status": "1", "tags": ["1"] }))
        .await
        .assert_redirect();
}

#[laravel::test]
async fn a_dependent_select_is_checked_against_a_disabled_fields_filled_value() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "country": "fr" })) })
            .schema([
                Component::from(
                    Select::make("country")
                        .options([("fr", "France"), ("us", "United States")])
                        .disabled(),
                ),
                Select::make("city")
                    .depends_on("country")
                    .options_using(|context: Context| async move { Ok(cities(&context)) })
                    .into(),
            ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.1.props.dependsOn", json!(["country"]))
        .equals(
            "page.schema.0.schema.1.props.options",
            json!([{ "value": "paris", "label": "Paris" }]),
        );

    // The request claims another country, which the user can't choose.
    app.post(FORM)
        .json(json!({ "country": "us", "city": "nyc" }))
        .await
        .assert_invalid(&["city"]);
    assert_eq!(submitted.get(), None);

    app.post(FORM)
        .json(json!({ "country": "us", "city": "paris" }))
        .await
        .assert_redirect();
    assert_eq!(submitted.get(), Some(json!({ "city": "paris" })));
}

/// A select of people that searches the server, counting its label lookups.
fn people(lookups: &Arc<AtomicUsize>) -> Select {
    let lookups = Arc::clone(lookups);

    Select::make("owners")
        .multiple()
        .search_using(|_, search: String| async move { Ok(vec![SelectOption::new("1", format!("Person {search}"))]) })
        .option_label_using(move |_, value: String| {
            lookups.fetch_add(1, Ordering::SeqCst);
            async move {
                Ok(value
                    .parse::<u32>()
                    .is_ok_and(|id| id < 1000)
                    .then(|| format!("Person {value}")))
            }
        })
}

#[laravel::test]
async fn a_select_that_searches_the_server_validates_and_labels_with_its_label_callback() {
    let lookups = Arc::new(AtomicUsize::new(0));
    let app = common::form_app(
        Form::make("settings")
            .fill_using(|_| async { Ok(json!({ "owners": [3, "nope"] })) })
            .schema([people(&lookups)]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.searchesServer", true)
        .equals("page.schema.0.schema.0.props.searchable", true)
        .equals("page.schema.0.schema.0.props.options", json!([]))
        .equals("page.schema.0.schema.0.props.optionLabels", json!({ "3": "Person 3" }));

    app.post(FORM)
        .json(json!({ "owners": ["1", "2"] }))
        .await
        .assert_redirect();
    app.post(FORM)
        .json(json!({ "owners": ["1", "5000"] }))
        .await
        .assert_status(422)
        .assert_json_path("errors.owners.0", "The selected owners is invalid.");
}

#[laravel::test]
async fn a_multiple_select_rejects_duplicates_and_stops_at_the_first_invalid_value() {
    let lookups = Arc::new(AtomicUsize::new(0));
    let app = common::form_app(Form::make("settings").schema([people(&lookups)]));

    app.post(FORM)
        .json(json!({ "owners": vec!["1"; 1000] }))
        .await
        .assert_invalid(&["owners"]);
    assert_eq!(lookups.load(Ordering::SeqCst), 0);

    let mut owners = vec![json!("1"), json!("5000")];
    owners.extend((2..1000).map(|id| json!(id.to_string())));
    app.post(FORM)
        .json(json!({ "owners": owners }))
        .await
        .assert_invalid(&["owners"]);
    assert_eq!(lookups.load(Ordering::SeqCst), 2);
}
