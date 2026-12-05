use laravel::testing::prelude::*;

const SETTINGS: &str = "/admin/settings";
const FORM: &str = "/admin/settings/forms/settings";
const OPTIONS: &str = "/admin/settings/forms/settings/options";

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
    app.post(FORM)
        .from(SETTINGS)
        .json(json!({
            "site_name": " Acme ",
            "support_email": " help@acme.test ",
            "country": "gb",
            "city": "London",
            "owner": "3",
            "tags": ["news", "guides"],
        }))
        .await
        .assert_redirect_back();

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

    app.post(FORM)
        .from(SETTINGS)
        .json(json!({ "site_name": "Acme", "support_email": "", "country": "fr", "city": null, "owner": null, "tags": [] }))
        .await
        .assert_redirect_back();

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.support_email", json!(null))
        .equals("page.schema.0.props.state.city", json!(null));
}

#[laravel::test]
async fn invalid_settings_are_not_saved(app: Application) {
    app.post(FORM)
        .from(SETTINGS)
        .json(json!({
            "site_name": "",
            "support_email": "not-an-email",
            "country": "fr",
            "city": "London",
            "owner": "99",
            "tags": ["news", "nope"],
        }))
        .await
        .assert_invalid(&["site_name", "support_email", "city", "owner", "tags"])
        .assert_valid(&["country"]);

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.site_name", "Filament Demo");
}

#[laravel::test]
async fn the_cities_follow_the_country(app: Application) {
    app.post(OPTIONS)
        .json(json!({ "field": "city", "state": { "country": "us" } }))
        .await
        .assert_ok()
        .assert_json_path("options.1", json!({ "value": "New York", "label": "New York" }));

    app.post(OPTIONS)
        .json(json!({ "field": "city", "state": { "country": null } }))
        .await
        .assert_ok()
        .assert_json_path("options", json!([]));
}

#[laravel::test]
async fn the_owner_is_searched_by_name(app: Application) {
    app.post(OPTIONS)
        .json(json!({ "field": "owner", "search": "GRACE" }))
        .await
        .assert_ok()
        .assert_json_path("options", json!([{ "value": "3", "label": "Grace Hopper" }]));
}
