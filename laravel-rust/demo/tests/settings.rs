mod common;

use laravel::testing::prelude::*;
use serde_json::Value;

const SETTINGS: &str = "/admin/settings";
const METHODS: &str = SETTINGS;

/// The body of a request that submits the settings form with `state`.
fn submit(state: &Value) -> Value {
    json!({ "component": "settings", "method": "submit", "state": state })
}

#[laravel::test]
async fn the_settings_start_with_their_defaults(app: Application) {
    let app = common::as_admin(&app).await;
    app.get(SETTINGS)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.type", "presence")
        .equals("page.schema.0.props.state.site_name", "Filament Demo")
        .equals(
            "page.schema.0.props.state.keywords",
            json!(["admin", "laravel"]),
        )
        .equals("page.schema.0.props.state.contact_by", "email")
        .equals("page.schema.0.props.state.mail_authentication", "password");
}

#[laravel::test]
async fn saved_settings_show_when_the_page_reloads(app: Application) {
    let app = common::as_admin(&app).await;
    app.post(METHODS)
        .json(submit(&json!({
            "site_name": " Acme ",
            "keywords": [" php ", "laravel"],
            "support_email": " help@acme.test ",
            "satisfaction": 4,
            "contact_by": "email",
            "contact": "hi@acme.test",
            "agency": "",
            "agency_contact": "",
            "country": "gb",
            "city": "London",
            "owner": "3",
            "tags": ["news", "guides"],
            "members": ["k1", "k2"],
            "members.k1.name": "Ada",
            "members.k1.role": "admin",
            "members.k1.links": ["l1"],
            "members.k1.links.l1.url": "https://ada.test",
            "members.k2.name": "Grace",
            "members.k2.role": null,
            "members.k2.links": [],
            "billing_type": "company",
            "company_name": "Acme Ltd",
            "vat_number": "",
            "mail_authentication": "token",
            "mail_secret": "not saved",
        })))
        .await
        .assert_ok()
        .assert_json_missing_path("errors")
        .assert_json_path("submitted.state.site_name", "Acme");

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({
                "site_name": "Acme",
                // Saved as `php,laravel`, the keywords split into their tags again.
                "keywords": ["php", "laravel"],
                "support_email": "help@acme.test",
                "satisfaction": 4,
                "contact_by": "email",
                "contact": "hi@acme.test",
                "agency": null,
                "agency_contact": null,
                "country": "gb",
                "city": "London",
                "owner": "3",
                "tags": ["news", "guides"],
                // Saved as a list, the members come back with the keys `0` and `1`.
                "members": ["0", "1"],
                "members.0.name": "Ada",
                "members.0.role": "admin",
                // So do the links inside them.
                "members.0.links": ["0"],
                "members.0.links.0.url": "https://ada.test",
                "members.1.name": "Grace",
                "members.1.role": null,
                "members.1.links": [],
                "billing_type": "company",
                "company_name": "Acme Ltd",
                "vat_number": null,
                // The secret isn't one of the settings, so it's never filled.
                "mail_authentication": "token",
                "mail_secret": "",
            }),
        )
        .equals(
            "page.schema.0.schema.6.schema.1.key",
            "settings.billing.company_name",
        )
        .equals(
            "page.schema.0.schema.4.schema.0.props.optionLabels",
            json!({ "3": "Grace Hopper" }),
        );

    app.post(METHODS)
        .json(submit(
            &json!({ "site_name": "Acme", "support_email": "", "contact_by": null, "country": "fr", "city": null, "owner": null, "tags": [] }),
        ))
        .await
        .assert_ok()
        .assert_json_missing_path("errors");

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.support_email", json!(null))
        .equals("page.schema.0.props.state.contact_by", json!(null))
        .equals("page.schema.0.props.state.city", json!(null));
}

#[laravel::test]
async fn invalid_settings_are_not_saved(app: Application) {
    let app = common::as_admin(&app).await;
    let response = app
        .post(METHODS)
        .json(submit(&json!({
            "site_name": "",
            "support_email": "not-an-email",
            "satisfaction": 9,
            "contact_by": null,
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

    assert_eq!(
        fields,
        [
            "site_name",
            "support_email",
            "satisfaction",
            "city",
            "owner",
            "tags"
        ]
    );

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.site_name", "Filament Demo");
}

#[laravel::test]
async fn changing_the_country_clears_the_city_and_renders_its_cities(app: Application) {
    let app = common::as_admin(&app).await;
    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "updated": ["country"],
            // The browser sends every field it holds.
            "state": {
                "site_name": "Filament Demo",
                "support_email": "",
                "keywords": ["admin", "laravel"],
                "satisfaction": null,
                "country": "us",
                "city": "Paris",
                "owner": null,
                "tags": [],
                "members": [],
                "billing_type": null,
                "contact_by": null,
                "contact": "",
                "agency": "",
                "agency_contact": "",
                "mail_authentication": "password",
                "mail_secret": "",
            },
        }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "city": null }))
        .assert_json_path(
            "schema.3.schema.1.props.options.1",
            json!({ "value": "New York", "label": "New York" }),
        );

    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": { "country": null, "satisfaction": null }, "updated": ["country"] }))
        .await
        .assert_ok()
        .assert_json_path("schema.3.schema.1.props.options", json!([]));
}

#[laravel::test]
async fn the_owner_is_searched_by_name(app: Application) {
    let app = common::as_admin(&app).await;
    app.post(METHODS)
        .json(json!({ "component": "settings.owner", "method": "search", "arguments": { "search": "GRACE" } }))
        .await
        .assert_ok()
        .assert_json_path("result", json!([{ "value": "3", "label": "Grace Hopper" }]));
}

#[laravel::test]
async fn a_member_is_added_and_the_billing_fields_follow_the_billing_type(app: Application) {
    let app = common::as_admin(&app).await;
    let state = json!({
        "site_name": "Filament Demo",
        "support_email": "",
        "keywords": ["admin", "laravel"],
        "satisfaction": null,
        "country": null,
        "city": null,
        "owner": null,
        "tags": [],
        "members": [],
        "billing_type": null,
        "contact_by": null,
        "contact": "",
        "agency": "",
        "agency_contact": "",
        "mail_authentication": "password",
        "mail_secret": "",
    });

    let response = app
        .post(METHODS)
        .json(json!({ "component": "settings.members", "method": "add", "arguments": {}, "state": state }))
        .await
        .assert_ok()
        .json();
    let key = response["state"]["members"][0]
        .as_str()
        .expect("the new member's key");
    assert_eq!(response["state"][format!("members.{key}.name")], "");

    let mut company = state.clone();
    company["billing_type"] = json!("company");
    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": company, "updated": ["billing_type"] }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "company_name": "", "vat_number": "" }))
        .assert_json_path("schema.6.schema.1.props.label", "Company name");
}
