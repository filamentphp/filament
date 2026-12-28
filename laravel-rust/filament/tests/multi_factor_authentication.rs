//! The panel's browser gate and Laravel's session and credential lifecycle.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use std::future::ready;
use std::time::Duration;

use filament::auth::{
    AppAuthentication, EmailAuthentication, EmailCodeProvider, MultiFactorProviders,
    multi_factor_authentication_section,
};
use filament::{Context, Page, Panel};
use laravel::auth::{Authenticatable, TwoFactorCredentials};
use laravel::db;
use laravel::foundation::ApplicationBuilder;
use laravel::http::Request;
use laravel::model::{create, update};
use laravel::testing::{TestResponse, prelude::*};
use serde_json::Value;

use user::User;

db::migrations!(fn migrations = "tests/fixtures/authentication");

const SETUP: &str = "/staff/multi-factor-authentication/set-up";
const CHALLENGE: &str = "/staff/multi-factor-authentication/challenge";

fn configure() -> ApplicationBuilder {
    user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
}

fn panel() -> Panel<User> {
    Panel::new("staff")
        .login::<User>()
        .can_access_panel(|user: &User| user.name == "Asha")
        .profile((User::name, User::email, User::email_verified_at))
        .multi_factor_authentication(AppAuthentication::new().recoverable(true))
        .pages([Page::new("dashboard")])
}

fn app() -> Application {
    configure()
        .with_providers(|providers| {
            providers.add(
                panel().requires_multi_factor_authentication(|user: &User| {
                    user.membership == "member"
                }),
            );
            providers.add(
                Panel::new("strict")
                    .can_access_panel::<User>(true)
                    .multi_factor_authentication(AppAuthentication::new())
                    .pages([Page::new("dashboard")]),
            );
        })
        .create()
}

async fn enroll(app: &Application) -> laravel::Result<(User, TwoFactorCredentials)> {
    app.scope(async || {
        let credentials = TwoFactorCredentials::generate()?;
        let user = create!(User {
            name: "Asha",
            email: "asha@example.com",
            password: "password",
            two_factor: &credentials
        })
        .await?;
        Ok((user, credentials))
    })
    .await
}

async fn member(app: &Application) -> laravel::Result<User> {
    app.scope(async || {
        create!(User {
            name: "Asha",
            email: "asha@example.com",
            password: "password"
        })
        .await
    })
    .await
}

fn login() -> Value {
    json!({"email":"asha@example.com", "password":"password", "remember":true})
}

fn method(arguments: Value) -> Value {
    common::call(
        "multiFactorAuthentication",
        "authenticate",
        arguments,
        json!({}),
    )
}

fn challenge(provider: &str, code: &str) -> Value {
    method(json!({"operation":"challenge", "provider":provider, "code":code}))
}

fn manage_app(operation: &str, code: &str) -> Value {
    method(json!({"operation": operation, "provider": "app", "proof": "recovery", "code": code}))
}

#[laravel::test]
async fn setup_resolves_the_locale_and_password_visibility_during_the_request()
-> laravel::Result<()> {
    let app = configure()
        .with_env("APP_LOCALE", "ar")
        .with_providers(|providers| {
            providers.add(
                panel()
                    .requires_multi_factor_authentication(true)
                    .revealable_passwords(|context: Context| async move {
                        Ok(context.request().header("x-private").is_none())
                    }),
            );
        })
        .create();
    let user = member(&app).await?;
    app.get(SETUP)
        .acting_as(&user)
        .header("x-private", "true")
        .await
        .assert_inertia()
        .equals("page.title", "إعداد المصادقة الثنائية (2FA)")
        .equals(
            "page.schema.0.schema.0.schema.0.props.heading",
            "إعداد المصادقة الثنائية",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.props.revealablePasswords",
            false,
        );
    app.get(SETUP)
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.1.props.revealablePasswords",
            true,
        );
    app.post(SETUP)
        .acting_as(&user)
        .json(method(
            json!({"operation":"begin", "provider":"app", "password":"incorrect"}),
        ))
        .await
        .assert_invalid_messages(&[("password", "كلمة المرور الحالية غير صحيحة.")]);
    Ok(())
}

#[laravel::test]
async fn html_validation_redirects_cannot_flash_nested_passwords_or_codes() -> laravel::Result<()> {
    let app = configure()
        .with_providers(|providers| {
            providers.add(panel());
            providers.add(
                Panel::new("required")
                    .can_access_panel::<User>(true)
                    .multi_factor_authentication(AppAuthentication::new())
                    .requires_multi_factor_authentication(true),
            );
        })
        .create();
    let user = member(&app).await?;
    let profile = app.get("/staff/profile").acting_as(&user).await;
    let page = profile.assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    for target in [url, "/required/multi-factor-authentication/set-up"] {
        app.post(target)
            .acting_as(&user)
            .with_cookies_from(&profile)
            .json(method(json!({"operation":"begin", "provider":"app", "password":"incorrect", "code":"123456"})))
            .header("Accept", "text/html")
            .await
            .assert_status(406)
            .assert_session_missing("_old_input");
    }
    Ok(())
}

#[laravel::test]
async fn an_empty_provider_selection_hides_profile_management_and_blocks_direct_calls()
-> laravel::Result<()> {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                panel().multi_factor_authentication(|_: &User| MultiFactorProviders::default()),
            );
        })
        .create();
    let user = member(&app).await?;
    let profile = app.get("/staff/profile").acting_as(&user).await;
    let page = profile.assert_inertia();
    page.equals("page.schema.0.schema.1.hidden", true)
        .missing("page.schema.0.schema.1.schema");
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    app.post(url)
        .acting_as(&user)
        .with_cookies_from(&profile)
        .json(method(
            json!({"operation":"begin", "provider":"app", "password":"password"}),
        ))
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn replacing_providers_resets_the_requirement_and_keeps_custom_profile_management()
-> laravel::Result<()> {
    let app = configure()
        .with_providers(|providers| {
            let staff = panel()
                .multi_factor_authentication_route_prefix("security")
                .set_up_required_multi_factor_authentication_route_slug("enroll")
                .without_multi_factor_authentication()
                .requires_multi_factor_authentication(|_: &User| true)
                .multi_factor_authentication(|user: &User| {
                    if user.membership == "member" {
                        AppAuthentication::new().into()
                    } else {
                        MultiFactorProviders::default()
                    }
                })
                .profile_page(|page| {
                    page.content(|header, form| {
                        (header, form, multi_factor_authentication_section::<User>())
                    })
                });
            assert_eq!(
                staff
                    .set_up_required_multi_factor_authentication_url()
                    .as_deref(),
                Some("/staff/security/enroll")
            );
            providers.add(staff);
        })
        .create();
    let mut user = member(&app).await?;
    app.get("/staff/profile")
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("page.schema.2.schema.0.props.mode", "profile");
    app.scope(async || {
        update!(user {
            membership: "other"
        })
        .await
    })
    .await?;
    app.get("/staff/profile")
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("page.schema.2.hidden", true)
        .missing("page.schema.2.schema");
    Ok(())
}

#[laravel::test]
async fn enrollment_confirms_the_pending_key_and_only_shows_new_codes() -> laravel::Result<()> {
    let app = app();
    member(&app).await?;
    let guest = app.get("/staff/dashboard?filter=mine").await;
    let setup = app.get(SETUP).with_cookies_from(&guest).await;
    setup.assert_redirect_to("/staff/login");
    let login = app
        .post("/staff/login")
        .with_cookies_from(&setup)
        .json(login())
        .await;
    login.assert_authenticated().assert_redirect_to(SETUP);
    app.post("/staff/dashboard")
        .with_cookies_from(&login)
        .json(json!({}))
        .await
        .assert_forbidden();
    app.get(SETUP)
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.1.props.mode", "setup")
        .missing("page.schema.0.schema.0.schema.1.props.secret");
    let begin = app
        .post(SETUP)
        .with_cookies_from(&login)
        .json(method(
            json!({"operation":"begin", "provider":"app", "password":"password"}),
        ))
        .await;
    begin.assert_ok();
    assert!(
        begin.json()["result"]["qrCode"]
            .as_str()
            .unwrap()
            .starts_with("data:image/")
    );
    assert!(begin.json()["result"]["secret"].is_string());
    let confirm =
        method(json!({"operation":"confirm", "provider":"app", "code":begin.two_factor_code()}));
    let confirmed = app
        .post(SETUP)
        .with_cookies_from(&begin)
        .json(confirm)
        .await;
    confirmed
        .assert_ok()
        .assert_json_path("result.redirectUrl", "/staff/dashboard?filter=mine");
    let codes = confirmed.json()["result"]["recoveryCodes"].clone();
    assert_eq!(codes.as_array().unwrap().len(), 8);
    app.get("/strict/dashboard")
        .with_cookies_from(&confirmed)
        .await
        .assert_ok();
    let profile = app
        .get("/staff/profile")
        .with_cookies_from(&confirmed)
        .await;
    let page = profile.assert_ok().assert_inertia();
    page.equals("page.schema.0.props.maxWidth", "md")
        .missing("page.schema.1")
        .equals("page.schema.0.schema.1.schema.0.props.mode", "profile")
        .equals(
            "page.schema.0.schema.1.schema.0.props.providers.0.enabled",
            true,
        );
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let code = codes[0].as_str().unwrap();
    app.post(url)
        .with_cookies_from(&confirmed)
        .json(manage_app("view", code))
        .await
        .assert_forbidden();
    app.post(url)
        .with_cookies_from(&confirmed)
        .json(method(
            json!({"operation":"disable", "provider":"app", "password":"password"}),
        ))
        .await
        .assert_forbidden();
    let regenerate = app
        .post(url)
        .with_cookies_from(&confirmed)
        .json(manage_app("regenerate", code))
        .await;
    regenerate.assert_ok();
    let replacement = regenerate.json()["result"]["recoveryCodes"].clone();
    assert_ne!(codes, replacement);
    app.post(url)
        .with_cookies_from(&regenerate)
        .json(manage_app("disable", replacement[0].as_str().unwrap()))
        .await
        .assert_ok()
        .assert_json_path("result.redirectUrl", SETUP);
    Ok(())
}

#[laravel::test]
async fn an_unconfirmed_key_belongs_to_one_session_and_expires() -> laravel::Result<()> {
    let app = app();
    member(&app).await?;
    let session = app.post("/staff/login").json(login()).await;
    let other = app.post("/staff/login").json(login()).await;
    let begin = app
        .post(SETUP)
        .with_cookies_from(&session)
        .json(method(
            json!({"operation":"begin", "provider":"app", "password":"password"}),
        ))
        .await;
    let confirm =
        method(json!({"operation":"confirm", "provider":"app", "code":begin.two_factor_code()}));
    app.post(SETUP)
        .with_cookies_from(&other)
        .json(&confirm)
        .await
        .assert_forbidden();
    app.travel(Duration::from_secs(301));
    app.post(SETUP)
        .with_cookies_from(&begin)
        .json(confirm)
        .await
        .assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn a_panel_can_accept_recovery_without_allowing_replacement() -> laravel::Result<()> {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                panel()
                    .simple_profile_page(false)
                    .multi_factor_authentication(
                        AppAuthentication::new()
                            .recoverable(true)
                            .regenerable_recovery_codes(false),
                    ),
            );
        })
        .create();
    let (_, credentials) = enroll(&app).await?;
    let pending = app.post("/staff/login").json(login()).await;
    let signed_in = app
        .post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(challenge("recovery", &credentials.recovery_codes()[0]))
        .await;
    signed_in.assert_authenticated();
    let profile = app
        .get("/staff/profile")
        .with_cookies_from(&signed_in)
        .await;
    let page = profile.assert_inertia();
    page.equals(
        "page.schema.1.schema.0.props.regenerableRecoveryCodes",
        false,
    );
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    app.post(url)
        .with_cookies_from(&signed_in)
        .json(manage_app("regenerate", &credentials.recovery_codes()[1]))
        .await
        .assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn a_recovery_challenge_defers_remember_and_does_not_prove_an_app_code() -> laravel::Result<()>
{
    let app = app();
    let (user, credentials) = enroll(&app).await?;
    let guest = app.get("/staff/dashboard?filter=mine").await;
    let pending = app
        .post("/staff/login")
        .with_cookies_from(&guest)
        .json(login())
        .await;
    pending
        .assert_guest()
        .assert_redirect_to(CHALLENGE)
        .assert_cookie_missing("remember_web");
    app.get(CHALLENGE)
        .with_cookies_from(&pending)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.1.props.mode", "challenge");
    let code = &credentials.recovery_codes()[0];
    app.post(CHALLENGE)
        .json(challenge("recovery", code))
        .await
        .assert_unauthorized();
    app.post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(challenge("app", code))
        .await
        .assert_invalid(&["code"]);
    let signed_in = app
        .post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(challenge("recovery", code))
        .await;
    signed_in
        .assert_ok()
        .assert_authenticated_as(&user)
        .assert_cookie_present("remember_web")
        .assert_json_path("result.redirectUrl", "/staff/dashboard?filter=mine");
    app.get("/staff/dashboard")
        .with_cookies_from(&signed_in)
        .await
        .assert_ok();
    let strict = "/strict/multi-factor-authentication/challenge";
    app.get("/strict/dashboard")
        .with_cookies_from(&signed_in)
        .await
        .assert_redirect_to(strict);
    app.post("/strict/dashboard")
        .with_cookies_from(&signed_in)
        .json(json!({}))
        .await
        .assert_forbidden();
    app.post(strict)
        .with_cookies_from(&signed_in)
        .json(challenge("recovery", &credentials.recovery_codes()[1]))
        .await
        .assert_forbidden();
    app.post(strict)
        .with_cookies_from(&signed_in)
        .json(challenge("app", &credentials.current_code()))
        .await
        .assert_ok()
        .assert_json_path("result.redirectUrl", "/strict/dashboard");
    let pending = app.post("/staff/login").json(login()).await;
    app.post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(challenge("recovery", code))
        .await
        .assert_guest()
        .assert_invalid(&["code"]);
    Ok(())
}

#[laravel::test]
async fn a_challenge_expires_and_rechecks_access_and_credentials() -> laravel::Result<()> {
    let app = app();
    let (mut user, credentials) = enroll(&app).await?;
    let pending = app.post("/staff/login").json(login()).await;
    app.travel(Duration::from_secs(301));
    app.get(CHALLENGE)
        .with_cookies_from(&pending)
        .await
        .assert_unauthorized();
    let pending = app.post("/staff/login").json(login()).await;
    app.scope(async || update!(user { name: "Other" }).await)
        .await?;
    app.post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(challenge("recovery", &credentials.recovery_codes()[0]))
        .await
        .assert_forbidden()
        .assert_guest();
    app.scope(async || {
        update!(user {
            name: "Asha",
            password: "different"
        })
        .await
    })
    .await?;
    app.get(CHALLENGE)
        .with_cookies_from(&pending)
        .await
        .assert_unauthorized();
    Ok(())
}

#[laravel::test]
async fn required_setup_checks_verification_and_rejects_unavailable_methods() -> laravel::Result<()>
{
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                panel()
                    .requires_multi_factor_authentication(true)
                    .email_verification(),
            );
            providers.add(
                Panel::new("closed")
                    .can_access_panel::<User>(true)
                    .multi_factor_authentication(|_: &User| MultiFactorProviders::default())
                    .requires_multi_factor_authentication(true)
                    .pages([Page::new("dashboard")]),
            );
        })
        .create();
    let user = member(&app).await?;
    app.get(SETUP)
        .acting_as(&user)
        .await
        .assert_redirect_to("/staff/email-verification/prompt");
    app.post(SETUP)
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_forbidden();
    app.get("/closed/dashboard")
        .acting_as(&user)
        .await
        .assert_forbidden();
    let error = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("closed")
                    .can_access_panel::<User>(true)
                    .requires_multi_factor_authentication(true),
            );
        })
        .create()
        .boot()
        .await
        .expect_err("invalid configuration");
    assert!(
        error
            .to_string()
            .contains("needs a provider and a setup page")
    );
    Ok(())
}

struct EmailCodes;

impl EmailCodeProvider<User> for EmailCodes {
    fn is_enabled(&self, user: &User) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(user.email_authentication))
    }

    fn send(&self, request: &Request, user: &User) -> impl Future<Output = laravel::Result<()>> {
        ready(
            request
                .session()
                .map(|session| session.put("email-code", user.id)),
        )
    }

    async fn verify(&self, request: &Request, user: &User, code: &str) -> laravel::Result<bool> {
        let valid =
            code == "012345" && request.session()?.pull::<u64>("email-code") == Some(user.id);
        if valid && request.header("x-promote").is_some() {
            let mut user = user.clone();
            update!(user {
                membership: "admin"
            })
            .await?;
        }
        Ok(valid)
    }

    async fn enable(&self, user: &User) -> laravel::Result<()> {
        let mut user = user.clone();
        update!(user {
            email_authentication: true
        })
        .await?;
        Ok(())
    }

    async fn disable(&self, user: &User) -> laravel::Result<()> {
        let mut user = user.clone();
        update!(user {
            email_authentication: false
        })
        .await?;
        Ok(())
    }
}

async fn sign_in_by_email(app: &Application) -> TestResponse {
    let pending = app.post("/staff/login").json(login()).await;
    pending.assert_guest().assert_redirect_to(CHALLENGE);
    app.post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(method(json!({"operation":"send", "provider":"email"})))
        .await
        .assert_ok();
    let signed_in = app
        .post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(challenge("email", "012345"))
        .await;
    signed_in.assert_authenticated();
    signed_in
}

fn role_based_app() -> Application {
    configure()
        .with_services(|services| EmailAuthentication::register(services, EmailCodes))
        .with_providers(|providers| {
            providers.add(panel().multi_factor_authentication(
                |user: &User| -> MultiFactorProviders<User> {
                    if user.membership == "admin" {
                        AppAuthentication::new().into()
                    } else {
                        EmailAuthentication::new().into()
                    }
                },
            ));
        })
        .create()
}

#[laravel::test]
async fn email_confirmation_checks_the_role_after_the_service_consumes_the_code()
-> laravel::Result<()> {
    let app = role_based_app();
    member(&app).await?;
    let signed_in = app.post("/staff/login").json(login()).await;
    let profile = app
        .get("/staff/profile")
        .with_cookies_from(&signed_in)
        .await;
    let page = profile.assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let begin = app
        .post(url)
        .with_cookies_from(&signed_in)
        .json(method(
            json!({"operation":"begin", "provider":"email", "password":"password"}),
        ))
        .await;
    begin.assert_ok();
    app.post(url)
        .with_cookies_from(&begin)
        .header("x-promote", "true")
        .json(method(
            json!({"operation":"confirm", "provider":"email", "code":"012345"}),
        ))
        .await
        .assert_forbidden();
    let saved = app
        .scope(async || User::query().first_or_fail().await)
        .await?;
    assert_eq!(saved.membership, "admin");
    assert!(!saved.email_authentication);
    Ok(())
}

#[laravel::test]
async fn verification_required_after_enrollment_blocks_proof_and_recovery_codes()
-> laravel::Result<()> {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                panel()
                    .requires_multi_factor_authentication(true)
                    .email_verification()
                    .requires_email_verification(|user: &User| user.two_factor().is_some()),
            );
        })
        .create();
    member(&app).await?;
    let signed_in = app.post("/staff/login").json(login()).await;
    signed_in.assert_redirect_to(SETUP);
    let begin = app
        .post(SETUP)
        .with_cookies_from(&signed_in)
        .json(method(
            json!({"operation":"begin", "provider":"app", "password":"password"}),
        ))
        .await;
    let confirmed = app
        .post(SETUP)
        .with_cookies_from(&begin)
        .json(method(
            json!({"operation":"confirm", "provider":"app", "code":begin.two_factor_code()}),
        ))
        .await;
    confirmed
        .assert_forbidden()
        .assert_session_missing("filament.multiFactorProof");
    app.get("/staff/dashboard")
        .with_cookies_from(&confirmed)
        .await
        .assert_redirect_to("/staff/email-verification/prompt");
    Ok(())
}

#[laravel::test]
async fn changing_roles_cannot_hide_enrollment_on_a_single_dynamic_panel() -> laravel::Result<()> {
    let app = role_based_app();
    let user = member(&app).await?;
    app.scope(async || EmailCodes.enable(&user).await).await?;
    let pending = app.post("/staff/login").json(login()).await;
    pending.assert_guest().assert_redirect_to(CHALLENGE);
    let signed_in = sign_in_by_email(&app).await;
    let profile = app
        .get("/staff/profile")
        .with_cookies_from(&signed_in)
        .await;
    let page = profile.assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    app.post(url)
        .with_cookies_from(&signed_in)
        .json(method(json!({"operation":"send", "provider":"email"})))
        .await
        .assert_ok();
    app.post(url)
        .with_cookies_from(&signed_in)
        .header("x-promote", "true")
        .json(method(json!({
            "operation":"disable", "provider":"email", "proof":"email", "code":"012345"
        })))
        .await
        .assert_forbidden();
    let user = app
        .scope(async || User::query().first_or_fail().await)
        .await?;
    assert_eq!(user.membership, "admin");
    assert!(user.email_authentication);
    app.post("/staff/login")
        .json(login())
        .await
        .assert_forbidden()
        .assert_guest();
    app.get(CHALLENGE)
        .with_cookies_from(&pending)
        .await
        .assert_forbidden();
    for url in ["/staff/dashboard", "/staff/profile", SETUP] {
        app.get(url).acting_as(&user).await.assert_forbidden();
    }
    app.post(SETUP)
        .acting_as(&user)
        .json(method(json!({
            "operation":"begin", "provider":"app", "password":"password"
        })))
        .await
        .assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn management_rechecks_the_recovery_policy_after_consuming_proof() -> laravel::Result<()> {
    let app = configure()
        .with_services(|services| EmailAuthentication::register(services, EmailCodes))
        .with_providers(|providers| {
            providers.add(panel().multi_factor_authentication(|user: &User| {
                (
                    AppAuthentication::new()
                        .recoverable(true)
                        .regenerable_recovery_codes(user.membership != "admin"),
                    EmailAuthentication::new(),
                )
            }));
        })
        .create();
    let (user, credentials) = enroll(&app).await?;
    app.scope(async || EmailCodes.enable(&user).await).await?;
    let signed_in = sign_in_by_email(&app).await;
    let profile = app
        .get("/staff/profile")
        .with_cookies_from(&signed_in)
        .await;
    let page = profile.assert_inertia();
    page.missing("page.schema.0.schema.1.schema.0.props.providers.0.canDisable");
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    app.post(url)
        .with_cookies_from(&signed_in)
        .json(method(json!({"operation":"send", "provider":"email"})))
        .await
        .assert_ok();
    app.post(url)
        .with_cookies_from(&signed_in)
        .header("x-promote", "true")
        .json(method(json!({
            "operation":"regenerate", "provider":"app", "proof":"email", "code":"012345"
        })))
        .await
        .assert_forbidden();
    let user = app
        .scope(async || User::query().first_or_fail().await)
        .await?;
    assert_eq!(user.membership, "admin");
    assert_eq!(
        user.two_factor().unwrap().recovery_codes(),
        credentials.recovery_codes()
    );
    Ok(())
}

#[laravel::test]
async fn disabling_cannot_leave_only_an_unaccepted_method() -> laravel::Result<()> {
    for id in ["app", "email"] {
        let app = configure()
            .with_services(|services| EmailAuthentication::register(services, EmailCodes))
            .with_providers(move |providers| {
                providers.add(if id == "app" {
                    panel()
                } else {
                    panel().multi_factor_authentication(EmailAuthentication::new())
                });
            })
            .create();
        let (user, credentials) = enroll(&app).await?;
        app.scope(async || EmailCodes.enable(&user).await).await?;
        let signed_in = if id == "app" {
            let pending = app.post("/staff/login").json(login()).await;
            app.post(CHALLENGE)
                .with_cookies_from(&pending)
                .json(challenge("recovery", &credentials.recovery_codes()[0]))
                .await
        } else {
            sign_in_by_email(&app).await
        };
        let profile = app
            .get("/staff/profile")
            .with_cookies_from(&signed_in)
            .await;
        let page = profile.assert_inertia();
        page.equals(
            "page.schema.0.schema.1.schema.0.props.providers",
            json!([{"id":id, "enabled":true, "canDisable":false}]),
        );
        let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
        let disable = if id == "app" {
            manage_app("disable", &credentials.recovery_codes()[1])
        } else {
            app.post(url)
                .with_cookies_from(&signed_in)
                .json(method(json!({"operation":"send", "provider":"email"})))
                .await
                .assert_ok();
            method(
                json!({"operation":"disable", "provider":"email", "proof":"email", "code":"012345"}),
            )
        };
        app.post(url)
            .with_cookies_from(&signed_in)
            .json(disable)
            .await
            .assert_forbidden();
        let saved = app
            .scope(async || User::query().first_or_fail().await)
            .await?;
        assert!(saved.email_authentication && saved.two_factor().is_some());
    }
    Ok(())
}

fn email_app() -> Application {
    configure()
        .with_services(|services| EmailAuthentication::register(services, EmailCodes))
        .with_providers(|providers| {
            providers.add(
                panel()
                    .multi_factor_authentication((
                        AppAuthentication::new(),
                        EmailAuthentication::new(),
                    ))
                    .requires_multi_factor_authentication(true),
            );
            providers.add(
                Panel::new("plain")
                    .login::<User>()
                    .can_access_panel(true)
                    .pages([Page::new("dashboard")]),
            );
            providers.add(
                Panel::new("strict")
                    .can_access_panel::<User>(true)
                    .multi_factor_authentication(AppAuthentication::new())
                    .pages([Page::new("dashboard")]),
            );
        })
        .create()
}

#[laravel::test]
async fn only_enrolled_methods_are_offered_and_plain_panels_keep_the_native_challenge()
-> laravel::Result<()> {
    let app = email_app();
    let (mut user, _) = enroll(&app).await?;
    let pending = app.post("/staff/login").json(login()).await;
    pending.assert_guest().assert_redirect_to(CHALLENGE);
    app.get(CHALLENGE)
        .with_cookies_from(&pending)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.1.props.providers",
            json!([{"id":"app", "enabled":true}]),
        );
    app.post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(method(json!({"operation":"send", "provider":"email"})))
        .await
        .assert_forbidden();
    app.scope(async || {
        update!(user {
            email_authentication: true
        })
        .await
    })
    .await?;
    app.post("/plain/login")
        .form([("email", "asha@example.com"), ("password", "password")])
        .await
        .assert_guest()
        .assert_redirect_to("/challenge");
    Ok(())
}

#[laravel::test]
async fn email_setup_reloads_enrollment_before_redirecting_and_blocks_other_panels()
-> laravel::Result<()> {
    let app = email_app();
    member(&app).await?;
    let session = app.post("/staff/login").json(login()).await;
    let begin = app
        .post(SETUP)
        .with_cookies_from(&session)
        .json(method(
            json!({"operation":"begin", "provider":"email", "password":"password"}),
        ))
        .await;
    begin
        .assert_ok()
        .assert_json_path("notifications.0.title", "Code sent");
    let send = method(json!({"operation":"send", "provider":"email"}));
    app.post(SETUP)
        .with_cookies_from(&begin)
        .json(&send)
        .await
        .assert_forbidden();
    let resend = method(json!({"operation":"resend", "provider":"email"}));
    app.post(SETUP)
        .with_cookies_from(&begin)
        .json(&resend)
        .await
        .assert_ok()
        .assert_json_path(
            "notifications.0.title",
            "We've sent you a new code by email",
        );
    let confirmed = app
        .post(SETUP)
        .with_cookies_from(&begin)
        .json(method(
            json!({"operation":"confirm", "provider":"email", "code":"012345"}),
        ))
        .await;
    confirmed
        .assert_ok()
        .assert_json_path("result.redirectUrl", "/staff");
    app.get("/staff/dashboard")
        .with_cookies_from(&confirmed)
        .await
        .assert_ok();
    app.post("/plain/login")
        .json(login())
        .await
        .assert_forbidden()
        .assert_guest()
        .assert_cookie_missing("remember_web");
    for url in ["/plain/dashboard", "/strict/dashboard"] {
        app.get(url)
            .with_cookies_from(&confirmed)
            .await
            .assert_forbidden();
    }
    Ok(())
}

#[laravel::test]
async fn email_challenge_and_removal_use_the_application_service() -> laravel::Result<()> {
    let app = email_app();
    let user = member(&app).await?;
    app.scope(async || EmailCodes.enable(&user).await).await?;
    let send = method(json!({"operation":"send", "provider":"email"}));
    let resend = method(json!({"operation":"resend", "provider":"email"}));
    let pending = app.post("/staff/login").json(login()).await;
    pending
        .assert_guest()
        .assert_redirect_to(CHALLENGE)
        .assert_session_missing("email-code");
    app.get(CHALLENGE)
        .with_cookies_from(&pending)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.1.props.providers",
            json!([{"id":"email", "enabled":true}]),
        );
    app.post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(&send)
        .await
        .assert_ok()
        .assert_json_path("notifications.0.title", "Code sent");
    app.post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(resend)
        .await
        .assert_ok();
    let signed_in = app
        .post(CHALLENGE)
        .with_cookies_from(&pending)
        .json(challenge("email", "012345"))
        .await;
    signed_in.assert_ok().assert_authenticated();
    let profile = app
        .get("/staff/profile")
        .with_cookies_from(&signed_in)
        .await;
    let page = profile.assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    app.post(url)
        .with_cookies_from(&signed_in)
        .json(send)
        .await
        .assert_ok();
    app.post(url)
        .with_cookies_from(&signed_in)
        .json(method(json!({
            "operation":"disable", "provider":"email", "proof":"email", "code":"012345"
        })))
        .await
        .assert_ok()
        .assert_json_path("result.redirectUrl", SETUP);
    Ok(())
}
