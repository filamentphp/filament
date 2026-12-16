package filament_test

import (
	"context"
	"net/url"
	"strings"
	"testing"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/inertia"
	"go.laravel.com/mail"
	"go.laravel.com/mailtest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type panelUser struct {
	ID              int64
	Name            string
	Email           string
	Membership      string `db:",default"`
	EmailVerifiedAt *time.Time
	Password        string  `json:"-"`
	RememberToken   *string `json:"-"`
}

func (u panelUser) MailAddress() mail.Address {
	return mail.Address{Name: u.Name, Email: u.Email}
}

var userMigration = db.Migration{Name: "2026_12_16_000000_create_panel_users", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "panel_users", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.String("email").Unique()
		table.String("membership").Default("member")
		table.Timestamp("email_verified_at").Nullable()
		table.String("password")
		table.RememberToken()
	})
}}

func TestAccountPagesRequireLoginAnExplicitDecisionAndTheirOwnSlugs(t *testing.T) {
	missing := filament.NewPanel("staff")
	missing.Login[panelUser]()
	for _, test := range []struct {
		panel *filament.Panel
		want  string
	}{
		{missing, "explicit CanAccessPanel"},
		{filament.NewPanel("staff").LoginPage(func(page *filament.LoginPage) { page.Title("Staff") }), "require Login"},
		{filament.NewPanel("staff").PasswordReset(), "require Login"},
		{filament.NewPanel("staff").Registration(), "require Login"},
		{filament.NewPanel("staff").EmailVerification(), "require Login"},
		{filament.NewPanel("staff").Login[struct{}]().CanAccessPanel(true).PasswordReset(), "mail.Recipient"},
		{filament.NewPanel("staff").Login[panelUser]().CanAccessPanel(true).Pages(filament.NewPage("login")), "same slug"},
		{loginPanel("staff").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
			page.Form.Schema(filament.NewSchema(page.Email, page.Email))
		}), "more than one component has the key"},
	} {
		if err := startupError(test.panel); err == nil || !strings.Contains(err.Error(), test.want) {
			t.Fatalf("got %v, want an error containing %q", err, test.want)
		}
	}
}

func loginPanel(id string) *filament.PanelLogin[panelUser] {
	return filament.NewPanel(id).Middleware(auth.Session[panelUser]{}).Login[panelUser]()
}

const (
	authHeader = "authPage.schema.0.schema.0.schema.0"
	authForm   = "authPage.schema.0.schema.0.schema.1"
)

func TestAccountPagesInheritTitlesAndKeepExplicitLabelsInEitherOrder(t *testing.T) {
	panel := loginPanel("workspace").CanAccessPanel(true).Registration().PasswordReset().EmailVerification()
	panel.LoginPage(func(page *filament.LoginPage) {
		page.Title("Enter")
		page.Remember.Label("Keep me signed in")
	}).RegistrationPage(func(page *filament.RegistrationPage) {
		page.Title("Join")
		page.Name.Label("Full name")
	}).RequestPasswordResetPage(func(page *filament.RequestPasswordResetPage) {
		page.Title("Request a link")
		page.LoginAction.Label("Cancel")
	}).ResetPasswordPage(func(page *filament.ResetPasswordPage) {
		page.Title("Recovery")
		page.Header.Heading("Choose a password")
		page.Form.SubmitActionLabel("Update")
	}).EmailVerificationPage(func(page *filament.AuthPage) {
		page.Header.Heading("Confirm your address")
		page.Form.SubmitActionLabel("Send again")
		page.Title("Verification").Content(filament.NewSchema(page.Header, page.Form))
	})
	client := newClient(t, panel.Path("work")).WithoutRedirects()
	emails := mailtest.New(client)
	client.Get("/work/login").AssertProp(authHeader+".props.heading", "Enter").
		AssertProp(authHeader+".schema.1.props.url", "/work/register").
		AssertProp(authForm+".props.submitActionLabel", "Enter").
		AssertProp(authForm+".schema.2.props.label", "Keep me signed in")
	client.Get("/work/register").AssertProp(authHeader+".props.heading", "Join").
		AssertProp(authForm+".props.submitActionLabel", "Join").
		AssertProp(authForm+".schema.0.props.label", "Full name")
	client.Get("/work/password-reset/request").AssertProp(authHeader+".props.heading", "Request a link").
		AssertProp(authHeader+".schema.0.props.label", "Cancel").AssertProp(authForm+".props.submitActionLabel", "Send email")
	client.Get("/work/password-reset/reset/example").AssertProp("authPage.title", "Recovery").
		AssertProp(authHeader+".props.heading", "Choose a password").AssertProp(authForm+".props.submitActionLabel", "Update")
	client.Post("/work/register", url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}).
		AssertAuthenticated().AssertRedirect("/work/email-verification/prompt")
	emails.AssertQueuedTimes[auth.VerificationEmail](1)
	client.Get("/work/email-verification/prompt").AssertProp("authPage.title", "Verification").
		AssertProp("authPage.schema.0.props.heading", "Confirm your address").
		AssertProp("authPage.schema.1.props.submitActionLabel", "Send again")
}

func TestLoginTitleDoesNotOverrideAnExplicitHeadingOrSubmitLabel(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
		page.Header.Heading("Welcome")
		page.Form.SubmitActionLabel("Continue")
		page.Title("Access")
	}))
	client.Get("/staff/login").AssertProp("authPage.title", "Access").
		AssertProp(authHeader+".props.heading", "Welcome").
		AssertProp(authForm+".props.submitActionLabel", "Continue")
}

func TestSimpleHeadersAndCheckboxesWorkInOrdinaryForms(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		schemas.NewSimpleHeader("Updates").Logo("Workspace").WithoutLogo().Schema([]string{"Choose notifications"}),
		forms.NewCheckbox("send_updates").Default(true),
	)))
	client.Get(editPage).AssertProp("page.schema.0.props.state.send_updates", true).
		AssertPropMissing("page.schema.0.schema.0.props.logo").
		AssertProp("page.schema.0.schema.0.schema.0.props.content", "Choose notifications")
	assertErrors(t, submit(client, map[string]any{"send_updates": "invalid"}), "send_updates")
	assertSubmitted(t, submit(client, map[string]any{"send_updates": false}))
	if submitted["send_updates"] != false {
		t.Fatalf("got %v, want false", submitted["send_updates"])
	}
}

func TestAccountPagesPreserveSharedAuthProps(t *testing.T) {
	share := web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		inertia.Share(r, "auth", inertia.Props{"user": nil})

		return next(r)
	})
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).Middleware(share))
	client.Get("/staff/login").AssertProp("auth.user", nil).AssertProp("authPage.screen", "login")
}

func TestPanelAccessIsCheckedBeforeLoginAndOnEveryRequest(t *testing.T) {
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(false).Registration(),
		loginPanel("projects").CanAccessPanel(func(user *panelUser) bool {
			return user.ID != 0 && user.Membership == "member"
		}).Path("work").Registration().Pages(filament.NewPage("dashboard"), filament.NewSimplePage("welcome")),
	).WithoutRedirects()
	form := url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}
	client.Post("/staff/register", form).AssertForbidden().AssertGuest()
	client.AssertDatabaseCount("panel_users", 0)
	client.Post("/work/register", form).AssertRedirect("/work").AssertAuthenticated()
	client.Post("/work/logout", nil).AssertRedirect("/work/login").AssertGuest()
	client.Post("/work/register", form).AssertInvalid("email").AssertGuest()

	client.Get("/work/dashboard?project=harbour").AssertRedirect("/work/login")
	client.Get("/staff/dashboard").AssertRedirect("/staff/login")
	client.WithHeader("Accept", "application/json").Get("/work/dashboard").AssertUnauthorized()
	login := map[string]any{"email": form.Get("email"), "password": form.Get("password"), "remember": true}
	client.PostJSON("/staff/login", login).AssertInvalid("email").AssertGuest().AssertCookieMissing("remember_web")
	client.PostJSON("/work/login", login).AssertRedirect("/work/dashboard?project=harbour").AssertAuthenticated().AssertCookiePresent("remember_web")
	client.Get("/staff/dashboard").AssertForbidden()
	client.Get("/work/dashboard").AssertOK().AssertProp("panel.logoutUrl", "/work/logout")
	client.Get("/work/welcome").AssertOK().AssertProp("page.simple", true)
	client.PostJSON("/work/login", login).AssertForbidden()

	if _, err := model.Query[panelUser]().Where("name", "=", "Asha").Update(client.Context(), db.Values{"membership": "former"}); err != nil {
		t.Fatal(err)
	}
	client.Get("/work").AssertForbidden()
	client.Get("/work/dashboard").AssertForbidden()
	client.PostJSON("/work/dashboard", nil).AssertForbidden()
	client.Get("/work/welcome").AssertForbidden()
	client.PostJSON("/work/welcome", nil).AssertForbidden()
	client.WithHeader("X-Filament-Upload", "metadata").PostJSON("/work/dashboard", nil).AssertForbidden()
	client.Post("/work/logout", nil).AssertGuest().AssertCookieExpired("remember_web")
}

func TestLoginAttemptsAreRateLimited(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true))
	form := map[string]any{"email": "unknown@example.com", "password": "invalid"}
	for range 6 {
		client.PostJSON("/staff/login", form).AssertInvalid("email").AssertGuest()
	}
	client.PostJSON("/staff/login", form).AssertTooManyRequests()
	client.WithHeader("X-Inertia", "true").WithoutRedirects().Post("/staff/login", url.Values{"email": {"UNKNOWN@example.com"}, "password": {"invalid"}}).AssertInvalid("rateLimit")
	client.PostJSON("/staff/login", map[string]any{"email": "another@example.com", "password": "invalid"}).AssertInvalid("email")
}

func TestOnlyTheRequestingPanelCanApproveItsRegistrationVerificationAndReset(t *testing.T) {
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(false).PasswordReset().EmailVerification(),
		loginPanel("account").CanAccessPanel(true).Registration().PasswordReset().EmailVerification(),
	).WithoutRedirects()
	emails := mailtest.New(client)
	form := url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}
	client.Post("/account/register", form).AssertAuthenticated().AssertRedirect("/account/email-verification/prompt")
	emails.AssertQueuedTimes[auth.VerificationEmail](1)
	link, err := url.Parse(emails.Queued[auth.VerificationEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	client.Post("/account/logout", nil).AssertGuest()
	client.Get("/account/dashboard?tab=2").AssertRedirect("/account/login")
	client.Get(link.RequestURI()).AssertRedirect("/account/login")
	client.Post("/account/login", form).AssertRedirect(link.RequestURI())
	client.Get(link.RequestURI()).AssertRedirect("/account/dashboard?tab=2")
	client.Post("/account/logout", nil).AssertGuest()

	request := url.Values{"email": form["email"]}
	client.Post("/staff/password-reset/request", request).AssertRedirect("/staff/password-reset/request")
	emails.AssertQueuedTimes[auth.ResetPasswordEmail](0)
	client.Post("/account/password-reset/request", request).AssertRedirect("/account/password-reset/request")
	emails.AssertQueuedTimes[auth.ResetPasswordEmail](1)
	link, err = url.Parse(emails.Queued[auth.ResetPasswordEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	token := strings.TrimPrefix(link.Path, "/account/password-reset/reset/")
	client.Get(link.RequestURI()).AssertOK().AssertProp("authPage.token", token).
		AssertProp(authForm+".props.state.email", form.Get("email")).
		AssertProp(authForm+".schema.0.props.readOnly", true).
		AssertProp(authForm+".schema.1.props.autofocus", true)
	client.Get("/account/password-reset/reset?token=another").AssertProp("authPage.token", "another").
		AssertProp(authForm+".props.state.email", "").
		AssertProp(authForm+".schema.0.props.readOnly", false).
		AssertProp(authForm+".schema.0.props.autofocus", true)
	reset := url.Values{"email": form["email"], "token": {token}, "password": {"replacement password"}, "password_confirmation": {"replacement password"}}
	client.Post("/staff/password-reset/reset", reset).AssertForbidden().AssertGuest()
	client.Post("/account/password-reset/reset", reset).AssertRedirect("/account/login").AssertGuest()
	client.Post("/account/password-reset/reset", reset).AssertInvalid("email")
	client.Post("/account/login", form).AssertInvalid("email").AssertGuest()
	client.Post("/account/login", reset).AssertAuthenticated()
}
