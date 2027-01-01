//! Personal profiles, application sign-in and confirmation of email changes.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use std::future::ready;
use std::time::Duration;

use filament::actions::Action;
use filament::auth::{EmailChangeVerified, NoticeOfEmailChangeRequest, VerifyEmailChange};
use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;
use filament::schemas::Text;
use filament::{Context, HasTenants, Panel, Realtime, Subject};
use laravel::auth::{Access, Authenticatable, RememberToken, VerificationEmail};
use laravel::hash::PasswordHash;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{Users, create, model, update};
use laravel::testing::{TestResponse, prelude::*};
use laravel::{db, event, hash, mail};
use serde_json::Value;

use user::User;

db::migrations!(fn migrations = "tests/fixtures/authentication");

impl HasTenants<User> for User {
    fn get_tenants(&self, _: &str) -> impl Future<Output = laravel::Result<Vec<User>>> {
        ready(Ok(Vec::new()))
    }

    fn can_access_tenant(&self, _: &User) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(false))
    }
}

fn app() -> Application {
    user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
        .with_providers(|providers| {
            let columns = (User::name, User::email, User::email_verified_at);
            providers.add(
                Panel::new("workspace")
                    .login::<User>()
                    .can_access_panel(true)
                    .tenant::<User>()
                    .registration((User::name, User::email, User::password))
                    .profile(columns)
                    .simple_profile_page(false)
                    .email_change_verification(true),
            );
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .can_access_panel(true)
                    .profile(columns)
                    .profile_page(|page| {
                        page.form(|fields| {
                            (
                                fields.name,
                                fields.email,
                                fields.password,
                                fields.password_confirmation,
                                fields.current_password,
                                TextInput::new(User::timezone).required(true),
                            )
                        })
                    }),
            );
            providers.add(
                Panel::new("verified")
                    .login::<User>()
                    .can_access_panel(true)
                    .profile(columns)
                    .profile_page(|page| page.redirect_url("/verified/dashboard"))
                    .email_verification(),
            );
            providers.add(
                Panel::new("team")
                    .can_access_panel::<User>(|user: &User| user.membership == "member")
                    .profile(columns)
                    .simple_profile_page(false)
                    .user_menu_items([Action::profile().label("My account")])
                    .profile_page(|page| page.title("My details"))
                    .email_change_verification(|user: &User| user.newsletter)
                    .middleware(rollback),
            );
            providers.add(
                Panel::new("account")
                    .login::<User>()
                    .can_access_panel(true)
                    .profile(columns)
                    .email_change_verification(true)
                    .email_change_verification_route_prefix("/mail/")
                    .email_change_verification_route_slug("/confirm/")
                    .without_profile()
                    .profile(columns)
                    .email_change_verification(true),
            );
            providers.add(
                Panel::new("custom")
                    .can_access_panel::<User>(true)
                    .profile(columns)
                    .profile_page(|page| {
                        page.redirect_url(|context: Context| async move {
                            let user = context.subject::<User>()?.expect("saved account");
                            Ok(format!("/members/{}", user.name))
                        })
                        .form(|fields| {
                            fields
                                .email(|_| TextInput::new(User::email))
                                .password(|field| {
                                    field.submit_using(|_, _| async {
                                        Ok("a different password".into())
                                    })
                                })
                        })
                        .content(|_, form| {
                            (
                                form,
                                Form::new("settings").schema([TextInput::new("language")]),
                            )
                        })
                    }),
            );
        })
        .create()
}

#[middleware]
async fn rollback(request: Request, next: Next) -> laravel::Result<Response> {
    if request.header("x-roll-back").is_none() {
        return Ok(next.run(request).await);
    }
    db::transaction(async |_| {
        let response = next.run(request).await;
        assert!(response.status().is_redirection());
        Err(laravel::abort(409))
    })
    .await
}

async fn member(app: &Application, name: &str, email: &str) -> User {
    app.scope(async || {
        create!(User {
            name,
            email,
            password: "old password",
            email_verified_at: laravel::now(),
            timezone: "Europe/London"
        })
        .await
        .expect("member")
    })
    .await
}

async fn login(app: &Application) -> TestResponse {
    member(app, "Asha", "asha@example.com").await;
    sign_in(app, "asha@example.com").await
}

async fn sign_in(app: &Application, email: &str) -> TestResponse {
    let response = app
        .post("/staff/login")
        .json(json!({"email":email, "password":"old password"}))
        .await;
    response.assert_authenticated();
    response
}

async fn saved(app: &Application) -> User {
    app.scope(async || {
        User::query()
            .order_by(User::id.asc())
            .first_or_fail()
            .await
            .expect("user")
    })
    .await
}

async fn methods(app: &Application, login: &TestResponse, panel: &str) -> String {
    let page = app
        .get(format!("/{panel}/profile"))
        .with_cookies_from(login)
        .await;
    page.assert_ok()
        .assert_inertia()
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned()
}

fn input(email: &str) -> Value {
    json!({"name":"Jo", "timezone":"Asia/Tokyo", "email":email, "current_password":"old password"})
}

#[laravel::test]
async fn profile_page_access_is_rechecked_before_saving_and_showing_the_action() {
    let app = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(
                Panel::new("account")
                    .can_access_panel::<User>(true)
                    .profile((User::name, User::email, User::email_verified_at))
                    .profile_page(|page| {
                        page.authorize_access(|context: Context| async move {
                            let user = context.request().user::<User>().await?.unwrap();
                            Ok(if user.membership == "blocked" {
                                Access::deny_as_not_found()
                            } else {
                                Access::allow()
                            })
                        })
                    }),
            );
        })
        .create();
    let mut user = member(&app, "Asha", "asha@example.com").await;
    app.get("/account/dashboard")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.userMenu.before.0.key", "profile");
    let url = app
        .get("/account/profile")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned();

    user.membership = "blocked".to_owned();
    app.get("/account/dashboard")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.userMenu.before", json!([]));
    app.get("/account/profile")
        .acting_as(&user)
        .await
        .assert_not_found();
    app.post(url)
        .acting_as(&user)
        .header("X-Filament-Form", "form")
        .json(input(&user.email))
        .await
        .assert_not_found();
    assert_eq!(saved(&app).await.name, "Asha");
}

#[laravel::test]
async fn login_page_access_applies_to_get_and_submit_and_can_be_reset() {
    let app = user::configure([])
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .can_access_panel(true)
                    .login_page(|page| page.authorize_access(Access::deny_with_status(451))),
            );
            providers.add(
                Panel::new("team")
                    .login::<User>()
                    .can_access_panel(true)
                    .login_page(|page| {
                        page.authorize_access(Access::deny_as_not_found())
                            .without_authorize_access()
                    }),
            );
        })
        .create();
    app.get("/staff/login").await.assert_status(451);
    app.post("/staff/login")
        .json(json!({"email":"asha@example.com","password":"password"}))
        .await
        .assert_status(451);
    app.get("/team/login").await.assert_ok();
}

#[laravel::test]
async fn profiles_keep_the_full_layout_without_requiring_a_tenant() {
    let app = app();
    let login = login(&app).await;
    let response = app
        .get("/workspace/profile")
        .with_cookies_from(&login)
        .await;
    let page = response.assert_ok().assert_inertia();
    page.missing("page.simple")
        .equals("panel.navigation", json!([]))
        .equals("panel.userMenu.groups.0.0.props.url", "/workspace/logout")
        .equals(
            "page.schema.0.schema.0.props.state.email",
            "asha@example.com",
        );
    app.post(page.prop("page.methodsUrl").unwrap().as_str().unwrap())
        .with_cookies_from(&login)
        .json(json!({"name":"Jo", "email":"asha@example.com"}))
        .await
        .assert_redirect_to("/workspace/profile");
    assert_eq!(saved(&app).await.name, "Jo");
}

#[laravel::test]
async fn profile_methods_preserve_the_application_query_for_secondary_forms_and_subscriptions() {
    let app = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(Realtime::new());
            providers.add(
                Panel::new("team")
                    .can_access_panel::<User>(true)
                    .profile((User::name, User::email, User::email_verified_at))
                    .profile_page(|page| {
                        page.content(|_, form| {
                            let settings = Form::new("settings")
                                .subject(Subject::of::<User>().resolve_using(
                                    |context| async move {
                                        Ok(context.request().user::<User>().await?.unwrap())
                                    },
                                ))
                                .persistence(
                                    ModelPersistence::<User>::new()
                                        .authorize_using(|_, _| async { Ok(()) }),
                                )
                                .protect_against_conflicts(true)
                                .schema([TextInput::new(User::timezone)]);
                            let summary = Text::new(|context: Context| async move {
                                Ok(context
                                    .request()
                                    .uri()
                                    .query()
                                    .unwrap_or_default()
                                    .to_owned())
                            })
                            .key("summary")
                            .subject(json!({"id":1}))
                            .subject_key("summary.1")
                            .realtime(true);
                            (form, settings, summary)
                        })
                    }),
            );
        })
        .create();
    let user = member(&app, "Asha", "asha@example.com").await;
    let query = "tab=one%20two&filter=one&filter=two";
    let path = format!("/team/profile?{query}");
    let page = app
        .get(&path)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    assert!(url.starts_with(&format!("{path}&_filament=")));
    let props = page.prop("page.schema.1.props").unwrap();
    let mut refresh = common::call(
        "settings",
        "filament:refreshForm",
        json!({}),
        props["state"].clone(),
    );
    refresh["editBaseline"] = props["editBaseline"].clone();
    app.post(url)
        .acting_as(&user)
        .json(&refresh)
        .await
        .assert_ok()
        .assert_json_path("state.timezone", &user.timezone);
    let scope = page.prop("page.schema.2.realtime.scope").unwrap();
    app.post(url)
        .acting_as(&user)
        .json(common::call(
            "summary",
            "filament:refreshSubject",
            json!({"scope":scope}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.props.content", query);
    app.post(url)
        .acting_as(&user)
        .json(json!({"name":"Jo", "email":"asha@example.com"}))
        .await
        .assert_redirect_to(&path);
    app.post(url.replace("filter=one", "filter=other"))
        .acting_as(&user)
        .json(refresh)
        .await
        .assert_forbidden();
}

#[laravel::test]
async fn profiles_load_and_save_mapped_fields_and_keep_blank_passwords_unchanged() {
    let app = app();
    let login = login(&app).await;
    let hash = saved(&app).await.password;
    app.get("/staff/dashboard")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .equals("panel.userMenu.before.0.props.url", "/staff/profile")
        .equals("panel.userMenu.groups.0.0.props.url", "/staff/logout");
    let response = app.get("/staff/profile").with_cookies_from(&login).await;
    let page = response.assert_ok().assert_inertia();
    page.equals("page.simple", true)
        .equals("page.schema.0.schema.0.schema.0.props.logo", false)
        .equals("panel.navigation", json!([]))
        .equals("panel.userMenu.before", json!([]))
        .equals("panel.userMenu.groups.0.0.props.url", "/staff/logout");
    let state = page
        .prop("page.schema.0.schema.0.schema.1.props.state")
        .unwrap();
    assert_eq!(state["name"], "Asha");
    assert_eq!(state["original_email"], "asha@example.com");
    assert_eq!(state["timezone"], "Europe/London");
    assert!(state["password"].is_null());
    assert!(
        !page
            .prop("page")
            .unwrap()
            .to_string()
            .contains(hash.as_str())
    );
    let url = methods(&app, &login, "staff").await;
    page.equals("page.methodsUrl", url.as_str());
    let post = |body| {
        app.post(&url)
            .with_cookies_from(&login)
            .header("X-Filament-Form", "form")
            .json(body)
    };
    let mut data = json!({"name":"Jo", "timezone":"", "email":"asha@example.com", "password":"", "membership":"admin"});
    post(data.clone()).await.assert_invalid(&["timezone"]);
    assert_eq!(saved(&app).await.name, "Asha");
    data["timezone"] = "Asia/Tokyo".into();
    post(data.clone())
        .await
        .assert_redirect_to("/staff/profile");
    assert_eq!(
        common::notified(&app, &login, "/staff/profile").await,
        ["success: Saved"]
    );
    data.as_object_mut().unwrap().remove("password");
    post(data).await.assert_redirect_to("/staff/profile");
    let user = saved(&app).await;
    assert_eq!(user.name, "Jo");
    assert_eq!(user.timezone, "Asia/Tokyo");
    assert_eq!(user.membership, "member");
    assert_eq!(user.password, hash);
    assert!(user.email_verified_at.is_some());
}

#[laravel::test]
async fn application_sign_in_and_full_profiles_check_the_account_and_panel_on_every_request() {
    let app = app();
    app.get("/team/profile").await.assert_unauthorized();
    app.post("/team/profile")
        .json(json!({}))
        .await
        .assert_unauthorized();
    app.get("/staff/profile")
        .await
        .assert_redirect_to("/staff/login");
    let login = login(&app).await;
    app.get("/team/dashboard")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .equals("panel.userMenu.before.0.props.label", "My account");
    app.get("/team/profile")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .missing("page.simple")
        .equals("panel.userMenu.before", json!([]))
        .equals("page.title", "My details")
        .equals("panel.navigation.0.items.0.url", "/team/dashboard")
        .equals(
            "page.schema.0.schema.0.props.state.email",
            "asha@example.com",
        );
    let url = methods(&app, &login, "team").await;
    let other = member(&app, "Sam", "sam@example.com").await;
    app.post(&url)
        .acting_as(&other)
        .json(input("sam@example.com"))
        .await
        .assert_forbidden();
    for path in ["/team/profile".to_owned(), url.replace("/team/", "/staff/")] {
        app.post(path)
            .with_cookies_from(&login)
            .json(input("asha@example.com"))
            .await
            .assert_forbidden();
    }
    let mut member = saved(&app).await;
    app.scope(async || {
        update!(member {
            membership: "inactive"
        })
        .await
        .expect("revoke");
    })
    .await;
    app.post(url)
        .with_cookies_from(&login)
        .json(input("asha@example.com"))
        .await
        .assert_forbidden();
    assert_eq!(saved(&app).await.name, "Asha");
}

#[laravel::test]
async fn profile_saves_are_limited_to_five_per_minute_per_account_and_per_ip_across_panels() {
    let app = app();
    let login = login(&app).await;
    let url = methods(&app, &login, "team").await;
    for _ in 0..5 {
        app.post(&url)
            .with_cookies_from(&login)
            .with_ip([10, 0, 0, 1])
            .json(input("asha@example.com"))
            .await
            .assert_redirect_to("/team/profile");
    }
    let url = methods(&app, &login, "custom").await;
    let method = common::update("language", &json!({"language":"en"}));
    app.post(&url)
        .with_cookies_from(&login)
        .with_ip([10, 0, 0, 1])
        .json(method.clone())
        .await
        .assert_ok();
    app.post(&url)
        .with_cookies_from(&login)
        .with_ip([10, 0, 0, 1])
        .header("X-Filament-Upload", "metadata")
        .json(json!({"component":"form.missing"}))
        .await
        .assert_not_found();
    app.post(&url)
        .with_cookies_from(&login)
        .with_ip([10, 0, 0, 2])
        .header("X-Filament-Form", "form")
        .json(method)
        .await
        .assert_too_many_requests();

    let other = member(&app, "Sam", "sam@example.com").await;
    let session = sign_in(&app, &other.email).await;
    let other_url = methods(&app, &session, "staff").await;
    app.post(other_url)
        .with_cookies_from(&session)
        .with_ip([10, 0, 0, 1])
        .header("X-Inertia", "true")
        .from("/staff/profile")
        .form([("email", "sam@example.com")])
        .await
        .assert_redirect_back_with_errors(&["rateLimit"]);

    app.travel(Duration::from_secs(61));
    app.post(url)
        .with_cookies_from(&login)
        .with_ip([10, 0, 0, 1])
        .json(input("asha@example.com"))
        .await
        .assert_redirect_to("/members/Jo");
}

#[laravel::test]
async fn password_changes_require_the_current_and_confirmed_password_and_keep_the_session() {
    let app = app();
    let login = login(&app).await;
    let url = methods(&app, &login, "staff").await;
    let post = |body| app.post(&url).with_cookies_from(&login).json(body);
    let mut data = input("asha@example.com");
    data["password"] = "new password".into();
    data["current_password"] = "wrong".into();
    post(data.clone())
        .await
        .assert_invalid(&["current_password", "password_confirmation"]);
    data["current_password"] = "old password".into();
    data["password_confirmation"] = "mismatch".into();
    post(data.clone()).await.assert_invalid(&["password"]);
    data["password_confirmation"] = "new password".into();
    let custom = methods(&app, &login, "custom").await;
    app.post(custom)
        .with_cookies_from(&login)
        .json(data.clone())
        .await
        .assert_invalid(&["password"]);
    assert_eq!(saved(&app).await.name, "Asha");
    let response = post(data).await;
    response.assert_redirect_to("/staff/profile");
    app.get("/staff/profile")
        .with_cookies_from(&response)
        .await
        .assert_ok();
    let user = saved(&app).await;
    assert_eq!(user.name, "Jo");
    assert!(hash::check("new password", &user.password).await);
}

#[laravel::test]
async fn direct_address_changes_require_the_current_password_and_restart_verification() {
    let app = app();
    let login = login(&app).await;
    let mail = app.scope(async || mail::fake()).await;
    let url = methods(&app, &login, "verified").await;
    let mut data = input("jo@example.com");
    data["original_email"] = data["email"].clone();
    data.as_object_mut().unwrap().remove("current_password");
    app.post(&url)
        .with_cookies_from(&login)
        .json(data)
        .await
        .assert_invalid(&["current_password"]);
    assert!(saved(&app).await.email_verified_at.is_some());
    app.post(url)
        .with_cookies_from(&login)
        .json(input("jo@example.com"))
        .await
        .assert_redirect_to("/verified/email-verification/prompt");
    let user = saved(&app).await;
    assert_eq!(user.email, "jo@example.com");
    assert!(user.email_verified_at.is_none());
    mail.assert_queued_where::<VerificationEmail>(|mail| mail.has_to("jo@example.com"));
}

#[laravel::test]
async fn replacing_the_email_field_keeps_the_address_rules_on_profile_updates() {
    let app = app();
    let login = login(&app).await;
    let url = methods(&app, &login, "custom").await;
    let long = format!("{}@{}com", "a".repeat(64), "example.".repeat(24));
    for address in ["not an email", "Jo <jo@example.com>", &long] {
        app.post(&url)
            .with_cookies_from(&login)
            .json(input(address))
            .await
            .assert_invalid(&["email"]);
    }
    let user = saved(&app).await;
    assert_eq!(user.name, "Asha");
    assert_eq!(user.email, "asha@example.com");
}

#[laravel::test]
async fn verifying_the_original_address_during_submission_prevents_a_stale_profile_write() {
    let app = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .can_access_panel(true)
                    .profile((User::name, User::email, User::email_verified_at))
                    .profile_page(|page| {
                        page.form(|fields| {
                            fields.email(|field| {
                                field.submit_using(|_, value: Value| async move {
                                    let mut user = User::query().first_or_fail().await?;
                                    update!(user {
                                        email_verified_at: laravel::now()
                                    })
                                    .await?;
                                    Ok(value)
                                })
                            })
                        })
                    }),
            );
        })
        .create();
    let user = app
        .scope(async || {
            create!(User {
                name: "Asha",
                email: "asha@example.com",
                password: "old password"
            })
            .await
            .expect("unverified user")
        })
        .await;
    let login = sign_in(&app, &user.email).await;
    app.post(methods(&app, &login, "staff").await)
        .with_cookies_from(&login)
        .json(input("jo@example.com"))
        .await
        .assert_forbidden();
    let user = saved(&app).await;
    assert!(user.email_verified_at.is_some());
    assert_eq!(user.name, "Asha");
    assert_eq!(user.email, "asha@example.com");
}

#[laravel::test]
async fn a_profile_rejects_a_transformed_email_before_writing_other_fields() {
    let app = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .can_access_panel(true)
                    .profile((User::name, User::email, User::email_verified_at))
                    .profile_page(|page| {
                        page.form(|fields| {
                            fields.email(|field| {
                                field.submit_using(|_, _| async {
                                    Ok("different@example.com".into())
                                })
                            })
                        })
                    }),
            );
        })
        .create();
    let login = login(&app).await;
    app.post(methods(&app, &login, "staff").await)
        .with_cookies_from(&login)
        .json(input("new@example.com"))
        .await
        .assert_invalid(&["email"]);
    let user = saved(&app).await;
    assert_eq!(user.name, "Asha");
    assert_eq!(user.email, "asha@example.com");
}

async fn change(app: &Application, login: &TestResponse, panel: &str, email: &str) {
    let url = methods(app, login, panel).await;
    app.post(url)
        .with_cookies_from(login)
        .json(input(email))
        .await
        .assert_redirect_to(format!("/{panel}/profile"));
    assert_eq!(
        common::notified(app, login, &format!("/{panel}/profile")).await,
        ["success: Email address change request sent"]
    );
}

#[laravel::test]
async fn confirming_a_case_only_change_does_not_count_the_current_account_as_a_conflict() {
    let app = app();
    let login = login(&app).await;
    let mail = app.scope(async || mail::fake()).await;
    change(&app, &login, "team", "Asha@example.com").await;
    app.get(&mail.queued::<VerifyEmailChange>()[0].mailable().url)
        .with_cookies_from(&login)
        .await;
    assert_eq!(
        common::notified(&app, &login, "/team/profile").await,
        ["success: Email address changed"]
    );
    assert_eq!(saved(&app).await.email, "Asha@example.com");
}

#[laravel::test]
async fn only_the_latest_request_across_panels_can_commit_once_and_dispatch_the_verified_event() {
    let app = app();
    let login = login(&app).await;
    let (mail, events) = app.scope(async || (mail::fake(), event::fake())).await;
    change(&app, &login, "team", "first@example.com").await;
    change(&app, &login, "account", "next@example.com").await;
    let user = saved(&app).await;
    assert_eq!(user.name, "Jo");
    assert_eq!(user.email, "asha@example.com");
    let notices = mail.queued::<NoticeOfEmailChangeRequest>();
    let confirmations = mail.queued::<VerifyEmailChange>();
    assert_eq!((notices.len(), confirmations.len()), (2, 2));
    assert!(notices[1].has_to("asha@example.com"));
    assert!(confirmations[1].has_to("next@example.com"));
    let get = |link: &str| app.get(link).with_cookies_from(&login);
    for stale in [&notices[0].mailable().url, &confirmations[0].mailable().url] {
        get(stale).await;
        assert_eq!(
            common::notified(&app, &login, "/team/profile").await,
            ["danger: This email change is no longer pending."]
        );
    }
    let link = &confirmations[1].mailable().url;
    assert!(link.contains("/account/mail/confirm/"));
    assert!(!link.contains("next@example.com"));
    get(&format!("{link}&extra=1")).await.assert_forbidden();
    let other = member(&app, "Sam", "sam@example.com").await;
    app.get(link).acting_as(&other).await.assert_forbidden();
    get(link).await.assert_redirect_to("/account/profile");
    assert_eq!(
        common::notified(&app, &login, "/account/profile").await,
        ["success: Email address changed"]
    );
    for stale in [link, &notices[1].mailable().url] {
        get(stale).await;
        assert_eq!(
            common::notified(&app, &login, "/account/profile").await,
            ["danger: This email change is no longer pending."]
        );
    }
    let user = saved(&app).await;
    assert_eq!(user.email, "next@example.com");
    assert!(user.email_verified_at.is_some());
    events
        .assert_dispatched_times::<EmailChangeVerified<User>>(1)
        .assert_dispatched_where::<EmailChangeVerified<User>>(|event| {
            event.previous_email == "asha@example.com" && event.user.email == "next@example.com"
        });
}

#[laravel::test]
async fn blocking_expiring_or_taking_the_address_prevents_confirmation() {
    let app = app();
    let login = login(&app).await;
    let (mail, events) = app.scope(async || (mail::fake(), event::fake())).await;
    let get = |link: &str| app.get(link).with_cookies_from(&login);
    change(&app, &login, "team", "jo@example.com").await;
    get(&mail.queued::<NoticeOfEmailChangeRequest>()[0]
        .mailable()
        .url)
    .await;
    assert_eq!(
        common::popups(&app, &login, "/team/profile").await,
        json!([{
            "title": "Email address change blocked",
            "body": "You have successfully blocked an email address change attempt to jo@example.com. If you did not make the original request, please contact us immediately.",
            "status": "success",
            "persistent": true,
        }])
    );
    get(&mail.queued::<VerifyEmailChange>()[0].mailable().url).await;
    assert_eq!(
        common::notified(&app, &login, "/team/profile").await,
        ["danger: This email change is no longer pending."]
    );
    change(&app, &login, "team", "jo@example.com").await;
    member(&app, "Other", "jo@example.com").await;
    get(&mail.queued::<VerifyEmailChange>()[1].mailable().url).await;
    assert_eq!(
        common::notified(&app, &login, "/team/profile").await,
        ["danger: That email address is no longer available."]
    );
    change(&app, &login, "team", "expired@example.com").await;
    app.travel(Duration::from_secs(3601));
    get(&mail.queued::<VerifyEmailChange>()[2].mailable().url)
        .await
        .assert_forbidden();
    assert_eq!(saved(&app).await.email, "asha@example.com");
    events.assert_dispatched_times::<EmailChangeVerified<User>>(0);
}

#[laravel::test]
async fn confirmation_checks_access_the_verification_policy_and_the_original_address_again() {
    let app = app();
    let login = login(&app).await;
    let (mail, events) = app.scope(async || (mail::fake(), event::fake())).await;
    change(&app, &login, "team", "jo@example.com").await;
    let link = mail.queued::<VerifyEmailChange>()[0].mailable().url.clone();
    let mut user = saved(&app).await;
    app.scope(async || {
        update!(user {
            membership: "inactive"
        })
        .await
        .expect("revoke");
    })
    .await;
    app.get(&link)
        .with_cookies_from(&login)
        .await
        .assert_forbidden();
    app.scope(async || {
        update!(user {
            membership: "member",
            newsletter: false
        })
        .await
        .expect("change policy");
    })
    .await;
    app.get(&link)
        .with_cookies_from(&login)
        .await
        .assert_forbidden();
    app.scope(async || {
        update!(user {
            newsletter: true,
            email: "elsewhere@example.com"
        })
        .await
        .expect("change address");
    })
    .await;
    app.get(link).with_cookies_from(&login).await;
    assert_eq!(
        common::notified(&app, &login, "/team/profile").await,
        ["danger: This email change is no longer pending."]
    );
    assert_eq!(saved(&app).await.email, "elsewhere@example.com");
    events.assert_dispatched_times::<EmailChangeVerified<User>>(0);
}

#[laravel::test]
async fn name_changes_preserve_pending_links_and_redirect_using_the_saved_profile() {
    let app = app();
    let login = login(&app).await;
    let mail = app.scope(async || mail::fake()).await;
    change(&app, &login, "team", "pending@example.com").await;
    for (panel, name, destination) in [
        ("verified", "Tara", "/verified/dashboard"),
        ("custom", "Ali", "/members/Ali"),
    ] {
        let url = methods(&app, &login, panel).await;
        app.post(url)
            .with_cookies_from(&login)
            .json(json!({"name":name,"email":"asha@example.com"}))
            .await
            .assert_redirect_to(destination);
        assert_eq!(
            common::notified(&app, &login, &format!("/{panel}/profile")).await,
            ["success: Saved"]
        );
    }
    app.get(&mail.queued::<VerifyEmailChange>()[0].mailable().url)
        .with_cookies_from(&login)
        .await;
    assert_eq!(
        common::notified(&app, &login, "/team/profile").await,
        ["success: Email address changed"]
    );
    assert_eq!(saved(&app).await.email, "pending@example.com");
}

#[laravel::test]
async fn profiles_require_the_verification_column_even_when_panel_verification_is_off() {
    let error = user::configure([])
        .with_providers(|providers| {
            providers.add(
                Panel::new("account")
                    .can_access_panel::<User>(true)
                    .profile((User::name, User::email)),
            );
        })
        .create()
        .boot()
        .await
        .expect_err("missing verification column")
        .to_string();
    assert!(
        error.contains("profile()") && error.contains("email_verified_at"),
        "{error}"
    );
}

#[model]
#[derive(Authenticatable)]
struct Member {
    id: u64,
    name: String,
    email: String,
    #[serde(skip)]
    password: PasswordHash,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

#[laravel::test]
async fn profiles_accept_two_columns_when_the_model_does_not_track_verification() {
    common::configure([])
        .with_auth(|auth, _| {
            auth.session::<Users<Member>>();
        })
        .with_providers(|providers| {
            providers.add(
                Panel::new("account")
                    .can_access_panel::<Member>(true)
                    .profile((Member::name, Member::email)),
            );
        })
        .create()
        .boot()
        .await
        .expect("profile without email verification");
}

#[laravel::test]
async fn profile_links_and_redirects_reject_unsupported_configuration_at_boot() {
    let error = user::configure([])
        .with_providers(|providers| {
            providers.add(
                Panel::new("account")
                    .can_access_panel::<User>(true)
                    .profile((User::name, User::email, User::email_verified_at))
                    .user_menu_items([Action::profile().submit()])
                    .profile_page(|page| {
                        page.redirect_url(when(state("name").is_filled(), "/a", "/b"))
                    }),
            );
        })
        .create()
        .boot()
        .await
        .expect_err("unsupported profile settings")
        .to_string();
    assert!(error.contains("URL action"), "{error}");
    assert!(error.contains("redirect_url()"), "{error}");
}

#[laravel::test]
async fn disabling_a_profile_clears_its_customization_and_fixed_false_registers_no_routes() {
    let app = user::configure([])
        .with_migrations(migrations())
        .with_providers(|providers| {
            let columns = (User::name, User::email, User::email_verified_at);
            let panel = Panel::new("team")
                .can_access_panel::<User>(true)
                .profile(columns)
                .profile_page(|page| page.title("Old title").redirect_url("/old"))
                .email_change_verification(true)
                .without_profile();
            assert!(panel.profile_url().is_none());
            providers.add(
                panel
                    .profile(columns)
                    .email_change_verification(true)
                    .email_change_verification(false),
            );
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .can_access_panel(true)
                    .email_change_verification(false),
            );
            providers.add(
                Panel::new("callback")
                    .can_access_panel::<User>(true)
                    .profile(columns)
                    .profile_page(|page| {
                        page.title("Account")
                            .redirect_url("/old")
                            .without_redirect_url()
                    })
                    .email_change_verification(|_: &User| panic!("must not run during boot")),
            );
        })
        .create();
    app.get("/staff/profile").await.assert_not_found();
    app.get("/team/email-change-verification/verify/account/token")
        .await
        .assert_not_found();
    let login = login(&app).await;
    app.get("/team/dashboard")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .equals("panel.userMenu.before.0.props.label", "Profile");
    app.get("/team/profile")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .equals("page.title", "Profile");
    app.post(methods(&app, &login, "team").await)
        .with_cookies_from(&login)
        .json(input("asha@example.com"))
        .await
        .assert_redirect_to("/team/profile");
    app.get("/callback/dashboard")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .equals("panel.userMenu.before.0.props.label", "Account");
    app.get("/callback/profile")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .equals("page.title", "Account");
    app.post(methods(&app, &login, "callback").await)
        .with_cookies_from(&login)
        .json(input("asha@example.com"))
        .await
        .assert_redirect_to("/callback/profile");
}

#[laravel::test]
async fn a_late_email_collision_is_a_validation_error_without_partial_profile_changes() {
    let app = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .can_access_panel(true)
                    .profile((User::name, User::email, User::email_verified_at))
                    .profile_page(|page| {
                        page.form(|fields| {
                            fields.email(|field| {
                                field.submit_using(|_, value: Value| async move {
                                    create!(User {
                                        name: "Another",
                                        email: "jo@example.com",
                                        password: "old password"
                                    })
                                    .await?;
                                    Ok(value)
                                })
                            })
                        })
                    }),
            );
        })
        .create();
    let login = login(&app).await;
    app.post(methods(&app, &login, "staff").await)
        .with_cookies_from(&login)
        .json(input("jo@example.com"))
        .await
        .assert_invalid(&["email"]);
    let user = saved(&app).await;
    assert_eq!(user.email, "asha@example.com");
    assert_eq!(user.name, "Asha");
}

#[laravel::test]
async fn a_direct_change_on_another_panel_permanently_supersedes_a_pending_change() {
    let app = app();
    let login = login(&app).await;
    let (mail, events) = app.scope(async || (mail::fake(), event::fake())).await;
    change(&app, &login, "team", "pending@example.com").await;
    let url = methods(&app, &login, "staff").await;
    for email in ["other@example.com", "asha@example.com"] {
        app.post(&url)
            .with_cookies_from(&login)
            .json(input(email))
            .await
            .assert_redirect_to("/staff/profile");
        assert_eq!(
            common::notified(&app, &login, "/staff/profile").await,
            ["success: Saved"]
        );
        let user = saved(&app).await;
        assert_eq!(user.email, email);
        assert!(user.email_verified_at.is_none());
    }
    let verify = mail.queued::<VerifyEmailChange>();
    app.get(&verify[0].mailable().url)
        .with_cookies_from(&login)
        .await;
    assert_eq!(
        common::notified(&app, &login, "/team/profile").await,
        ["danger: This email change is no longer pending."]
    );
    assert_eq!(saved(&app).await.email, "asha@example.com");
    events.assert_dispatched_times::<EmailChangeVerified<User>>(0);
}

#[laravel::test]
async fn rolling_back_a_password_change_keeps_the_current_session_authenticated() {
    let app = app();
    let login = login(&app).await;
    let url = methods(&app, &login, "team").await;
    let mut body = input("asha@example.com");
    body["password"] = "changed password".into();
    body["password_confirmation"] = "changed password".into();
    let response = app
        .post(url)
        .with_cookies_from(&login)
        .header("x-roll-back", "1")
        .json(body)
        .await;
    response.assert_status(409);
    let user = saved(&app).await;
    assert!(hash::check("old password", &user.password).await);
    app.get("/team/profile")
        .with_cookies_from(&response)
        .await
        .assert_ok()
        .assert_authenticated_as(&user);
}

#[laravel::test]
async fn rolling_back_an_outer_transaction_discards_the_mails_or_confirmation_event() {
    let app = app();
    let login = login(&app).await;
    let (mail, events) = app.scope(async || (mail::fake(), event::fake())).await;
    let url = methods(&app, &login, "team").await;
    app.post(url)
        .with_cookies_from(&login)
        .header("x-roll-back", "1")
        .json(input("jo@example.com"))
        .await
        .assert_status(409);
    mail.assert_nothing_sent();
    assert_eq!(saved(&app).await.name, "Asha");
    change(&app, &login, "team", "jo@example.com").await;
    app.get(&mail.queued::<VerifyEmailChange>()[0].mailable().url)
        .with_cookies_from(&login)
        .header("x-roll-back", "1")
        .await
        .assert_status(409);
    assert_eq!(saved(&app).await.email, "asha@example.com");
    events.assert_dispatched_times::<EmailChangeVerified<User>>(0);
}
