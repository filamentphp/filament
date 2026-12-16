package filament

import (
	"cmp"
	"database/sql"
	"errors"
	"net/http"
	"reflect"
	"strings"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/inertia"
	"go.laravel.com/mail"
	"go.laravel.com/middleware"
	"go.laravel.com/rate"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

type panelAuthentication interface {
	checkAuth() []error
	protect(string) web.Middleware
	registerRoutes(*routing.Router, []authScreen)
}

// PanelLogin binds the panel's access decision to the application's session user type.
type PanelLogin[U any] struct {
	*Panel
	allows                func(*U) bool
	verificationCondition func(*U) bool
}

// Login adds a login page and POST logout to this panel. Use the user type
// from auth.Session and call [PanelLogin.CanAccessPanel] before returning
// to ordinary panel setters, which return *Panel.
func (p *Panel) Login[U any]() *PanelLogin[U] {
	login := &PanelLogin[U]{Panel: p}
	p.auth = login

	return login
}

// CanAccessPanel decides who may sign in and checks access again on every
// protected request. Pass true to admit all users, or false to deny everyone.
func (a *PanelLogin[U]) CanAccessPanel[V bool | func(*U) bool](condition V) *Panel {
	switch decision := any(condition).(type) {
	case bool:
		a.allows = func(*U) bool { return decision }
	case func(*U) bool:
		a.allows = decision
	}

	return a.Panel
}

// EmailVerification enables [Panel.EmailVerification] and keeps the user
// type for [PanelLogin.RequiresEmailVerification] and [PanelLogin.CanAccessPanel].
func (a *PanelLogin[U]) EmailVerification() *PanelLogin[U] {
	a.Panel.EmailVerification()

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
// verified address to use this panel.
func (p *Panel) EmailVerification() *Panel {
	p.verification = true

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
func (p *Panel) EmailVerificationPage(configure func(*AuthPage)) *Panel {
	p.emailVerificationPage = configure

	return p
}

func (a *PanelLogin[U]) checkAuth() []error {
	var problems []error
	at := location{"panel", a.id}
	if a.allows == nil {
		problems = append(problems, at.problem("Login requires an explicit CanAccessPanel decision"))
	}
	if a.passwordReset || a.verification {
		if _, ok := any(new(U)).(mail.Recipient); !ok {
			problems = append(problems, at.problem("account emails require the user model to implement mail.Recipient"))
		}
	}
	if a.verification {
		if _, supported := emailVerified(new(U)); !supported {
			problems = append(problems, at.problem("EmailVerification requires EmailVerifiedAt on the user model, or EmailVerified bool with a custom auth.EmailVerifier"))
		}
		if a.requiresVerification == nil && a.verificationCondition == nil {
			problems = append(problems, at.problem("RequiresEmailVerification needs a non-nil condition"))
		}
	}

	return problems
}

func (a *PanelLogin[U]) verificationRequired(user *U) bool {
	if a.requiresVerification != nil {
		return *a.requiresVerification
	}

	return a.verificationCondition(user)
}

// Laravel reads these fields by name but its RequireVerifiedEmail middleware
// only redirects to one application-wide notice and intended URL.
func emailVerified[U any](user *U) (verified, supported bool) {
	value := reflect.ValueOf(user).Elem()
	if value.Kind() != reflect.Struct {
		return false, false
	}
	if field := value.FieldByName("EmailVerified"); field.Kind() == reflect.Bool {
		return field.Bool(), true
	}
	if field := value.FieldByName("EmailVerifiedAt"); field.IsValid() {
		switch timestamp := field.Interface().(type) {
		case *time.Time:
			return timestamp != nil && !timestamp.IsZero(), true
		case time.Time:
			return !timestamp.IsZero(), true
		case sql.NullTime:
			return timestamp.Valid, true
		}
	}

	return false, false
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

func (a *PanelLogin[U]) registerRoutes(route *routing.Router, screens []authScreen) {
	controller := authController[U]{PanelLogin: a}
	assets := a.assets("node_modules/@filament-hq/ui/react/pages/auth.tsx")
	name := "filament." + a.id + ".auth."
	guest := route.Middleware(web.MiddlewareFunc(a.guest))
	for _, screen := range screens {
		group := guest
		if screen.name == "verifyEmail" {
			group = route.Middleware(a.protect(screen.name))
		}
		path := a.authURL(screen.page.slug)
		group.Get(path, a.show(screen)).Name(name + screen.name).Middleware(assets)
		group.Post(path, controller.submit(screen)).Name(name + screen.name + ".submit").Middleware(authThrottle(screen.name))
		if screen.name == "resetPassword" {
			controller.reset = mailRoute(route, "password.reset", name+"reset", path+"/{token}")
			guest.Get(controller.reset.path, a.show(screen)).Name(controller.reset.name).Middleware(assets)
		}
	}
	route.Post(a.authURL("logout"), a.logout).Name(name + "logout")

	if a.verification {
		controller.verify = mailRoute(route, "verification.verify", name+"verify", a.authURL(verifyPath))
		route.Get(controller.verify.path, controller.verifyEmail).Name(controller.verify.name).
			Middleware(middleware.ThrottlePerMinute(6).WithBucket("filament-verify"), middleware.ValidateSignature{}, a.protect("verify"))
	}
}

func (a *PanelLogin[U]) guest(r *web.Request, next web.Next) *web.Response {
	user := auth.User[U](r)
	if user == nil {
		return next(r)
	}
	if r.Method != http.MethodGet || !a.allows(user) {
		return web.Abort(http.StatusForbidden)
	}

	return a.afterLogin(r, user)
}

func authThrottle(screen string) web.Middleware {
	return web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		key := "filament.auth." + screen + "|" + r.IP()
		if screen == "login" {
			input, err := r.Bind[map[string]any]()
			if err != nil {
				return authFailure(r, err)
			}
			email, _ := input["email"].(string)
			key += "|" + strings.ToLower(email)
		}
		if _, err := rate.Attempt(r, key, rate.PerMinute(6)); err != nil {
			if limit, ok := errors.AsType[*rate.TooManyAttemptsError](err); ok && r.Header.Get("X-Inertia") != "" {
				return authFailure(r, limit.On("rateLimit", "Too many attempts. Please try again in a minute."))
			}

			return web.Fail(err)
		}

		return next(r)
	})
}

func (a *PanelLogin[U]) protect(screen string) web.Middleware {
	return web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		user := auth.User[U](r)
		if user == nil {
			if r.Method != http.MethodGet || r.ExpectsJSON() {
				return web.Abort(http.StatusUnauthorized)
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
			return web.Abort(http.StatusForbidden)
		}
		if a.verification && screen != "verify" {
			verified, _ := emailVerified(user)
			if screen == "verifyEmail" && verified {
				return a.afterLogin(r, user)
			}
			if screen == "" && !verified && a.verificationRequired(user) {
				if r.Method != http.MethodGet || r.ExpectsJSON() {
					return web.Abort(http.StatusForbidden)
				}
				r.Session().Put(a.sessionKey("intended"), r.URL.RequestURI())

				return web.Redirect(a.authURL(promptPath))
			}
		}
		if r.Method == http.MethodGet {
			inertia.EncryptHistory(r)
		}

		return next(r)
	})
}

func (a *PanelLogin[U]) afterLogin(r *web.Request, user *U) *web.Response {
	if a.verification {
		if verified, _ := emailVerified(user); !verified && a.verificationRequired(user) {
			return web.Redirect(a.authURL(promptPath))
		}
	}
	intended, _ := r.Session().Pull[string](a.sessionKey("intended"))

	return web.Redirect(cmp.Or(intended, a.path))
}

type authPageProps struct {
	Screen       string       `json:"screen"`
	Title        string       `json:"title"`
	Schema       []wireNode   `json:"schema"`
	SchemaLayout schemaLayout `json:"schemaLayout,omitzero"`
	SubmitURL    string       `json:"submitUrl"`
	Token        *string      `json:"token,omitempty"`
	Status       string       `json:"status,omitempty"`
}

func (a *PanelLogin[U]) show(screen authScreen) web.Handler {
	return func(r *web.Request) *web.Response {
		page := screen.page
		schema, err := page.render(a.withMemo(r, page))
		if err != nil {
			return web.Fail(err)
		}
		props := authPageProps{
			Screen: screen.name, Title: page.displayTitle(), Schema: schema,
			SchemaLayout: page.content.wireLayout(), SubmitURL: a.authURL(page.slug),
		}
		if screen.name == "resetPassword" {
			props.Token = new(cmp.Or(r.PathValue("token"), r.URL.Query().Get("token")))
		}
		props.Status, _ = r.Session().Value[string](a.sessionKey("status"))

		return inertia.Render("filament/Auth", inertia.Props{"panel": a.props(r, nil), "authPage": props})
	}
}
