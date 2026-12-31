package filament_test

import (
	"context"
	"fmt"
	"net/url"
	"strconv"
	"strings"
	"testing"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/eventtest"
	"go.laravel.com/hash"
	"go.laravel.com/laraveltest"
	"go.laravel.com/mail"
	"go.laravel.com/mailtest"
	"go.laravel.com/model"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/realtime"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestProfileRequiresAnAccessDecisionAndItsOwnSlugAndURLAction(t *testing.T) {
	for _, test := range []struct {
		panel *filament.Panel
		want  string
	}{
		{filament.NewPanel("staff").Profile(), "explicit CanAccessPanel"},
		{filament.NewPanel("staff").CanAccessPanel[panelUser](true).Profile().Pages(filament.NewPage("profile")), "same slug"},
		{loginPanel("staff").CanAccessPanel(true).Profile().UserMenuItems(filament.ProfileAction().Submit()), "user menu items must be URL actions"},
		{loginPanel("staff").CanAccessPanel(true).EmailChangeVerification(true), "require Profile"},
		{loginPanel("staff").EmailChangeVerification((func(*panelUser) bool)(nil)).CanAccessPanel(true).Profile(), "non-nil condition"},
	} {
		if err := startupError(test.panel); err == nil || !strings.Contains(err.Error(), test.want) {
			t.Fatalf("got %v, want an error containing %q", err, test.want)
		}
	}
}

func profileUser(t *testing.T, client *laraveltest.Client, email string) panelUser {
	t.Helper()
	password, err := hash.Make(client.Context(), "old password")
	if err != nil {
		t.Fatal(err)
	}
	user := panelUser{Name: "Asha", Email: email, Password: password, Timezone: "Europe/London", Membership: "staff", EmailVerifiedAt: new(client.Now())}
	if err := model.Create(client.Context(), &user); err != nil {
		t.Fatal(err)
	}

	return user
}

type profileMember struct {
	ID            int64 `db:"member_id"`
	Name          string
	Email         *string
	EmailVerified bool
	Password      *string `json:"-"`
	RememberToken *string `json:"-"`
}

var _ auth.MustVerifyEmail = profileMember{}

func (m profileMember) AuthIdentifier() string {
	return strconv.FormatInt(m.ID, 10)
}

func (m profileMember) AuthPassword() string {
	return stringValue(m.Password)
}

func (m profileMember) AuthRememberToken() string {
	return stringValue(m.RememberToken)
}

func (m profileMember) HasVerifiedEmail() bool {
	return m.EmailVerified
}

func (m profileMember) EmailForVerification() string {
	return stringValue(m.Email)
}

func (m profileMember) MailAddress() mail.Address {
	return mail.Addr(*m.Email, m.Name)
}

func registeredProfileMember(t *testing.T, verify bool) *laraveltest.Client {
	t.Helper()
	panel := filament.NewPanel("staff").Middleware(auth.Session[profileMember]{}).Login[profileMember]().
		CanAccessPanel(true).Registration().Profile().EmailChangeVerification(verify)
	client := newClient(t, panel).WithoutRedirects()
	client.PostJSON("/staff/register", map[string]any{
		"name": "Asha", "email": "asha@example.com", "password": "old password", "password_confirmation": "old password",
	}).AssertAuthenticated()

	return client
}

func TestRegistrationAndProfileAcceptPointerEmailAndPasswordFields(t *testing.T) {
	client := registeredProfileMember(t, false)
	endpoint := client.Get("/staff/profile").AssertOK().AssertProp(authForm+".props.state.email", "asha@example.com").
		AssertProp(authForm+".props.state.password", nil).Prop[string]("page.methodsUrl")
	client.PostJSON(endpoint, map[string]any{"name": "Sam", "email": "asha@example.com"})
	assertNotified(t, client, "/staff/profile", "success: Saved")
	client.AssertDatabaseHas("profile_members", db.Values{"name": "Sam", "email": "asha@example.com"})
	client.PostJSON(endpoint, map[string]any{
		"name": "Sam", "email": "sam@example.com", "current_password": "old password",
		"password": "new password", "password_confirmation": "new password",
	}).AssertRedirect("/staff/profile").AssertAuthenticated()
	member, err := model.Query[profileMember]().First(client.Context())
	if err != nil || member.Email == nil || *member.Email != "sam@example.com" || member.Password == nil || !hash.Check("new password", *member.Password) {
		t.Fatalf("expected the new address and password hash: %v", err)
	}
}

func TestProfileUsesTheApplicationAccountAndSavesAdditionalFieldsWithoutUpdatingCredentials(t *testing.T) {
	panel := filament.NewPanel("staff").Middleware(auth.Session[panelUser]{}).CanAccessPanel[panelUser](true).Profile().
		UserMenuItems(filament.ProfileAction().Label("My details")).ProfilePage(func(page *filament.ProfilePage) {
		page.Title("My account")
		page.RedirectURL(func(*filament.Context) (string, error) { panic("removed redirect") }).WithoutRedirectURL()
		page.Form.Schema(filament.NewSchema(page.Email, page.Name, page.Password, page.PasswordConfirmation, page.CurrentPassword, forms.NewTextInput("timezone").Required(true)).Columns(2))
	})
	disabled := loginPanel("other").CanAccessPanel(true).Profile().WithoutProfile()
	if url := disabled.ProfileURL(); url != "" {
		t.Fatalf("got %q, want no profile URL", url)
	}
	client := newClient(t, panel, disabled).WithoutRedirects()
	client.Get("/staff/profile").AssertUnauthorized()
	client.Get("/other/profile").AssertNotFound()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	member.Get("/staff/dashboard").AssertProp("panel.userMenu.before.0.props.label", "My details").AssertProp("panel.userMenu.before.0.props.url", "/staff/profile").
		AssertPropMissing("panel.userMenu.before.1").AssertProp("panel.userMenu.groups", []any{})
	page := member.Get("/staff/profile").AssertOK().AssertProp("panel.userMenu.before", []any{}).AssertProp("page.simple", true).
		AssertProp("page.title", "My account").AssertProp(authForm+".props.state.name", "Asha").AssertProp(authForm+".props.state.password", nil).
		AssertProp(authForm+".props.state.original_email", user.Email).AssertProp(authForm+".props.state.timezone", user.Timezone).
		AssertProp(authForm+".schemaLayout.columns.lg", 2).AssertProp(authForm+".schema.0.props.name", "email").
		AssertProp(authForm+".schema.4.hiddenWhen.not.any.1.not.eq.1.state", "original_email").
		AssertProp(authForm+".schema.6.type", "hidden").AssertProp(authForm+".schema.6.props.name", "original_email").AssertProp(authForm+".schema.6.props.disabled", true).
		AssertProp(authForm+".props.submitDirectly", true).AssertProp(authForm+".schema.7.schema.0.props.label", "Save changes").
		AssertProp(authForm+".schema.7.schema.0.props.keyBindings.0", "mod+s")
	endpoint := page.Prop[string]("page.methodsUrl")
	form := map[string]any{"name": "Sam", "email": user.Email, "password": "", "timezone": "", "membership": "admin"}
	member.WithHeader("X-Filament-Form", "form").PostJSON(endpoint, form).AssertInvalid("timezone")
	form["timezone"] = "Asia/Tokyo"
	member.PostJSON("/staff/profile", form).AssertForbidden()
	other := profileUser(t, client, "other@example.com")
	client.ActingAs(&other).PostJSON(endpoint, form).AssertForbidden()
	member.PostJSON(endpoint, form).AssertRedirect("/staff/profile")
	assertNotified(t, member, "/staff/profile", "success: Saved")
	delete(form, "password")
	form["timezone"] = "Europe/Paris"
	member.PostJSON(endpoint, form).AssertRedirect("/staff/profile")
	client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "name": "Sam", "timezone": "Europe/Paris", "membership": "staff", "password": user.Password})
}

func TestTheDefaultProfileLinkKeepsTheCustomPageTitleAndRedirect(t *testing.T) {
	panel := loginPanel("staff").CanAccessPanel(true).Profile().ProfilePage(func(page *filament.ProfilePage) {
		page.Title("My account")
		page.WithoutRedirectURL().RedirectURL("/staff/dashboard")
	})
	client := newClient(t, panel).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	member.Get("/staff/dashboard").AssertOK().AssertProp("panel.userMenu.before.0.props.label", "My account").AssertProp("panel.userMenu.before.0.props.url", "/staff/profile")
	endpoint := member.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
	member.PostJSON(endpoint, map[string]any{"name": "Jo", "email": user.Email}).AssertRedirect("/staff/dashboard")
}

func TestProfileMethodsKeepTheOriginalQueryForOrdinaryFormsAndRealtimeUpdates(t *testing.T) {
	configureReverb(t)
	var savedQuery string
	panel := loginPanel("staff").CanAccessPanel(true).Profile().ProfilePage(func(page *filament.ProfilePage) {
		preferences := forms.NewForm("preferences").Schema(filament.NewSchema(forms.NewTextInput("timezone"))).
			SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
				savedQuery = ctx.Request().URL.RawQuery

				return nil
			})
		summary := schemas.NewText(func(ctx *filament.Context) (string, error) {
			return ctx.Request().URL.RawQuery, nil
		}).Key("summary").Subject(filament.NewSubject[panelUser]().ResolveUsing(func(ctx *filament.Context) (*panelUser, error) {
			return auth.User[panelUser](ctx), nil
		})).SubjectKey("preferences").Realtime(true)
		page.Content(filament.NewSchema(page.Form, preferences, summary))
	})
	client := newClient(t, realtime.New(), panel).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	const query = "tab=two%20words&label=one&blank=&label=two"
	const path = "/staff/profile?" + query
	page := member.Get(path).AssertOK()
	methods := page.Prop[string]("page.methodsUrl")
	if !strings.HasPrefix(methods, path+"&_filament=") {
		t.Fatalf("got methods URL %q, want the original path and query", methods)
	}
	save := call("preferences", "submit", nil, map[string]any{"timezone": "Asia/Tokyo"})
	member.PostJSON(strings.Replace(methods, "blank=", "blank=changed", 1), save).AssertForbidden()
	assertSubmitted(t, member.PostJSON(methods, save))
	if savedQuery != query {
		t.Fatalf("got query %q, want %q", savedQuery, query)
	}
	arguments := map[string]any{"scope": page.Prop[string]("page.schema.2.realtime.scope"), "socketId": "12.34"}
	member.PostJSON(methods, call("summary", "filament:authorizeRealtime", arguments, nil)).AssertOK()
	member.PostJSON(methods, call("summary", "filament:refreshSubject", arguments, nil)).AssertOK().AssertJSONPath("result.props.content", query)
	member.PostJSON(methods, map[string]any{"name": "Jo", "email": user.Email}).AssertRedirect(path)
}

func TestProfileRechecksPageAccessBeforeSavingAndOmitsTheDeniedLink(t *testing.T) {
	allowed := true
	panel := filament.NewPanel("account").CanAccessPanel[panelUser](true).Profile().ProfilePage(func(page *filament.ProfilePage) {
		page.AuthorizeAccess(func(*filament.Context) error {
			if !allowed {
				return auth.DenyAsNotFound()
			}

			return nil
		})
	})
	client := newClient(t, panel).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	member.Get("/account/dashboard").AssertOK().AssertProp("panel.userMenu.before.0.key", "profile")
	endpoint := member.Get("/account/profile").AssertOK().Prop[string]("page.methodsUrl")
	allowed = false
	member.Get("/account/dashboard").AssertOK().AssertProp("panel.userMenu.before", []any{})
	member.Get("/account/profile").AssertNotFound()
	member.WithHeader("X-Filament-Form", "form").PostJSON(endpoint, map[string]any{"name": "Jo", "email": user.Email}).AssertNotFound()
	client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "name": user.Name})
}

func TestProfileKeepsTheFullLayoutWithoutRequiringATenant(t *testing.T) {
	panel := loginPanel("team").CanAccessPanel(true).Tenant[organization]().Profile().SimpleProfilePage(false)
	account := loginPanel("account").CanAccessPanel(true).Profile().Pages()
	client := newClient(t, panel, account).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	member.Get("/account/profile").AssertOK().AssertProp(authForm+".props.state.name", user.Name)
	page := member.Get("/team/profile").AssertOK().AssertPropMissing("page.simple").AssertPropMissing("panel.navigation.0").
		AssertProp("panel.userMenu.before", []any{}).AssertProp("panel.userMenu.groups.0.0.key", "logout").AssertProp("page.schema.0.schema.0.props.state.email", user.Email)
	member.PostJSON(page.Prop[string]("page.methodsUrl"), map[string]any{"name": "Jo", "email": user.Email}).AssertRedirect("/team/profile")
	client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "name": "Jo"})
}

func TestProfileChecksTheCurrentPasswordAndConfirmationAndKeepsTheSession(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile().SimpleProfilePage(false)).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	client.Get("/staff/profile").AssertRedirect("/staff/login")
	client.PostJSON("/staff/login", map[string]any{"email": user.Email, "password": "old password"}).AssertRedirect("/staff/profile")
	client.Get("/staff/dashboard").AssertProp("panel.userMenu.before.0.key", "profile").AssertProp("panel.userMenu.groups.0.0.key", "logout")
	page := client.Get("/staff/profile").AssertOK().AssertPropMissing("page.simple").AssertProp("panel.navigation.0.items.0.url", "/staff/dashboard").
		AssertProp("panel.userMenu.before", []any{}).AssertProp("panel.userMenu.groups.0.0.key", "logout").AssertProp("page.schema.0.schema.0.props.state.email", user.Email)
	endpoint := page.Prop[string]("page.methodsUrl")
	form := map[string]any{"name": "Sam", "email": user.Email, "password": "new password"}
	client.PostJSON(endpoint, form).AssertInvalid("password_confirmation", "current_password")
	form["password_confirmation"] = "new password"
	form["current_password"] = "incorrect"
	client.PostJSON(endpoint, form).AssertInvalid("current_password")
	form["current_password"] = []string{"invalid"}
	client.PostJSON(endpoint, form).AssertInvalid("current_password")
	form["current_password"] = "old password"
	form["password_confirmation"] = "mismatch"
	client.PostJSON(endpoint, form).AssertInvalid("password")
	form["password_confirmation"], form["password"] = "short", "short"
	client.PostJSON(endpoint, form).AssertInvalid("password")
	client.AssertDatabaseHas("panel_users", db.Values{"name": user.Name, "password": user.Password})
	form["password_confirmation"], form["password"] = "new password", "new password"
	client.Travel(time.Minute).PostJSON(endpoint, form).AssertRedirect("/staff/profile").AssertAuthenticated()
	client.Get("/staff/profile").AssertOK().AssertProp("page.schema.0.schema.0.props.state.password", nil)
	updated, err := model.Find[panelUser](client.Context(), user.ID)
	if err != nil || !hash.Check("new password", updated.Password) || updated.EmailVerifiedAt == nil {
		t.Fatalf("password update did not preserve verification: %v", err)
	}
}

func TestProfileLimitsFiveSaveAttemptsPerMinuteByAccountAndIPIndependently(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile()).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	other := profileUser(t, client, "other@example.com")
	member := client.ActingAs(&user).WithIP("192.0.2.1")
	endpoint := member.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
	member.PostJSON(endpoint, call("form", "submit", nil, nil)).AssertNotFound()
	member.WithHeader("X-Filament-Upload", "metadata").PostJSON(endpoint, map[string]any{"component": "missing"}).AssertNotFound()
	invalid := map[string]any{"name": ""}
	for range 4 {
		member.PostJSON(endpoint, invalid).AssertInvalid("name")
	}
	form := map[string]any{"name": "Sam", "email": user.Email, "component": "field", "method": "field"}
	member.WithHeader("X-Filament-Form", "form").PostJSON(endpoint, form).AssertRedirect("/staff/profile")
	member.WithIP("192.0.2.2").PostJSON(endpoint, invalid).AssertTooManyRequests()
	member.WithHeader("X-Inertia", "true").Post(endpoint, url.Values{"name": {"Jo"}}).AssertInvalid("rateLimit")
	second := client.ActingAs(&other).WithIP("192.0.2.1")
	otherEndpoint := second.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
	second.PostJSON(otherEndpoint, invalid).AssertTooManyRequests()
	second.WithIP("192.0.2.2").PostJSON(otherEndpoint, invalid).AssertInvalid("name")
	member.Travel(time.Minute).PostJSON(endpoint, invalid).AssertInvalid("name")
}

func TestProfilePasswordRollbackKeepsTheOriginalPasswordAndSession(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile()).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	client.PostJSON("/staff/login", map[string]any{"email": user.Email, "password": "old password"}).AssertAuthenticated()
	endpoint := client.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
	ctx := client.Context()
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		t.Fatal(err)
	}
	within := client.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
	within.PostJSON(endpoint, map[string]any{
		"name": "Sam", "email": user.Email, "current_password": "old password",
		"password": "new password", "password_confirmation": "new password",
	}).AssertRedirect("/staff/profile")
	updated, err := model.Find[panelUser](transaction.Context(ctx), user.ID)
	if err != nil || !hash.Check("new password", updated.Password) {
		t.Fatalf("expected the new password inside the transaction: %v", err)
	}
	if err := transaction.Rollback(ctx); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("panel_users", db.Values{"name": user.Name, "password": user.Password})
	client.Get("/staff/profile").AssertOK().AssertAuthenticated().AssertProp(authForm+".props.state.name", user.Name)
}

func TestProfileRejectsCredentialTransformationsAndForgedOriginalAddresses(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile().ProfilePage(func(page *filament.ProfilePage) {
		page.Password.SubmitUsing(func(*filament.Context, any) (any, error) { return "transformed password", nil })
		page.Email.SubmitUsing(func(_ *filament.Context, value any) (any, error) { return strings.ToLower(value.(string)), nil })
	})).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	endpoint := member.Get("/staff/profile").Prop[string]("page.methodsUrl")
	form := map[string]any{"name": "Sam", "email": user.Email, "password": "new password", "password_confirmation": "new password", "current_password": "old password"}
	member.PostJSON(endpoint, form).AssertInvalidMessage("password", "The password must be submitted unchanged.")
	member.PostJSON(endpoint, map[string]any{"name": "Sam", "email": "New@example.com", "current_password": "old password"}).AssertInvalidMessage("email", "The email must be submitted unchanged.")
	member.PostJSON(endpoint, map[string]any{"name": "Sam", "email": "new@example.com", "original_email": "new@example.com"}).AssertInvalid("current_password")
	client.AssertDatabaseHas("panel_users", db.Values{"name": user.Name, "email": user.Email, "password": user.Password})
}

func TestProfileReportsAnEmailConflictAfterValidation(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile().ProfilePage(func(page *filament.ProfilePage) {
		page.Email.SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
			return value, model.Create(ctx, &panelUser{Name: "Jo", Email: value.(string)})
		})
	})).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	endpoint := member.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
	member.PostJSON(endpoint, map[string]any{"name": "Sam", "email": "jo@example.com", "current_password": "old password"}).
		AssertInvalidMessage("email", "The email has already been taken.")
	client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "name": user.Name, "email": user.Email})
}

func TestProfileDoesNotReportOtherUniqueConstraintsAsEmailConflicts(t *testing.T) {
	// Each client's test transaction holds its rows until its subtest ends.
	for _, verify := range []bool{false, true} {
		t.Run(fmt.Sprintf("verify %t", verify), func(t *testing.T) {
			client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile().EmailChangeVerification(verify).ProfilePage(func(page *filament.ProfilePage) {
				page.Form.Schema(filament.NewSchema(page.Name, page.Email, page.Password, page.PasswordConfirmation, page.CurrentPassword, forms.NewTextInput("handle")))
			})).WithoutRedirects()
			user := profileUser(t, client, "asha@example.com")
			if err := model.Create(client.Context(), &panelUser{Name: "Jo", Email: "jo@example.com", Handle: new("jo")}); err != nil {
				t.Fatal(err)
			}
			member := client.ActingAs(&user)
			endpoint := member.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
			member.PostJSON(endpoint, map[string]any{"name": "Sam", "handle": "jo", "email": "free@example.com", "current_password": "old password"}).
				AssertInternalServerError().AssertErrorWhere(db.IsUniqueViolation)
			client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "name": user.Name, "email": user.Email, "handle": nil})
		})
	}
}

func TestProfileRejectsOtherFieldsThatWriteTheEmailOrPasswordColumn(t *testing.T) {
	for _, verify := range []bool{false, true} {
		for _, column := range []string{"email", "password"} {
			t.Run(fmt.Sprintf("%s verify %t", column, verify), func(t *testing.T) {
				client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile().EmailChangeVerification(verify).ProfilePage(func(page *filament.ProfilePage) {
					page.Form.Schema(filament.NewSchema(page.Name, page.Email, page.Password, page.PasswordConfirmation, page.CurrentPassword, forms.NewTextInput("extra").Attribute(column)))
				})).WithoutRedirects()
				emails := mailtest.New(client)
				user := profileUser(t, client, "asha@example.com")
				member := client.ActingAs(&user)
				endpoint := member.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
				member.PostJSON(endpoint, map[string]any{"name": "Sam", "email": "new@example.com", "extra": "forged@example.com", "current_password": "old password"}).
					AssertForbidden()
				client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "name": user.Name, "email": user.Email, "password": user.Password})
				emails.AssertNothingSent()
			})
		}
	}
}

func TestProfileDirectEmailChangesClearVerificationAndSendOrdinaryVerificationWhenEnabled(t *testing.T) {
	fixedRedirect := func(page *filament.ProfilePage) { page.RedirectURL("/staff/dashboard") }
	dynamicRedirect := func(page *filament.ProfilePage) {
		page.RedirectURL(func(ctx *filament.Context) (string, error) {
			user, err := ctx.Subject[panelUser]()
			if err != nil {
				return "", err
			}

			return ctx.Request().URL.Path + "/" + user.Name, nil
		})
	}
	for _, test := range []struct {
		panel    *filament.Panel
		redirect string
		queued   int
	}{
		{loginPanel("staff").CanAccessPanel(true).Profile(), "/staff/profile", 0},
		{loginPanel("staff").CanAccessPanel(true).Profile().ProfilePage(fixedRedirect), "/staff/dashboard", 0},
		{loginPanel("staff").CanAccessPanel(true).Profile().ProfilePage(dynamicRedirect).EmailVerification[panelUser]().RequiresEmailVerification(false), "/staff/profile/Jo", 1},
		{loginPanel("staff").CanAccessPanel(true).Profile().ProfilePage(fixedRedirect).EmailVerification[panelUser](), "/staff/email-verification/prompt", 1},
	} {
		t.Run(test.redirect, func(t *testing.T) {
			client := newClient(t, test.panel).WithoutRedirects()
			emails := mailtest.New(client)
			events := eventtest.New(client)
			user := profileUser(t, client, "asha@example.com")
			member := client.ActingAs(&user)
			endpoint := member.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
			member.PostJSON(endpoint, map[string]any{"name": "Jo", "email": "jo@example.com", "current_password": "old password"}).AssertRedirect(test.redirect)
			client.AssertDatabaseHas("panel_users", db.Values{"email": "jo@example.com", "email_verified_at": nil})
			emails.AssertQueuedTimes[auth.VerificationEmail](test.queued)
			events.AssertNotDispatched[filament.EmailChangeVerified[panelUser]]()
		})
	}
}

func requestEmailChange(t *testing.T, client *laraveltest.Client, emails *mailtest.Fake, panel, email string) (string, string) {
	t.Helper()
	path := "/" + panel + "/profile"
	page := client.Get(path).AssertOK()
	endpoint := page.Prop[string]("page.methodsUrl")
	previous := page.Prop[string](authForm + ".props.state.email")
	index := len(emails.Queued[filament.VerifyEmailChange]())
	client.PostJSON(endpoint, map[string]any{"name": "Sam", "email": email, "current_password": "old password"}).
		AssertRedirect(path)
	assertNotified(t, client, path, "success: Email address change request sent")
	emails.AssertQueuedTimes[filament.VerifyEmailChange](index + 1)
	emails.AssertQueuedTimes[filament.NoticeOfEmailChangeRequest](index + 1)
	verify := emails.Queued[filament.VerifyEmailChange]()[index]
	block := emails.Queued[filament.NoticeOfEmailChangeRequest]()[index]
	if !verify.HasTo(email) || !block.HasTo(previous) || !strings.Contains(block.Text, email) || verify.To[0].Name != "Sam" || block.To[0].Name != "Sam" {
		t.Fatal("the old and new recipients did not receive their respective emails")
	}
	confirmURL, err := url.Parse(verify.Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}
	blockURL, err := url.Parse(block.Mailable.URL)
	if err != nil {
		t.Fatal(err)
	}

	return confirmURL.RequestURI(), blockURL.RequestURI()
}

func TestEmailConfirmationUsesTheMappedKeyAndPreservesUnrelatedUniqueViolations(t *testing.T) {
	client := registeredProfileMember(t, true)
	emails := mailtest.New(client)
	verify, _ := requestEmailChange(t, client, emails, "staff", "jo@example.com")
	if err := model.Create(client.Context(), &profileMember{Name: "Jo", Email: new("jo@example.com"), EmailVerified: true}); err != nil {
		t.Fatal(err)
	}
	client.Get(verify)
	assertNotified(t, client, "/staff/profile", "danger: That email address is no longer available.")

	verify, _ = requestEmailChange(t, client, emails, "staff", "free@example.com")
	client.Get(verify).AssertInternalServerError().AssertErrorWhere(db.IsUniqueViolation)
	client.AssertDatabaseHas("profile_members", db.Values{"email": "asha@example.com", "email_verified": false})
}

func TestEmailChangeLinksShareOneLimitPerAccountAndNetwork(t *testing.T) {
	client := registeredProfileMember(t, true)
	emails := mailtest.New(client)
	verify, block := requestEmailChange(t, client, emails, "staff", "jo@example.com")
	for _, link := range []string{verify, block, verify, block, verify, block} {
		client.Get(link).AssertRedirect("/staff/profile")
	}
	client.Get(verify).AssertTooManyRequests()
	other := profileMember{Name: "Ben", Email: new("ben@example.com")}
	if err := model.Create(client.Context(), &other); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(&other).Get(verify).AssertForbidden()
}

func TestProfileDirectChangesSupersedePendingRequestsAcrossPanelsOnlyWhenTheAddressChanges(t *testing.T) {
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(true).Profile().EmailChangeVerification(true),
		filament.NewPanel("app").Middleware(auth.Session[panelUser]{}).CanAccessPanel[panelUser](true).Profile(),
	).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	client.PostJSON("/staff/login", map[string]any{"email": user.Email, "password": "old password"}).AssertAuthenticated()
	emails := mailtest.New(client)
	events := eventtest.New(client)
	verify, block := requestEmailChange(t, client, emails, "staff", "first@example.com")
	endpoint := client.Get("/app/profile").AssertOK().Prop[string]("page.methodsUrl")
	for _, email := range []string{"direct@example.com", user.Email} {
		client.PostJSON(endpoint, map[string]any{"name": "Sam", "email": email, "current_password": "old password"}).AssertRedirect("/app/profile")
		assertNotified(t, client, "/app/profile", "success: Saved")
		client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "email": email})
	}
	client.Get(verify)
	assertNotified(t, client, "/staff/profile", "danger: This email change is no longer pending.")
	client.Get(block)
	assertNotified(t, client, "/staff/profile", "danger: This email change is no longer pending.")
	events.AssertNotDispatched[filament.EmailChangeVerified[panelUser]]()
	latest, _ := requestEmailChange(t, client, emails, "staff", "latest@example.com")
	client.PostJSON(endpoint, map[string]any{"name": "Jo", "email": user.Email}).AssertRedirect("/app/profile")
	assertNotified(t, client, "/app/profile", "success: Saved")
	client.Get(verify)
	assertNotified(t, client, "/staff/profile", "danger: This email change is no longer pending.")
	client.Get(latest)
	assertNotified(t, client, "/staff/profile", "success: Email address changed")
	client.AssertDatabaseHas("panel_users", db.Values{"name": "Jo", "email": "latest@example.com"})
	events.AssertDispatchedTimes[filament.EmailChangeVerified[panelUser]](1)
}

func TestProfileDirectChangesDoNotCancelRequestsMadeAfterCommit(t *testing.T) {
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(true).Profile().EmailChangeVerification(true),
		loginPanel("app").CanAccessPanel(true).Profile().EmailVerification[panelUser]().RequiresEmailVerification(false),
	).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	client.PostJSON("/staff/login", map[string]any{"email": user.Email, "password": "old password"}).AssertAuthenticated()
	emails := mailtest.New(client)
	first, _ := requestEmailChange(t, client, emails, "staff", "first@example.com")
	endpoint := client.Get("/app/profile").AssertOK().Prop[string]("page.methodsUrl")
	ctx := client.Context()
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		t.Fatal(err)
	}
	// Start another request between the direct edit committing and its publication.
	var latest string
	if err := db.AfterCommit(transaction.Context(ctx), func(context.Context) error {
		latest, _ = requestEmailChange(t, client, emails, "staff", "latest@example.com")

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	within := client.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
	within.PostJSON(endpoint, map[string]any{"name": "Sam", "email": "direct@example.com", "current_password": "old password"}).AssertRedirect("/app/profile")
	if err := transaction.Commit(ctx); err != nil {
		t.Fatal(err)
	}
	client.Get(first)
	assertNotified(t, client, "/staff/profile", "danger: This email change is no longer pending.")
	client.Get(latest)
	assertNotified(t, client, "/staff/profile", "success: Email address changed")
	client.AssertDatabaseHas("panel_users", db.Values{"email": "latest@example.com"})
	emails.AssertQueuedTimes[auth.VerificationEmail](0)
}

func TestProfileQueuesMailWhenTheRequestEndsBeforeCommit(t *testing.T) {
	for _, confirm := range []bool{false, true} {
		t.Run(fmt.Sprintf("confirm %t", confirm), func(t *testing.T) {
			client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile().EmailVerification[panelUser]().RequiresEmailVerification(false).EmailChangeVerification(confirm)).WithoutRedirects()
			user := profileUser(t, client, "asha@example.com")
			member := client.ActingAs(&user)
			emails := mailtest.New(client)
			endpoint := member.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
			ctx := client.Context()
			transaction, err := db.From(ctx).Begin(ctx)
			if err != nil {
				t.Fatal(err)
			}
			within := member.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
			within.PostJSON(endpoint, map[string]any{"name": "Jo", "email": "jo@example.com", "current_password": "old password"}).AssertRedirect("/staff/profile")
			emails.AssertNothingSent()
			if err := transaction.Commit(ctx); err != nil {
				t.Fatal(err)
			}
			if confirm {
				emails.AssertQueuedTimes[filament.VerifyEmailChange](1)
				emails.AssertQueuedTimes[filament.NoticeOfEmailChangeRequest](1)
			} else {
				emails.AssertQueuedTimes[auth.VerificationEmail](1)
			}
		})
	}
}

func TestProfileSkipsObsoleteMailWhenAnEarlierLinkIsConfirmedBetweenCommitAndPublication(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).Profile().EmailChangeVerification(true)).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	emails := mailtest.New(client)
	events := eventtest.New(client)
	first, _ := requestEmailChange(t, member, emails, "staff", "first@example.com")
	endpoint := member.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
	ctx := client.Context()
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if err := db.AfterCommit(transaction.Context(ctx), func(context.Context) error {
		member.Get(first)
		assertNotified(t, member, "/staff/profile", "success: Email address changed")

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	within := member.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
	within.PostJSON(endpoint, map[string]any{"name": "Jo", "email": "obsolete@example.com", "current_password": "old password"}).AssertRedirect("/staff/profile")
	if err := transaction.Commit(ctx); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("panel_users", db.Values{"name": "Jo", "email": "first@example.com"})
	emails.AssertQueuedTimes[filament.VerifyEmailChange](1)
	emails.AssertQueuedTimes[filament.NoticeOfEmailChangeRequest](1)
	events.AssertDispatchedTimes[filament.EmailChangeVerified[panelUser]](1)
}

func TestProfileDelayedEmailRequestsCannotReplaceLaterChangesOrReviveConsumedLinks(t *testing.T) {
	for _, outcome := range []string{"pending", "confirmed", "blocked", "direct"} {
		t.Run(outcome, func(t *testing.T) {
			client := newClient(t,
				loginPanel("staff").CanAccessPanel(true).Profile().EmailChangeVerification(true),
				loginPanel("app").CanAccessPanel(true).Profile().EmailChangeVerification(outcome != "direct"),
			).WithoutRedirects()
			user := profileUser(t, client, "asha@example.com")
			client.PostJSON("/staff/login", map[string]any{"email": user.Email, "password": "old password"}).AssertAuthenticated()
			emails := mailtest.New(client)
			endpoint := client.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
			ctx := client.Context()
			transaction, err := db.From(ctx).Begin(ctx)
			if err != nil {
				t.Fatal(err)
			}
			var latest string
			if err := db.AfterCommit(transaction.Context(ctx), func(context.Context) error {
				if outcome == "direct" {
					direct := client.Get("/app/profile").AssertOK().Prop[string]("page.methodsUrl")
					client.PostJSON(direct, map[string]any{"name": "Sam", "email": "latest@example.com", "current_password": "old password"}).AssertRedirect("/app/profile")

					return nil
				}
				var block string
				latest, block = requestEmailChange(t, client, emails, "app", "latest@example.com")
				switch outcome {
				case "confirmed":
					client.Get(latest)
					client.Get("/app/profile").AssertFlashMissing("filamentNotifications.1").
						AssertFlash("filamentNotifications.0.title", "Email address changed").
						AssertFlash("filamentNotifications.0.body", "Your email address has been successfully changed to latest@example.com.").
						AssertFlash("filamentNotifications.0.status", "success").AssertFlashMissing("filamentNotifications.0.persistent")
				case "blocked":
					client.Get(block)
					client.Get("/app/profile").AssertFlashMissing("filamentNotifications.1").
						AssertFlash("filamentNotifications.0.title", "Email address change blocked").
						AssertFlash("filamentNotifications.0.body", "You have successfully blocked an email address change attempt to latest@example.com. If you did not make the original request, please contact us immediately.").
						AssertFlash("filamentNotifications.0.status", "success").AssertFlash("filamentNotifications.0.persistent", true)
				}

				return nil
			}); err != nil {
				t.Fatal(err)
			}
			within := client.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
			within.PostJSON(endpoint, map[string]any{"name": "Sam", "email": "delayed@example.com", "current_password": "old password"}).AssertRedirect("/staff/profile")
			if err := transaction.Commit(ctx); err != nil {
				t.Fatal(err)
			}
			queued := 1
			switch outcome {
			case "direct":
				queued = 0
			case "pending":
				client.Get(latest)
				assertNotified(t, client, "/app/profile", "success: Email address changed")
			default:
				client.Get(latest)
				assertNotified(t, client, "/app/profile", "danger: This email change is no longer pending.")
			}
			emails.AssertQueuedTimes[filament.VerifyEmailChange](queued)
			emails.AssertQueuedTimes[filament.NoticeOfEmailChangeRequest](queued)
		})
	}
}

func TestProfileRollingBackAnEmailEditKeepsTheLastCommittedRequest(t *testing.T) {
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(true).Profile().EmailChangeVerification(true),
		loginPanel("app").CanAccessPanel(true).Profile(),
	).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	member := client.ActingAs(&user)
	emails := mailtest.New(client)
	verify, _ := requestEmailChange(t, member, emails, "staff", "committed@example.com")
	ctx := client.Context()
	for _, path := range []string{"/staff/profile", "/app/profile"} {
		endpoint := member.Get(path).AssertOK().Prop[string]("page.methodsUrl")
		transaction, err := db.From(ctx).Begin(ctx)
		if err != nil {
			t.Fatal(err)
		}
		within := member.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
		within.PostJSON(endpoint, map[string]any{"name": "Sam", "email": "rollback@example.com", "current_password": "old password"}).AssertRedirect(path)
		if err := transaction.Rollback(ctx); err != nil {
			t.Fatal(err)
		}
	}
	emails.AssertQueuedTimes[filament.VerifyEmailChange](1)
	emails.AssertQueuedTimes[filament.NoticeOfEmailChangeRequest](1)
	member.Get(verify)
	assertNotified(t, member, "/staff/profile", "success: Email address changed")
	client.AssertDatabaseHas("panel_users", db.Values{"email": "committed@example.com"})
}

func TestProfileEmailChangeHonorsOnlyTheLatestRequestAcrossPanelsAndDispatchesOnce(t *testing.T) {
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(true).Profile().EmailChangeVerification(true),
		filament.NewPanel("app").Middleware(auth.Session[panelUser]{}).CanAccessPanel[panelUser](true).Profile().EmailChangeVerification(false).
			EmailChangeVerification(func(ctx *filament.Context) (bool, error) {
				user, err := ctx.Subject[panelUser]()

				return err == nil && user.Membership == "staff" && ctx.Request() != nil, err
			}).
			EmailChangeVerificationRoutePrefix("address").EmailChangeVerificationRouteSlug("confirm"),
	).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	if err := model.Update(client.Context(), &user, db.Values{"email_verified_at": nil}); err != nil {
		t.Fatal(err)
	}
	other := profileUser(t, client, "other@example.com")
	member := client.ActingAs(&user)
	emails := mailtest.New(client)
	events := eventtest.New(client)
	first, cancel := requestEmailChange(t, member, emails, "staff", "first@example.com")
	verify, block := requestEmailChange(t, member, emails, "app", "latest@example.com")
	if !strings.HasPrefix(verify, "/app/address/confirm/") || strings.Contains(verify, "latest") {
		t.Fatal("expected an opaque confirmation link on the customized route")
	}
	member.Get(first)
	assertNotified(t, member, "/staff/profile", "danger: This email change is no longer pending.")
	member.Get(cancel)
	assertNotified(t, member, "/staff/profile", "danger: This email change is no longer pending.")
	client.ActingAs(&other).Get(verify).AssertForbidden()
	client.ActingAs(&other).Get(block).AssertForbidden()
	member.Get(verify + "&changed=1").AssertForbidden()
	client.AssertDatabaseHas("panel_users", db.Values{"name": "Sam", "email": user.Email, "email_verified_at": nil})
	ctx := client.Context()
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		t.Fatal(err)
	}
	within := member.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
	within.Get(verify).AssertRedirect("/app/profile")
	assertNotified(t, within, "/app/profile", "success: Email address changed")
	events.AssertNotDispatched[filament.EmailChangeVerified[panelUser]]()
	if err := transaction.Commit(ctx); err != nil {
		t.Fatal(err)
	}
	member.Get(verify)
	assertNotified(t, member, "/app/profile", "danger: This email change is no longer pending.")
	member.Get(block)
	assertNotified(t, member, "/app/profile", "danger: This email change is no longer pending.")
	client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "email": "latest@example.com"})
	events.AssertDispatchedTimes[filament.EmailChangeVerified[panelUser]](1)
	events.AssertDispatched(func(change filament.EmailChangeVerified[panelUser]) bool {
		return change.User.ID == user.ID && change.User.Email == "latest@example.com" && change.User.EmailVerifiedAt != nil && change.PreviousEmail == user.Email
	})
}

func TestProfileEmailChangeCannotProceedAfterBlockingExpiryConflictOrAccountChanges(t *testing.T) {
	for _, test := range []string{"blocked", "expired", "conflict", "stale", "denied", "disabled"} {
		t.Run(test, func(t *testing.T) {
			panel := loginPanel("staff").EmailChangeVerification(func(user *panelUser) bool { return user.Membership != "disabled" }).
				CanAccessPanel(func(user *panelUser) bool { return user.Membership != "denied" }).Profile()
			client := newClient(t, panel).WithoutRedirects()
			user := profileUser(t, client, "asha@example.com")
			member := client.ActingAs(&user)
			emails := mailtest.New(client)
			events := eventtest.New(client)
			verify, block := requestEmailChange(t, member, emails, "staff", "jo@example.com")
			previous := user.Email
			switch test {
			case "blocked":
				member.Get(block)
				assertNotified(t, member, "/staff/profile", "success: Email address change blocked")
				member.Get(verify)
				assertNotified(t, member, "/staff/profile", "danger: This email change is no longer pending.")
			case "expired":
				member.Travel(61 * time.Minute).Get(verify).AssertForbidden()
				member.Get(block).AssertForbidden()
			case "conflict":
				profileUser(t, client, "jo@example.com")
				member.Get(verify)
				assertNotified(t, member, "/staff/profile", "danger: That email address is no longer available.")
				member.Get(verify)
				assertNotified(t, member, "/staff/profile", "danger: This email change is no longer pending.")
			case "stale":
				previous = "changed@example.com"
				if _, err := model.Query[panelUser]().Where("id", "=", user.ID).Update(client.Context(), db.Values{"email": previous}); err != nil {
					t.Fatal(err)
				}
				member.Get(verify)
				assertNotified(t, member, "/staff/profile", "danger: This email change is no longer pending.")
			case "denied", "disabled":
				if _, err := model.Query[panelUser]().Where("id", "=", user.ID).Update(client.Context(), db.Values{"membership": test}); err != nil {
					t.Fatal(err)
				}
				member.Get(verify).AssertForbidden()
			}
			client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "email": previous})
			events.AssertNotDispatched[filament.EmailChangeVerified[panelUser]]()
		})
	}
}
