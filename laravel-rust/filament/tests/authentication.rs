//! Session authentication, panel policies and the application's password broker.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::forms::{Checkbox, FileUpload, Form, Repeater, TextInput};
use filament::persistence::ModelPersistence;
use filament::schemas::{Method, Section, Text};
use filament::{Context, Heroicon, Page, Panel, Subject};
use laravel::auth::{Auth, ResetPasswordEmail, TwoFactorCredentials, VerificationEmail};
use laravel::foundation::ApplicationBuilder;
use laravel::hash::{self, Password};
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use laravel::{db, mail};
use serde::Deserialize;
use serde_json::Value;

use common::Submission;
use user::User;

db::migrations!(fn migrations = "tests/fixtures/authentication");

fn configure() -> ApplicationBuilder {
    user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
}

fn app() -> Application {
    configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .login_page(|page| page.title(""))
                    .revealable_passwords(false)
                    .revealable_passwords(|context: Context| async move {
                        Ok(context.request().header("x-reveal").is_some())
                    })
                    .can_access_panel(|_: &User| true)
                    .can_access_panel(false)
                    .registration((User::name, User::email, User::password))
                    .password_reset(),
            );
            providers.add(
                Panel::new("projects")
                    .login::<User>()
                    .logout_action(|action| action.label("Leave workspace"))
                    .login_page(|page| {
                        page.form(|fields| fields.password(|password| password.revealable(false)))
                            .form_content_component(|form| {
                                form.submit_action(|action: Action| {
                                    action.icon(Heroicon::ArrowRight)
                                })
                            })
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
                    .revealable_passwords(true)
                    .can_access_panel(false)
                    .can_access_panel(|user: &User| user.name == "Asha")
                    .registration((User::name, User::email, User::password))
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
async fn password_reveal_defaults_are_resolved_on_each_request() {
    let app = app();
    for (path, fields) in [
        ("login", &[1][..]),
        ("register", &[2, 3][..]),
        ("password-reset/reset", &[1, 2][..]),
    ] {
        for reveal in [false, true] {
            let mut request = app.get(format!("/staff/{path}"));
            if reveal {
                request = request.header("x-reveal", "yes");
            }
            let response = request.await;
            for index in fields {
                response.assert_inertia().equals(
                    &format!("page.schema.0.schema.0.schema.1.schema.{index}.props.revealable"),
                    reveal,
                );
            }
        }
    }
}

#[laravel::test]
async fn registration_validates_and_transforms_the_configured_fields_before_creating_the_user() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("team")
                    .login::<User>()
                    .can_access_panel(|user: &User| user.membership == "member")
                    .registration((User::name, User::email, User::password))
                    .registration_page(|page| {
                        page.form(|fields| {
                            (
                                fields.name.submit_using(|_, value| async move {
                                    Ok(value.as_str().expect("name").to_uppercase().into())
                                }),
                                fields.email,
                                fields.password,
                                fields.password_confirmation,
                                TextInput::new(User::timezone).required(true),
                                Checkbox::new("subscribe").attribute(User::newsletter),
                                TextInput::new("invitation").required(true).submitted(false),
                            )
                        })
                    }),
            );
        })
        .create();
    let mut input = registration();
    app.post("/team/register")
        .json(input.clone())
        .await
        .assert_invalid(&["timezone", "invitation"]);
    app.assert_database_count("users", 0).await;
    input["invitation"] = "Harbour".into();
    input["timezone"] = "Europe/London".into();
    input["membership"] = "staff".into();
    input["subscribe"] = false.into();
    app.post("/team/register")
        .json(input)
        .await
        .assert_authenticated()
        .assert_redirect_to("/team");
    app.scope(async || {
        let user = User::query().first_or_fail().await.expect("user");
        assert_eq!(user.name, "ASHA");
        assert_eq!(user.timezone, "Europe/London");
        assert_eq!(user.membership, "member");
        assert!(!user.newsletter);
        assert!(hash::check("example password", &user.password).await);
    })
    .await;
}

#[laravel::test]
async fn built_in_handlers_reject_missing_or_unusable_credentials_after_field_transforms() {
    let app = configure()
        .with_providers(|providers| {
            let change_password =
                |field: TextInput| field.submit_using(|_, _| async { Ok("short".into()) });
            providers.add(
                Panel::new("team")
                    .login::<User>()
                    .can_access_panel(true)
                    .login_page(|page| page.form(|fields| [fields.password]))
                    .registration((User::name, User::email, User::password))
                    .registration_page(|page| {
                        page.form(move |fields| fields.password(change_password))
                    })
                    .password_reset()
                    .request_password_reset_page(|page| {
                        page.form(|fields| {
                            fields.email(|email| {
                                email.submit_using(|_, _| async { Ok(json!(["invalid"])) })
                            })
                        })
                    })
                    .reset_password_page(|page| {
                        page.form(move |fields| fields.password(change_password))
                    }),
            );
            providers.add(
                Panel::new("staff")
                    .login::<User>()
                    .can_access_panel(true)
                    .registration((User::name, User::email, User::password))
                    .registration_page(|page| {
                        page.form(|fields| {
                            fields.name(|name| name.submit_using(|_, _| async { Ok("  ".into()) }))
                        })
                    }),
            );
        })
        .create();
    let mut input = registration();
    input["token"] = "token".into();
    for (url, field) in [
        ("/team/login", "email"),
        ("/team/register", "password"),
        ("/team/password-reset/request", "email"),
        ("/team/password-reset/reset", "password"),
        ("/staff/register", "name"),
    ] {
        app.post(url)
            .json(input.clone())
            .await
            .assert_invalid(&[field]);
    }
    app.assert_database_count("users", 0).await;
}

#[laravel::test]
async fn the_rendered_login_form_handles_filtered_data_once_without_flashing_credentials() {
    let submissions = Arc::new(Mutex::new(Vec::new()));
    let recorded = Arc::clone(&submissions);
    let app = configure()
        .with_providers(move |providers| {
            providers.add(
                Panel::new("team")
                    .login::<User>()
                    .can_access_panel(true)
                    .login_page(|page| {
                        page.content(move |_, form| {
                            let recorded = Arc::clone(&recorded);
                            [Section::new("").key("card").schema([form
                                .key("entry")
                                .fill_using(|_| async { Err::<Value, _>(laravel::abort(500)) })
                                .schema([
                                    TextInput::new("code")
                                        .required(true)
                                        .min_length(5)
                                        .submit_using(|_, value| async move {
                                            Ok(value.as_str().expect("code").to_uppercase().into())
                                        }),
                                    TextInput::new("helper").submitted(false),
                                ])
                                .submit_using(move |context, values: Value| {
                                    let recorded = Arc::clone(&recorded);
                                    async move {
                                        assert!(context.arguments().is_empty());
                                        if values["code"] == "WRONG" {
                                            return Err(InvalidInput::new()
                                                .with("code", "Invalid code.")
                                                .into());
                                        }
                                        recorded.lock().expect("submissions").push(values);
                                        Ok("ignored")
                                    }
                                })])]
                        })
                    }),
            );
        })
        .create();
    for code in ["no", "wrong"] {
        app.post("/team/login")
            .from("/team/login")
            .header("X-Inertia", "true")
            .header("X-Filament-Form", "card.entry")
            .form([("code", code)])
            .await
            .assert_redirect_back_with_errors(&["code"])
            .assert_session_missing("_old_input");
    }
    app.post("/team/login")
        .header("X-Filament-Form", "card.entry")
        .json(json!({
            "code": "harbour", "helper": "ignored", "extra": true, "component": "form", "method": "afterStateUpdated",
            "arguments": {"id": 1},
        }))
        .await
        .assert_status(302)
        .assert_redirect_to("/team/login")
        .assert_guest();
    for _ in 0..3 {
        app.post("/team/login")
            .header("X-Filament-Form", "card.entry")
            .json(json!({"code": "wrong"}))
            .await
            .assert_unprocessable();
    }
    app.post("/team/login")
        .header("X-Filament-Form", "card.entry")
        .json(json!({"code": "harbour"}))
        .await
        .assert_too_many_requests();
    app.post("/team/login")
        .header("X-Filament-Form", "card.entry")
        .header("X-Inertia", "true")
        .from("/team/login")
        .form([("code", "harbour")])
        .await
        .assert_redirect_back_with_errors(&["rateLimit"])
        .assert_session_missing("_old_input");
    assert_eq!(
        *submissions.lock().expect("submissions"),
        [json!({"code": "HARBOUR"})]
    );
}

#[middleware]
async fn share_guard(
    auth: Auth<User>,
    mut request: Request,
    next: Next,
) -> laravel::Result<Response> {
    request.extensions_mut().insert(auth);
    Ok(next.run(request).await)
}

#[derive(Deserialize)]
struct SignUp {
    name: String,
    email: String,
    password: Password,
}

#[laravel::test]
async fn a_custom_registration_that_signs_in_checks_access_and_returns_to_the_intended_page() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("team")
                    .middleware(share_guard)
                    .login::<User>()
                    .can_access_panel(|user: &User| user.name == "Asha")
                    .registration((User::name, User::email, User::password))
                    .registration_page(|page| {
                        page.form_content_component(|form| {
                            form.without_persistence().submit_using(
                                |context, input: SignUp| async move {
                                    let auth =
                                        context.request().extension::<Auth<User>>().expect("guard");
                                    let user = create!(User {
                                        name: input.name,
                                        email: input.email,
                                        password: input.password,
                                    })
                                    .await?;
                                    auth.login(&user).await
                                },
                            )
                        })
                    }),
            );
        })
        .create();

    let guest = app.get("/team/dashboard").await;
    app.post("/team/register")
        .with_cookies_from(&guest)
        .json(registration())
        .await
        .assert_authenticated()
        .assert_redirect_to("/team/dashboard");
    let mut denied = registration();
    denied["name"] = "Ben".into();
    denied["email"] = "ben@example.com".into();
    app.post("/team/register")
        .json(denied)
        .await
        .assert_forbidden();
}

fn record_submissions(submissions: Arc<Mutex<Vec<Value>>>) -> impl Fn(Form) -> Form + Clone {
    move |form| {
        let submissions = Arc::clone(&submissions);
        form.submit_using(move |_, values: Value| {
            let submissions = Arc::clone(&submissions);
            async move {
                submissions.lock().expect("submissions").push(values);
                Ok(())
            }
        })
    }
}

#[laravel::test]
async fn custom_registration_and_password_handlers_replace_the_operations_and_success_messages() {
    let submissions = Arc::new(Mutex::new(Vec::new()));
    let handle = record_submissions(Arc::clone(&submissions));
    let password =
        |field: TextInput| field.validation_messages([("confirmed", "Passwords must match.")]);
    let app = configure()
        .with_providers(move |providers| {
            providers.add(
                Panel::new("team")
                    .login::<User>()
                    .can_access_panel(true)
                    .registration((User::name, User::email, User::password))
                    .registration_page(|page| {
                        let handle = handle.clone();
                        page.form(move |fields| fields.password(password))
                            .form_content_component(move |form| handle(form.without_persistence()))
                    })
                    .password_reset()
                    .request_password_reset_page(|page| {
                        page.form_content_component(handle.clone())
                            .form(|fields| [fields.email.label("Account email")])
                            .submit_action_label("Send link")
                    })
                    .reset_password_page(|page| {
                        page.form(move |fields| fields.password(password))
                            .form_content_component(handle)
                    }),
            );
        })
        .create();

    app.get("/team/password-reset/request")
        .await
        .assert_inertia()
        .equals("page.schema.0.type", "center")
        .equals("page.schema.0.schema.0.type", "section")
        .equals("page.schema.0.schema.0.schema.0.type", "simple-header")
        .equals(
            "page.schema.0.schema.0.schema.1.props.submitActionLabel",
            "Send link",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.label",
            "Account email",
        );

    for path in ["register", "password-reset/reset"] {
        let mut input = registration();
        input["password_confirmation"] = "different".into();
        app.post(format!("/team/{path}"))
            .json(input.clone())
            .await
            .assert_invalid_messages(&[("password", "Passwords must match.")]);
        input["password"] = "short".into();
        input["password_confirmation"] = "short".into();
        app.post(format!("/team/{path}"))
            .json(input)
            .await
            .assert_invalid(&["password"]);
    }
    let mut input = registration();
    input["name"] = "x".repeat(256).into();
    app.post("/team/register")
        .json(input)
        .await
        .assert_invalid(&["name"]);

    let mut registered = registration();
    registered
        .as_object_mut()
        .expect("registration")
        .remove("password_confirmation");
    let mut reset = registered.clone();
    reset.as_object_mut().expect("registration").remove("name");
    reset["token"] = "issued".into();
    for (page, destination, expected) in [
        ("register", "/team/register", registered),
        (
            "password-reset/request",
            "/team/password-reset/request",
            json!({"email": "asha+projects@example.com"}),
        ),
        ("password-reset/reset", "/team/login", reset),
    ] {
        app.post(format!("/team/{page}"))
            .json(json!({}))
            .await
            .assert_invalid(&["email"]);
        assert!(submissions.lock().expect("submissions").is_empty());

        let mut input = registration();
        input["token"] = "issued".into();
        app.post(format!("/team/{page}"))
            .json(input)
            .await
            .assert_redirect_to(destination)
            .assert_guest()
            .assert_session_missing("filament.notifications");
        let mut values = submissions.lock().expect("submissions");
        assert_eq!(*values, [expected]);
        values.clear();
    }
    app.assert_database_count("users", 0).await;
}

#[laravel::test]
async fn a_replacement_form_without_a_handler_validates_but_does_not_register_a_user() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("team")
                    .login::<User>()
                    .can_access_panel(true)
                    .registration((User::name, User::email, User::password))
                    .registration_page(|page| {
                        page.form_content_component(|_| {
                            Form::new("replacement").submit_directly(true).schema(vec![
                                TextInput::new("name").required(true),
                                TextInput::new("email"),
                                TextInput::new("password").password(),
                                TextInput::new("password_confirmation").password(),
                            ])
                        })
                    }),
            );
        })
        .create();

    app.post("/team/register")
        .header("X-Filament-Form", "replacement")
        .json(json!({}))
        .await
        .assert_invalid(&["name"]);
    app.post("/team/register")
        .header("X-Filament-Form", "replacement")
        .json(registration())
        .await
        .assert_redirect_to("/team/register")
        .assert_guest();
    app.assert_database_count("users", 0).await;
}

#[laravel::test]
async fn direct_forms_reject_uploads_and_collections_at_boot() {
    for section in [
        Section::new("Files").schema([FileUpload::new("documents")]),
        Section::new("Files").schema([Repeater::new("documents").schema([TextInput::new("name")])]),
    ] {
        let form = Form::new("project").submit_directly(true).schema([section]);
        let panel = Panel::new("staff").pages([Page::new("create").content([form])]);
        let error = common::configure([panel])
            .create()
            .boot()
            .await
            .expect_err("unsupported direct form field")
            .to_string();
        assert!(
            error.contains("documents") && error.contains("submit_directly()"),
            "{error}"
        );
    }
}

#[laravel::test]
async fn direct_forms_reject_conflicting_handlers_and_resolve_only_the_submitted_model() {
    fn persistent(form: Form) -> Form {
        form.subject(
            Subject::of::<User>().resolve_using(|_| async { Err::<User, _>(laravel::abort(404)) }),
        )
        .persistence(ModelPersistence::<User>::new().authorize_using(|_, _| async { Ok(()) }))
    }

    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("team")
                    .login::<User>()
                    .can_access_panel(true)
                    .login_page(|page| page.form_content_component(persistent)),
            );
        })
        .create();
    let error = app.boot().await.expect_err("persistent login form");
    assert!(error.to_string().contains("fill or submit handler"));

    let app = configure()
        .with_providers(|providers| {
            providers.add(Panel::new("public").pages([
                Page::new("profile").content([
                    persistent(Form::new("profile")).submit_directly(true),
                    Form::new("preferences").submit_directly(true),
                ]),
                Page::new("direct").content([Section::new("").schema(|_: Context| async {
                    Ok([persistent(Form::new("profile")).submit_directly(true)])
                })]),
            ]));
        })
        .create();

    app.get("/public/profile").await.assert_not_found();
    app.post("/public/profile")
        .header("X-Filament-Form", "preferences")
        .json(json!({}))
        .await
        .assert_redirect_to("/public/profile");
    app.get("/public/direct").await.assert_not_found();
    app.post("/public/direct")
        .header("X-Filament-Form", "profile")
        .json(json!({}))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn plain_account_submissions_target_the_default_form_and_siblings_accept_methods() {
    let app = configure()
        .with_providers(|providers| {
            let panel = |name| Panel::new(name).login::<User>().can_access_panel(true);
            providers.add(panel("missing").login_page(|page| page.content(|header, _| [header])));
            providers.add(panel("hidden").login_page(|page| {
                page.content(|_, form| [Section::new("").hidden(true).schema([form])])
            }));
            providers.add(panel("multiple").login_page(|page| {
                page.content(|_, form| {
                    [
                        form,
                        Form::new("other").schema([TextInput::new("code").required(true)]),
                    ]
                })
            }));
            providers.add(panel("disabled").login_page(|page| {
                page.content(|_, form| [Section::new("").disabled(true).schema([form])])
            }));
        })
        .create();
    for panel in ["missing", "hidden"] {
        app.post(format!("/{panel}/login"))
            .json(json!({}))
            .await
            .assert_not_found();
    }
    app.post("/multiple/login")
        .json(json!({}))
        .await
        .assert_invalid(&["email"]);
    app.post("/multiple/login")
        .json(common::submit_to("form", json!({})))
        .await
        .assert_not_found();
    for _ in 0..5 {
        app.post("/multiple/login")
            .json(common::submit_to("other", json!({})))
            .await
            .assert_errors(&["code"]);
    }
    app.post("/multiple/login")
        .json(common::submit_to("other", json!({})))
        .await
        .assert_too_many_requests();
    app.post("/multiple/login")
        .header("X-Filament-Upload", "metadata")
        .json(json!({}))
        .await
        .assert_too_many_requests();
    app.post("/disabled/login")
        .json(json!({}))
        .await
        .assert_forbidden();
}

#[laravel::test]
async fn optional_verification_still_sends_links_and_each_panel_checks_its_own_requirement() {
    let submissions = Arc::new(Mutex::new(Vec::new()));
    let handle = record_submissions(Arc::clone(&submissions));
    let app = configure()
        .with_providers(move |providers| {
            let panel = |name| {
                Panel::new(name)
                    .login::<User>()
                    .can_access_panel(true)
                    .email_verification()
            };
            providers.add(
                panel("team")
                    .requires_email_verification(false)
                    .registration((User::name, User::email, User::password)),
            );
            providers.add(
                panel("staff")
                    .requires_email_verification(|user: &User| user.name == "Asha")
                    .email_verification_page(|page| {
                        page.content(move |_, resend| {
                            (
                                resend.label("Send again"),
                                handle(
                                    Form::new("form")
                                        .submit_directly(true)
                                        .schema([TextInput::new("code").required(true)]),
                                ),
                            )
                        })
                    }),
            );
        })
        .create();
    let mail = app.scope(async || mail::fake()).await;
    let signed_in = app.post("/team/register").json(registration()).await;
    signed_in.assert_redirect_to("/team");
    let get = |path: &str| app.get(path).with_cookies_from(&signed_in);
    let post = |path: &str| app.post(path).with_cookies_from(&signed_in);
    get("/team/dashboard").await.assert_ok();
    let prompt = "/team/email-verification/prompt";
    get(prompt)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.methodsUrl", prompt)
        .equals("page.schema.0.schema.0.schema.1.type", "button")
        .equals("page.schema.0.schema.0.schema.1.key", "resend")
        .equals(
            "page.schema.0.schema.0.schema.1.props.successNotificationTitle",
            "A new verification link has been sent.",
        )
        .equals("panel.navigation", json!([]))
        .equals("panel.actions.0.type", "button")
        .equals("panel.actions.0.key", "logout")
        .equals("panel.actions.0.props.label", "Sign out")
        .equals("panel.actions.0.props.color", "gray")
        .equals("panel.actions.0.props.url", "/team/logout")
        .equals("panel.actions.0.props.postToUrl", true);
    post(prompt)
        .json(json!({"component": "resend", "method": "action"}))
        .await
        .assert_ok()
        .assert_session_missing("filament.notifications");
    let staff = "/staff/email-verification/prompt";
    get("/staff/dashboard").await.assert_redirect_to(staff);
    post(staff).json(json!({})).await.assert_invalid(&["code"]);
    assert!(submissions.lock().expect("submissions").is_empty());
    post(staff)
        .json(json!({"code": "harbour"}))
        .await
        .assert_redirect_to(staff)
        .assert_session_missing("filament.notifications");
    assert_eq!(
        *submissions.lock().expect("submissions"),
        [json!({"code": "harbour"})]
    );
    let messages = mail.queued::<VerificationEmail>();
    assert_eq!(messages.len(), 2);
    get(&messages[0].mailable().url)
        .await
        .assert_redirect_to("/team");
    post(staff).await.assert_redirect_to("/staff/dashboard");
    get("/staff/dashboard").await.assert_ok();
}

#[laravel::test]
async fn a_panel_can_check_the_application_session_without_registering_account_routes() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff").can_access_panel::<User>(|user: &User| user.name == "Asha"),
            );
            providers.add(Panel::new("closed").can_access_panel::<User>(false));
            providers.add(
                Panel::new("team")
                    .login::<User>()
                    .can_access_panel(true)
                    .registration((User::name, User::email, User::password)),
            );
        })
        .create();
    app.get("/staff").await.assert_unauthorized();
    app.get("/staff/dashboard").await.assert_unauthorized();
    app.post("/staff/dashboard")
        .json(json!({}))
        .await
        .assert_unauthorized();
    app.get("/staff/login").await.assert_not_found();
    app.post("/staff/logout").await.assert_not_found();

    let signed_in = app.post("/team/register").json(registration()).await;
    signed_in.assert_authenticated();
    app.get("/staff/dashboard")
        .with_cookies_from(&signed_in)
        .await
        .assert_ok()
        .assert_inertia()
        .missing("panel.actions");
    app.get("/closed/dashboard")
        .with_cookies_from(&signed_in)
        .await
        .assert_forbidden();
    app.post("/closed/dashboard")
        .with_cookies_from(&signed_in)
        .json(json!({}))
        .await
        .assert_forbidden();
}

fn verification_app() -> Application {
    configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("projects")
                    .can_access_panel::<User>(|user: &User| user.membership == "member")
                    .email_verification()
                    .email_verification_page(|page| page.title("Verify your address")),
            );
        })
        .create()
}

#[laravel::test]
async fn email_verification_uses_the_application_session_and_throttles_resends_without_panel_login()
-> laravel::Result<()> {
    let app = verification_app();
    app.scope(async || {
        let mail = mail::fake();
        let user = create!(User {
            name: "Asha",
            email: "asha@example.com",
            password: "password",
        })
        .await?;
        app.get("/projects/login").await.assert_not_found();
        app.post("/projects/logout").await.assert_not_found();
        let intended = "/projects/dashboard?project=harbour";
        let prompt = "/projects/email-verification/prompt";
        let redirect = app.get(intended).acting_as(&user).await;
        redirect.assert_redirect_to(prompt);
        app.post("/projects/dashboard")
            .acting_as(&user)
            .json(json!({}))
            .await
            .assert_forbidden();
        app.get(prompt)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.title", "Verify your address")
            .equals("page.methodsUrl", prompt)
            .missing("panel.actions");
        let resend = || {
            app.post(prompt)
                .acting_as(&user)
                .json(json!({"component": "resend", "method": "action"}))
        };
        for _ in 0..6 {
            resend().await.assert_ok();
        }
        resend().await.assert_too_many_requests();
        let messages = mail.queued::<VerificationEmail>();
        assert_eq!(messages.len(), 6);
        let link = &messages[0].mailable().url;
        app.get(format!("{link}&extra=1"))
            .acting_as(&user)
            .await
            .assert_forbidden();
        assert!(
            User::find_or_fail(user.id)
                .await?
                .email_verified_at
                .is_none()
        );
        app.get(link)
            .acting_as(&user)
            .with_cookies_from(&redirect)
            .await
            .assert_redirect_to(intended);
        let verified = User::find_or_fail(user.id).await?;
        assert!(verified.email_verified_at.is_some());
        app.get(intended).acting_as(&verified).await.assert_ok();
        Ok(())
    })
    .await
}

#[laravel::test]
async fn email_verification_without_panel_login_requires_the_admitted_recipient()
-> laravel::Result<()> {
    let app = verification_app();
    app.scope(async || {
        let mail = mail::fake();
        let mut user = create!(User {
            name: "Asha",
            email: "asha@example.com",
            password: "password",
        })
        .await?;
        let other = create!(User {
            name: "Ben",
            email: "ben@example.com",
            password: "password",
        })
        .await?;
        let prompt = "/projects/email-verification/prompt";
        let resend = || {
            app.post(prompt)
                .json(json!({"component": "resend", "method": "action"}))
        };
        resend().acting_as(&user).await.assert_ok();
        let messages = mail.queued::<VerificationEmail>();
        let link = &messages[0].mailable().url;

        app.get("/projects/dashboard").await.assert_unauthorized();
        app.get(prompt).await.assert_unauthorized();
        resend().await.assert_unauthorized();
        app.get(link).await.assert_unauthorized();
        app.get(link).acting_as(&other).await.assert_forbidden();

        update!(user {
            membership: "revoked"
        })
        .await?;
        app.get(prompt).acting_as(&user).await.assert_forbidden();
        resend().acting_as(&user).await.assert_forbidden();
        app.get(link).acting_as(&user).await.assert_forbidden();
        assert_eq!(mail.queued::<VerificationEmail>().len(), 1);
        assert!(
            User::find_or_fail(user.id)
                .await?
                .email_verified_at
                .is_none()
        );
        assert!(
            User::find_or_fail(other.id)
                .await?
                .email_verified_at
                .is_none()
        );
        Ok(())
    })
    .await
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
#[expect(
    clippy::large_stack_arrays,
    reason = "the test builds each panel once"
)]
async fn access_only_panels_still_require_login_for_registration_password_resets_and_logout() {
    let panel = || Panel::new("staff").can_access_panel::<User>(true);
    for configured in [
        panel().login_page(|page| page.title("Sign in")),
        panel().logout_action(|action| action.label("Leave")),
        panel()
            .email_verification()
            .registration((User::name, User::email, User::password)),
        panel().email_verification().password_reset(),
        panel()
            .email_verification()
            .logout_action(|action| action.label("Leave")),
    ] {
        let error = common::configure([])
            .with_providers(move |providers| {
                providers.add(configured);
            })
            .create()
            .boot()
            .await
            .expect_err("customizations require login")
            .to_string();
        assert!(error.contains("require login()"), "{error}");
    }
}

#[laravel::test]
async fn logout_requires_a_valid_url_action_at_boot() {
    type Configure = fn(Action) -> Action;
    let cases: [(Configure, &str); 5] = [
        (Action::submit, "URL action"),
        (
            |action| action.action(Method::write(|_, _: Value| async { Ok(()) })),
            "URL action",
        ),
        (|action| action.requires_confirmation(true), "URL action"),
        (|action| action.url(" "), "URL action"),
        (
            |_| Action::new("").url("/sign-out"),
            "an action needs a key",
        ),
    ];
    for (configure, message) in cases {
        let error = common::configure([])
            .with_providers(move |providers| {
                providers.add(
                    Panel::new("staff")
                        .login::<User>()
                        .can_access_panel(true)
                        .logout_action(configure),
                );
            })
            .create()
            .boot()
            .await
            .expect_err("unsupported logout action")
            .to_string();
        assert!(error.contains(message), "{error}");
    }
}

#[laravel::test]
async fn clearing_the_login_title_uses_the_page_fallback_for_the_heading_and_submit_button() {
    app()
        .get("/staff/login")
        .await
        .assert_inertia()
        .equals("page.title", "Login")
        .equals("page.heading", "Login")
        .equals("page.schema.0.schema.0.schema.0.props.heading", "Login")
        .equals(
            "page.schema.0.schema.0.schema.1.props.submitActionLabel",
            "Login",
        );
}

#[laravel::test]
async fn account_schemas_use_the_final_panel_path_and_keep_independent_page_settings() {
    let app = app();
    let response = app.get("/work/login").await;
    assert_eq!(
        common::view_data(&response)["filament"]["page"],
        "node_modules/@filament-hq/ui/react/pages/page.tsx"
    );
    response
        .assert_inertia()
        .component("filament/Page")
        .missing("panel.actions")
        .missing("page.submitData")
        .equals("page.simple", true)
        .equals("page.schema.0.type", "center")
        .equals("page.schema.0.props.maxWidth", "md")
        .equals("page.schema.0.schema.0.type", "section")
        .equals(
            "page.schema.0.schema.0.props.extraAttributes.class",
            "fi-simple-page-card",
        )
        .equals("page.methodsUrl", "/work/login")
        .equals("page.schema.0.schema.0.schema.1.props.submitDirectly", true)
        .equals(
            "page.schema.0.schema.0.schema.1.schema.3.schema.0.props.label",
            "Sign in",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.3.schema.0.props.icon",
            "heroicon-arrow-right",
        )
        .missing("page.schema.0.schema.0.schema.2")
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.props.url",
            "/work/register",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.props.revealable",
            false,
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.schema.0.schema.0.props.url",
            "/work/password-reset/request",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.props.state.remember",
            false,
        );
    app.get("/work/register")
        .await
        .assert_inertia()
        .equals("page.title", "Join the team")
        .equals("page.methodsUrl", "/work/register")
        .equals("page.schema.0.props.heading", "Create an account")
        .missing("page.schema.0.props.logo")
        .equals("page.schema.0.schema.0.props.url", "/work/login")
        .equals("page.schema.1.props.submitActionLabel", "Join")
        .equals("page.schema.1.schemaLayout.columns.lg", 2)
        .equals("page.schema.1.schema.0.props.label", "Full name")
        .equals("page.schema.1.schema.0.props.maxLength", 255)
        .equals("page.schema.1.schema.1.props.maxLength", 255)
        .equals("page.schema.1.schema.3.props.autocomplete", "new-password")
        .missing("page.schema.2");
    app.get("/work/password-reset/request")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.label",
            "Account email",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.props.submitActionLabel",
            "Send email",
        );
    app.get("/work/password-reset/reset")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.props.content",
            "Choose a new password.",
        )
        .equals("page.schema.0.schema.0.schema.1.props.state.email", "")
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.readOnly",
            false,
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.autofocus",
            true,
        );
}

#[laravel::test]
async fn registration_checks_the_provider_before_custom_handlers_and_handles_late_collisions() {
    let submissions = Arc::new(Mutex::new(Vec::new()));
    let handle = record_submissions(Arc::clone(&submissions));
    let app = configure()
        .with_providers(move |providers| {
            let panel = |id| {
                Panel::new(id)
                    .login::<User>()
                    .can_access_panel(true)
                    .registration((User::name, User::email, User::password))
            };
            providers.add(panel("team"));
            providers.add(panel("custom").registration_page(|page| {
                page.form_content_component(move |form| handle(form.without_persistence()))
            }));
            providers.add(panel("alias").registration_page(|page| {
                page.form(|fields| {
                    fields.email(|email| {
                        email.submit_using(|_, _| async { Ok("asha+projects@example.com".into()) })
                    })
                })
            }));
        })
        .create();
    app.post("/team/register")
        .json(registration())
        .await
        .assert_authenticated();
    app.post("/custom/register")
        .json(registration())
        .await
        .assert_invalid(&["email"]);
    assert!(submissions.lock().expect("submissions").is_empty());

    let mut alias = registration();
    alias["name"] = "Ben".into();
    alias["email"] = "alias@example.com".into();
    app.post("/alias/register")
        .json(alias)
        .await
        .assert_invalid(&["email"])
        .assert_guest();

    let mut duplicate_name = registration();
    duplicate_name["email"] = "another@example.com".into();
    app.post("/team/register")
        .json(duplicate_name)
        .await
        .assert_server_error()
        .assert_guest();
    app.assert_database_count("users", 1).await;
}

#[middleware]
async fn roll_back_registration(
    auth: Auth<User>,
    request: Request,
    next: Next,
) -> laravel::Result<Response> {
    db::transaction(async |_| {
        let response = next.run(request).await;
        assert!(response.status().is_redirection());
        assert_eq!(User::query().count().await?, 1);
        assert!(!auth.check().await?);
        Err(laravel::abort(409))
    })
    .await
}

#[laravel::test]
async fn registration_defers_verification_and_sign_in_until_the_outer_transaction_commits() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("team")
                    .middleware(roll_back_registration)
                    .login::<User>()
                    .can_access_panel(true)
                    .registration((User::name, User::email, User::password))
                    .email_verification(),
            );
        })
        .create();
    let mail = app.scope(async || mail::fake()).await;
    app.post("/team/register")
        .json(registration())
        .await
        .assert_status(409)
        .assert_guest();
    app.assert_database_count("users", 0).await;
    assert!(mail.queued::<VerificationEmail>().is_empty());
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
        .equals("panel.actions.0.props.label", "Leave workspace")
        .equals("panel.actions.0.props.url", "/work/logout")
        .equals("panel.actions.0.props.postToUrl", true);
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
async fn login_leaves_enrolled_users_signed_out_until_the_application_challenge()
-> laravel::Result<()> {
    let app = configure()
        .with_providers(|providers| {
            providers.add(Panel::new("staff").login::<User>().can_access_panel(false));
            providers.add(
                Panel::new("work")
                    .login::<User>()
                    .can_access_panel(true)
                    .email_verification(),
            );
        })
        .create();
    let mail = app.scope(async || mail::fake()).await;
    let (user, code) = app
        .scope(async || {
            let credentials = TwoFactorCredentials::generate()?;
            let user = create!(User {
                name: "Asha",
                email: "asha@example.com",
                password: "password",
                two_factor: &credentials,
            })
            .await?;
            Ok::<_, laravel::Error>((user, credentials.recovery_codes()[0].clone()))
        })
        .await?;
    let login = [
        ("email", "asha@example.com"),
        ("password", "password"),
        ("remember", "1"),
    ];
    app.post("/staff/login")
        .from("/staff/login")
        .form(login)
        .await
        .assert_redirect_back_with_errors(&["email"])
        .assert_guest();
    let guest = app.get("/work/dashboard?project=harbour").await;
    guest.assert_redirect_to("/work/login");
    app.post("/work/email-verification/prompt")
        .acting_as(&user)
        .json(json!({"component": "resend", "method": "action"}))
        .await
        .assert_ok();
    let link = url::Url::parse(&mail.queued::<VerificationEmail>()[0].mailable().url)?;
    let verification = app.get(link.as_str()).with_cookies_from(&guest).await;
    verification.assert_redirect_to("/work/login");
    for _ in 0..4 {
        app.post("/work/login")
            .json(json!({"email": "asha@example.com", "password": "incorrect"}))
            .await
            .assert_unprocessable();
    }
    let first = app
        .post("/work/login")
        .with_cookies_from(&verification)
        .form(login)
        .await;
    first.assert_redirect_to("/challenge").assert_guest();
    let pending = app
        .post("/work/login")
        .with_cookies_from(&first)
        .header("X-Inertia", "true")
        .form(login)
        .await;
    pending
        .assert_redirect_to("/challenge")
        .assert_guest()
        .assert_cookie_missing("remember_web");
    let completed = app
        .post("/challenge")
        .with_cookies_from(&pending)
        .form([("code", code)])
        .await;
    completed
        .assert_redirect_to("/work/login")
        .assert_authenticated()
        .assert_cookie_present("remember_web");
    let resumed = app.get("/work/login").with_cookies_from(&completed).await;
    resumed.assert_redirect_to(&link[url::Position::BeforePath..]);
    app.get(link.as_str())
        .with_cookies_from(&resumed)
        .await
        .assert_redirect_to("/work/dashboard?project=harbour");
    Ok(())
}

#[laravel::test]
async fn login_limits_are_shared_by_address_and_ip_network_across_panels() {
    let app = app();
    let network: [u16; 8] = [0x2001, 0xdb8, 0, 0, 0, 0, 0, 1];
    let credentials = |email: &str| json!({"email": email, "password": "incorrect"});
    for _ in 0..5 {
        app.post("/work/login")
            .with_ip(network)
            .json(credentials("asha@example.com"))
            .await
            .assert_unprocessable();
    }
    app.post("/staff/login")
        .with_ip([0x2001, 0xdb8, 0, 0, 0, 0, 0, 0xffff])
        .json(credentials("Asha@example.com"))
        .await
        .assert_too_many_requests();
    app.post("/staff/login")
        .with_ip([0x2001, 0xdb8, 0, 1, 0, 0, 0, 1])
        .json(credentials("asha@example.com"))
        .await
        .assert_unprocessable();
    app.post("/staff/login")
        .with_ip(network)
        .header("X-Inertia", "true")
        .from("/staff/login")
        .form([
            ("email", "asha@example.com"),
            ("password", "incorrect"),
            ("invitation", "custom"),
        ])
        .await
        .assert_redirect_back_with_errors(&["email"])
        .assert_session_missing("_old_input");
    app.post("/staff/login")
        .with_ip(network)
        .json(credentials("ben@example.com"))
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
    assert_eq!(
        common::popups(&app, &sent, "/work/password-reset/request").await,
        json!([{
            "title": "We have emailed your password reset link.",
            "body": "If your account doesn't exist, you will not receive the email.",
            "status": "success",
        }])
    );
    app.get("/work/password-reset/request")
        .with_cookies_from(&sent)
        .await
        .assert_inertia()
        .missing("page.schema.0.schema.0.schema.2");
    let messages = mail.queued::<ResetPasswordEmail>();
    assert_eq!(messages.len(), 1);
    let link = messages[0].mailable();
    app.get(&link.url)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.1.props.state.email", email)
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.props.readOnly",
            true,
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.props.autofocus",
            true,
        )
        .equals("page.schema.0.schema.0.schema.1.schema.3.type", "hidden")
        .equals(
            "page.schema.0.schema.0.schema.1.schema.3.props.name",
            "token",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.props.state.token",
            &link.token,
        )
        .missing("page.submitData")
        .equals("page.methodsUrl", "/work/password-reset/reset");
    app.post(&link.url)
        .json(registration())
        .await
        .assert_invalid(&["token"]);
    app.post("/work/password-reset/reset")
        .json(json!({"email": email, "password": "short", "password_confirmation": "short", "token": link.token}))
        .await.assert_invalid(&["password"]);
    let input = json!({"email": email, "password": "new password", "password_confirmation": "new password", "token": link.token});
    app.post("/staff/password-reset/reset")
        .json(input.clone())
        .await
        .assert_forbidden();
    let reset = app
        .post("/work/password-reset/reset")
        .json(input.clone())
        .await;
    reset.assert_redirect_to("/work/login").assert_guest();
    assert_eq!(
        common::notified(&app, &reset, "/work/login").await,
        ["success: Your password has been reset."]
    );
    app.post("/work/password-reset/reset")
        .json(input)
        .await
        .assert_invalid(&["email"]);
    app.post("/work/login")
        .json(json!({"email": email, "password": "new password"}))
        .await
        .assert_authenticated();
}
