mod common;

use laravel::testing::prelude::*;
use serde_json::Value;

fn submit(component: &str, state: Value) -> Value {
    json!({ "component": component, "method": "submit", "state": state })
}

#[laravel::test]
async fn the_two_billing_forms_keep_separate_session_data(app: Application) {
    let app = common::as_admin(&app).await;
    let sections = app.post("/admin/sections").json(submit("billing", json!({
        "presentation": "aside", "billing_email": "team@example.com", "reference": "TEAM-42",
    }))).await;
    sections
        .assert_ok()
        .assert_session_has("sections-billing.reference", "TEAM-42");

    let billing = app
        .post("/admin/billing")
        .with_cookies_from(&sections)
        .json(submit(
            "billing",
            json!({
                "plan": "annual", "company": "Acme", "email": "annual@example.com",
            }),
        ))
        .await;
    billing
        .assert_ok()
        .assert_session_has("billing.plan", "annual");

    app.get("/admin/billing")
        .with_cookies_from(&billing)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.plan", "annual");
    app.get("/admin/sections")
        .with_cookies_from(&billing)
        .await
        .assert_inertia()
        .equals("page.schema.3.props.state.presentation", "aside")
        .equals("page.schema.3.props.state.reference", "TEAM-42");
}

#[laravel::test]
async fn contact_changes_only_apply_to_the_current_session(app: Application) {
    let app = common::as_admin(&app).await;
    let contact =
        json!({"first_name": "Grace", "last_name": "Hopper", "email": "grace@example.com"});
    let saved = app
        .post("/admin/contact")
        .json(submit("contact", contact.clone()))
        .await;
    saved.assert_ok().assert_session_has("contact", &contact);
    app.get("/admin/contact")
        .with_cookies_from(&saved)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state", contact);
    app.get("/admin/contact")
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.email", "ada@example.com");
}

#[laravel::test]
async fn publishing_filters_reviewers_and_checks_the_city_and_topics_against_the_country(
    app: Application,
) {
    let app = common::as_admin(&app).await;
    app.get("/admin/publishing")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.state.topics",
            json!(["guides"]),
        )
        .equals(
            "page.schema.0.schema.0.schema.5.props.optionLabels",
            json!({ "1": "Ada Lovelace" }),
        );
    app.post("/admin/publishing")
        .json(json!({
            "component": "publishing.reviewer", "method": "search", "arguments": {"search": "TUR"},
        }))
        .await
        .assert_ok()
        .assert_json_path("result", json!([{"value": "2", "label": "Alan Turing"}]));

    let mut publication = json!({"status": "review", "visibility": "secret", "country": "fr", "city": "london", "topics": ["releases"], "reviewer": "2"});
    let invalid = app
        .post("/admin/publishing")
        .json(submit("publishing", publication.clone()))
        .await;
    let errors = invalid
        .assert_ok()
        .assert_session_missing("publication")
        .json();
    assert!(errors["errors"]["city"].is_string());
    assert!(errors["errors"]["topics"].is_string());
    assert!(errors["errors"]["visibility"].is_string());

    publication["visibility"] = json!("unlisted");
    publication["city"] = json!("lyon");
    publication["topics"] = json!(["news"]);
    app.post("/admin/publishing")
        .json(submit("publishing", publication.clone()))
        .await
        .assert_ok()
        .assert_session_has("publication", publication);
}

#[laravel::test]
async fn creating_and_renaming_a_reviewer_changes_only_this_sessions_options(app: Application) {
    let app = common::as_admin(&app).await;
    let reviewer_form = |name: &str| json!({"component":"form", "method":"submit", "arguments":{}, "state":{"name":name}});
    let create = app.post("/admin/publishing").json(json!({
        "component": "publishing.reviewer.@suffixActions.createOption", "method": "applySurface",
        "state": {"reviewer": "1"},
        "arguments": {"surface":"modal", "key":"modal", "request":reviewer_form("Katherine")},
    })).await;
    create
        .assert_ok()
        .assert_session_has("reviewers.4", "Katherine")
        .assert_session_missing("publication")
        .assert_json_path("state.reviewer", "4");

    let edit = app.post("/admin/publishing").with_cookies_from(&create).json(json!({
        "component": "publishing.reviewer.@suffixActions.editOption", "method": "applySurface",
        "state": {"reviewer": "4"},
        "arguments": {"surface":"modal", "key":"editOption:4", "request":reviewer_form("Katherine Johnson")},
    })).await;
    edit.assert_ok()
        .assert_session_has("reviewers.4", "Katherine Johnson")
        .assert_json_path(
            "schema.5.props.optionLabels",
            json!({"4":"Katherine Johnson"}),
        );
    let search = json!({
        "component": "publishing.reviewer", "method":"search", "arguments":{"search":"johnson"},
    });
    app.post("/admin/publishing")
        .with_cookies_from(&edit)
        .json(search.clone())
        .await
        .assert_ok()
        .assert_json_path(
            "result",
            json!([{"value":"4", "label":"Katherine Johnson"}]),
        );
    app.post("/admin/publishing")
        .json(search)
        .await
        .assert_ok()
        .assert_json_path("result", json!([]));
}

#[laravel::test]
async fn teams_save_their_members_as_nested_lists(app: Application) {
    let app = common::as_admin(&app).await;
    app.post("/admin/teams").json(submit("teams", json!({
        "teams": ["design"], "teams.design.name": "Design", "teams.design.members": ["grace"],
        "teams.design.members.grace.name": "Grace Hopper", "teams.design.members.grace.role": "member",
    }))).await.assert_ok().assert_session_has("workspace-teams.teams", json!([
        { "name": "Design", "members": [{ "name": "Grace Hopper", "role": "member" }] },
    ]));
}

#[laravel::test]
async fn the_site_address_follows_the_name_until_customized(app: Application) {
    let app = common::as_admin(&app).await;
    let rename = |slug: &str| {
        json!({
            "component": "settings", "method": "afterStateUpdated", "updated": ["site_name"],
            "old": {"site_name": "Acme Studio"},
            "state": {"site_name": "Acme Café", "slug": slug, "support_email": "help@example.com", "support_phone": ""},
        })
    };
    app.post("/admin/site")
        .json(rename("acme-studio"))
        .await
        .assert_ok()
        .assert_json_path("state.slug", "acme-cafe")
        .assert_json_path("schema.3.props.label", "Preview")
        .assert_json_path("schema.3.props.state", "Acme Café")
        .assert_json_path("schema.3.props.placeholder", "Your site")
        .assert_json_path("schema.3.expressions.state.entryState.0.state", "site_name")
        .assert_json_path(
            "schema.4.props.state",
            "Customers can contact you by email.",
        )
        .assert_json_path(
            "schema.4.props.placeholder",
            "Add a phone number so customers can reach you.",
        );
    app.post("/admin/site")
        .json(rename("custom"))
        .await
        .assert_ok()
        .assert_json_missing_path("state.slug");
}

#[laravel::test]
async fn site_settings_validate_the_name_and_address_and_allow_phone_only_support(
    app: Application,
) {
    let app = common::as_admin(&app).await;
    let settings = |name: &str, slug: &str| {
        submit(
            "settings",
            json!({
                "site_name": name, "slug": slug, "support_email": "", "support_phone": "1234567890",
            }),
        )
    };
    app.post("/admin/site")
        .json(settings("admin", "admin"))
        .await
        .assert_ok()
        .assert_json_path("errors.site_name", "Choose a name other than admin.")
        .assert_session_missing("site-settings");
    app.post("/admin/site")
        .json(settings("Studio", "bad--slug"))
        .await
        .assert_ok()
        .assert_json_path(
            "errors.slug",
            "Use lowercase letters, numbers and single dashes.",
        )
        .assert_session_missing("site-settings");
    let mut colored = settings("Studio", "studio");
    colored["state"]["brand_color"] = json!("blue");
    let invalid = app.post("/admin/site").json(colored.clone()).await;
    invalid.assert_ok().assert_session_missing("site-settings");
    assert!(invalid.json()["errors"]["brand_color"].is_string());
    colored["state"]["brand_color"] = json!("#16a34a");
    let saved = app.post("/admin/site").json(colored).await;
    saved
        .assert_ok()
        .assert_json_missing_path("errors")
        .assert_session_has("site-settings.brand_color", "#16a34a");
    app.get("/admin/site")
        .with_cookies_from(&saved)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.state.support_email",
            json!(null),
        )
        .equals(
            "page.schema.0.schema.0.props.state.support_phone",
            "1234567890",
        )
        .equals("page.schema.0.schema.0.props.state.brand_color", "#16a34a")
        .equals("page.schema.0.schema.0.schema.4.props.state", json!(null))
        .equals(
            "page.schema.0.schema.0.schema.4.props.placeholder",
            "Customers can contact you by phone.",
        );
}
