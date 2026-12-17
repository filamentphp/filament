use app::models::User;
use laravel::auth::VerificationEmail;
use laravel::mail;
use laravel::testing::prelude::*;

#[laravel::test]
async fn registering_and_verifying_returns_to_the_requested_workspace_page(app: Application) {
    let mail = mail::fake();
    let intended = "/account/dashboard?project=harbour";
    let prompt = "/account/email-verification/prompt";
    let guest = app.get(intended).await;
    guest.assert_redirect_to("/account/login");
    let guest = app.get(prompt).with_cookies_from(&guest).await;
    guest.assert_redirect_to("/account/login");
    app.get("/account/login")
        .await
        .assert_ok()
        .assert_inertia()
        .component("filament/Page")
        .equals("panel.brandName", "Workspace")
        .missing("panel.actions")
        .equals("page.schema.0.schema.0.schema.0.props.logo", "Workspace")
        .equals(
            "page.schema.0.schema.0.schema.0.schema.1.props.url",
            "/account/register",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.1.schema.0.schema.0.props.url",
            "/account/password-reset/request",
        )
        .equals("page.schema.0.schema.0.schema.1.schema.2.type", "checkbox");
    let registered = app
        .post("/account/register")
        .with_cookies_from(&guest)
        .json(json!({
            "name": "Asha", "email": "asha@example.com", "password": "example password",
            "password_confirmation": "example password",
        }))
        .await;
    registered.assert_redirect_to(prompt).assert_authenticated();
    assert_eq!(mail.queued::<VerificationEmail>().len(), 1);
    app.post("/account/dashboard")
        .with_cookies_from(&registered)
        .json(json!({}))
        .await
        .assert_forbidden();
    let verification = app.get(prompt).with_cookies_from(&registered).await;
    let page = verification.assert_ok().assert_inertia();
    assert!(page.page().encrypt_history);
    page.component("filament/Page")
        .equals("page.simple", true)
        .equals("page.schema.0.type", "simple-header")
        .equals("page.schema.0.props.heading", "Verify your email address")
        .equals("page.schema.1.type", "section")
        .equals("page.schema.1.schema.0.key", "resend")
        .equals(
            "page.schema.1.schema.0.props.label",
            "Resend verification email",
        )
        .equals("page.methodsUrl", prompt)
        .equals("panel.actions.0.props.url", "/account/logout")
        .equals("panel.actions.0.props.postToUrl", true);
    app.post(prompt)
        .with_cookies_from(&registered)
        .json(json!({"component": "resend", "method": "action"}))
        .await
        .assert_ok();
    let messages = mail.queued::<VerificationEmail>();
    assert_eq!(messages.len(), 2);
    let link = &messages[0].mailable().url;
    app.get(format!("{link}&extra=1"))
        .with_cookies_from(&registered)
        .await
        .assert_forbidden();
    app.get(link)
        .with_cookies_from(&registered)
        .await
        .assert_redirect_to(intended);
    app.get(intended)
        .with_cookies_from(&registered)
        .await
        .assert_ok();
    app.post("/account/logout")
        .with_cookies_from(&registered)
        .await
        .assert_guest()
        .assert_redirect_to("/account/login");
    app.post("/account/dashboard")
        .with_cookies_from(&registered)
        .json(json!({}))
        .await
        .assert_unauthorized();
}

#[laravel::test]
async fn verification_links_return_guests_to_the_panel_login_and_only_verify_the_recipient(
    app: Application,
) {
    let mail = mail::fake();
    let user = User::factory().unverified().create().await.expect("user");
    app.post("/account/email-verification/prompt")
        .acting_as(&user)
        .json(json!({"component": "resend", "method": "action"}))
        .await
        .assert_ok();
    let messages = mail.queued::<VerificationEmail>();
    let link = &messages[0].mailable().url;
    let other = User::factory()
        .unverified()
        .create()
        .await
        .expect("other user");
    app.get(link).acting_as(&other).await.assert_forbidden();
    let guest = app.get(link).await;
    guest.assert_redirect_to("/account/login");
    let login = app
        .post("/account/login")
        .with_cookies_from(&guest)
        .json(json!({"email": user.email, "password": "password"}))
        .await;
    login
        .assert_authenticated_as(&user)
        .assert_redirect_to(link);
    app.get(link)
        .with_cookies_from(&login)
        .await
        .assert_redirect_to("/account");
    app.get("/account/dashboard")
        .with_cookies_from(&login)
        .await
        .assert_ok();
}
