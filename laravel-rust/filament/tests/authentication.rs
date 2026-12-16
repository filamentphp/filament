//! Session authentication, panel policies and the application's password broker.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use filament::auth::Registration;
use filament::forms::TextInput;
use filament::schemas::Text;
use filament::{Page, Panel};
use laravel::auth::ResetPasswordEmail;
use laravel::model::{Users, create, update};
use laravel::testing::prelude::*;
use laravel::{db, mail};
use serde_json::Value;

use user::User;

db::migrations!(fn migrations = "tests/fixtures/authentication");

fn app() -> Application {
    let create_user = |Registration {
                           name,
                           email,
                           password,
                       }| {
        create!(User {
            name,
            email,
            password
        })
    };

    common::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .login_page(|page| page.title(""))
                    .can_access_panel(|_: &User| true)
                    .can_access_panel(false)
                    .registration(create_user)
                    .password_reset(),
            );
            providers.add(
                Panel::new("projects")
                    .login::<User>()
                    .login_page(|page| {
                        page.form(|fields| fields.password(|password| password.revealable(false)))
                    })
                    .registration_page(|page| {
                        page.title("Join the team")
                            .header(|header| header.heading("Create an account").without_logo())
                            .form(|fields| fields.name(|name| name.label("Full name")))
                            .submit_action_label("Join")
                            .content(|header, form| (header, form.columns(2)))
                    })
                    .request_password_reset_page(|page| {
                        page.form(|fields| [fields.email.label("Account email")])
                    })
                    .reset_password_page(|page| {
                        page.header(|header| header.schema([Text::new("Choose a new password.")]))
                    })
                    .path("work")
                    .can_access_panel(false)
                    .can_access_panel(|user: &User| user.name == "Asha")
                    .registration(create_user)
                    .password_reset()
                    .pages([Page::new("dashboard"), Page::simple("welcome")]),
            );
        })
        .create()
}

fn registration() -> Value {
    json!({"name": "Asha", "email": "asha+projects@example.com", "password": "example password", "password_confirmation": "example password"})
}

#[laravel::test]
async fn login_requires_an_explicit_access_policy_and_its_own_routes() {
    let error = common::configure([])
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .login_page(|page| page.form(|fields| [fields.email, TextInput::new("email")]))
                    .pages([Page::new("login")]),
            );
        })
        .create()
        .boot()
        .await
        .expect_err("invalid configuration")
        .to_string();
    assert!(error.contains("can_access_panel()"), "{error}");
    assert!(error.contains("same slug"), "{error}");
    assert!(error.contains("form.email"), "{error}");
}

#[laravel::test]
async fn clearing_the_login_title_uses_the_page_fallback_for_the_heading_and_submit_button() {
    app()
        .get("/staff/login")
        .await
        .assert_inertia()
        .equals("authPage.title", "Login")
        .equals("authPage.schema.0.schema.0.schema.0.props.heading", "Login")
        .equals(
            "authPage.schema.0.schema.0.schema.1.props.submitActionLabel",
            "Login",
        );
}

#[laravel::test]
async fn account_schemas_use_the_final_panel_path_and_keep_independent_page_settings() {
    let app = app();
    app.get("/work/login")
        .await
        .assert_inertia()
        .equals("authPage.schema.0.type", "center")
        .equals("authPage.schema.0.props.maxWidth", "md")
        .equals("authPage.schema.0.schema.0.type", "section")
        .missing("authPage.methodsUrl")
        .equals(
            "authPage.schema.0.schema.0.schema.0.schema.1.props.url",
            "/work/register",
        )
        .equals(
            "authPage.schema.0.schema.0.schema.1.schema.1.props.revealable",
            false,
        )
        .equals(
            "authPage.schema.0.schema.0.schema.1.schema.1.schema.0.schema.0.props.url",
            "/work/password-reset/request",
        )
        .equals(
            "authPage.schema.0.schema.0.schema.1.props.state.remember",
            false,
        );
    app.get("/work/register")
        .await
        .assert_inertia()
        .equals("authPage.title", "Join the team")
        .equals("authPage.submitUrl", "/work/register")
        .equals("authPage.schema.0.props.heading", "Create an account")
        .missing("authPage.schema.0.props.logo")
        .equals("authPage.schema.0.schema.0.props.url", "/work/login")
        .equals("authPage.schema.1.props.submitActionLabel", "Join")
        .equals("authPage.schema.1.schemaLayout.columns.lg", 2)
        .equals("authPage.schema.1.schema.0.props.label", "Full name")
        .equals(
            "authPage.schema.1.schema.3.props.autocomplete",
            "new-password",
        );
    app.get("/work/password-reset/request")
        .await
        .assert_inertia()
        .equals(
            "authPage.schema.0.schema.0.schema.1.schema.0.props.label",
            "Account email",
        )
        .equals(
            "authPage.schema.0.schema.0.schema.1.props.submitActionLabel",
            "Send email",
        );
    app.get("/work/password-reset/reset")
        .await
        .assert_inertia()
        .equals(
            "authPage.schema.0.schema.0.schema.0.schema.0.props.content",
            "Choose a new password.",
        )
        .equals("authPage.schema.0.schema.0.schema.1.props.state.email", "")
        .equals(
            "authPage.schema.0.schema.0.schema.1.schema.0.props.readOnly",
            false,
        )
        .equals(
            "authPage.schema.0.schema.0.schema.1.schema.0.props.autofocus",
            true,
        );
}

#[laravel::test]
async fn registration_rolls_back_on_denial_and_rejects_duplicates() {
    let app = app();
    let mut weak = registration();
    weak["password"] = "short".into();
    weak["password_confirmation"] = "short".into();
    app.post("/work/register")
        .json(weak)
        .await
        .assert_invalid(&["password"]);
    app.post("/staff/register")
        .json(registration())
        .await
        .assert_forbidden()
        .assert_guest();
    app.assert_database_count("users", 0).await;
    app.post("/work/register")
        .json(registration())
        .await
        .assert_redirect_to("/work")
        .assert_authenticated();
    app.post("/work/register")
        .json(registration())
        .await
        .assert_invalid(&["email"])
        .assert_guest();
    app.assert_database_count("users", 1).await;
}

#[laravel::test]
async fn access_is_checked_before_login_and_on_each_request_including_uploads() {
    let app = app();
    app.post("/work/register")
        .json(registration())
        .await
        .assert_authenticated();
    let intended = "/work/dashboard?project=harbour&filters%5B%5D=open";
    let guest = app.get(intended).await;
    guest.assert_redirect_to("/work/login");
    let other = app.get("/staff/dashboard").with_cookies_from(&guest).await;
    other.assert_redirect_to("/staff/login");
    app.get("/work/dashboard")
        .header("accept", "application/json")
        .await
        .assert_unauthorized();
    let credentials = json!({"email": "asha+projects@example.com", "password": "example password", "remember": true});
    app.post("/staff/login")
        .json(credentials.clone())
        .await
        .assert_invalid(&["email"])
        .assert_guest()
        .assert_cookie_missing("remember_web");
    let signed_in = app
        .post("/work/login")
        .with_cookies_from(&other)
        .json(credentials)
        .await;
    signed_in
        .assert_redirect_to(intended)
        .assert_authenticated()
        .assert_cookie_present("remember_web");
    app.get("/staff/dashboard")
        .with_cookies_from(&signed_in)
        .await
        .assert_forbidden();
    app.get("/work/dashboard")
        .header("x-inertia", "true")
        .with_cookies_from(&signed_in)
        .await
        .assert_ok()
        .assert_json_path("encryptHistory", true)
        .assert_inertia()
        .equals("panel.logoutUrl", "/work/logout");
    app.scope(async || {
        let mut user = User::query().first().await.expect("query").expect("user");
        update!(user { name: "Ben" }).await.expect("change role");
    })
    .await;
    app.get("/work")
        .with_cookies_from(&signed_in)
        .await
        .assert_forbidden();
    app.get("/work/dashboard")
        .with_cookies_from(&signed_in)
        .await
        .assert_forbidden();
    app.get("/work/welcome")
        .with_cookies_from(&signed_in)
        .await
        .assert_forbidden();
    app.post("/work/welcome")
        .with_cookies_from(&signed_in)
        .json(json!({}))
        .await
        .assert_forbidden();
    app.post("/work/dashboard")
        .with_cookies_from(&signed_in)
        .json(json!({}))
        .await
        .assert_forbidden();
    app.post("/work/dashboard")
        .with_cookies_from(&signed_in)
        .header("X-Filament-Upload", "metadata")
        .json(json!({}))
        .await
        .assert_forbidden();
    app.post("/work/logout")
        .with_cookies_from(&signed_in)
        .await
        .assert_guest()
        .assert_redirect_to("/work/login")
        .assert_cookie_expired("remember_web");
}

#[laravel::test]
async fn login_limits_are_shared_by_address_and_ip_across_panels() {
    let app = app();
    for _ in 0..6 {
        app.post("/work/login")
            .json(json!({"email": "asha@example.com"}))
            .await
            .assert_unprocessable();
    }
    app.post("/staff/login")
        .json(json!({"email": "Asha@example.com"}))
        .await
        .assert_too_many_requests();
    app.post("/staff/login")
        .header("X-Inertia", "true")
        .from("/staff/login")
        .form([("email", "asha@example.com")])
        .await
        .assert_redirect_back_with_errors(&["rateLimit"]);
    app.post("/staff/login")
        .json(json!({"email": "ben@example.com"}))
        .await
        .assert_unprocessable();
}

#[laravel::test]
async fn reset_links_use_the_originating_panel_and_check_access_before_sending_and_resetting() {
    let app = app();
    let mail = app.scope(async || mail::fake()).await;
    app.post("/work/register")
        .json(registration())
        .await
        .assert_authenticated();
    let email = "asha+projects@example.com";
    app.post("/staff/password-reset/request")
        .form([("email", email)])
        .await
        .assert_redirect_to("/staff/password-reset/request");
    assert!(mail.queued::<ResetPasswordEmail>().is_empty());
    let sent = app
        .post("/work/password-reset/request")
        .form([("email", email)])
        .await;
    sent.assert_redirect_to("/work/password-reset/request");
    app.get("/work/password-reset/request")
        .with_cookies_from(&sent)
        .await
        .assert_inertia()
        .equals(
            "authPage.status",
            "If your account exists, we’ve emailed you a password reset link.",
        );
    let messages = mail.queued::<ResetPasswordEmail>();
    assert_eq!(messages.len(), 1);
    let link = messages[0].mailable();
    app.get(&link.url)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "authPage.schema.0.schema.0.schema.1.props.state.email",
            email,
        )
        .equals(
            "authPage.schema.0.schema.0.schema.1.schema.0.props.readOnly",
            true,
        )
        .equals(
            "authPage.schema.0.schema.0.schema.1.schema.1.props.autofocus",
            true,
        )
        .missing("authPage.schema.0.schema.0.schema.1.props.state.token")
        .equals("authPage.token", link.token.clone())
        .equals("authPage.submitUrl", "/work/password-reset/reset");
    app.post("/work/password-reset/reset")
        .json(json!({"email": email, "password": "short", "password_confirmation": "short", "token": link.token}))
        .await.assert_invalid(&["password"]);
    let input = json!({"email": email, "password": "new password", "password_confirmation": "new password", "token": link.token});
    app.post("/staff/password-reset/reset")
        .json(input.clone())
        .await
        .assert_forbidden();
    app.post("/work/password-reset/reset")
        .json(input.clone())
        .await
        .assert_redirect_to("/work/login")
        .assert_guest();
    app.post("/work/password-reset/reset")
        .json(input)
        .await
        .assert_invalid(&["email"]);
    app.post("/work/login")
        .json(json!({"email": email, "password": "new password"}))
        .await
        .assert_authenticated();
}
