package filament

import (
	"cmp"
	"context"
	"errors"
	"net/http"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/inertia"
	"go.laravel.com/mail"
	"go.laravel.com/middleware"
	"go.laravel.com/model"
	"go.laravel.com/rate"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

type panelAuthentication interface {
	checkAuth() []error
	currentUser(context.Context) any
	queuedRequester(context.Context, ActionReceiptIdentity) (context.Context, auth.Authenticatable, error)
	resourceToolUser(context.Context) (func(context.Context) (context.Context, error), error)
	// userName returns the display name of a stored user, or nil when they no longer exist.
	userName(ctx context.Context, userType, id string) *string
	protect(string) web.Middleware
	registerMultiFactor(*laravel.Registrar) error
	registerProfileRoutes(*routing.Router, authScreen, int64)
	authScreens(string) ([]authScreen, func(*routing.Router, map[*Page]int64))
	inspectAccess(*inspectionRun) map[string]any
	inspectEmailVerification(*inspectionRun) map[string]any
	inspectAs(ctx context.Context, inspection *Inspection, id string) (*Inspection, error)
}

// PanelLogin binds the panel's access decision to the application's session user type.
type PanelLogin[U auth.Authenticatable] struct {
	*Panel
	allows                  func(*U) bool
	fixedAccess             *bool
	verificationCondition   func(*U) bool
	resetRoute, verifyRoute authMailRoute
}

// Login adds a login page and POST logout to this panel. Use the user type
// from auth.Session and call [PanelLogin.CanAccessPanel] before returning
// to ordinary panel setters, which return *Panel.
func (p *Panel) Login[U auth.Authenticatable]() *PanelLogin[U] {
	p.login = true

	return p.SessionUser[U]()
}

// CanAccessPanel protects a panel using the application's session without
// registering login or logout routes. Use the user type from auth.Session.
func (p *Panel) CanAccessPanel[U auth.Authenticatable, V bool | func(*U) bool](condition V) *Panel {
	return p.SessionUser[U]().CanAccessPanel(condition)
}

// SessionUser binds the application's session user for per-user settings
// without adding login or logout routes. Finish with [PanelLogin.CanAccessPanel].
func (p *Panel) SessionUser[U auth.Authenticatable]() *PanelLogin[U] {
	if current, ok := p.auth.(*PanelLogin[U]); ok {
		return current
	}
	login := &PanelLogin[U]{Panel: p}
	p.auth = login

	return login
}

// CanAccessPanel decides who may sign in and checks access again on every
// protected request. Pass true to admit all users, or false to deny everyone.
func (a *PanelLogin[U]) CanAccessPanel[V bool | func(*U) bool](condition V) *Panel {
	switch decision := any(condition).(type) {
	case bool:
		a.allows, a.fixedAccess = func(*U) bool { return decision }, &decision
	case func(*U) bool:
		a.allows, a.fixedAccess = decision, nil
	}

	return a.Panel
}

// EmailVerification enables [Panel.EmailVerification] for the panel's user
// type U and keeps the user type for [PanelLogin.RequiresEmailVerification]
// and [PanelLogin.CanAccessPanel].
func (a *PanelLogin[U]) EmailVerification[V auth.MustVerifyEmail]() *PanelLogin[U] {
	a.Panel.EmailVerification[V]()

	return a
}

// RequiresEmailVerification decides which users need to verify their email
// address. Call it after EmailVerification and before CanAccessPanel.
func (a *PanelLogin[U]) RequiresEmailVerification[V bool | func(*U) bool](condition V) *PanelLogin[U] {
	switch decision := any(condition).(type) {
	case bool:
		a.Panel.RequiresEmailVerification(decision)
	case func(*U) bool:
		a.requiresVerification = nil
		a.verificationCondition = decision
	}

	return a
}

// LoginPage customizes the page enabled by [Panel.Login].
func (p *Panel) LoginPage(configure func(*LoginPage)) *Panel {
	p.loginPage = configure

	return p
}

// LogoutAction customizes the sign-out URL action on protected pages and
// the email verification prompt. It cannot open a modal or another surface.
func (p *Panel) LogoutAction(configure func(*Action)) *Panel {
	p.logoutAction = configure

	return p
}

// Registration lets visitors create an account with a name, email and password.
func (p *Panel) Registration() *Panel {
	p.registration = true

	return p
}

// RegistrationPage customizes the sign-up page enabled by [Panel.Registration].
func (p *Panel) RegistrationPage(configure func(*RegistrationPage)) *Panel {
	p.registrationPage = configure

	return p
}

// PasswordReset lets visitors request an emailed link to reset their password.
func (p *Panel) PasswordReset() *Panel {
	p.passwordReset = true

	return p
}

// RequestPasswordResetPage customizes the link request page enabled by [Panel.PasswordReset].
func (p *Panel) RequestPasswordResetPage(configure func(*RequestPasswordResetPage)) *Panel {
	p.requestPasswordResetPage = configure

	return p
}

// ResetPasswordPage customizes the new password page enabled by [Panel.PasswordReset].
func (p *Panel) ResetPasswordPage(configure func(*ResetPasswordPage)) *Panel {
	p.resetPasswordPage = configure

	return p
}

// EmailVerification sends verification links and, by default, requires a
// verified address to use this panel. U is the panel's user type, the one
// passed to [Panel.Login] or [Panel.CanAccessPanel].
func (p *Panel) EmailVerification[U auth.MustVerifyEmail]() *Panel {
	p.verification = true
	p.emailVerifier = emailVerifier[U]{send: auth.SendVerificationLinkWith[U], verify: auth.VerifyEmail[U]}

	return p.RequiresEmailVerification(true)
}

// RequiresEmailVerification makes verification optional when false. For a
// per-user decision, use [PanelLogin.RequiresEmailVerification].
func (p *Panel) RequiresEmailVerification(condition bool) *Panel {
	p.requiresVerification = &condition

	return p
}

// RevealablePasswords sets the reveal button default for account passwords.
// Each field can override it with [TextInput.Revealable].
func (p *Panel) RevealablePasswords[V bool | func(ctx *Context) (bool, error)](condition V) *Panel {
	p.revealablePasswords = NewProp[bool](condition)

	return p
}

// EmailVerificationPage customizes the prompt enabled by [Panel.EmailVerification].
func (p *Panel) EmailVerificationPage(configure func(*EmailVerificationPage)) *Panel {
	p.emailVerificationPage = configure

	return p
}

func (a *PanelLogin[U]) currentUser(ctx context.Context) any {
	return auth.User[U](ctx)
}

// resourceToolUser captures the authenticated user for agent tools outside
// the panel's pages. Each call checks panel access and email verification
// again, as the API does, and acts as that user.
func (a *PanelLogin[U]) resourceToolUser(ctx context.Context) (func(context.Context) (context.Context, error), error) {
	user := auth.User[U](ctx)
	if user == nil {
		return nil, auth.ErrUnauthenticated
	}

	return func(ctx context.Context) (context.Context, error) {
		if !a.allows(user) {
			return nil, auth.Allow(false)
		}
		if verified, _ := emailVerified(user); a.verification && !verified && a.verificationRequired(user) {
			return nil, auth.Allow(false)
		}

		return auth.WithUser(ctx, user), nil
	}, nil
}

func (a *PanelLogin[U]) userName(ctx context.Context, userType, id string) *string {
	if userType != receiptModelTable(new(U)) {
		return nil
	}
	// tenantquery:allow model.Find: The tenant-scoped approval identifies a participant by their global login account.
	user, err := model.Find[U](ctx, id)
	if err != nil {
		return nil
	}
	if named, ok := any(&user).(HasName); ok {
		return new(named.GetFilamentName())
	}
	if value := reflect.Indirect(reflect.ValueOf(user)); value.Kind() == reflect.Struct {
		if name := value.FieldByName("Name"); name.Kind() == reflect.String {
			return new(name.String())
		}
	}

	return nil
}

func (a *PanelLogin[U]) checkAuth() []error {
	var problems []error
	at := location{"panel", a.id}
	if a.allows == nil {
		problems = append(problems, at.problem("panel authentication requires an explicit CanAccessPanel decision"))
	}
	if a.multiFactor.condition != nil {
		if condition, ok := a.multiFactor.condition.(func(*U) bool); !ok || condition == nil {
			problems = append(problems, at.problem("RequiresMultiFactorAuthentication needs a non-nil condition for the panel's user type"))
		}
	}
	if a.emailChangeVerification == nil {
		problems = append(problems, at.problem("EmailChangeVerification needs a non-nil condition"))
	}
	if a.passwordReset || a.verification || a.hasEmailChangeRoutes() {
		if _, ok := any(new(U)).(mail.Recipient); !ok {
			problems = append(problems, at.problem("account emails require the user model to implement mail.Recipient"))
		}
	}
	if a.verification {
		if _, ok := a.emailVerifier.(emailVerifier[U]); !ok {
			problems = append(problems, at.problem("EmailVerification[U] must name the panel's user type"))
		}
		if a.requiresVerification == nil && a.verificationCondition == nil {
			problems = append(problems, at.problem("RequiresEmailVerification needs a non-nil condition"))
		}
	}

	return problems
}

func (a *PanelLogin[U]) inspectAccess(run *inspectionRun) map[string]any {
	if a.fixedAccess != nil {
		return fixedFact(*a.fixedAccess)
	}

	return run.dynamic("CanAccessPanel() callback", func(context.Context) (any, error) {
		user, ok := run.user.(*U)
		if !ok {
			return nil, errInspectedUserType
		}

		return a.allows(user), nil
	})
}

func (a *PanelLogin[U]) inspectEmailVerification(run *inspectionRun) map[string]any {
	if a.requiresVerification != nil {
		return fixedFact(*a.requiresVerification)
	}

	return run.dynamic("RequiresEmailVerification() callback", func(context.Context) (any, error) {
		user, ok := run.user.(*U)
		if !ok {
			return nil, errInspectedUserType
		}

		return a.verificationCondition(user), nil
	})
}

// inspectAs resolves an inspection for the user with this ID, loaded with
// auth.ModelUsers.
func (a *PanelLogin[U]) inspectAs(ctx context.Context, inspection *Inspection, id string) (*Inspection, error) {
	user, err := auth.ModelUsers[U]{}.Find(ctx, id)
	if err != nil || user == nil {
		return nil, err
	}

	return inspection.As(user), nil
}

func (a *PanelLogin[U]) verificationRequired(user *U) bool {
	if a.requiresVerification != nil {
		return *a.requiresVerification
	}

	return a.verificationCondition(user)
}

// emailVerifier holds Laravel's verification functions for a user type that
// implements auth.MustVerifyEmail, which PanelLogin's own type parameter
// doesn't require.
type emailVerifier[U any] struct {
	send   func(*web.Request, *U, func(context.Context, *U, string) error) error
	verify func(*web.Request) (*U, error)
}

// Laravel's RequireVerifiedEmail middleware only redirects to one
// application-wide notice and intended URL, so panels check verification
// themselves.
func emailVerified[U any](user *U) (verified, supported bool) {
	verifier, ok := any(*user).(auth.MustVerifyEmail)
	if !ok {
		return false, false
	}

	return verifier.HasVerifiedEmail(), true
}

const (
	requestPath = "password-reset/request"
	resetPath   = "password-reset/reset"
	promptPath  = "email-verification/prompt"
	verifyPath  = "email-verification/verify/{id}/{hash}"
)

func (p *Panel) authURL(path string) string {
	return strings.TrimSuffix(p.path, "/") + "/" + path
}

func (p *Panel) sessionKey(name string) string {
	return "filament." + p.id + "." + name
}

func (a *PanelLogin[U]) registerRoutes(route *routing.Router, screens []authScreen, uploadLimits map[*Page]int64) {
	assets := a.assets()
	name := "filament." + a.id + ".auth."
	guest := route.Middleware(web.MiddlewareFunc(a.guest))
	for _, screen := range screens {
		if screen.name == "profile" {
			continue
		}
		group := guest
		switch screen.name {
		case "verifyEmail", "setup":
			group = route.Middleware(a.protect(screen.name))
		case "challenge":
			group = route.Middleware(web.MiddlewareFunc(a.challenge))
		}
		group = a.pageRoutes(group, screen.page)
		path := a.authURL(screen.page.slug)
		group.Get(path, a.show(screen)).Name(name + screen.name).Middleware(assets)
		group.Post(path, a.callMethod(screen.page, a.afterSubmit(screen))).Name(name + screen.name + ".methods").
			Middleware(authThrottle(screen.name)).Limits(web.Limits{Body: maxMethodBody, Uploads: uploadLimits[screen.page], Files: 1})
		if screen.name == "resetPassword" {
			a.resetRoute = mailRoute(route, "password.reset", name+"reset", path+"/{token}")
			group.Get(a.resetRoute.path, a.show(screen)).Name(a.resetRoute.name).Middleware(assets)
		}
	}
	if a.login {
		route.Post(a.authURL("logout"), a.logout).Name(name + "logout")
	}

	if a.verification {
		a.verifyRoute = mailRoute(route, "verification.verify", name+"verify", a.authURL(verifyPath))
		route.Get(a.verifyRoute.path, a.verifyEmail).Name(a.verifyRoute.name).
			Middleware(middleware.ThrottlePerMinute(6).WithBucket("filament-verify"), middleware.ValidateSignature{}, a.protect("verify"))
	}
}

func (a *PanelLogin[U]) guest(r *web.Request, next web.Next) *web.Response {
	user := auth.User[U](r)
	if user == nil {
		return next(r)
	}
	if r.Method != http.MethodGet || !a.allows(user) {
		return localization.Abort(r.Context(), http.StatusForbidden)
	}

	return a.afterLogin(r, user)
}

func authThrottle(screen string) web.Middleware {
	return web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		keys := []string{"filament.auth." + screen + "|" + r.IPNetwork()}
		maximum := 6
		switch screen {
		case "login", "profile":
			_, component := r.Header["X-Filament-Upload"]
			if !component {
				input, err := r.Bind[map[string]any]()
				if err != nil {
					return submissionFailure(r, err)
				}
				component = isComponentRequest(r, input)
			}
			// Login submissions use the resolved handler's limit. Only profile saves count.
			if (screen == "login" && !component) || (screen == "profile" && component) {
				return next(r)
			}
			if screen == "profile" {
				keys = []string{"filament.auth.profile|user|" + auth.ID(r), "filament.auth.profile|ip|" + r.IPNetwork()}
				maximum = 5
			}
		case "verify", "block-verification":
			keys = []string{"filament.auth.email-change|" + auth.ID(r) + "|" + r.IPNetwork()}
		}
		for _, key := range keys {
			if err := throttleAccount(r, key, maximum); err != nil {
				return submissionFailure(r, err)
			}
		}

		return next(r)
	})
}

func throttleAccount(r *web.Request, key string, maximum int) error {
	_, err := rate.Attempt(r, key, rate.PerMinute(maximum))
	if limit, ok := errors.AsType[*rate.TooManyAttemptsError](err); ok && r.Header.Get("X-Inertia") != "" {
		return limit.On("rateLimit", localization.Get(r, "filament-panels::auth/messages.throttled"))
	}

	return err
}

func (a *PanelLogin[U]) protect(screen string) web.Middleware {
	return web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		user := auth.User[U](r)
		if user == nil {
			if !a.login || r.Method != http.MethodGet || r.ExpectsJSON() {
				return localization.Abort(r.Context(), http.StatusUnauthorized)
			}
			switch screen {
			case "verify":
				r.Session().Put(a.sessionKey("verification"), r.URL.RequestURI())
			case "":
				r.Session().Put(a.sessionKey("intended"), r.URL.RequestURI())
			}

			return web.Redirect(a.authURL("login"))
		}
		if !a.allows(user) {
			return localization.Abort(r.Context(), http.StatusForbidden)
		}
		if a.verification && screen != "verify" {
			verified, _ := emailVerified(user)
			if screen == "verifyEmail" && verified {
				return a.afterLogin(r, user)
			}
			if screen != "verifyEmail" && !verified && a.verificationRequired(user) {
				if r.Method != http.MethodGet || r.ExpectsJSON() {
					return localization.Abort(r.Context(), http.StatusForbidden)
				}
				if screen != "setup" {
					r.Session().Put(a.sessionKey("intended"), r.URL.RequestURI())
				}

				return web.Redirect(a.authURL(promptPath))
			}
		}
		if r.Method == http.MethodGet && !r.Route().JSON {
			inertia.EncryptHistory(r)
		}
		if screen == "" || screen == "setup" {
			target, err := a.requiredMultiFactorScreen(r, user)
			if err != nil {
				return web.Fail(err)
			}
			if screen != target {
				if screen == "setup" || r.Method != http.MethodGet || r.ExpectsJSON() || r.Route().JSON {
					return localization.Abort(r.Context(), http.StatusForbidden)
				}
				r.Session().Put(a.sessionKey("intended"), r.URL.RequestURI())

				return web.Redirect(a.multiFactorURL(target))
			}
		}

		return next(r)
	})
}

func (a *PanelLogin[U]) afterLogin(r *web.Request, user *U) *web.Response {
	url, err := a.loginDestination(r, user)
	if err != nil {
		return web.Fail(err)
	}

	return web.Redirect(url)
}

func (a *PanelLogin[U]) loginDestination(r *web.Request, user *U) (string, error) {
	if r.URL.Path == a.authURL("login") || r.URL.Path == a.multiFactorURL("challenge") {
		if verification, ok := r.Session().Pull[string](a.sessionKey("verification")); ok {
			return verification, nil
		}
	}
	if a.verification {
		if verified, _ := emailVerified(user); !verified && a.verificationRequired(user) {
			return a.authURL(promptPath), nil
		}
	}
	target, err := a.requiredMultiFactorScreen(r, user)
	if err != nil {
		return "", err
	}
	if target != "" {
		return a.multiFactorURL(target), nil
	}
	intended, _ := r.Session().Pull[string](a.sessionKey("intended"))

	return cmp.Or(intended, a.path), nil
}

func (a *PanelLogin[U]) show(screen authScreen) web.Handler {
	return func(r *web.Request) *web.Response {
		view := pageView{url: a.url(screen.page)}
		if screen.name == "verifyEmail" || screen.name == "setup" || screen.name == "challenge" && auth.Check(r) {
			view.actions = a.logoutOnly
		}

		return a.renderPage(r, screen.page, view)
	}
}

func (a *PanelLogin[U]) afterSubmit(screen authScreen) web.Handler {
	return func(r *web.Request) *web.Response {
		if user := auth.User[U](r); user != nil && (screen.name == "login" || screen.name == "register") {
			if !a.allows(user) {
				return localization.Abort(r.Context(), http.StatusForbidden)
			}

			return a.afterLogin(r, user)
		}
		if screen.name == "resetPassword" {
			return web.Redirect(a.authURL("login"))
		}

		return web.Redirect(a.authURL(screen.page.slug))
	}
}

func (a *PanelLogin[U]) logout(r *web.Request) *web.Response {
	if !auth.Check(r) {
		return localization.Abort(r.Context(), http.StatusUnauthorized)
	}
	if err := auth.Logout(r); err != nil {
		return web.Fail(err)
	}
	inertia.ClearHistory(r)

	return web.Redirect(a.authURL("login"))
}
