//! Selects: their options, labels, and rules.

mod common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use filament::expression::{state, when};
use filament::forms::{Form, Select, SelectOption, TextInput};
use filament::schemas::{Component, CustomComponent};
use filament::{Color, Context};
use laravel::testing::prelude::*;

use common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
async fn a_select_sends_its_props_and_options() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "status": "draft" })) })
            .schema([Select::new("status")
                .placeholder("Pick one")
                .helper_text("")
                .searchable(true)
                .required(true)
                .prefix("Status")
                .suffix_icon("heroicon-m-flag")
                .suffix_icon_color(Color::Success)
                .options([
                    SelectOption::new("draft", "Draft"),
                    SelectOption::new("archived", "Archived").disabled(true),
                ])]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0",
        json!({
            "type": "select",
            "key": "settings.status",
            "props": {
                "name": "status",
                "live": null,
                "label": "Status",
                "placeholder": "Pick one",
                "helperText": null,
                "required": true,
                "disabled": false,
                "multiple": false,
                "searchable": true,
                "searchesServer": false,
                "options": [
                    { "value": "draft", "label": "Draft" },
                    { "value": "archived", "label": "Archived", "disabled": true },
                ],
                "optionLabels": { "draft": "Draft" },
                "selectablePlaceholder": true,
                "noOptionsMessage": "No options available.",
                "noSearchResultsMessage": "No options match your search.",
                "searchPrompt": "Start typing to search",
                "searchingMessage": "Searching...",
                "searchDebounce": 1000,
                "optionsLimit": 50,
                "searchLabels": true,
                "searchValues": false,
                "wrapOptionLabels": true,
                "minItems": null,
                "maxItems": null,
                "maxItemsMessage": "Only :count can be selected.",
                "prefix": "Status",
                "suffix": null,
                "prefixIcon": null,
                "suffixIcon": "heroicon-m-flag",
                "prefixIconColor": "gray",
                "suffixIconColor": "success",
                "inlinePrefix": false,
                "inlineSuffix": false,
            },
        }),
    );
}

#[laravel::test]
async fn a_disabled_select_has_no_default_placeholder() {
    let app = common::form_app(
        Form::new("settings").schema([
            Select::new("status").options([("draft", "Draft")]),
            Select::new("locked")
                .disabled(true)
                .options([("draft", "Draft")]),
            Select::new("named").disabled(true).placeholder("Locked"),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.placeholder",
            json!("Select an option"),
        )
        .equals("page.schema.0.schema.1.props.placeholder", json!(null))
        .equals("page.schema.0.schema.2.props.placeholder", json!("Locked"));
}

#[laravel::test]
async fn a_selects_multiple_searchable_and_default_can_come_from_callbacks() {
    let submitted = Submitted::default();
    let team =
        |context: Context| async move { Ok(context.get_string("plan").as_deref() == Some("team")) };
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "plan": "team", "tags": "a" })) })
            .schema([
                Component::from(TextInput::new("plan").live(true)),
                Select::new("tags")
                    .options([("a", "A"), ("b", "B")])
                    .multiple(team)
                    .searchable(team)
                    .into(),
                Select::new("role")
                    .options([("editor", "Editor"), ("viewer", "Viewer")])
                    .default(|_| async { Ok("editor".to_owned()) })
                    .into(),
            ]),
    );

    // A filled value of the other shape becomes this one's.
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.tags", json!(["a"]))
        .equals("page.schema.0.props.state.role", json!("editor"))
        .equals("page.schema.0.schema.1.props.multiple", json!(true))
        .equals("page.schema.0.schema.1.props.searchable", json!(true));

    // When the plan changes, the browser gets the value in the new shape and the new props.
    let response = app
        .post(METHODS)
        .json(common::update(
            "plan",
            &json!({ "plan": "solo", "tags": ["b", "a"], "role": "viewer" }),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"], json!({ "tags": "b" }));
    assert_eq!(response["schema"][1]["props"]["multiple"], json!(false));
    assert_eq!(response["schema"][1]["props"]["searchable"], json!(false));

    app.post(METHODS)
        .json(common::submit(
            json!({ "plan": "team", "tags": "a", "role": "viewer" }),
        ))
        .await
        .assert_errors(&["tags"]);
    app.post(METHODS)
        .json(common::submit(
            json!({ "plan": "solo", "tags": "a", "role": "viewer" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "plan": "solo", "tags": "a", "role": "viewer" }))
    );
}

#[laravel::test]
async fn a_select_rejects_a_positive_search_debounce_below_one_millisecond() {
    let field =
        Select::new("owner").search_debounce(|_: Context| async { Ok(Duration::from_nanos(1)) });
    let app = common::form_app(Form::new("settings").schema([field]));

    app.get(PAGE).await.assert_status(500);
}

#[laravel::test]
async fn a_select_rejects_an_options_limit_below_one_from_a_closure() {
    let field = Select::new("owner").options_limit(|_: Context| async { Ok(0_u32) });
    let app = common::form_app(Form::new("settings").schema([field]));

    app.get(PAGE).await.assert_status(500);
}

#[laravel::test]
async fn an_empty_scalar_default_means_no_selection_in_the_current_mode() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "loaded": "" })) })
            .schema(vec![
                Select::new("fixed").default(""),
                Select::new("derived").default(|_| async { Ok(String::new()) }),
                Select::new("multiple").multiple(true).default(""),
                Select::new("loaded").default("draft"),
                Select::new("transformed")
                    .default("")
                    .fill_using(|_, value| async move {
                        Ok(if value == "" { json!("draft") } else { value })
                    }),
            ]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({ "fixed": null, "derived": null, "multiple": [], "loaded": "", "transformed": "draft" }),
    );
}

#[laravel::test]
async fn a_selects_conversion_and_default_read_earlier_fields_as_converted_or_defaulted() {
    let multiple =
        |context: Context| async move { Ok(context.get_string("plan").as_deref() == Some("1")) };
    let features = || {
        Select::new("features")
            .options([("a", "A"), ("b", "B")])
            .multiple(multiple)
    };
    let plan = || Select::new("plan").options([("1", "Pro"), ("2", "Solo")]);

    // A default the plan gets is what the features see.
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([plan().default("1").into(), Component::from(features())]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.features", json!([]))
        .equals("page.schema.0.schema.1.props.multiple", json!(true));

    // A browser that still holds a multiple select as `null` submits it empty.
    app.post(METHODS)
        .json(common::submit(json!({ "plan": "1", "features": null })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "plan": "1", "features": [] }))
    );

    // A filled number the plan converts to text is what the features see, so they keep both.
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "plan": 1, "features": ["a", "b"] })) })
            .schema([plan().into(), Component::from(features())]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.plan", json!("1"))
        .equals("page.schema.0.props.state.features", json!(["a", "b"]));
}

#[laravel::test]
async fn a_select_accepts_only_its_enabled_options() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([Select::new("owner_id").options([
        SelectOption::new("draft", "Draft"),
        SelectOption::new("archived", "Archived").disabled(true),
    ])]));

    for value in [json!("archived"), json!("other")] {
        app.post(METHODS)
            .json(common::submit(json!({ "owner_id": value })))
            .await
            .assert_ok()
            .assert_json_path("errors.owner_id", "The selected owner id is invalid.");
    }

    app.post(METHODS)
        .json(common::submit(json!({ "owner_id": "draft" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "owner_id": "draft" })));
}

#[laravel::test]
async fn a_select_sends_option_groups_and_validates_their_options_like_any_other() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([
            Component::from(
                Select::new("nested")
                    .options([
                        SelectOption::new("top", "Top"),
                        SelectOption::group(
                            "In process",
                            [("draft", "Draft"), ("review", "Review")],
                        ),
                    ])
                    .disable_option_when(
                        |_, value: String, _| async move { Ok(value == "review") },
                    ),
            ),
            Select::new("grouped")
                .options([SelectOption::group(
                    "Reviewed",
                    [
                        SelectOption::new("published", "Published"),
                        SelectOption::new("rejected", "Rejected").disabled(true),
                    ],
                )])
                .into(),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.options",
            json!([
                { "value": "top", "label": "Top" },
                {
                    "label": "In process",
                    "options": [
                        { "value": "draft", "label": "Draft" },
                        { "value": "review", "label": "Review", "disabled": true },
                    ],
                },
            ]),
        )
        .equals(
            "page.schema.0.schema.1.props.options.0.options.1",
            json!({ "value": "rejected", "label": "Rejected", "disabled": true }),
        );

    for invalid in ["review", "In process"] {
        app.post(METHODS)
            .json(common::submit(
                json!({ "nested": invalid, "grouped": "published" }),
            ))
            .await
            .assert_ok()
            .assert_json_path("errors.nested", "The selected nested is invalid.");
    }

    app.post(METHODS)
        .json(common::submit(
            json!({ "nested": "draft", "grouped": "rejected" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("errors.grouped", "The selected grouped is invalid.");

    app.post(METHODS)
        .json(common::submit(
            json!({ "nested": "draft", "grouped": "published" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "nested": "draft", "grouped": "published" }))
    );
}

#[test]
fn select_options_round_trip_through_json_as_options_and_groups() {
    let options = vec![
        SelectOption::new("top", "Top").disabled(true),
        SelectOption::group("Group", [("a", "A")]),
    ];
    let encoded = json!([
        { "value": "top", "label": "Top", "disabled": true },
        { "label": "Group", "options": [{ "value": "a", "label": "A" }] },
    ]);

    assert_eq!(serde_json::to_value(&options).expect("serializes"), encoded);
    assert_eq!(
        serde_json::from_value::<Vec<SelectOption>>(encoded).expect("deserializes"),
        options
    );
    assert!(serde_json::from_value::<SelectOption>(json!({ "label": "No value" })).is_err());
}

#[laravel::test]
async fn a_select_fails_to_render_options_from_a_closure_with_a_group_inside_a_group() {
    let field = Select::new("status").options(|_: Context| async {
        Ok(vec![SelectOption::group(
            "Outer",
            [SelectOption::group("Inner", [("a", "A")])],
        )])
    });
    let app = common::form_app(Form::new("settings").schema([field]));

    app.get(PAGE).await.assert_status(500);
}

#[laravel::test]
async fn a_select_rejects_values_of_the_wrong_shape() {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(Select::new("status").options([("1", "One")])),
            Select::new("tags")
                .multiple(true)
                .options([("1", "One")])
                .into(),
        ]),
    );

    for (status, tags, invalid, valid) in [
        (json!(1), json!([]), "status", "tags"),
        (json!(["1"]), json!([]), "status", "tags"),
        (json!(null), json!("1"), "tags", "status"),
        (json!(null), json!([1]), "tags", "status"),
    ] {
        app.post(METHODS)
            .json(common::submit(json!({ "status": status, "tags": tags })))
            .await
            .assert_errors(&[invalid])
            .assert_no_errors(&[valid]);
    }
}

#[laravel::test]
async fn a_required_select_needs_a_choice() {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(Select::new("status").required(true).options([("1", "One")])),
            Select::new("tags")
                .required(true)
                .multiple(true)
                .options([("1", "One")])
                .into(),
        ]),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "status": null, "tags": [] })))
        .await
        .assert_ok()
        .assert_json_path("errors.status", "The status field is required.")
        .assert_json_path("errors.tags", "The tags field is required.");
    app.post(METHODS)
        .json(common::submit(json!({ "status": "1", "tags": ["1"] })))
        .await
        .assert_submitted();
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
                    Select::new("country")
                        .options([("fr", "France"), ("us", "United States")])
                        .disabled(true),
                ),
                Select::new("city")
                    .options(|context: Context| async move { Ok(common::cities(&context)) })
                    .into(),
            ]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.1.props.options",
        json!([{ "value": "paris", "label": "Paris" }]),
    );

    // The request claims another country, which the user can't choose.
    app.post(METHODS)
        .json(common::submit(json!({ "country": "us", "city": "nyc" })))
        .await
        .assert_errors(&["city"]);
    assert_eq!(submitted.get(), None);

    app.post(METHODS)
        .json(common::submit(json!({ "country": "us", "city": "paris" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "city": "paris" })));
}

/// A select of people that searches the server, counting its label lookups.
fn people(lookups: &Arc<AtomicUsize>) -> Select {
    let lookups = Arc::clone(lookups);

    Select::new("owners")
        .multiple(true)
        .get_search_results_using(|_, search: String| async move {
            Ok(vec![SelectOption::new("1", format!("Person {search}"))])
        })
        .get_option_labels_using(move |_, values: Vec<String>| {
            lookups.fetch_add(1, Ordering::SeqCst);
            async move {
                Ok(values
                    .into_iter()
                    .filter(|value| value.parse::<u32>().is_ok_and(|id| id < 1000))
                    .map(|value| SelectOption::new(value.clone(), format!("Person {value}")))
                    .collect())
            }
        })
}

#[laravel::test]
async fn a_remote_select_uses_its_resolver_even_for_values_in_its_initial_options() {
    let lookups = Arc::new(AtomicUsize::new(0));
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "owners": [3, "nope"] })) })
            .schema([people(&lookups).options(when(
                state("owners").is_filled(),
                vec![
                    SelectOption::new("3", "Suggested"),
                    SelectOption::new("5000", "Unavailable"),
                ],
                Vec::new(),
            ))]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.searchesServer", true)
        .equals("page.schema.0.schema.0.props.searchable", true)
        .equals(
            "page.schema.0.schema.0.props.options",
            json!([
                { "value": "3", "label": "Suggested" },
                { "value": "5000", "label": "Unavailable" },
            ]),
        )
        .equals(
            "page.schema.0.schema.0.expressions.options.if.0",
            json!({ "filled": { "state": "owners" } }),
        )
        .equals(
            "page.schema.0.schema.0.props.optionLabels",
            json!({ "3": "Person 3", "nope": "nope" }),
        );

    app.post(METHODS)
        .json(common::submit(json!({ "owners": ["1", "2"] })))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({ "owners": ["1", "5000"] })))
        .await
        .assert_ok()
        .assert_json_path("errors.owners", "The selected owners is invalid.");
}

#[laravel::test]
async fn a_multiple_select_rejects_duplicates_and_bounds_resolution_batches() {
    let lookups = Arc::new(AtomicUsize::new(0));
    let app = common::form_app(Form::new("settings").schema([people(&lookups)]));

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.options", json!([]));
    app.post(METHODS)
        .json(common::submit(json!({ "owners": [] })))
        .await
        .assert_submitted();
    assert_eq!(lookups.load(Ordering::SeqCst), 0);

    app.post(METHODS)
        .json(common::submit(json!({ "owners": vec!["1"; 900] })))
        .await
        .assert_errors(&["owners"]);
    assert_eq!(lookups.load(Ordering::SeqCst), 0);

    let mut owners = vec![json!("1"), json!("5000")];
    owners.extend((2..100).map(|id| json!(id.to_string())));
    app.post(METHODS)
        .json(common::submit(json!({ "owners": owners })))
        .await
        .assert_errors(&["owners"]);
    assert_eq!(lookups.load(Ordering::SeqCst), 1);

    // It accepts as many values as it labels when it renders, and more fail without a lookup.
    lookups.store(0, Ordering::SeqCst);
    let owners: Vec<String> = (1..=101).map(|id| id.to_string()).collect();
    app.post(METHODS)
        .json(common::submit(json!({ "owners": owners[..100] })))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({ "owners": owners })))
        .await
        .assert_errors(&["owners"]);
    assert_eq!(lookups.load(Ordering::SeqCst), 1);

    // Rendering labels each value the browser holds once, and only the first ones.
    lookups.store(0, Ordering::SeqCst);
    let mut owners = vec![json!("1"); 500];
    owners.extend((2..400).map(|id| json!(id.to_string())));
    app.post(METHODS)
        .json(common::update("owners", &json!({ "owners": owners })))
        .await
        .assert_ok();
    assert_eq!(lookups.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn an_empty_single_select_submits_null() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([Select::new("status").options([("draft", "Draft")])]),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "status": "" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "status": null })));
}

#[laravel::test]
async fn each_callback_gets_its_own_copy_of_the_state() {
    let seen = Arc::new(Mutex::new(Vec::<String>::new()));
    let vandal = |seen: Arc<Mutex<Vec<String>>>| {
        move |context: Context| {
            seen.lock()
                .expect("lock")
                .push(context.get_string("country").unwrap_or_default());
            context.set("country", "changed");
            async { Ok(vec![SelectOption::new("a", "A")]) }
        }
    };
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "country": "fr", "first": "a", "second": "a" })) })
            .schema([
                Component::from(TextInput::new("country")),
                CustomComponent::new("vandal", |context: Context| async move {
                    context.set("country", "changed");
                    Ok(())
                })
                .into(),
                Select::new("first")
                    .options(vandal(Arc::clone(&seen)))
                    .into(),
                Select::new("second")
                    .options(vandal(Arc::clone(&seen)))
                    .into(),
            ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.country", json!("fr"));
    app.post(METHODS)
        .json(common::submit(
            json!({ "country": "fr", "first": "a", "second": "a" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().expect("submitted")["country"], "fr");

    let seen = seen.lock().expect("lock");
    assert!(
        !seen.is_empty() && seen.iter().all(|country| country == "fr"),
        "{seen:?}"
    );
}
