package feature_test

import (
	"net/url"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/hash"
	"go.laravel.com/laraveltest"
	"go.laravel.com/mailtest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestTheDemoAdminReturnsToTheRequestedPageAndSharesTheLoginAcrossPanels(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin").Seed("admin")
	client.Get("/admin/projects").AssertRedirect("/admin/login")
	client.PostJSON("/admin/projects", nil).AssertUnauthorized()
	client.Post("/admin/login", url.Values{"email": {"admin@example.com"}, "password": {"password"}}).
		AssertAuthenticated().AssertRedirect("/admin/projects").AssertOK()
	client.Get("/admin/profile").AssertOK().AssertProp("page.simple", true).
		AssertProp("page.schema.0.schema.0.schema.1.props.state.email", "admin@example.com")
	client.Get("/app/dashboard").AssertOK()
	client.Get("/account/dashboard").AssertOK().AssertProp("panel.userMenu.before.0.props.url", "/account/profile")
	client.Get("/account/profile").AssertOK().AssertPropMissing("page.simple").
		AssertProp("page.schema.0.schema.0.props.state.email", "admin@example.com")
	client.Post("/admin/logout", nil).AssertRedirect("/admin/login").AssertGuest()
	client.Get("/account/dashboard").AssertRedirect("/account/login")
}

func TestFreshDemoSeedsASecondDiscussionParticipant(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin").Seed("admin")
	client.AssertDatabaseCount("users", 2)
	client.Post("/admin/login", url.Values{"email": {"colleague@example.com"}, "password": {"password"}}).AssertAuthenticated()
	client.Get("/admin/discussions").AssertOK()
	client.Get("/admin/collaboration-center").AssertOK().AssertProp("page.schema.0.type", "collaboration-center")
}

func TestSeedingAnExistingDemoDoesNotPromoteAColleague(t *testing.T) {
	client := tests.New(t)
	member := client.Create(factories.User, func(user *models.User) { user.Email = "colleague@example.com" })
	client.Seed("admin")
	client.AssertDatabaseHas("users", db.Values{"id": member.ID, "is_admin": false})
}

func TestAConflictingDemoEmailIsReportedWithoutPromotingTheMember(t *testing.T) {
	client := tests.New(t)
	member := client.Create(factories.User, func(user *models.User) { user.Email = "admin@example.com" })

	client.Command("db:seed admin").AssertFailed().AssertErrorOutputContains("before seeding admin@example.com")
	client.AssertDatabaseHas("users", db.Values{"id": member.ID, "is_admin": false})
}

func TestReseedingPreservesTheWorkspaceAdministratorsProfileChanges(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	ctx := client.Context()
	admin, err := model.Query[models.User]().WhereEq("email", "admin@example.com").Sole(ctx)
	if err != nil {
		t.Fatal(err)
	}

	password, err := hash.Make(ctx, "changed password")
	if err != nil {
		t.Fatal(err)
	}
	if err := model.Update(ctx, &admin, db.Values{"password": password}); err != nil {
		t.Fatal(err)
	}
	client.Seed("admin")

	if err := model.Update(ctx, &admin, db.Values{"email": "updated@example.com", "email_verified_at": nil}); err != nil {
		t.Fatal(err)
	}
	client.Seed("admin")

	client.AssertDatabaseCount("users", 2)
	client.AssertDatabaseHas("users", db.Values{"id": admin.ID, "email": "updated@example.com", "email_verified_at": nil})
	for _, slug := range []string{"north", "south"} {
		client.AssertDatabaseHas("organizations", db.Values{"user_id": admin.ID, "slug": slug})
	}
	client.Post("/admin/login", url.Values{"email": {"updated@example.com"}, "password": {"changed password"}}).AssertAuthenticatedAs(&admin)
}

func TestConflictingWorkspaceOwnershipIsRejectedWithoutCreatingAnotherAdministrator(t *testing.T) {
	client := tests.New(t)
	client.Seed("admin")
	ctx := client.Context()
	admin, err := model.Query[models.User]().WhereEq("email", "admin@example.com").Sole(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if err := model.Update(ctx, &admin, db.Values{"email": "updated@example.com"}); err != nil {
		t.Fatal(err)
	}

	member := client.Create(factories.User)
	if _, err := model.Query[models.Organization]().WhereEq("slug", "south").Update(ctx, db.Values{"user_id": member.ID}); err != nil {
		t.Fatal(err)
	}

	client.Command("db:seed admin").AssertFailed().AssertErrorOutputContains("before seeding admin@example.com")
	client.AssertDatabaseCount("users", 3)
	client.AssertDatabaseHas("organizations", db.Values{"slug": "south", "user_id": member.ID})
	client.AssertDatabaseHas("users", db.Values{"id": member.ID, "is_admin": false})
}

func TestAnUnrelatedAdministratorsDifferentPasswordIsRejectedWithoutOverwritingIt(t *testing.T) {
	client := tests.New(t)
	password, err := hash.Make(client.Context(), "changed password")
	if err != nil {
		t.Fatal(err)
	}
	client.Create(factories.User.State(factories.Admin), func(user *models.User) {
		user.Email = "admin@example.com"
		user.Password = password
	})

	client.Command("db:seed admin").AssertFailed().AssertErrorOutputContains("before seeding admin@example.com")
	client.Post("/admin/login", url.Values{"email": {"admin@example.com"}, "password": {"changed password"}}).AssertAuthenticated()
}

func TestRegistrationAndSignedVerificationReturnToTheWorkspace(t *testing.T) {
	client := tests.New(t)
	emails := mailtest.New(client)
	const section = "page.schema.0.schema.0"
	client.Get("/account/dashboard?project=harbour").AssertRedirect("/account/login").
		AssertInertia("filament/Page").AssertProp("panel.brandName", "Workspace").
		AssertProp(section+".schema.0.schema.1.props.url", "/account/register").
		AssertProp(section+".schema.1.schema.1.schema.0.schema.0.props.url", "/account/password-reset/request")
	client.Get("/account/register").AssertProp(section+".schema.1.schema.0.props.label", "Full name")
	form := url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}
	client.Post("/account/register", form).AssertAuthenticated().AssertRedirect("/account/email-verification/prompt").
		AssertProp("page.methodsUrl", "/account/email-verification/prompt").AssertProp("panel.userMenu.groups.0.0.props.url", "/account/logout").
		AssertProp("page.schema.0.type", "center").
		AssertProp("page.schema.0.schema.0.type", "simple-header").
		AssertProp("page.schema.0.schema.1.schema.0.key", "resend").
		AssertProp("page.schema.0.schema.1.schema.0.props.successNotificationTitle", "A new verification link has been sent.")
	client.Get("/account/email-verification/prompt").Reload().AssertJSONPath("encryptHistory", true)
	emails.AssertQueuedTimes[auth.VerificationEmail](1)
	client.PostJSON("/account/dashboard", nil).AssertForbidden()
	client.WithHeader("X-Filament-Upload", "metadata").PostJSON("/account/dashboard", nil).AssertForbidden()
	client.PostJSON("/account/email-verification/prompt", map[string]any{"component": "resend", "method": "action"}).AssertOK()
	emails.AssertQueuedTimes[auth.VerificationEmail](2)
	link, err := url.Parse(emails.Queued[auth.VerificationEmail]()[1].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	client.Get(link.RequestURI() + "&extra=1").AssertForbidden()
	client.Get(link.RequestURI()).AssertRedirect("/account/dashboard?project=harbour").AssertInertia("filament/Page")
	client.Get("/account/dashboard").Reload().AssertJSONPath("encryptHistory", true)
	client.Get("/app/dashboard").Reload().AssertOK().AssertJSONMissingPath("encryptHistory")
	client.Get("/admin/dashboard").AssertForbidden()
	client.PostJSON("/admin/projects", nil).AssertForbidden()
	client.Post("/account/logout", nil).AssertRedirect("/account/login").AssertGuest()
	client.PostJSON("/app/dashboard", nil).AssertUnauthorized()
}

func TestAccountLinksKeepThePanelWhenTheAppDefinesItsOwnMailRoutes(t *testing.T) {
	client := tests.New(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		register := options.Routes.Web
		options.Routes.Web = func(route *routing.Router, configuration *config.Config) {
			register(route, configuration)

			handler := func(*web.Request) *web.Response { return web.Redirect("/admin") }
			route.Get("/confirm/{hash}/user/{id}", handler).Name("verification.verify")
			route.Get("/forgot/{token}/password", handler).Name("password.reset")
		}
	})).WithoutRedirects()
	emails := mailtest.New(client)
	client.Get("/confirm/example/user/1").AssertRedirect("/admin")
	client.Get("/forgot/example/password").AssertRedirect("/admin")
	client.PostJSON("/account/register", map[string]any{
		"name": "Asha", "email": "asha@example.com", "password": "example password", "password_confirmation": "example password",
	}).AssertAuthenticated()
	emails.AssertQueuedTimes[auth.VerificationEmail](1)
	link, err := url.Parse(emails.Queued[auth.VerificationEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	client.Get(link.RequestURI()).AssertRedirect("/account")
	client.Post("/account/logout", nil).AssertGuest()
	client.Post("/account/password-reset/request", url.Values{"email": {"asha@example.com"}}).AssertRedirect("/account/password-reset/request")
	client.Get("/account/password-reset/request").AssertFlash("filamentNotifications.0.title", "We have emailed your password reset link.").
		AssertFlash("filamentNotifications.0.status", "success")
	emails.AssertQueuedTimes[auth.ResetPasswordEmail](1)
	link, err = url.Parse(emails.Queued[auth.ResetPasswordEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	client.Get(link.RequestURI()).AssertInertia("filament/Page").
		AssertProp("page.schema.0.schema.0.schema.1.props.state.token", strings.TrimPrefix(link.Path, "/account/password-reset/reset/")).
		AssertProp("page.methodsUrl", "/account/password-reset/reset")
}

func TestAccountPagesEnforceTheApplicationPasswordPolicy(t *testing.T) {
	client := tests.New(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Password = rule.Password.Min(12).Numbers()
	}))
	form := map[string]any{"name": "Asha", "email": "asha@example.com", "password": "missing numbers", "password_confirmation": "missing numbers"}
	client.PostJSON("/account/register", form).AssertInvalid("password").AssertGuest()
	client.AssertDatabaseCount("users", 0)
	form["token"] = "invalid"
	client.PostJSON("/account/password-reset/reset", form).AssertInvalid("password").AssertGuest()
}
