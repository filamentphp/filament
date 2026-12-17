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
	client.Get("/app/dashboard").AssertOK()
	client.Get("/account/dashboard").AssertOK()
	client.Post("/admin/logout", nil).AssertRedirect("/admin/login").AssertGuest()
	client.Get("/account/dashboard").AssertRedirect("/account/login")
}

func TestAConflictingDemoEmailIsReportedWithoutPromotingTheMember(t *testing.T) {
	client := tests.New(t)
	member := client.Create(factories.User, func(user *models.User) { user.Email = "admin@example.com" })

	client.Command("db:seed admin").AssertFailed().AssertErrorOutputContains("before seeding admin@example.com")
	client.AssertDatabaseHas("users", db.Values{"id": member.ID, "is_admin": false})
}

func TestReseedingReportsAChangedDemoPasswordWithoutOverwritingIt(t *testing.T) {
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
		AssertProp("page.methodsUrl", "/account/email-verification/prompt").AssertProp("panel.actions.0.props.url", "/account/logout").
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
		options.Routes.Web = func(route *routing.Router, _ *config.Config) {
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
	client.Get("/account/password-reset/request").AssertProp("page.schema.0.schema.0.schema.2.props.extraAttributes.role", "status")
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
