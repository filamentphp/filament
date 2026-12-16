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

type loginRequest struct {
	Email    string `json:"email"`
	Password string `json:"password"`
	Remember bool   `json:"remember"`
}

func (f *loginRequest) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Email, rule.Required, rule.Email),
		rule.Field(&f.Password, rule.Required),
	)
}

func (a *authController[U]) login(r *web.Request) *web.Response {
	form, err := r.Validate[loginRequest]()
	if err != nil {
		return web.Fail(err)
	}
	user, err := auth.Validate[U](r, form.Email, form.Password)
	if err != nil {
		return web.Fail(err)
	}
	if user == nil || !a.allows(user) {
		return web.Fail(emailError("These credentials do not match our records."))
	}
	if err := auth.Login(r, user, form.Remember); err != nil {
		return web.Fail(err)
	}
	if verification, ok := r.Session().Pull[string](a.sessionKey("verification")); ok {
		return web.Redirect(verification)
	}

	return a.afterLogin(r, user)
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
	Name     string `json:"name"`
	Email    string `json:"email"`
	Password string `json:"password"`
}

func (f *registrationRequest[U]) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Name, rule.Required, rule.Max(255)),
		rule.Field(&f.Email, rule.Required, rule.Email, rule.Max(255), model.Unique[U]()),
		rule.Field(&f.Password, rule.Required, rule.Password, hash.Password, rule.Confirmed),
	)
}

func (a *authController[U]) register(r *web.Request) *web.Response {
	form, err := r.Validate[registrationRequest[U]]()
	if err != nil {
		return web.Fail(err)
	}
	hashed, err := hash.Make(r, form.Password)
	if err != nil {
		return web.Fail(err)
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
		return web.Fail(err)
	}

	if a.verification {
		if err := a.sendVerification(r, &user); err != nil {
			return web.Fail(err)
		}
	}
	if err := auth.Login(r, &user, false); err != nil {
		return web.Fail(err)
	}

	return a.afterLogin(r, &user)
}

type forgotPasswordRequest struct {
	Email string `json:"email"`
}

func (f *forgotPasswordRequest) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Email, rule.Required, rule.Email))
}

func (a *authController[U]) forgotPassword(r *web.Request) *web.Response {
	form, err := r.Validate[forgotPasswordRequest]()
	if err != nil {
		return web.Fail(err)
	}

	// SendResetLinkWith replaces the previous token before calling send.
	// Don't invalidate another panel's link when this panel denies access.
	user, err := auth.ModelUsers[U]{}.FindForLogin(r, form.Email)
	if err != nil {
		return web.Fail(err)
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
			return web.Fail(err)
		}
	}
	r.Session().Flash(a.sessionKey("status"), "If your account exists, we’ve emailed you a password reset link.")

	return web.Redirect(a.authURL(requestPath))
}

type resetPasswordRequest struct {
	Email    string `json:"email"`
	Token    string `json:"token"`
	Password string `json:"password"`
}

func (f *resetPasswordRequest) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Email, rule.Required, rule.Email),
		rule.Field(&f.Token, rule.Required),
		rule.Field(&f.Password, rule.Required, rule.Password, hash.Password, rule.Confirmed),
	)
}

func (a *authController[U]) resetPassword(r *web.Request) *web.Response {
	form, err := r.Validate[resetPasswordRequest]()
	if err != nil {
		return web.Fail(err)
	}
	user, err := auth.ValidateResetToken[U](r, form.Email, form.Token)
	if err != nil {
		return web.Fail(err)
	}
	if user == nil {
		return web.Fail(emailError("This password reset link is invalid or has expired."))
	}
	if !a.allows(user) {
		return web.Abort(http.StatusForbidden)
	}
	if _, err := auth.ResetPassword[U](r, form.Email, form.Token, form.Password); err != nil {
		return web.Fail(err)
	}
	r.Session().Flash(a.sessionKey("status"), "Your password has been reset.")

	return web.Redirect(a.authURL("login"))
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

func (a *authController[U]) resend(r *web.Request) *web.Response {
	if err := a.sendVerification(r, auth.User[U](r)); err != nil {
		return web.Fail(err)
	}
	r.Session().Flash(a.sessionKey("status"), "A new verification link has been sent.")

	return web.Redirect(a.authURL(promptPath))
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
