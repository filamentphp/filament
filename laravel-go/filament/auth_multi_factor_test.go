package filament_test

import (
	"crypto/hmac"
	"crypto/sha1"
	"encoding/base32"
	"encoding/binary"
	"fmt"
	"net/url"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

const (
	setupPath     = "/staff/multi-factor-authentication/set-up"
	challengePath = "/staff/multi-factor-authentication/challenge"
)

func multiFactorRequest(operation, provider string, values ...string) map[string]any {
	arguments := map[string]any{"operation": operation, "provider": provider}
	for index := 0; index < len(values); index += 2 {
		arguments[values[index]] = values[index+1]
	}

	return call("multiFactorAuthentication", "authenticate", arguments, nil)
}

func enrolledUser(t *testing.T, client *laraveltest.Client) (panelUser, auth.TwoFactorCredentials) {
	t.Helper()
	user := profileUser(t, client, "asha@example.com")
	credentials, err := auth.GenerateTwoFactorCredentials(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if err := model.Update(client.Context(), &user, db.Values{"two_factor": new(crypt.NewEncrypted(credentials))}); err != nil {
		t.Fatal(err)
	}

	return user, credentials
}

// Act as the authenticator app scanning the returned setup key, before
// Laravel has saved any credentials on the account.
func pairingCode(t *testing.T, key string, now time.Time) string {
	t.Helper()
	secret, err := base32.StdEncoding.WithPadding(base32.NoPadding).DecodeString(key)
	if err != nil {
		t.Fatal(err)
	}
	mac := hmac.New(sha1.New, secret)
	mac.Write(binary.BigEndian.AppendUint64(nil, uint64(now.Unix()/30)))
	digest := mac.Sum(nil)
	offset := digest[len(digest)-1] & 15
	number := binary.BigEndian.Uint32(digest[offset:]) & 0x7fffffff

	return fmt.Sprintf("%06d", number%1_000_000)
}

func TestMultiFactorSetupNeedsIdentityAndConfirmationBeforeReturningToTheIntendedPage(t *testing.T) {
	panel := loginPanel("staff").MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]().Recoverable(true)).
		RequiresMultiFactorAuthentication(func(user *panelUser) bool { return user.Membership == "staff" }).CanAccessPanel(true).Profile()
	client := newClient(t, panel).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	client.Get("/staff/dashboard?tab=reports").AssertRedirect("/staff/login")
	client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect(setupPath)
	client.PostJSON("/staff/dashboard", nil).AssertForbidden()
	client.PostJSON("/staff/profile", multiFactorRequest("begin", "app")).AssertForbidden()
	client.Get(setupPath).AssertOK().AssertProp(authForm+".props.mode", "setup").AssertPropMissing("panel.databaseNotifications")
	client.PostJSON(setupPath, multiFactorRequest("begin", "app", "password", "wrong")).AssertInvalid("password")
	result := client.PostJSON(setupPath, multiFactorRequest("begin", "app", "password", "old password")).AssertOK().
		AssertJSONMissingPath("result.recoveryCodes").JSON[map[string]any]()["result"].(map[string]any)
	if !strings.HasPrefix(result["qrCode"].(string), "data:image/svg+xml;base64,") {
		t.Fatal("expected a QR code")
	}
	key := result["secret"].(string)
	client.Get(setupPath).AssertOK().AssertDontSee(key)
	client.PostJSON(setupPath, multiFactorRequest("confirm", "app", "code", "wrong")).AssertInvalidMessage("code", "The code you entered is invalid.")
	client.Get("/staff/profile").AssertRedirect(setupPath)
	client.Get("/staff/dashboard?tab=reports").AssertRedirect(setupPath)
	code := pairingCode(t, key, client.Now())
	issued := client.PostJSON(setupPath, multiFactorRequest("confirm", "app", "code", code)).AssertOK().
		AssertJSONPath("result.redirectUrl", "/staff/dashboard?tab=reports").AssertJSONCount("result.recoveryCodes", 8).
		JSON[struct {
		Result struct {
			RecoveryCodes []string `json:"recoveryCodes"`
		} `json:"result"`
	}]()
	recovery := issued.Result.RecoveryCodes[0]
	client.Get("/staff/dashboard").AssertOK()
	endpoint := client.Get("/staff/profile").AssertOK().AssertDontSee(key).AssertDontSee(recovery).
		AssertPropCount("page.schema", 1).AssertPropCount("page.schema.0.schema", 2).
		AssertProp("page.schema.0.schema.1.schema.0.props.mode", "profile").Prop[string]("page.methodsUrl")
	client.PostJSON(endpoint, multiFactorRequest("disable", "app", "password", "old password")).AssertForbidden()
	client.PostJSON(endpoint, multiFactorRequest("disable", "app", "proof", "recovery", "code", recovery)).AssertOK().AssertJSONPath("result.redirectUrl", setupPath)
	client.Get("/staff/dashboard").AssertRedirect(setupPath)
}

func TestMultiFactorLoginDefersRememberingAndEnforcesRecoveryRestrictionsAcrossPanels(t *testing.T) {
	staff := loginPanel("staff").CanAccessPanel(true).MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]().Recoverable(true)).Profile()
	secure := loginPanel("secure").CanAccessPanel(true).
		MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]())
	client := newClient(t, staff, secure).WithoutRedirects()
	user, credentials := enrolledUser(t, client)
	code := credentials.RecoveryCodes()[0]
	login := url.Values{"email": {user.Email}, "password": {"old password"}, "remember": {"1"}}
	client.Post("/staff/login", login).AssertRedirect(challengePath).AssertGuest().AssertCookieMissing("remember_web")
	client.Get(challengePath).AssertOK().AssertProp(authForm+".props.mode", "challenge").AssertDontSee(code).
		AssertProp(authHeader+".schema.1.props.label", "Back to login").AssertProp(authHeader+".schema.1.props.url", "/staff/login")
	client.PostJSON(challengePath, multiFactorRequest("challenge", "app", "code", code)).AssertInvalid("code").AssertGuest()
	client.PostJSON(challengePath, multiFactorRequest("challenge", "recovery", "code", code)).AssertOK().AssertAuthenticated().AssertCookiePresent("remember_web")
	client.Get("/staff/dashboard").AssertOK()
	const strictChallenge = "/secure/multi-factor-authentication/challenge"
	client.Get("/secure/dashboard").AssertRedirect(strictChallenge)
	client.Get(strictChallenge).AssertOK().AssertProp(authHeader+".schema.1.hidden", true).AssertPropMissing(authHeader + ".schema.1.props.url")
	client.PostJSON("/secure/dashboard", nil).AssertForbidden()
	client.PostJSON(strictChallenge, multiFactorRequest("challenge", "recovery", "code", credentials.RecoveryCodes()[1])).AssertInvalid("code")
	client.PostJSON(strictChallenge, multiFactorRequest("challenge", "app", "code", credentials.CurrentCode(client.Context()))).AssertOK().AssertJSONPath("result.redirectUrl", "/secure/dashboard")
	client.Get("/secure/dashboard").AssertOK()
	client.Post("/staff/logout", nil).AssertGuest()
	client.Post("/staff/login", login).AssertRedirect(challengePath)
	client.PostJSON(challengePath, multiFactorRequest("challenge", "recovery", "code", code)).AssertInvalidMessage("code", "The recovery code you entered is invalid.").AssertGuest()
}

func TestMultiFactorRecoveryCodesAreOnlyShownOnIssuanceAndReplacement(t *testing.T) {
	staff := loginPanel("staff").CanAccessPanel(true).Profile().SimpleProfilePage(false).
		MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]().Recoverable(true))
	other := loginPanel("other").CanAccessPanel(true).Profile().MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]().Recoverable(true).RegenerableRecoveryCodes(false))
	client := newClient(t, staff, other).WithoutRedirects()
	user, credentials := enrolledUser(t, client)
	client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect(challengePath)
	client.PostJSON(challengePath, multiFactorRequest("challenge", "app", "code", credentials.CurrentCode(client.Context()))).AssertOK()
	endpoint := client.Get("/staff/profile").AssertOK().AssertProp("page.schema.1.schema.0.props.mode", "profile").Prop[string]("page.methodsUrl")
	otherEndpoint := client.Get("/other/profile").AssertOK().AssertProp("page.schema.0.schema.0.schema.0.props.logo", false).AssertProp("page.schema.0.schema.1.schema.0.props.regenerableRecoveryCodes", false).Prop[string]("page.methodsUrl")
	code := credentials.RecoveryCodes()[0]
	client.PostJSON(endpoint, multiFactorRequest("view", "app", "proof", "recovery", "code", code)).AssertForbidden()
	regenerate := multiFactorRequest("regenerate", "app", "proof", "recovery", "code", code)
	client.PostJSON(otherEndpoint, regenerate).AssertForbidden()
	client.PostJSON(endpoint, regenerate).AssertOK().AssertJSONCount("result.recoveryCodes", 8).AssertDontSee(code)
	client.PostJSON(endpoint, multiFactorRequest("disable", "app", "proof", "recovery", "code", credentials.RecoveryCodes()[1])).AssertInvalid("code")
}

func TestMultiFactorLoginRechecksAccessCredentialsAndExpiryBeforeConsumingACode(t *testing.T) {
	for _, test := range []string{"access", "password", "expired"} {
		t.Run(test, func(t *testing.T) {
			staff := loginPanel("staff").CanAccessPanel(func(user *panelUser) bool { return user.Membership == "staff" }).MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]().Recoverable(true))
			client := newClient(t, staff).WithoutRedirects()
			user, credentials := enrolledUser(t, client)
			client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect(challengePath)
			status := 401
			switch test {
			case "expired":
				client.Travel(6 * time.Minute)
			case "password":
				if err := model.Update(client.Context(), &user, db.Values{"password": "changed"}); err != nil {
					t.Fatal(err)
				}
			case "access":
				status = 403
				if err := model.Update(client.Context(), &user, db.Values{"membership": "visitor"}); err != nil {
					t.Fatal(err)
				}
			}
			client.PostJSON(challengePath, multiFactorRequest("challenge", "recovery", "code", credentials.RecoveryCodes()[0])).AssertStatus(status).AssertGuest()
		})
	}
}

type emailCodes struct {
	sent           bool
	changeOnVerify db.Values
}

var _ filament.EmailCodeProvider[panelUser] = (*emailCodes)(nil)

func (e *emailCodes) IsEnabled(_ *web.Request, user *panelUser) (bool, error) {
	return user.EmailCodes, nil
}

func (e *emailCodes) Enable(r *web.Request, user *panelUser) error {
	return model.Update(r, new(*user), db.Values{"email_codes": true})
}

func (e *emailCodes) Disable(r *web.Request, user *panelUser) error {
	return model.Update(r, new(*user), db.Values{"email_codes": false})
}

func (e *emailCodes) Send(*web.Request, *panelUser) error { e.sent = true; return nil }
func (e *emailCodes) Verify(r *web.Request, user *panelUser, code string) (bool, error) {
	if !e.sent || code != "123456" {
		return false, nil
	}
	e.sent = false
	if e.changeOnVerify != nil {
		return true, model.Update(r, new(*user), e.changeOnVerify)
	}

	return true, nil
}

func TestMultiFactorEmailUsesTheApplicationProviderAndDoesNotUnlockAnAppOnlyPanel(t *testing.T) {
	staff := loginPanel("staff").CanAccessPanel(true).Profile().MultiFactorAuthentication(filament.NewAppAuthentication[panelUser](), filament.NewEmailAuthentication())
	secure := loginPanel("secure").CanAccessPanel(true).MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]())
	client := newClient(t, filament.WithEmailCodeProvider(&emailCodes{}), staff, secure, loginPanel("work").CanAccessPanel(true)).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	login := url.Values{"email": {user.Email}, "password": {"old password"}}
	client.Post("/staff/login", login).AssertRedirect("/staff")
	endpoint := client.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(endpoint, multiFactorRequest("send", "email")).AssertForbidden()
	client.PostJSON(endpoint, multiFactorRequest("begin", "email", "password", "old password")).AssertOK().AssertJSONPath("notifications.0.title", "Code sent")
	client.PostJSON(endpoint, multiFactorRequest("resend", "email")).AssertOK().AssertJSONPath("notifications.0.title", "We've sent you a new code by email")
	client.PostJSON(endpoint, multiFactorRequest("confirm", "email", "code", "123456")).AssertOK()
	client.Get("/staff/profile").AssertOK().AssertProp("page.schema.0.schema.1.schema.0.props.providers.0.id", "email")
	client.Get("/secure/dashboard").AssertForbidden()
	client.Get("/work/dashboard").AssertForbidden()
	client.Post("/staff/logout", nil).AssertGuest()
	client.Post("/work/login", login).AssertForbidden().AssertGuest()
	client.Travel(time.Minute)
	client.Post("/staff/login", login).AssertRedirect(challengePath).AssertGuest()
	client.Get(challengePath).AssertOK().AssertPropCount(authForm+".props.providers", 1).AssertProp(authForm+".props.providers.0.id", "email")
	client.PostJSON(challengePath, multiFactorRequest("send", "email")).AssertOK().AssertJSONPath("notifications.0.title", "Code sent")
	client.PostJSON(challengePath, multiFactorRequest("resend", "email")).AssertOK().AssertJSONPath("notifications.0.title", "We've sent you a new code by email")
	client.PostJSON(challengePath, multiFactorRequest("challenge", "email", "code", "123456")).AssertOK().AssertAuthenticated()
	client.Get("/staff/dashboard").AssertOK()
	client.PostJSON(endpoint, multiFactorRequest("send", "email")).AssertOK()
	client.PostJSON(endpoint, multiFactorRequest("disable", "email", "proof", "email", "code", "123456")).AssertOK()
	client.Get("/work/dashboard").AssertOK()
}

func TestMultiFactorEmailEnrollmentSurvivesAChangeToAppOnlyAccess(t *testing.T) {
	staff := loginPanel("staff").MultiFactorAuthentication(func(user *panelUser) []filament.MultiFactorAuthenticationProvider {
		if user.Membership == "admin" {
			return []filament.MultiFactorAuthenticationProvider{filament.NewAppAuthentication[panelUser]()}
		}

		return []filament.MultiFactorAuthenticationProvider{filament.NewEmailAuthentication()}
	}).RequiresMultiFactorAuthentication(true).CanAccessPanel(true).Profile()
	client := newClient(t, filament.WithEmailCodeProvider(&emailCodes{}), staff).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	login := url.Values{"email": {user.Email}, "password": {"old password"}}
	client.Post("/staff/login", login).AssertRedirect(setupPath)
	client.PostJSON(setupPath, multiFactorRequest("begin", "email", "password", "old password")).AssertOK()
	client.PostJSON(setupPath, multiFactorRequest("send", "email")).AssertForbidden()
	client.PostJSON(setupPath, multiFactorRequest("confirm", "email", "code", "123456")).AssertOK().AssertJSONPath("result.redirectUrl", "/staff")
	client.Get("/staff/dashboard").AssertOK()
	if err := model.Update(client.Context(), &user, db.Values{"membership": "admin"}); err != nil {
		t.Fatal(err)
	}
	client.Get("/staff/dashboard").AssertForbidden()
	client.PostJSON(setupPath, multiFactorRequest("begin", "app", "password", "old password")).AssertForbidden()
	client.Post("/staff/logout", nil).AssertGuest()
	client.Post("/staff/login", login).AssertForbidden().AssertGuest()
}

func TestMultiFactorSessionUserSupportsPerUserMethodsAndRequirementsWithoutLoginRoutes(t *testing.T) {
	required := func(user *panelUser) bool { return user.Membership == "staff" }
	staff := filament.NewPanel("staff").Middleware(auth.Session[panelUser]{}).SessionUser[panelUser]().
		MultiFactorAuthentication(func(*panelUser) []filament.MultiFactorAuthenticationProvider {
			return []filament.MultiFactorAuthenticationProvider{filament.NewAppAuthentication[panelUser]()}
		}).RequiresMultiFactorAuthentication(required).CanAccessPanel(true)
	blocked := filament.NewPanel("blocked").Middleware(auth.Session[panelUser]{}).SessionUser[panelUser]().RequiresMultiFactorAuthentication(required).CanAccessPanel(true)
	client := newClient(t, staff, blocked).WithoutRedirects()
	client.Get("/staff/login").AssertNotFound()
	client.Post("/staff/logout", nil).AssertNotFound()
	guest := profileUser(t, client, "member@example.com")
	client.ActingAs(&guest).Get("/staff/dashboard").AssertRedirect(setupPath)
	user, _ := enrolledUser(t, client)
	client.ActingAs(&user).Get("/blocked/dashboard").AssertForbidden()
	client.ActingAs(&user).Get("/staff/dashboard").AssertRedirect(challengePath)
	client.ActingAs(&user).Get(challengePath).AssertOK().AssertPropMissing(authHeader + ".schema.1")
}

func TestMultiFactorDeclarationsReplaceRequirementsWithoutChangingTheSetupPath(t *testing.T) {
	app := filament.NewAppAuthentication[panelUser]()
	staff := loginPanel("staff").MultiFactorAuthentication(app).RequiresMultiFactorAuthentication(true).
		MultiFactorAuthentication(func(*panelUser) []filament.MultiFactorAuthenticationProvider {
			return []filament.MultiFactorAuthenticationProvider{app}
		}).CanAccessPanel(true)
	work := loginPanel("work").RequiresMultiFactorAuthentication(func(*panelUser) bool { return true }).CanAccessPanel(true).
		MultiFactorAuthenticationRoutePrefix("security").SetUpRequiredMultiFactorAuthenticationRouteSlug("enroll").MultiFactorAuthentication(app)
	other := loginPanel("other").CanAccessPanel(true).MultiFactorAuthentication(app).RequiresMultiFactorAuthentication(true).MultiFactorAuthentication()
	client := newClient(t, staff, work, other).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	client.ActingAs(&user).Get("/staff/dashboard").AssertOK()
	client.ActingAs(&user).Get("/work/dashboard").AssertOK()
	client.ActingAs(&user).Get("/other/dashboard").AssertOK()
	if work.SetUpRequiredMultiFactorAuthenticationURL() != "/work/security/enroll" || other.HasMultiFactorAuthentication() {
		t.Fatal("expected the configured setup path and no methods on the cleared panel")
	}
}

func TestMultiFactorProvidersAreSelectedForEachCandidateAndRecheckedAtTheChallenge(t *testing.T) {
	staff := loginPanel("staff").MultiFactorAuthentication(func(user *panelUser) []filament.MultiFactorAuthenticationProvider {
		if user.Membership != "staff" {
			return nil
		}

		return []filament.MultiFactorAuthenticationProvider{filament.NewAppAuthentication[panelUser]().Recoverable(true)}
	}).RequiresMultiFactorAuthentication(true).CanAccessPanel(true)
	client := newClient(t, staff).WithoutRedirects()
	user, credentials := enrolledUser(t, client)
	login := url.Values{"email": {user.Email}, "password": {"old password"}}
	client.Post("/staff/login", login).AssertRedirect(challengePath).AssertGuest()
	client.Get(challengePath).AssertOK().AssertProp(authForm+".props.recoverable", true)
	if err := model.Update(client.Context(), &user, db.Values{"membership": "visitor"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(challengePath, multiFactorRequest("challenge", "recovery", "code", credentials.RecoveryCodes()[0])).AssertForbidden().AssertGuest()
	client.Post("/staff/login", login).AssertForbidden().AssertGuest()
}

func TestMultiFactorProfileHidesEmptyMethodsAndRejectsDirectCalls(t *testing.T) {
	staff := loginPanel("staff").MultiFactorAuthentication(func(*panelUser) []filament.MultiFactorAuthenticationProvider {
		return nil
	}).CanAccessPanel(true).Profile()
	client := newClient(t, staff).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertAuthenticated()
	endpoint := client.Get("/staff/profile").AssertOK().AssertProp("page.schema.0.schema.1.hidden", true).
		AssertPropMissing("page.schema.0.schema.1.schema").Prop[string]("page.methodsUrl")
	client.PostJSON(endpoint, multiFactorRequest("begin", "app", "password", "old password")).AssertNotFound()
}

func TestMultiFactorPageUsesTheRequestLocaleAndPasswordVisibility(t *testing.T) {
	staff := loginPanel("staff").CanAccessPanel(true).MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]()).
		RequiresMultiFactorAuthentication(true).Middleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		return next(r.WithContext(lang.WithLocale(r.Context(), r.Header.Get("X-Locale"))))
	})).RevealablePasswords(func(ctx *filament.Context) (bool, error) {
		return ctx.Request().Header.Get("X-Reveal") == "yes", nil
	})
	client := newClient(t, staff).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect(setupPath)
	client.WithHeader("X-Locale", "ar").Get(setupPath).AssertOK().AssertProp("page.title", "إعداد المصادقة الثنائية (2FA)").
		AssertProp(authHeader+".props.heading", "إعداد المصادقة الثنائية").AssertProp(authForm+".props.revealablePasswords", false)
	client.WithHeader("X-Locale", "ar").PostJSON(setupPath, multiFactorRequest("begin", "app", "password", "wrong")).
		AssertInvalidMessage("password", "كلمة المرور الحالية غير صحيحة.")
	client.WithHeader("X-Locale", "en").WithHeader("X-Reveal", "yes").Get(setupPath).AssertOK().
		AssertProp(authHeader+".props.heading", "Set up two-factor authentication").AssertProp(authForm+".props.revealablePasswords", true)
}

func TestMultiFactorConfigurationRejectsAnImpossibleRequirementOrMissingEmailService(t *testing.T) {
	for _, panel := range []*filament.Panel{
		loginPanel("staff").CanAccessPanel(true).RequiresMultiFactorAuthentication(true),
		loginPanel("staff").RequiresMultiFactorAuthentication((func(*panelUser) bool)(nil)).CanAccessPanel(true),
		loginPanel("staff").CanAccessPanel(true).MultiFactorAuthentication(filament.NewEmailAuthentication()),
		loginPanel("staff").CanAccessPanel(true).MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]()).WithoutSetUpRequiredMultiFactorAuthenticationPage().RequiresMultiFactorAuthentication(true),
	} {
		if err := startupError(panel); err == nil {
			t.Fatal("expected a configuration error")
		}
	}
}

func TestMultiFactorSetupRequiresVerifiedEmailAndExpiresBeforeConfirmation(t *testing.T) {
	panel := loginPanel("staff").CanAccessPanel(true).EmailVerification[panelUser]().
		MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]()).RequiresMultiFactorAuthentication(true).
		MultiFactorAuthenticationRoutePrefix("/security/").SetUpRequiredMultiFactorAuthenticationRouteSlug("enroll").
		SetUpRequiredMultiFactorAuthenticationPage(func(page *filament.AuthPage) { page.Header.Heading("Secure your account") })
	client := newClient(t, panel).WithoutRedirects()
	user := profileUser(t, client, "asha@example.com")
	if err := model.Update(client.Context(), &user, db.Values{"email_verified_at": nil}); err != nil {
		t.Fatal(err)
	}
	setup := panel.SetUpRequiredMultiFactorAuthenticationURL()
	if setup != "/staff/security/enroll" {
		t.Fatalf("got %q, want /staff/security/enroll", setup)
	}
	client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect("/staff/email-verification/prompt")
	client.PostJSON(setup, multiFactorRequest("begin", "app", "password", "old password")).AssertForbidden()
	if err := model.Update(client.Context(), &user, db.Values{"email_verified_at": new(client.Now())}); err != nil {
		t.Fatal(err)
	}
	client.Get("/staff/dashboard").AssertRedirect(setup)
	client.Get(setup).AssertOK().AssertProp(authHeader+".props.heading", "Secure your account").AssertProp(authForm+".props.recoverable", false)
	client.PostJSON(setup, multiFactorRequest("begin", "app", "password", "old password")).AssertOK()
	client.Travel(6 * time.Minute)
	client.PostJSON(setup, multiFactorRequest("confirm", "app", "code", "invalid")).AssertForbidden()
	client.Get("/staff/dashboard").AssertRedirect(setup)
}

func TestMultiFactorChallengeIsIndependentOfTheApplicationChallenge(t *testing.T) {
	staff := loginPanel("staff").CanAccessPanel(true).MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]())
	client := newClient(t, staff, loginPanel("work").CanAccessPanel(true), webRoutes(func(route *routing.Router) {
		route.Get("/challenge", func(r *web.Request) *web.Response {
			user, err := auth.ChallengedUser[panelUser](r)
			if err != nil {
				return web.Fail(err)
			}

			return web.JSON(map[string]bool{"pending": user != nil})
		}).Name("two-factor.challenge").Middleware(auth.Session[panelUser]{})
	})).WithoutRedirects()
	user, credentials := enrolledUser(t, client)
	login := url.Values{"email": {user.Email}, "password": {"old password"}}
	client.Post("/staff/login", login).AssertRedirect(challengePath).AssertGuest()
	client.Get("/challenge").AssertOK().AssertJSONPath("pending", false)
	client.Post("/work/login", login).AssertRedirect("/challenge").AssertGuest()
	client.Get("/challenge").AssertOK().AssertJSONPath("pending", true)
	client.Get(challengePath).AssertUnauthorized()
	client.PostJSON(challengePath, multiFactorRequest("challenge", "app", "code", credentials.CurrentCode(client.Context()))).AssertUnauthorized().AssertGuest()
}

func TestMultiFactorLoginRechecksAccessAndEligibilityAfterVerificationBeforeRemembering(t *testing.T) {
	for _, test := range []struct {
		name   string
		change db.Values
	}{
		{"access", db.Values{"membership": "visitor"}},
		{"methods", db.Values{"membership": "admin"}},
		{"fingerprint", db.Values{"email": "new@example.com"}},
	} {
		t.Run(test.name, func(t *testing.T) {
			staff := loginPanel("staff").MultiFactorAuthentication(func(user *panelUser) []filament.MultiFactorAuthenticationProvider {
				if user.Membership == "admin" {
					return []filament.MultiFactorAuthenticationProvider{filament.NewAppAuthentication[panelUser]()}
				}

				return []filament.MultiFactorAuthenticationProvider{filament.NewEmailAuthentication()}
			}).CanAccessPanel(func(user *panelUser) bool { return user.Membership != "visitor" })
			client := newClient(t, filament.WithEmailCodeProvider(&emailCodes{changeOnVerify: test.change}), staff).WithoutRedirects()
			user := profileUser(t, client, "asha@example.com")
			if err := model.Update(client.Context(), &user, db.Values{"email_codes": true}); err != nil {
				t.Fatal(err)
			}
			client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}, "remember": {"1"}}).AssertRedirect(challengePath)
			client.PostJSON(challengePath, multiFactorRequest("send", "email")).AssertOK()
			client.PostJSON(challengePath, multiFactorRequest("challenge", "email", "code", "123456")).AssertForbidden().AssertGuest().AssertCookieMissing("remember_web")
		})
	}
}

func TestMultiFactorEmailConfirmationRechecksTheRoleAndPendingIdentityBeforeEnabling(t *testing.T) {
	for _, test := range []struct {
		name    string
		before  db.Values
		change  db.Values
		enabled bool
	}{
		{name: "access", change: db.Values{"membership": "visitor"}},
		{name: "methods", change: db.Values{"membership": "admin"}},
		{name: "fingerprint", change: db.Values{"email": "new@example.com"}},
		{name: "verification cleared", change: db.Values{"email_verified_at": nil}},
		{name: "verification now required", before: db.Values{"membership": "optional", "email_verified_at": nil}, change: db.Values{"membership": "staff"}},
		{name: "verification required after enable", before: db.Values{"membership": "optional", "email_verified_at": nil}, enabled: true},
	} {
		t.Run(test.name, func(t *testing.T) {
			staff := loginPanel("staff").EmailVerification[panelUser]().
				RequiresEmailVerification(func(user *panelUser) bool { return user.Membership != "optional" || user.EmailCodes }).
				MultiFactorAuthentication(func(user *panelUser) []filament.MultiFactorAuthenticationProvider {
					if user.Membership == "admin" {
						return []filament.MultiFactorAuthenticationProvider{filament.NewAppAuthentication[panelUser]()}
					}

					return []filament.MultiFactorAuthenticationProvider{filament.NewEmailAuthentication()}
				}).RequiresMultiFactorAuthentication(true).CanAccessPanel(func(user *panelUser) bool { return user.Membership != "visitor" })
			client := newClient(t, filament.WithEmailCodeProvider(&emailCodes{changeOnVerify: test.change}), staff).WithoutRedirects()
			user := profileUser(t, client, "asha@example.com")
			if test.before != nil {
				if err := model.Update(client.Context(), &user, test.before); err != nil {
					t.Fatal(err)
				}
			}
			client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect(setupPath)
			client.PostJSON(setupPath, multiFactorRequest("begin", "email", "password", "old password")).AssertOK()
			client.PostJSON(setupPath, multiFactorRequest("confirm", "email", "code", "123456")).AssertForbidden().AssertSessionMissing("filament.multiFactorProof")
			client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "email_codes": test.enabled})
		})
	}
}

func TestMultiFactorAppConfirmationChecksTheUpdatedAccountBeforeGrantingAccessOrReturningCodes(t *testing.T) {
	for _, test := range []string{"no recovery", "no app"} {
		t.Run(test, func(t *testing.T) {
			staff := loginPanel("staff").MultiFactorAuthentication(func(user *panelUser) []filament.MultiFactorAuthenticationProvider {
				if test == "no app" && user.TwoFactor != nil {
					return nil
				}

				return []filament.MultiFactorAuthenticationProvider{filament.NewAppAuthentication[panelUser]().Recoverable(user.TwoFactor == nil)}
			}).RequiresMultiFactorAuthentication(true).CanAccessPanel(true)
			client := newClient(t, staff).WithoutRedirects()
			user := profileUser(t, client, "asha@example.com")
			client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect(setupPath)
			result := client.PostJSON(setupPath, multiFactorRequest("begin", "app", "password", "old password")).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
			code := pairingCode(t, result["secret"].(string), client.Now())
			response := client.PostJSON(setupPath, multiFactorRequest("confirm", "app", "code", code)).AssertJSONMissingPath("result.recoveryCodes")
			if test == "no app" {
				response.AssertForbidden().AssertSessionMissing("filament.multiFactorProof")
				client.Get("/staff/dashboard").AssertForbidden()
			} else {
				response.AssertOK()
				client.Get("/staff/dashboard").AssertOK()
			}
		})
	}
}

func TestMultiFactorManagementRechecksAccessMethodsAndRegenerationAfterProof(t *testing.T) {
	for _, test := range []struct {
		operation, provider, reason string
		change                      db.Values
	}{
		{"begin", "app", "target", db.Values{"membership": "email-only"}},
		{"begin", "app", "proof", db.Values{"membership": "app-only"}},
		{"disable", "app", "target", db.Values{"membership": "email-only"}},
		{"disable", "email", "access", db.Values{"membership": "visitor"}},
		{"regenerate", "app", "policy", db.Values{"membership": "restricted"}},
		{"begin", "app", "verification", db.Values{"email_verified_at": nil}},
		{"disable", "email", "verification", db.Values{"email_verified_at": nil}},
		{"regenerate", "app", "verification", db.Values{"email_verified_at": nil}},
	} {
		t.Run(test.operation+"/"+test.reason, func(t *testing.T) {
			staff := loginPanel("staff").MultiFactorAuthentication(func(user *panelUser) []filament.MultiFactorAuthenticationProvider {
				app := filament.NewAppAuthentication[panelUser]().Recoverable(true).RegenerableRecoveryCodes(user.Membership != "restricted")
				switch user.Membership {
				case "email-only":
					return []filament.MultiFactorAuthenticationProvider{filament.NewEmailAuthentication()}
				case "app-only":
					return []filament.MultiFactorAuthenticationProvider{app}
				}

				return []filament.MultiFactorAuthenticationProvider{app, filament.NewEmailAuthentication()}
			}).CanAccessPanel(func(user *panelUser) bool { return user.Membership != "visitor" }).EmailVerification[panelUser]().Profile()
			codes := &emailCodes{}
			client := newClient(t, filament.WithEmailCodeProvider(codes), staff).WithoutRedirects()
			var user panelUser
			if test.operation == "begin" {
				user = profileUser(t, client, "asha@example.com")
			} else {
				user, _ = enrolledUser(t, client)
			}
			if err := model.Update(client.Context(), &user, db.Values{"email_codes": true}); err != nil {
				t.Fatal(err)
			}
			client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect(challengePath)
			client.PostJSON(challengePath, multiFactorRequest("send", "email")).AssertOK()
			client.PostJSON(challengePath, multiFactorRequest("challenge", "email", "code", "123456")).AssertOK().AssertAuthenticated()
			endpoint := client.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
			codes.changeOnVerify = test.change
			client.PostJSON(endpoint, multiFactorRequest("send", "email")).AssertOK()
			client.PostJSON(endpoint, multiFactorRequest(test.operation, test.provider, "proof", "email", "code", "123456")).AssertForbidden()
			client.AssertDatabaseHas("panel_users", test.change)
			client.AssertDatabaseHas("panel_users", db.Values{"id": user.ID, "email_codes": true})
			if test.operation != "begin" {
				previous := user.TwoFactorCredentials().RecoveryCodes()[0]
				if err := model.Refresh(client.Context(), &user); err != nil {
					t.Fatal(err)
				}
				if user.TwoFactor == nil || user.TwoFactorCredentials().RecoveryCodes()[0] != previous {
					t.Fatal("the authenticator or its recovery codes changed")
				}
			}
		})
	}
}

func TestMultiFactorDisableCannotLeaveOnlyMethodsThePanelRejects(t *testing.T) {
	for _, method := range []string{"app", "email"} {
		t.Run(method, func(t *testing.T) {
			app := filament.NewAppAuthentication[panelUser]().Recoverable(true)
			email := filament.NewEmailAuthentication()
			var accepted filament.MultiFactorAuthenticationProvider = app
			if method == "email" {
				accepted = email
			}
			staff := loginPanel("staff").CanAccessPanel(true).MultiFactorAuthentication(accepted).Profile()
			other := loginPanel("other").CanAccessPanel(true).MultiFactorAuthentication(app, email).Profile()
			client := newClient(t, filament.WithEmailCodeProvider(&emailCodes{}), staff, other).WithoutRedirects()
			user, credentials := enrolledUser(t, client)
			if err := model.Update(client.Context(), &user, db.Values{"email_codes": true}); err != nil {
				t.Fatal(err)
			}
			client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}}).AssertRedirect(challengePath)
			client.Get(challengePath).AssertOK().AssertPropMissing(authForm + ".props.providers.0.canDisable")
			code := credentials.CurrentCode(client.Context())
			if method == "email" {
				client.PostJSON(challengePath, multiFactorRequest("send", "email")).AssertOK()
				code = "123456"
			}
			client.PostJSON(challengePath, multiFactorRequest("challenge", method, "code", code)).AssertOK()
			const providers = "page.schema.0.schema.1.schema.0.props.providers"
			endpoint := client.Get("/staff/profile").AssertOK().AssertProp(providers+".0.canDisable", false).Prop[string]("page.methodsUrl")
			otherEndpoint := client.Get("/other/profile").AssertOK().AssertPropMissing(providers + ".0.canDisable").AssertPropMissing(providers + ".1.canDisable").Prop[string]("page.methodsUrl")
			proof := "recovery"
			code = credentials.RecoveryCodes()[0]
			if method == "email" {
				client.PostJSON(endpoint, multiFactorRequest("send", "email")).AssertOK()
				proof, code = "email", "123456"
			}
			disable := multiFactorRequest("disable", method, "proof", proof, "code", code)
			client.PostJSON(endpoint, disable).AssertForbidden()
			client.PostJSON(otherEndpoint, disable).AssertOK().AssertJSONPath("result.redirectUrl", "/other/multi-factor-authentication/challenge")
		})
	}
}

func TestMultiFactorOperationsRejectHTMLWithoutFlashingSecrets(t *testing.T) {
	staff := loginPanel("staff").CanAccessPanel(true).Profile().MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]())
	secure := loginPanel("secure").CanAccessPanel(true).MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]()).RequiresMultiFactorAuthentication(true)
	client := newClient(t, staff, secure).WithoutRedirects()
	user := profileUser(t, client, "member@example.com")
	// A plain form can have a field called method without being a component request.
	client.Post("/staff/login", url.Values{"email": {user.Email}, "password": {"old password"}, "method": {"authenticate"}}).AssertAuthenticated()
	profile := client.Get("/staff/profile").AssertOK().Prop[string]("page.methodsUrl")
	for _, path := range []string{profile, secure.SetUpRequiredMultiFactorAuthenticationURL()} {
		client.WithHeader("Accept", "text/html").PostBody(path, "application/json", []byte(`{"component":"multiFactorAuthentication","method":"authenticate","arguments":{"operation":"begin","provider":"app","password":"wrong"}}`)).
			AssertStatus(406).AssertSessionMissingInput("arguments")
	}
	client.Post("/staff/logout", nil).AssertGuest()
	enrolled, _ := enrolledUser(t, client)
	client.Post("/staff/login", url.Values{"email": {enrolled.Email}, "password": {"old password"}}).AssertRedirect(challengePath)
	client.WithHeader("Accept", "text/html").PostBody(challengePath, "application/json", []byte(`{"component":"multiFactorAuthentication","method":"authenticate","arguments":{"operation":"challenge","provider":"app","code":"wrong"}}`)).
		AssertStatus(406).AssertSessionMissingInput("arguments").AssertGuest()
}
