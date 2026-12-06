use laravel::testing::prelude::*;
use serde_json::Value;

const SETTINGS: &str = "/admin/settings";
const METHODS: &str = "/admin/settings/methods";

/// The body of a request that submits the settings form with `state`.
fn submit(state: &Value) -> Value {
    json!({ "component": "settings", "method": "submit", "state": state })
}

#[laravel::test]
async fn the_settings_start_with_the_site_name(app: Application) {
    app.get(SETTINGS)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.props.state.site_name", "Filament Demo");
}

#[laravel::test]
async fn saved_settings_show_when_the_page_reloads(app: Application) {
    app.post(METHODS)
        .json(submit(&json!({
            "site_name": " Acme ",
            "support_email": " help@acme.test ",
            "country": "gb",
            "city": "London",
            "owner": "3",
            "tags": ["news", "guides"],
        })))
        .await
        .assert_ok()
        .assert_json_missing_path("errors")
        .assert_json_path("saved.state.site_name", "Acme");

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({
                "site_name": "Acme",
                "support_email": "help@acme.test",
                "country": "gb",
                "city": "London",
                "owner": "3",
                "tags": ["news", "guides"],
            }),
        )
        .equals(
            "page.schema.0.schema.2.schema.0.props.optionLabels",
            json!({ "3": "Grace Hopper" }),
        );

    app.post(METHODS)
        .json(submit(
            &json!({ "site_name": "Acme", "support_email": "", "country": "fr", "city": null, "owner": null, "tags": [] }),
        ))
        .await
        .assert_ok()
        .assert_json_missing_path("errors");

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.support_email", json!(null))
        .equals("page.schema.0.props.state.city", json!(null));
}

#[laravel::test]
async fn invalid_settings_are_not_saved(app: Application) {
    let response = app
        .post(METHODS)
        .json(submit(&json!({
            "site_name": "",
            "support_email": "not-an-email",
            "country": "fr",
            "city": "London",
            "owner": "99",
            "tags": ["news", "nope"],
        })))
        .await
        .assert_ok()
        .json();
    let errors = response["errors"].as_object().expect("errors");
    let fields: Vec<&String> = errors.keys().collect();

    assert_eq!(fields, ["site_name", "support_email", "city", "owner", "tags"]);

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.site_name", "Filament Demo");
}

#[laravel::test]
async fn changing_the_country_clears_the_city_and_renders_its_cities(app: Application) {
    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "updated": ["country"],
            "state": { "country": "us", "city": "Paris" },
        }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "city": null }))
        .assert_json_path(
            "schema.1.schema.1.props.options.1",
            json!({ "value": "New York", "label": "New York" }),
        );

    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": { "country": null }, "updated": ["country"] }))
        .await
        .assert_ok()
        .assert_json_path("schema.1.schema.1.props.options", json!([]));
}

#[laravel::test]
async fn the_owner_is_searched_by_name(app: Application) {
    app.post(METHODS)
        .json(json!({ "component": "settings.owner", "method": "search", "arguments": { "search": "GRACE" } }))
        .await
        .assert_ok()
        .assert_json_path("result", json!([{ "value": "3", "label": "Grace Hopper" }]));
}
