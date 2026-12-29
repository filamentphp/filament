package filament_test

import (
	"context"
	"net/url"
	"strconv"
	"strings"
	"testing"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/eventtest"
	"go.laravel.com/hash"
	"go.laravel.com/inertia"
	"go.laravel.com/mail"
	"go.laravel.com/mailtest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/schema"
	"go.laravel.com/validation"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type panelUser struct {
	ID              int64
	Name            string
	Email           string
	Handle          *string
	Timezone        string
	Membership      string
	Newsletter      bool `db:",default"`
	EmailCodes      bool `db:",default"`
	EmailVerifiedAt *time.Time
	Password        string                                      `json:"-"`
	RememberToken   *string                                     `json:"-"`
	TwoFactor       *crypt.Encrypted[auth.TwoFactorCredentials] `json:"-"`
}

var (
	_ auth.MustVerifyEmail          = panelUser{}
	_ auth.TwoFactorAuthenticatable = panelUser{}
)

func (u panelUser) TwoFactorAccount() string { return u.Email }

func (u panelUser) TwoFactorCredentials() *auth.TwoFactorCredentials {
	if u.TwoFactor == nil {
		return nil
	}

	return &u.TwoFactor.Value
}

func (u panelUser) AuthIdentifier() string {
	return strconv.FormatInt(u.ID, 10)
}

func (u panelUser) AuthPassword() string {
	return u.Password
}

func (u panelUser) AuthRememberToken() string {
	return stringValue(u.RememberToken)
}

func (u panelUser) HasVerifiedEmail() bool {
	return u.EmailVerifiedAt != nil
}

func (u panelUser) EmailForVerification() string {
	return u.Email
}

func (u panelUser) MailAddress() mail.Address {
	return mail.Address{Name: u.Name, Email: u.Email}
}

func stringValue(value *string) string {
	if value == nil {
		return ""
	}

	return *value
}

var userMigration = db.Migration{Name: "2026_12_16_000000_create_panel_users", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "panel_users", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.String("email").Unique()
		table.String("handle").Nullable().Unique()
		table.String("timezone").Default("UTC")
		table.String("membership").Default("member")
		table.Boolean("newsletter").Default(true)
		table.Boolean("email_codes").Default(false)
		table.Timestamp("email_verified_at").Nullable()
		table.String("password")
		table.RememberToken()
		table.Text("two_factor").Nullable()
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "profile_members", func(table *schema.Blueprint) {
		table.BigIncrements("member_id")
		table.String("name")
		table.String("email").Nullable().Unique()
		table.String("password").Nullable()
		table.RememberToken()
		// Force a constraint failure unrelated to the address during confirmation.
		table.Boolean("email_verified").Default(false).Unique()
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
		{filament.NewPanel("staff").EmailVerification[panelUser](), "explicit CanAccessPanel"},
		{filament.NewPanel("staff").CanAccessPanel[panelUser](true).EmailVerification[profileMember](), "must name the panel's user type"},
		{filament.NewPanel("staff").CanAccessPanel[panelUser](true).EmailVerification[panelUser]().Registration(), "require Login"},
		{filament.NewPanel("staff").CanAccessPanel[panelUser](true).EmailVerification[panelUser]().PasswordReset(), "require Login"},
		{filament.NewPanel("staff").CanAccessPanel[panelUser](true).EmailVerification[panelUser]().LogoutAction(func(*filament.Action) {}), "require Login"},
		{filament.NewPanel("staff").Login[tenantMember]().CanAccessPanel(true).PasswordReset(), "mail.Recipient"},
		{loginPanel("staff").CanAccessPanel(true).EmailVerification[profileMember](), "must name the panel's user type"},
		{loginPanel("staff").EmailVerification[panelUser]().RequiresEmailVerification((func(*panelUser) bool)(nil)).CanAccessPanel(true), "non-nil condition"},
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

func TestPanelAccessCanUseTheApplicationSessionWithoutAccountRoutes(t *testing.T) {
	panel := filament.NewPanel("staff").Middleware(auth.Session[panelUser]{}).
		CanAccessPanel[panelUser](func(user *panelUser) bool { return user.Membership == "staff" })
	client := newClient(t, panel, filament.NewPanel("members").CanAccessPanel[panelUser](true)).WithoutRedirects()
	client.Get("/staff").AssertUnauthorized()
	client.Get("/staff/dashboard").AssertUnauthorized()
	client.PostJSON("/staff/dashboard", nil).AssertUnauthorized()
	client.Get("/staff/login").AssertNotFound()
	client.Post("/staff/logout", nil).AssertNotFound()
	member := client.ActingAs(&panelUser{Membership: "member"})
	member.Get("/members/dashboard").AssertOK().AssertPropMissing("panel.actions")
	member.Get("/staff/dashboard").AssertForbidden()
	member.PostJSON("/staff/dashboard", nil).AssertForbidden()
	client.ActingAs(&panelUser{Membership: "staff"}).Get("/staff/dashboard").AssertOK().AssertPropMissing("panel.actions")
}

func TestEmailVerificationUsesTheApplicationSessionWithoutPanelLoginOrLogout(t *testing.T) {
	panel := filament.NewPanel("projects").Middleware(auth.Session[panelUser]{}).
		CanAccessPanel[panelUser](true).EmailVerification[panelUser]().
		EmailVerificationPage(func(page *filament.EmailVerificationPage) { page.Title("Verify your address") })
	user := panelUser{Name: "Asha", Email: "asha@example.com"}
	client := newClient(t, panel, webRoutes(func(route *routing.Router) {
		route.Post("/sign-in", func(r *web.Request) *web.Response {
			if err := auth.Login(r, &user, false); err != nil {
				return web.Fail(err)
			}

			return web.Text("Signed in")
		}).Middleware(auth.Session[panelUser]{})
	})).WithoutRedirects()
	if err := model.Create(client.Context(), &user); err != nil {
		t.Fatal(err)
	}
	emails := mailtest.New(client)
	client.Post("/sign-in", nil).AssertOK().AssertAuthenticated()
	client.Get("/projects/login").AssertNotFound()
	client.Post("/projects/logout", nil).AssertNotFound()
	const prompt = "/projects/email-verification/prompt"
	client.Get("/projects/dashboard?project=harbour").AssertRedirect(prompt)
	client.PostJSON("/projects/dashboard", nil).AssertForbidden()
	client.Get(prompt).AssertOK().AssertProp("page.title", "Verify your address").AssertProp("page.methodsUrl", prompt).AssertPropMissing("panel.actions")
	client.PostJSON(prompt, call("resend", "action", nil, nil)).AssertOK()
	emails.AssertQueuedTimes[auth.VerificationEmail](1)
	link, err := url.Parse(emails.Queued[auth.VerificationEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	client.Get(link.RequestURI() + "&extra=1").AssertForbidden()
	client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "email_verified_at": nil})
	client.Get(link.RequestURI()).AssertRedirect("/projects/dashboard?project=harbour")
	client.Get("/projects/dashboard").AssertOK().AssertPropMissing("panel.actions")
}

func TestEmailVerificationRequiresTheSameAdmittedApplicationUserWithoutPanelLogin(t *testing.T) {
	panel := filament.NewPanel("projects").Middleware(auth.Session[panelUser]{}).
		CanAccessPanel[panelUser](func(user *panelUser) bool { return user.Membership == "staff" }).EmailVerification[panelUser]()
	client := newClient(t, panel).WithoutRedirects()
	emails := mailtest.New(client)
	user := panelUser{Name: "Asha", Email: "asha@example.com", Membership: "staff"}
	other := panelUser{Name: "Ben", Email: "ben@example.com", Membership: "staff"}
	for _, account := range []*panelUser{&user, &other} {
		if err := model.Create(client.Context(), account); err != nil {
			t.Fatal(err)
		}
	}
	const prompt = "/projects/email-verification/prompt"
	resend := call("resend", "action", nil, nil)
	client.ActingAs(&user).PostJSON(prompt, resend).AssertOK()
	emails.AssertQueuedTimes[auth.VerificationEmail](1)
	link, err := url.Parse(emails.Queued[auth.VerificationEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	client.Get("/projects/dashboard").AssertUnauthorized()
	client.Get(prompt).AssertUnauthorized()
	client.PostJSON(prompt, resend).AssertUnauthorized()
	client.Get(link.RequestURI()).AssertUnauthorized()
	user.Membership = "former"
	denied := client.ActingAs(&user)
	denied.Get(prompt).AssertForbidden()
	denied.PostJSON(prompt, resend).AssertForbidden()
	denied.Get(link.RequestURI()).AssertForbidden()
	client.ActingAs(&other).Get(link.RequestURI()).AssertForbidden()
	emails.AssertQueuedTimes[auth.VerificationEmail](1)
	client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "email_verified_at": nil})
	client.AssertDatabaseHas("panel_users", db.Values{"id": other.ID, "email_verified_at": nil})
}

func TestEmailVerificationThrottlesResendsWithoutPanelLogin(t *testing.T) {
	panel := filament.NewPanel("projects").Middleware(auth.Session[panelUser]{}).CanAccessPanel[panelUser](true).EmailVerification[panelUser]()
	client := newClient(t, panel).ActingAs(&panelUser{ID: 1, Email: "asha@example.com"})
	emails := mailtest.New(client)
	const prompt = "/projects/email-verification/prompt"
	resend := call("resend", "action", nil, nil)
	for range 6 {
		client.PostJSON(prompt, resend).AssertOK()
	}
	client.PostJSON(prompt, resend).AssertTooManyRequests()
	emails.AssertQueuedTimes[auth.VerificationEmail](6)
}

func TestLogoutActionsRequireAURLWithoutSurfaces(t *testing.T) {
	for name, configure := range map[string]func(*filament.Action){
		"blank": func(action *filament.Action) { action.URL(" ") },
		"method": func(action *filament.Action) {
			action.Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "", nil }))
		},
		"submit":       func(action *filament.Action) { action.Submit() },
		"modal":        func(action *filament.Action) { action.Modal(schemas.NewModal()) },
		"confirmation": func(action *filament.Action) { action.RequiresConfirmation(true) },
		"surface":      func(action *filament.Action) { action.Surface("details", schemas.NewModal()) },
	} {
		t.Run(name, func(t *testing.T) {
			panel := loginPanel("staff").CanAccessPanel(true).LogoutAction(configure)
			if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "LogoutAction must be a URL action") {
				t.Fatalf("got %v, want an invalid logout action error", err)
			}
		})
	}
}

const (
	authHeader = "page.schema.0.schema.0.schema.0"
	authForm   = "page.schema.0.schema.0.schema.1"
)

func TestAccountPagesInheritTitlesAndKeepExplicitLabelsInEitherOrder(t *testing.T) {
	panel := loginPanel("workspace").CanAccessPanel(true).Registration().PasswordReset().EmailVerification[panelUser]()
	panel.LogoutAction(func(action *filament.Action) {
		action.Label("Leave workspace").Color(filament.ColorDanger)
	})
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
	}).EmailVerificationPage(func(page *filament.EmailVerificationPage) {
		page.Header.Heading("Confirm your address")
		page.ResendAction.Label("Send again")
		page.Title("Verification").Content(filament.NewSchema(page.Header, page.ResendAction))
	})
	client := newClient(t, panel.Path("work")).WithoutRedirects()
	emails := mailtest.New(client)
	client.Get("/work/login").AssertInertia("filament/Page").AssertProp("page.simple", true).
		AssertProp("page.title", "Enter").AssertProp("page.heading", "Enter").
		AssertProp("page.methodsUrl", "/work/login").AssertPropMissing("page.submitUrl").
		AssertPropMissing("page.submitData").AssertPropMissing("panel.actions").
		AssertProp("page.schema.0.schema.0.props.extraAttributes.class", "fi-simple-page-card").
		AssertProp(authForm+".props.submitDirectly", true).
		AssertProp(authHeader+".props.heading", "Enter").
		AssertProp(authHeader+".schema.1.props.url", "/work/register").
		AssertProp(authForm+".props.submitActionLabel", "Enter").
		AssertProp(authForm+".schema.2.props.label", "Keep me signed in")
	client.Get("/work/register").AssertProp(authHeader+".props.heading", "Join").
		AssertProp(authForm+".props.submitActionLabel", "Join").
		AssertProp(authForm+".schema.0.props.label", "Full name")
	client.Get("/work/password-reset/request").AssertProp(authHeader+".props.heading", "Request a link").
		AssertProp(authHeader+".schema.0.props.label", "Cancel").AssertProp(authForm+".props.submitActionLabel", "Send email")
	client.Get("/work/password-reset/reset/example").AssertProp("page.title", "Recovery").
		AssertProp(authHeader+".props.heading", "Choose a password").AssertProp(authForm+".props.submitActionLabel", "Update")
	client.Post("/work/register", url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}).
		AssertAuthenticated().AssertRedirect("/work/email-verification/prompt")
	emails.AssertQueuedTimes[auth.VerificationEmail](1)
	client.Get("/work/email-verification/prompt").AssertProp("page.title", "Verification").
		AssertProp("page.schema.0.props.heading", "Confirm your address").
		AssertProp("page.schema.1.props.label", "Send again").
		AssertPropMissing("page.schema.2").
		AssertProp("panel.actions.0.props.url", "/work/logout").AssertProp("panel.actions.0.props.postToUrl", true).
		AssertProp("panel.actions.0.props.label", "Leave workspace").AssertProp("panel.actions.0.props.color", "danger")
}

func TestLoginTitleDoesNotOverrideAnExplicitHeadingOrSubmitLabel(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
		page.Header.Heading("Welcome")
		page.Form.SubmitActionLabel("Continue")
		page.Title("Access")
	}))
	client.Get("/staff/login").AssertProp("page.title", "Access").
		AssertProp(authHeader+".props.heading", "Welcome").
		AssertProp(authForm+".props.submitActionLabel", "Continue")
}

func TestAccountPasswordsUseTheRequestDefaultUnlessOverridden(t *testing.T) {
	panel := loginPanel("staff").CanAccessPanel(true).Registration().PasswordReset().
		RegistrationPage(func(page *filament.RegistrationPage) { page.PasswordConfirmation.Revealable(true) }).
		RevealablePasswords(func(ctx *filament.Context) (bool, error) {
			return ctx.Request().Header.Get("X-Reveal") == "yes", nil
		})
	client := newClient(t, panel)
	for _, reveal := range []bool{false, true} {
		if reveal {
			client = client.WithHeader("X-Reveal", "yes")
		}
		client.Get("/staff/login").AssertProp(authForm+".schema.1.props.revealable", reveal)
		client.Get("/staff/register").AssertProp(authForm+".schema.2.props.revealable", reveal).
			AssertProp(authForm+".schema.3.props.revealable", true)
		client.Get("/staff/password-reset/reset").AssertProp(authForm+".schema.1.props.revealable", reveal).
			AssertProp(authForm+".schema.2.props.revealable", reveal)
	}
}

func TestAccountVerificationCanBeOptionalAndStillSendLinks(t *testing.T) {
	var resends int
	client := newClient(t,
		loginPanel("projects").CanAccessPanel(true).Registration().EmailVerification[panelUser]().RequiresEmailVerification(false),
		loginPanel("required").EmailVerification[panelUser]().RequiresEmailVerification(false).CanAccessPanel(true).EmailVerification[panelUser](),
		loginPanel("members").EmailVerification[panelUser]().RequiresEmailVerification(func(user *panelUser) bool { return user.Name != "Asha" }).CanAccessPanel(true),
		loginPanel("staff").EmailVerification[panelUser]().
			RequiresEmailVerification(func(user *panelUser) bool { return user.Name == "Asha" }).
			CanAccessPanel(true).
			EmailVerificationPage(func(page *filament.EmailVerificationPage) {
				page.ResendAction.Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) {
					resends++

					return nil, nil
				}))
			}),
	).WithoutRedirects()
	emails := mailtest.New(client)
	client.Post("/projects/register", url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}).
		AssertAuthenticated().AssertRedirect("/projects")
	client.Get("/projects/dashboard").AssertOK()
	client.Get("/members/dashboard").AssertOK()
	client.Get("/required/dashboard").AssertRedirect("/required/email-verification/prompt")
	client.Get("/staff/dashboard").AssertRedirect("/staff/email-verification/prompt")
	resend := call("resend", "action", nil, nil)
	client.PostJSON("/staff/email-verification/prompt", resend).AssertOK().AssertSessionMissing("filament.notifications")
	client.Get("/projects/email-verification/prompt").AssertOK().AssertProp(authForm+".key", "resend").
		AssertProp(authForm+".props.action.method", "action").
		AssertProp(authForm+".props.successNotificationTitle", "A new verification link has been sent.")
	client.PostJSON("/projects/email-verification/prompt", resend).AssertOK().AssertSessionMissing("filament.notifications")
	emails.AssertQueuedTimes[auth.VerificationEmail](2)
	link, err := url.Parse(emails.Queued[auth.VerificationEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	client.Get(link.RequestURI()).AssertRedirect("/projects")
	client.PostJSON("/staff/email-verification/prompt", resend).AssertRedirect("/staff/dashboard")
	client.Get("/staff/dashboard").AssertOK()
	if resends != 1 {
		t.Fatalf("got %d custom resends, want 1 before verification only", resends)
	}
}

func TestAccountFormsValidateAndTransformFieldsBeforeTheBuiltInOperation(t *testing.T) {
	var checks int
	panel := loginPanel("projects").CanAccessPanel(func(*panelUser) bool {
		checks++

		return true
	}).Registration().RegistrationPage(func(page *filament.RegistrationPage) {
		page.Form.Schema(filament.NewSchema(
			page.Name.SubmitUsing(func(_ *filament.Context, value any) (any, error) {
				return strings.ToUpper(value.(string)), nil
			}),
			page.Email, page.Password, page.PasswordConfirmation,
			forms.NewTextInput("timezone").Required(true),
			forms.NewCheckbox("subscribe").Attribute("newsletter"),
			forms.NewTextInput("invitation").Required(true).Submitted(false),
		))
	}).LoginPage(func(page *filament.LoginPage) {
		page.Form.SubmitAction(func(action *actions.Action) *actions.Action {
			return action.Icon(filament.HeroiconArrowRight)
		}).Schema(filament.NewSchema(page.Email, page.Password))
		page.Title("Enter projects")
	})
	staff := loginPanel("staff").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
		page.Remember.SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			if value == true {
				return "1", nil
			}

			return "0", nil
		})
	})
	client := newClient(t, panel, staff).WithoutRedirects()
	form := url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"mismatch"}}
	client.Post("/projects/register", form).AssertInvalid("timezone", "invitation")
	form.Set("timezone", "Europe/London")
	form.Set("invitation", "Harbour")
	client.Post("/projects/register", form).AssertInvalid("password").AssertSessionMissingInput("invitation")
	client.AssertDatabaseCount("panel_users", 0)
	form.Set("password_confirmation", form.Get("password"))
	form.Set("membership", "staff")
	form.Set("subscribe", "0")
	client.Post("/projects/register", form).AssertRedirect("/projects").AssertAuthenticated()
	client.AssertDatabaseHas("panel_users", db.Values{"name": "ASHA", "timezone": "Europe/London", "membership": "member", "newsletter": false})
	user, err := model.Query[panelUser]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if !hash.Check(form.Get("password"), user.Password) {
		t.Fatal("expected the stored hash to match the confirmed password")
	}
	client.Post("/projects/logout", nil).AssertGuest()
	client.Get("/projects/login").AssertProp(authForm+".props.submitDirectly", true).
		AssertProp(authForm+".schema.2.schema.0.props.label", "Enter projects").
		AssertProp(authForm+".schema.2.schema.0.props.icon", filament.HeroiconArrowRight)
	form.Set("remember", "1")
	client.Post("/projects/login", form).AssertAuthenticated().AssertCookieMissing("remember_web")
	if checks != 4 {
		t.Fatalf("got %d access checks, want 2 per sign-in (before login and before redirect)", checks)
	}
	client.Post("/projects/logout", nil).AssertGuest()
	client.Post("/staff/login", form).AssertAuthenticated().AssertCookiePresent("remember_web")
}

func TestRegistrationReportsAnEmailConflictAfterValidation(t *testing.T) {
	user := panelUser{Name: "Asha", Email: "asha@example.com"}
	client := newClient(t, loginPanel("projects").CanAccessPanel(true).Registration().RegistrationPage(func(page *filament.RegistrationPage) {
		page.Email.SubmitUsing(func(*filament.Context, any) (any, error) { return user.Email, nil })
	}))
	if err := model.Create(client.Context(), &user); err != nil {
		t.Fatal(err)
	}
	client.PostJSON("/projects/register", map[string]any{"name": "Ben", "email": "ben@example.com", "password": "example password", "password_confirmation": "example password"}).
		AssertInvalidMessage("email", "The email has already been taken.").AssertGuest()
	client.AssertDatabaseCount("panel_users", 1)
	client.AssertDatabaseHas("panel_users", db.Values{"name": "Asha", "email": user.Email})
}

func TestRegistrationDoesNotRedirectBackToSignUpWhenVerificationMailFails(t *testing.T) {
	client := newClient(t, loginPanel("projects").CanAccessPanel(true).Registration().EmailVerification[panelUser]().RegistrationPage(func(page *filament.RegistrationPage) {
		page.Email.SubmitUsing(func(*filament.Context, any) (any, error) { return "invalid-recipient", nil })
	})).WithoutRedirects()
	events := eventtest.New(client, eventtest.Only(model.Created[panelUser]{}))
	client.Post("/projects/register", url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}).
		AssertInternalServerError().AssertGuest()
	client.AssertDatabaseCount("panel_users", 1)
	events.AssertDispatchedTimes[model.Created[panelUser]](1)
}

func TestAccountFieldsKeepTheirRulesWhenTheHandlerIsReplaced(t *testing.T) {
	var submissions []map[string]any
	record := func(_ *filament.Context, values map[string]any) error {
		submissions = append(submissions, values)

		return nil
	}
	client := newClient(t, loginPanel("projects").CanAccessPanel(true).Registration().PasswordReset().
		RegistrationPage(func(page *filament.RegistrationPage) { page.Form.WithoutPersistence().SubmitUsing(record) }).
		ResetPasswordPage(func(page *filament.ResetPasswordPage) { page.Form.SubmitUsing(record) })).WithoutRedirects()
	user := panelUser{Name: "Asha", Email: "asha@example.com"}
	if err := model.Create(client.Context(), &user); err != nil {
		t.Fatal(err)
	}
	client.Get("/projects/register").AssertProp(authForm+".schema.0.props.maxLength", 255).
		AssertProp(authForm+".schema.1.props.maxLength", 255)
	form := map[string]any{"name": strings.Repeat("a", 256), "email": user.Email, "password": "example password", "password_confirmation": "example password", "token": "example"}
	client.PostJSON("/projects/register", form).AssertInvalid("name", "email")
	form["name"], form["email"] = "Ben", "ben@example.com"
	for _, test := range []struct{ path, redirect string }{
		{"/projects/register", "/projects/register"},
		{"/projects/password-reset/reset", "/projects/login"},
	} {
		for _, password := range []string{"short", strings.Repeat("a", 73)} {
			form["password"], form["password_confirmation"] = password, password
			client.PostJSON(test.path, form).AssertInvalid("password")
		}
		form["password"], form["password_confirmation"] = "example password", "mismatch"
		client.PostJSON(test.path, form).AssertInvalid("password")
		form["password_confirmation"] = form["password"]
		client.PostJSON(test.path, form).AssertRedirect(test.redirect)
	}
	assertJSONEqual(t, submissions, []map[string]any{
		{"name": "Ben", "email": "ben@example.com", "password": "example password"},
		{"email": "ben@example.com", "password": "example password", "token": "example"},
	})
}

func TestAccountOperationsRejectMissingOrInvalidTransformedCredentials(t *testing.T) {
	change := func(*filament.Context, any) (any, error) { return "different password", nil }
	client := newClient(t, loginPanel("projects").CanAccessPanel(true).Registration().PasswordReset().
		LoginPage(func(page *filament.LoginPage) { page.Password.Submitted(false) }).
		RegistrationPage(func(page *filament.RegistrationPage) {
			page.Password.SubmitUsing(change)
		}).RequestPasswordResetPage(func(page *filament.RequestPasswordResetPage) {
		page.Email.SubmitUsing(func(*filament.Context, any) (any, error) { return false, nil })
	}).ResetPasswordPage(func(page *filament.ResetPasswordPage) {
		page.Password.SubmitUsing(change)
	}))
	form := map[string]any{"name": "Asha", "email": "asha@example.com", "password": "example password", "password_confirmation": "example password", "token": "example"}
	client.PostJSON("/projects/login", form).AssertInvalid("password").AssertGuest()
	client.PostJSON("/projects/register", form).AssertInvalidMessage("password", "The password must be submitted unchanged.").AssertGuest()
	client.PostJSON("/projects/password-reset/request", form).AssertInvalid("email")
	client.PostJSON("/projects/password-reset/reset", form).AssertInvalidMessage("password", "The password must be submitted unchanged.")
	client.AssertDatabaseCount("panel_users", 0)
}

func TestAccountReplacementFormWithoutAHandlerValidatesButDoesNotRegister(t *testing.T) {
	client := newClient(t, loginPanel("projects").CanAccessPanel(true).Registration().RegistrationPage(func(page *filament.RegistrationPage) {
		page.Content(filament.NewSchema(forms.NewForm("form").SubmitDirectly(true).Schema(filament.NewSchema(
			page.Name, page.Email, page.Password, page.PasswordConfirmation,
		))))
	})).WithoutRedirects()
	client.Post("/projects/register", nil).AssertInvalid("email").AssertGuest()
	client.Post("/projects/register", url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}).
		AssertRedirect("/projects/register").AssertGuest()
	client.AssertDatabaseCount("panel_users", 0)
}

func TestAccountSubmissionUsesOnlyTheVisibleFormUnderItsKeyedLayout(t *testing.T) {
	var submissions []map[string]any
	var fills int
	client := newClient(t, loginPanel("projects").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
		form := forms.NewForm("access").SubmitDirectly(true).FillUsing(func(*filament.Context) (map[string]any, error) {
			fills++

			return nil, nil
		}).Schema(filament.NewSchema(
			forms.NewTextInput("code").Required(true).MinLength(5).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
				return strings.ToUpper(value.(string)), nil
			}),
			forms.NewTextInput("helper").Submitted(false),
		)).SubmitResultUsing(func(_ *filament.Context, values map[string]any) (*web.Response, error) {
			if values["code"] != "HARBOUR" {
				return nil, &web.InputError{Fields: validation.Errors{{Field: "code", Messages: []string{"Unknown code."}}}}
			}
			submissions = append(submissions, values)

			return web.Redirect("/elsewhere"), nil
		})
		page.Content(filament.NewSchema(page.Form.Hidden(true), page.Section.Key("card").Schema(filament.NewSchema(form))))
	})).WithoutRedirects()
	client.Get("/projects/login").AssertProp("page.schema.1.schema.0.key", "card.access")
	client.Post("/projects/login", nil).AssertNotFound()
	client = client.WithHeader("X-Filament-Form", "card.access")
	client.Post("/projects/login", url.Values{"code": {"no"}}).AssertInvalid("code").AssertSessionMissingInput("code")
	client.Post("/projects/login", url.Values{"code": {"incorrect"}}).AssertInvalidMessage("code", "Unknown code.").AssertSessionMissingInput("code")
	client.PostJSON("/projects/login", map[string]any{"code": "harbour", "helper": "omitted", "component": "form", "method": "afterStateUpdated"}).
		AssertRedirect("/projects/login").AssertGuest()
	for range 3 {
		client.PostJSON("/projects/login", map[string]any{"code": "incorrect"}).AssertUnprocessable()
	}
	client.PostJSON("/projects/login", map[string]any{"code": "harbour"}).AssertTooManyRequests()
	client.WithHeader("X-Inertia", "true").Post("/projects/login", url.Values{"code": {"harbour"}}).
		AssertInvalid("rateLimit").AssertSessionMissingInput("code")
	assertJSONEqual(t, submissions, []map[string]any{{"code": "HARBOUR"}})
	if fills != 1 {
		t.Fatalf("got %d fills, want only the initial GET", fills)
	}
}

func TestAccountSubmissionRequiresAVisibleEnabledDirectForm(t *testing.T) {
	client := newClient(t,
		loginPanel("missing").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
			page.Content(filament.NewSchema(page.Header))
		}),
		loginPanel("hidden").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) { page.Section.Hidden(true) }),
		loginPanel("disabled").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) { page.Section.Disabled(true) }),
	)
	client.PostJSON("/missing/login", nil).AssertNotFound()
	client.PostJSON("/hidden/login", nil).AssertNotFound()
	client.PostJSON("/disabled/login", nil).AssertForbidden()
}

func TestAccountPagesAcceptMethodsForOrdinarySiblingForms(t *testing.T) {
	client := newClient(t, loginPanel("mixed").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
		page.Content(filament.NewSchema(page.Form, forms.NewForm("second").Schema(filament.NewSchema(forms.NewTextInput("code").Required(true)))))
	}))
	client.PostJSON("/mixed/login", nil).AssertInvalid("email", "password")
	client.PostJSON("/mixed/login", call("form", "submit", nil, nil)).AssertNotFound()
	for range 5 {
		assertErrors(t, client.PostJSON("/mixed/login", call("second", "submit", nil, nil)), "code")
	}
	client.PostJSON("/mixed/login", call("second", "submit", nil, nil)).AssertTooManyRequests()
	client.WithHeader("X-Filament-Upload", "metadata").PostJSON("/mixed/login", nil).AssertTooManyRequests()
	client.WithHeader("X-Filament-Form", "second").PostJSON("/mixed/login", nil).AssertNotFound()
}

func TestDirectFormsRejectUploadsAndCollectionsAtRegistration(t *testing.T) {
	editor := &uploadEditor{policy: documents()}
	editor.ComponentBase = filament.NewComponentBase(editor)
	for _, field := range []filament.Component{
		forms.NewFileUpload("documents"),
		forms.NewRepeater("documents").Schema(filament.NewSchema(forms.NewTextInput("name"))),
		receipt(documents()).Key("documents"),
		editor.Key("documents"),
	} {
		panel := loginPanel("staff").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
			page.Form.Schema(filament.NewSchema(schemas.NewSection("Files").Schema(filament.NewSchema(field))))
		})
		if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "form.documents") || !strings.Contains(err.Error(), "SubmitDirectly") {
			t.Fatalf("got %v, want a direct form error for form.documents", err)
		}
	}
}

func TestDirectFormsRejectCompetingSaveHandlersAtRegistration(t *testing.T) {
	panel := loginPanel("persistent").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
		page.Form.Persistence(filament.NewModelPersistence[panelUser]())
	})
	if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "SubmitUsing") {
		t.Fatalf("got %v, want a competing save handler error", err)
	}
}

func TestAccountHandlersThatSignInRespectPanelAccessAndTheIntendedPage(t *testing.T) {
	user := panelUser{Name: "Asha", Email: "asha@example.com"}
	signIn := func(ctx *filament.Context, _ map[string]any) error {
		return auth.Login(ctx.Request(), &user, false)
	}
	client := newClient(t,
		loginPanel("projects").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
			page.Form.Schema(filament.NewSchema()).SubmitUsing(signIn)
		}),
		loginPanel("staff").CanAccessPanel(false).Registration().RegistrationPage(func(page *filament.RegistrationPage) {
			page.Form.WithoutPersistence().Schema(filament.NewSchema()).SubmitUsing(signIn)
		}),
	).WithoutRedirects()
	if err := model.Create(client.Context(), &user); err != nil {
		t.Fatal(err)
	}
	client.Get("/projects/dashboard?tab=2").AssertRedirect("/projects/login")
	client.Post("/projects/login", nil).AssertAuthenticated().AssertRedirect("/projects/dashboard?tab=2")
	client.Post("/projects/logout", nil).AssertGuest()
	client.Post("/staff/register", nil).AssertForbidden()
}

func TestAccountResetHandlersReplaceBothOperationsWithoutFlashingSuccess(t *testing.T) {
	var submissions []map[string]any
	record := func(_ *filament.Context, data map[string]any) error {
		submissions = append(submissions, data)

		return nil
	}
	client := newClient(t, loginPanel("projects").CanAccessPanel(true).PasswordReset().
		RequestPasswordResetPage(func(page *filament.RequestPasswordResetPage) {
			page.Form.SubmitUsing(record)
		}).ResetPasswordPage(func(page *filament.ResetPasswordPage) {
		page.Form.Schema(filament.NewSchema(page.Email)).SubmitUsing(record)
	})).WithoutRedirects()
	client.Post("/projects/password-reset/request", url.Values{"email": {"asha@example.com"}}).
		AssertRedirect("/projects/password-reset/request").AssertSessionMissing("filament.notifications")
	client.Post("/projects/password-reset/reset", url.Values{"email": {"ben@example.com"}, "token": {"example"}}).
		AssertRedirect("/projects/login").AssertSessionMissing("filament.notifications").AssertGuest()
	assertJSONEqual(t, submissions, []map[string]any{{"email": "asha@example.com"}, {"email": "ben@example.com"}})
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
	client.Get("/staff/login").AssertProp("auth.user", nil).AssertProp("page.methodsUrl", "/staff/login")
}

func TestPanelAccessIsCheckedBeforeLoginAndOnEveryRequest(t *testing.T) {
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(false).Registration(),
		loginPanel("projects").CanAccessPanel(func(user *panelUser) bool {
			return user.ID != 0 && user.Membership == "member"
		}).Path("work").Registration().Pages(filament.NewPage("dashboard"), filament.NewSimplePage("welcome")),
	).WithoutRedirects()
	events := eventtest.New(client, eventtest.Only(model.Created[panelUser]{}))
	form := url.Values{"name": {"Asha"}, "email": {"asha@example.com"}, "password": {"example password"}, "password_confirmation": {"example password"}}
	client.Post("/staff/register", form).AssertForbidden().AssertGuest()
	client.AssertDatabaseCount("panel_users", 0)
	events.AssertNotDispatched[model.Created[panelUser]]()
	client.Post("/work/register", form).AssertRedirect("/work").AssertAuthenticated()
	events.AssertDispatchedTimes[model.Created[panelUser]](1)
	client.AssertDatabaseHas("panel_users", db.Values{"membership": "member", "timezone": "UTC", "newsletter": true})
	client.Post("/work/logout", nil).AssertRedirect("/work/login").AssertGuest()
	client.Post("/work/register", form).AssertInvalid("email").AssertGuest()

	client.Get("/work/dashboard?project=harbour").AssertRedirect("/work/login")
	client.Get("/staff/dashboard").AssertRedirect("/staff/login")
	client.WithHeader("Accept", "application/json").Get("/work/dashboard").AssertUnauthorized()
	login := map[string]any{"email": form.Get("email"), "password": form.Get("password"), "remember": true}
	client.PostJSON("/staff/login", login).AssertInvalid("email").AssertGuest().AssertCookieMissing("remember_web")
	client.PostJSON("/work/login", login).AssertRedirect("/work/dashboard?project=harbour").AssertAuthenticated().AssertCookiePresent("remember_web")
	client.Get("/staff/dashboard").AssertForbidden()
	client.Get("/work/dashboard").AssertOK().AssertProp("panel.actions.0.type", "button").AssertProp("panel.actions.0.key", "logout").
		AssertProp("panel.actions.0.props.label", "Sign out").AssertProp("panel.actions.0.props.color", "gray").
		AssertProp("panel.actions.0.props.url", "/work/logout").AssertProp("panel.actions.0.props.postToUrl", true)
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

func TestLoginLeavesEnrolledUsersSignedOutUntilTheApplicationChallenge(t *testing.T) {
	custom := loginPanel("custom").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
		page.Form.SubmitUsing(func(ctx *filament.Context, values map[string]any) error {
			user, err := auth.Validate[panelUser](ctx.Request(), values["email"].(string), values["password"].(string))
			if err != nil || user == nil {
				return err
			}

			return auth.LoginWithTwoFactor(ctx.Request(), user, false)
		})
	})
	work := loginPanel("work").CanAccessPanel(true).EmailVerification[panelUser]()
	client := newClient(t, loginPanel("staff").CanAccessPanel(false), work, custom, webRoutes(func(route *routing.Router) {
		route.Get("/challenge", func(*web.Request) *web.Response { return web.Text("Enter your code") }).Name("two-factor.challenge")
		route.Post("/challenge", func(r *web.Request) *web.Response {
			if err := auth.CompleteTwoFactorChallenge(r, r.FormValue("code")); err != nil {
				return web.Fail(err)
			}

			return auth.RedirectIntended("/")
		}).Middleware(auth.Session[panelUser]{})
	})).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	credentials, err := auth.GenerateTwoFactorCredentials(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if err := model.Update(client.Context(), &user, db.Values{"two_factor": new(crypt.NewEncrypted(credentials)), "email_verified_at": nil}); err != nil {
		t.Fatal(err)
	}
	emails := mailtest.New(client)
	client.ActingAs(&user).PostJSON("/work/email-verification/prompt", call("resend", "action", nil, nil)).AssertOK()
	link, err := url.Parse(emails.Queued[auth.VerificationEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	login := url.Values{"email": {user.Email}, "password": {"old password"}, "remember": {"1"}}
	client.Post("/staff/login", login).AssertInvalid("email").AssertGuest()
	client.Get("/work/dashboard?project=harbour").AssertRedirect("/work/login")
	client.Get(link.RequestURI()).AssertRedirect("/work/login")
	for range 4 {
		client.PostJSON("/work/login", map[string]any{"email": user.Email, "password": "incorrect"}).AssertUnprocessable()
	}
	client.Post("/work/login", login).AssertRedirect("/challenge").AssertGuest()
	client.WithHeader("X-Inertia", "true").Post("/work/login", login).AssertRedirect("/challenge").AssertGuest().AssertCookieMissing("remember_web")
	client.Post("/challenge", url.Values{"code": {credentials.RecoveryCodes()[0]}}).AssertRedirect("/work/login").AssertAuthenticated().AssertCookiePresent("remember_web")
	client.Get("/work/login").AssertRedirect(link.RequestURI())
	client.Get(link.RequestURI()).AssertRedirect("/work/dashboard?project=harbour")
	client.Post("/work/logout", nil).AssertGuest()
	client.Post("/custom/login", login).AssertRedirect("/challenge").AssertGuest()
	client.Post("/challenge", url.Values{"code": {credentials.RecoveryCodes()[1]}}).AssertRedirect("/custom/login").AssertAuthenticated()
}

func TestLoginAttemptsAreRateLimited(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true), loginPanel("work").CanAccessPanel(true)).WithIP("2001:db8::1")
	form := map[string]any{"email": "unknown@example.com", "password": "invalid"}
	for range 5 {
		client.PostJSON("/work/login", form).AssertUnprocessable().AssertInvalid("email").AssertGuest()
	}
	client.WithIP("2001:db8::ffff").PostJSON("/staff/login", map[string]any{"email": "UNKNOWN@example.com", "password": "invalid"}).AssertTooManyRequests()
	client.WithIP("2001:db8:0:1::1").PostJSON("/staff/login", form).AssertUnprocessable().AssertInvalid("email")
	client.WithHeader("X-Inertia", "true").WithoutRedirects().Post("/staff/login", url.Values{"email": {"UNKNOWN@example.com"}, "password": {"invalid"}, "invitation": {"custom"}}).
		AssertInvalid("email").AssertSessionMissingInput("invitation")
	client.PostJSON("/staff/login", map[string]any{"email": "another@example.com", "password": "invalid"}).AssertUnprocessable().AssertInvalid("email")
}

func TestOnlyTheRequestingPanelCanApproveItsRegistrationVerificationAndReset(t *testing.T) {
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(false).PasswordReset().EmailVerification[panelUser](),
		loginPanel("account").CanAccessPanel(true).Registration().PasswordReset().EmailVerification[panelUser](),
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
	// A denied account sees the same popup as anyone else.
	assertNotified(t, client, "/staff/password-reset/request", "success: We have emailed your password reset link.")
	emails.AssertQueuedTimes[auth.ResetPasswordEmail](0)
	client.Post("/account/password-reset/request", request).AssertRedirect("/account/password-reset/request")
	client.Get("/account/password-reset/request").AssertProp(authForm+".type", "form").
		AssertPropMissing("page.schema.0.schema.0.schema.2").AssertFlashMissing("filamentNotifications.1").
		AssertFlash("filamentNotifications.0.title", "We have emailed your password reset link.").
		AssertFlash("filamentNotifications.0.body", "If your account doesn't exist, you will not receive the email.").
		AssertFlash("filamentNotifications.0.status", "success")
	client.Get("/account/password-reset/request").AssertFlashMissing("filamentNotifications")
	emails.AssertQueuedTimes[auth.ResetPasswordEmail](1)
	link, err = url.Parse(emails.Queued[auth.ResetPasswordEmail]()[0].Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	token := strings.TrimPrefix(link.Path, "/account/password-reset/reset/")
	client.Get(link.RequestURI()).AssertOK().AssertProp(authForm+".props.state.token", token).
		AssertProp(authForm+".schema.3.type", "hidden").AssertProp(authForm+".schema.3.props.name", "token").
		AssertProp(authForm+".schema.3.props.required", true).AssertPropMissing("page.submitData").
		AssertProp("page.methodsUrl", "/account/password-reset/reset").AssertPropMissing("panel.actions").
		AssertProp(authForm+".props.state.email", form.Get("email")).
		AssertProp(authForm+".schema.0.props.readOnly", true).
		AssertProp(authForm+".schema.1.props.autofocus", true)
	client.Get("/account/password-reset/reset?token=another").AssertProp(authForm+".props.state.token", "another").
		AssertProp(authForm+".props.state.email", "").
		AssertProp(authForm+".schema.0.props.readOnly", false).
		AssertProp(authForm+".schema.0.props.autofocus", true)
	client.Post("/account/password-reset/reset?token="+url.QueryEscape(token), form).AssertInvalid("token").AssertGuest()
	reset := url.Values{"email": form["email"], "token": {token}, "password": {"replacement password"}, "password_confirmation": {"replacement password"}}
	client.Post("/staff/password-reset/reset", reset).AssertForbidden().AssertGuest()
	client.Post("/account/password-reset/reset", reset).AssertRedirect("/account/login").AssertGuest()
	assertNotified(t, client, "/account/login", "success: Your password has been reset.")
	client.Post("/account/password-reset/reset", reset).AssertInvalid("email")
	client.Post("/account/login", form).AssertInvalid("email").AssertGuest()
	client.Post("/account/login", reset).AssertAuthenticated()
}
