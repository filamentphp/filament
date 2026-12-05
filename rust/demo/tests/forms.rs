use laravel::testing::prelude::*;

const SETTINGS: &str = "/admin/settings";
const FORM: &str = "/admin/settings/forms/settings";

#[laravel::test]
async fn a_form_renders_its_fields_with_their_values_and_options(app: Application) {
    app.get(SETTINGS)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.type", "form")
        .equals("page.schema.0.props.action", FORM)
        .has("page.schema.0.props.state.site_name")
        .equals("page.schema.0.schema.0.schema.0.type", "text-input")
        .equals(
            "page.schema.0.schema.1.schema.0.props.options.0",
            json!({ "value": "fr", "label": "France" }),
        )
        .equals("page.schema.0.schema.1.schema.1.props.dependsOn", json!(["country"]));
}

#[laravel::test]
async fn a_form_reports_each_invalid_field(app: Application) {
    app.post(FORM)
        .from(SETTINGS)
        .header("X-Inertia", "true")
        .json(json!({
            "site_name": "",
            "support_email": "not-an-email",
            "country": "fr",
            "city": "London",
            "owner": "99",
            "tags": ["news", "nope"],
        }))
        .await
        .assert_status(422)
        .assert_json_path("errors.site_name.0", "The site name field is required.")
        .assert_json_path(
            "errors.support_email.0",
            "The support email field must be a valid email address.",
        )
        .assert_json_path("errors.city.0", "The selected city is invalid.")
        .assert_json_path("errors.owner.0", "The selected owner is invalid.")
        .assert_json_path("errors.tags.0", "The selected tags is invalid.");
}

#[laravel::test]
async fn a_valid_submission_saves_and_shows_the_new_values(app: Application) {
    // Empty optional fields save as nothing, even though the app turns empty strings into `null`.
    app.post(FORM)
        .from(SETTINGS)
        .json(json!({
            "site_name": "Acme",
            "support_email": "",
            "country": "fr",
            "city": null,
            "owner": null,
            "tags": [],
        }))
        .await
        .assert_redirect_back();

    app.get(SETTINGS)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.support_email", json!(null));

    app.post(FORM)
        .from(SETTINGS)
        .json(json!({
            "site_name": "Acme",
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
        .equals("page.schema.0.props.state.site_name", "Acme")
        .equals("page.schema.0.props.state.support_email", "help@acme.test")
        .equals("page.schema.0.props.state.city", "London")
        .equals(
            "page.schema.0.schema.1.schema.1.props.options.0",
            json!({ "value": "Edinburgh", "label": "Edinburgh" }),
        )
        .equals(
            "page.schema.0.schema.2.schema.0.props.optionLabels",
            json!({ "3": "Grace Hopper" }),
        );
}

#[laravel::test]
async fn a_dependent_select_loads_options_for_the_current_values(app: Application) {
    app.post(format!("{FORM}/options"))
        .json(json!({ "field": "city", "state": { "country": "us" } }))
        .await
        .assert_ok()
        .assert_json_path("options.1", json!({ "value": "New York", "label": "New York" }));
}

#[laravel::test]
async fn a_select_searches_the_server(app: Application) {
    app.post(format!("{FORM}/options"))
        .json(json!({ "field": "owner", "search": "GRACE" }))
        .await
        .assert_ok()
        .assert_json_path("options", json!([{ "value": "3", "label": "Grace Hopper" }]));

    app.post(format!("{FORM}/options"))
        .json(json!({ "field": "nope" }))
        .await
        .assert_status(404);
}
