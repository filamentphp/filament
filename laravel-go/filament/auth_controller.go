package filament

import (
	"context"
	"errors"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/hash"
	"go.laravel.com/inertia"
	"go.laravel.com/mail"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/urls"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

type authController[U any] struct {
	*PanelLogin[U]
	reset, verify authMailRoute
}

func (a *authController[U]) submit(screen authScreen) web.Handler {
	return func(r *web.Request) *web.Response {
		input, err := r.Bind[map[string]any]()
		if err != nil {
			return authFailure(r, err)
		}
		values, err := screen.submit(a.withMemo(r, screen.page), input)
		if err != nil {
			return authFailure(r, err)
		}

		if values != nil {
			var status string
			switch screen.name {
			case "login":
				err = a.login(r, values)
			case "register":
				err = a.register(r, values)
			case "forgotPassword":
				err = a.forgotPassword(r, values)
				status = "If your account exists, we’ve emailed you a password reset link."
			case "resetPassword":
				token, _ := input["token"].(string)
				err = a.resetPassword(r, values, token)
				status = "Your password has been reset."
			case "verifyEmail":
				err = a.sendVerification(r, auth.User[U](r))
				status = "A new verification link has been sent."
			}
			if err != nil {
				return authFailure(r, err)
			}
			if status != "" {
				r.Session().Flash(a.sessionKey("status"), status)
			}
		}

		if user := auth.User[U](r); user != nil && (screen.name == "login" || screen.name == "register") {
			if values == nil && !a.allows(user) {
				return web.Abort(http.StatusForbidden)
			}
			if screen.name == "login" {
				if verification, ok := r.Session().Pull[string](a.sessionKey("verification")); ok {
					return web.Redirect(verification)
				}
			}

			return a.afterLogin(r, user)
		}
		if screen.name == "resetPassword" {
			return web.Redirect(a.authURL("login"))
		}

		return web.Redirect(a.authURL(screen.page.slug))
	}
}

func authFailure(r *web.Request, err error) *web.Response {
	// Laravel's default validation redirect flashes custom credentials as old input.
	if invalid, ok := errors.AsType[*web.InputError](err); ok && web.StatusOf(err) == http.StatusUnprocessableEntity && r.HasSession() && !r.ExpectsJSON() {
		return web.Back().WithErrors(invalid)
	}

	return web.Fail(err)
}

func (s authScreen) submit(ctx context.Context, input map[string]any) (*FormState, error) {
	state := NewFormState(nil)
	resolved, err := resolveTree(s.page.content, nil, resolveMode{live: true, ctx: ctx, state: state})
	if err != nil {
		return nil, err
	}

	var selected *entry
	var disabled bool
	for index := range resolved.entries {
		entry := &resolved.entries[index]
		if entry.form() == nil {
			continue
		}
		hidden, locked, _, err := resolved.hiddenDisabled(ctx, index, state)
		if err != nil {
			return nil, err
		}
		if hidden {
			continue
		}
		if selected != nil {
			return nil, web.Errorf(http.StatusNotFound, "Not found")
		}
		selected, disabled = entry, locked
	}
	if selected == nil {
		return nil, web.Errorf(http.StatusNotFound, "Not found")
	}
	if disabled {
		return nil, errDisabledComponent()
	}

	return selected.form().submitOnce(ctx, selected.key, input)
}

// Validate the transformed fields, not a second binding of the request body.
func validateAccount[T any](ctx context.Context, form *T) error {
	invalid, err := validation.Validate(ctx, form)
	if err != nil {
		return err
	}
	if len(invalid) > 0 {
		return &web.InputError{Fields: invalid}
	}

	return nil
}

type loginRequest struct {
	Email    string `json:"email"`
	Password string `json:"password"`
}

func (f *loginRequest) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Email, rule.Required, rule.Email),
		rule.Field(&f.Password, rule.Required),
	)
}

func (a *authController[U]) login(r *web.Request, values *FormState) error {
	form := loginRequest{Email: values.String("email"), Password: values.String("password")}
	if err := validateAccount(r, &form); err != nil {
		return err
	}
	user, err := auth.Validate[U](r, form.Email, form.Password)
	if err != nil {
		return err
	}
	if user == nil || !a.allows(user) {
		return emailError("These credentials do not match our records.")
	}
	remember, _ := strconv.ParseBool((validation.Field{Value: values.Get("remember")}).String())

	return auth.Login(r, user, remember)
}

func (a *PanelLogin[U]) logout(r *web.Request) *web.Response {
	if !auth.Check(r) {
		return web.Abort(http.StatusUnauthorized)
	}
	if err := auth.Logout(r); err != nil {
		return web.Fail(err)
	}
	inertia.ClearHistory(r)

	return web.Redirect(a.authURL("login"))
}

type registrationRequest[U any] struct {
	Name         string `json:"name"`
	Email        string `json:"email"`
	Password     string `json:"password"`
	Confirmation string `json:"password_confirmation"`
}

func (f *registrationRequest[U]) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Name, rule.Required, rule.Max(255)),
		rule.Field(&f.Email, rule.Required, rule.Email, rule.Max(255), model.Unique[U]()),
		rule.Field(&f.Password, rule.Required, rule.Password, hash.Password, rule.Confirmed),
	)
}

func (a *authController[U]) register(r *web.Request, values *FormState) error {
	form := registrationRequest[U]{
		Name: values.String("name"), Email: values.String("email"),
		Password: values.String("password"), Confirmation: values.String("password_confirmation"),
	}
	if err := validateAccount(r, &form); err != nil {
		return err
	}
	hashed, err := hash.Make(r, form.Password)
	if err != nil {
		return err
	}

	var user U
	err = db.Transaction(r, func(ctx context.Context) error {
		created, inserted, err := model.FirstOrCreate[U](ctx, db.Values{"email": form.Email}, db.Values{"name": form.Name, "password": hashed})
		if err != nil {
			return err
		}
		if !inserted {
			return emailError("The email has already been taken.")
		}
		user = created

		return auth.Allow(a.allows(&user))
	})
	if err != nil {
		return err
	}

	if a.verification {
		if err := a.sendVerification(r, &user); err != nil {
			return err
		}
	}

	return auth.Login(r, &user, false)
}

type forgotPasswordRequest struct {
	Email string `json:"email"`
}

func (f *forgotPasswordRequest) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Email, rule.Required, rule.Email))
}

func (a *authController[U]) forgotPassword(r *web.Request, values *FormState) error {
	form := forgotPasswordRequest{Email: values.String("email")}
	if err := validateAccount(r, &form); err != nil {
		return err
	}

	// SendResetLinkWith replaces the previous token before calling send.
	// Don't invalidate another panel's link when this panel denies access.
	user, err := auth.ModelUsers[U]{}.FindForLogin(r, form.Email)
	if err != nil {
		return err
	}
	if user != nil && a.allows(user) {
		denied := errors.New("filament: password reset denied")
		err := auth.SendResetLinkWith(r, form.Email, func(ctx context.Context, user *U, link string) error {
			if !a.allows(user) {
				return denied
			}
			link, err := a.reset.panelLink(ctx, link)
			if err != nil {
				return err
			}

			return mail.To(any(user).(mail.Recipient)).Queue(ctx, auth.ResetPasswordEmail{URL: link})
		})
		if err != nil && !errors.Is(err, denied) {
			return err
		}
	}

	return nil
}

type resetPasswordRequest struct {
	Email        string `json:"email"`
	Token        string `json:"token"`
	Password     string `json:"password"`
	Confirmation string `json:"password_confirmation"`
}

func (f *resetPasswordRequest) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Email, rule.Required, rule.Email),
		rule.Field(&f.Token, rule.Required),
		rule.Field(&f.Password, rule.Required, rule.Password, hash.Password, rule.Confirmed),
	)
}

func (a *authController[U]) resetPassword(r *web.Request, values *FormState, token string) error {
	form := resetPasswordRequest{
		Email: values.String("email"), Token: token,
		Password: values.String("password"), Confirmation: values.String("password_confirmation"),
	}
	if err := validateAccount(r, &form); err != nil {
		return err
	}
	user, err := auth.ValidateResetToken[U](r, form.Email, form.Token)
	if err != nil {
		return err
	}
	if user == nil {
		return emailError("This password reset link is invalid or has expired.")
	}
	if !a.allows(user) {
		return auth.Allow(false)
	}
	_, err = auth.ResetPassword[U](r, form.Email, form.Token, form.Password)

	return err
}

func emailError(message string) error {
	return &web.InputError{Fields: validation.Errors{{Field: "email", Messages: []string{message}}}}
}

func (a *authController[U]) sendVerification(r *web.Request, user *U) error {
	return auth.SendVerificationLinkWith(r, user, func(ctx context.Context, user *U, link string) error {
		link, err := a.verify.panelLink(ctx, link)
		if err != nil {
			return err
		}

		return mail.To(any(user).(mail.Recipient)).Queue(ctx, auth.VerificationEmail{URL: link})
	})
}

func (a *authController[U]) verifyEmail(r *web.Request) *web.Response {
	user, err := auth.VerifyEmail[U](r)
	if err != nil {
		return web.Fail(err)
	}

	return a.afterLogin(r, user)
}

type authMailRoute struct{ name, path, source string }

// Laravel generates all account emails from two application-wide route names.
// Only supply a name if neither the app nor an earlier panel already did.
func mailRoute(route *routing.Router, shared, name, path string) authMailRoute {
	for _, existing := range route.Routes() {
		if existing.Name == shared {
			return authMailRoute{name: name, path: path, source: existing.URI}
		}
	}

	return authMailRoute{name: shared, path: path}
}

// The mail callbacks receive a URL, not the broker's token or email hash.
// Carry the native parameters and expiry over to the requesting panel's route.
func (m authMailRoute) panelLink(ctx context.Context, link string) (string, error) {
	if m.source == "" {
		return link, nil
	}
	generated, err := url.Parse(link)
	if err != nil {
		return "", err
	}
	parts := strings.Split(generated.EscapedPath(), "/")
	params := urls.Params{}
	for index, part := range strings.Split(m.source, "/") {
		if !strings.HasPrefix(part, "{") {
			continue
		}
		if index >= len(parts) {
			return "", errors.New("filament: account link does not match its named route")
		}
		key, _, _ := strings.Cut(strings.Trim(part, "{}"), ":")
		value, err := url.PathUnescape(parts[index])
		if err != nil {
			return "", err
		}
		params[key] = value
	}
	if _, reset := params["token"]; reset {
		return urls.Route(ctx, m.name, "token", params["token"], "email", generated.Query().Get("email"))
	}
	expires, err := strconv.ParseInt(generated.Query().Get("expires"), 10, 64)
	if err != nil {
		return "", err
	}

	return urls.TemporarySignedRouteUntil(ctx, m.name, time.Unix(expires, 0), params)
}
