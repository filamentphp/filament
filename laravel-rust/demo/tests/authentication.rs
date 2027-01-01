use app::models::{Organization, User};
use app::seeders;
use laravel::auth::VerificationEmail;
use laravel::mail;
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use laravel::time::Timestamp;

#[laravel::test]
async fn the_demo_admin_returns_to_the_requested_page_and_shares_the_login_across_panels(
    app: Application,
) {
    app.seed(seeders::admin).await;
    app.seed(seeders::admin).await;
    let guest = app.get("/admin/projects").await;
    guest.assert_redirect_to("/admin/login");
    app.post("/admin/projects")
        .json(json!({}))
        .await
        .assert_unauthorized();

    let login = app
        .post("/admin/login")
        .with_cookies_from(&guest)
        .json(json!({"email": "admin@example.com", "password": "password"}))
        .await;
    login
        .assert_authenticated()
        .assert_redirect_to("/admin/projects");
    for path in ["/admin/projects", "/app/dashboard", "/account/dashboard"] {
        app.get(path).with_cookies_from(&login).await.assert_ok();
    }
    app.get("/admin/profile")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .equals("page.simple", true)
        .equals(
            "page.schema.0.schema.0.schema.1.props.state.email",
            "admin@example.com",
        );
    app.get("/account/profile")
        .with_cookies_from(&login)
        .await
        .assert_inertia()
        .missing("page.simple")
        .equals(
            "page.schema.0.schema.0.props.state.email",
            "admin@example.com",
        );
    let logout = app.post("/admin/logout").with_cookies_from(&login).await;
    logout.assert_redirect_to("/admin/login");
    app.get("/account/dashboard")
        .with_cookies_from(&logout)
        .await
        .assert_redirect_to("/account/login");
}

#[laravel::test]
async fn a_conflicting_demo_email_is_reported_without_promoting_the_member(app: Application) {
    let member = create!(User::factory() { email: "admin@example.com" })
        .await
        .expect("member");

    app.command("db:seed admin")
        .await
        .assert_failed()
        .assert_error_output_contains("before seeding admin@example.com");
    assert!(
        !User::find_or_fail(member.id)
            .await
            .expect("member")
            .is_admin
    );
}

#[laravel::test]
async fn reseeding_preserves_the_workspace_administrators_profile_changes(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let mut admin = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    update!(admin {
        password: "changed password"
    })
    .await?;
    app.seed(seeders::admin).await;

    update!(admin {
        email: "updated@example.com",
        email_verified_at: None::<Timestamp>,
    })
    .await?;
    app.seed(seeders::admin).await;

    app.assert_database_count("users", 2).await;
    app.assert_database_has("users", json!({"email": "colleague@example.com"}))
        .await;
    app.assert_database_has(
        "users",
        json!({"id": admin.id, "email": "updated@example.com", "email_verified_at": null}),
    )
    .await;
    for slug in ["north", "south"] {
        app.assert_database_has("organizations", json!({"user_id": admin.id, "slug": slug}))
            .await;
    }
    app.post("/admin/login")
        .json(json!({"email": "updated@example.com", "password": "changed password"}))
        .await
        .assert_authenticated_as(&admin);

    Ok(())
}

#[laravel::test]
async fn conflicting_workspace_ownership_is_rejected_without_creating_another_administrator(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let mut admin = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    update!(admin {
        email: "updated@example.com"
    })
    .await?;
    let member = User::factory().create().await?;
    update!(Organization::query().filter(Organization::slug.eq("south")) {
        user_id: member.id,
    })
    .await?;

    app.command("db:seed admin")
        .await
        .assert_failed()
        .assert_error_output_contains("before seeding admin@example.com");
    app.assert_database_count("users", 3).await;
    app.assert_database_has(
        "organizations",
        json!({"slug": "south", "user_id": member.id}),
    )
    .await;
    assert!(!User::find_or_fail(member.id).await?.is_admin);

    Ok(())
}

#[laravel::test]
async fn an_unrelated_administrators_different_password_is_rejected_without_overwriting_it(
    app: Application,
) {
    create!(User::factory().admin() {
        email: "admin@example.com",
        password: "changed password",
    })
    .await
    .expect("admin");

    app.command("db:seed admin")
        .await
        .assert_failed()
        .assert_error_output_contains("before seeding admin@example.com");
    app.post("/admin/login")
        .json(json!({"email": "admin@example.com", "password": "changed password"}))
        .await
        .assert_authenticated();
}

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
        .equals("panel.brandLogo", "/images/account-logo.svg")
        .equals("panel.darkModeBrandLogo", "/images/account-logo-dark.svg")
        .equals("panel.favicon", "/images/account-favicon.svg")
        .missing("panel.userMenu")
        .equals("page.schema.0.schema.0.schema.0.props.logo", true)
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
        .equals("page.schema.0.type", "center")
        .equals("page.schema.0.schema.0.type", "simple-header")
        .equals(
            "page.schema.0.schema.0.props.heading",
            "Verify your email address",
        )
        .equals("page.schema.0.schema.1.type", "section")
        .equals("page.schema.0.schema.1.schema.0.key", "resend")
        .equals(
            "page.schema.0.schema.1.schema.0.props.label",
            "Resend verification email",
        )
        .equals("page.methodsUrl", prompt)
        .equals("panel.userMenu.name", "Asha")
        .equals("panel.userMenu.before", json!([]))
        .equals("panel.userMenu.groups.0.0.props.url", "/account/logout")
        .equals("panel.userMenu.groups.0.0.props.postToUrl", true);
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
    app.get("/admin/dashboard")
        .with_cookies_from(&registered)
        .await
        .assert_forbidden();
    app.post("/admin/projects")
        .with_cookies_from(&registered)
        .json(json!({}))
        .await
        .assert_forbidden();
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
