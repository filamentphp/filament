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
	"go.laravel.com/web"
)

func (a *PanelLogin[U]) submit(screen authScreen) web.Handler {
	return func(r *web.Request) *web.Response {
		if failure := a.submitForm(r, screen.page); failure != nil {
			return failure
		}

		if user := auth.User[U](r); user != nil && (screen.name == "login" || screen.name == "register") {
			if !a.allows(user) {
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

func (a *PanelLogin[U]) authenticate(ctx *Context, values map[string]any) error {
	email, err := submittedString(values, "email")
	if err != nil {
		return err
	}
	password, err := submittedString(values, "password")
	if err != nil {
		return err
	}
	user, err := auth.Validate[U](ctx.Request(), email, password)
	if err != nil {
		return err
	}
	if user == nil || !a.allows(user) {
		return accountError("email", "These credentials do not match our records.")
	}
	remember, _ := strconv.ParseBool((validation.Field{Value: values["remember"]}).String())

	return auth.Login(ctx.Request(), user, remember)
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

func (a *PanelLogin[U]) register(ctx *Context, values map[string]any) error {
	name, err := submittedString(values, "name")
	if err != nil {
		return err
	}
	email, err := submittedString(values, "email")
	if err != nil {
		return err
	}
	input, err := ctx.Request().Bind[map[string]any]()
	if err != nil {
		return err
	}
	password, err := accountNewPassword(values, input)
	if err != nil {
		return err
	}
	hashed, err := hash.Make(ctx, password)
	if err != nil {
		return err
	}

	var user U
	err = db.Transaction(ctx, func(ctx context.Context) error {
		created, inserted, err := model.FirstOrCreate[U](ctx, db.Values{"email": email}, db.Values{"name": name, "password": hashed})
		if err != nil {
			return err
		}
		if !inserted {
			return accountError("email", "The email has already been taken.")
		}
		user = created

		return auth.Allow(a.allows(&user))
	})
	if err != nil {
		return err
	}

	if a.verification {
		if err := a.sendVerification(ctx.Request(), &user); err != nil {
			return err
		}
	}

	return auth.Login(ctx.Request(), &user, false)
}

func (a *PanelLogin[U]) requestPasswordReset(ctx *Context, values map[string]any) error {
	email, err := submittedString(values, "email")
	if err != nil {
		return err
	}

	// SendResetLinkWith replaces the previous token before calling send.
	// Don't invalidate another panel's link when this panel denies access.
	user, err := auth.ModelUsers[U]{}.FindForLogin(ctx, email)
	if err != nil {
		return err
	}
	if user != nil && a.allows(user) {
		denied := errors.New("filament: password reset denied")
		err := auth.SendResetLinkWith(ctx.Request(), email, func(ctx context.Context, user *U, link string) error {
			if !a.allows(user) {
				return denied
			}
			link, err := a.resetRoute.panelLink(ctx, link)
			if err != nil {
				return err
			}

			return mail.To(any(user).(mail.Recipient)).Queue(ctx, auth.ResetPasswordEmail{URL: link})
		})
		if err != nil && !errors.Is(err, denied) {
			return err
		}
	}
	ctx.Request().Session().Flash(a.sessionKey("status"), "If your account exists, we’ve emailed you a password reset link.")

	return nil
}

func (a *PanelLogin[U]) resetPassword(ctx *Context, values map[string]any) error {
	request := ctx.Request()
	input, err := request.Bind[map[string]any]()
	if err != nil {
		return err
	}
	token, err := submittedString(input, "token")
	if err != nil {
		return err
	}
	email, err := submittedString(values, "email")
	if err != nil {
		return err
	}
	password, err := accountNewPassword(values, input)
	if err != nil {
		return err
	}
	user, err := auth.ValidateResetToken[U](request, email, token)
	if err != nil {
		return err
	}
	if user == nil {
		return accountError("email", "This password reset link is invalid or has expired.")
	}
	if !a.allows(user) {
		return auth.Allow(false)
	}
	if _, err := auth.ResetPassword[U](request, email, token, password); err != nil {
		return err
	}
	request.Session().Flash(a.sessionKey("status"), "Your password has been reset.")

	return nil
}

// Custom schemas can omit fields or transform their values after validation.
func submittedString(values map[string]any, field string) (string, error) {
	text, _ := values[field].(string)
	if strings.TrimSpace(text) == "" {
		return "", accountError(field, "The "+field+" field is required.")
	}

	return text, nil
}

func accountNewPassword(values, input map[string]any) (string, error) {
	password, err := submittedString(values, "password")
	if err != nil {
		return "", err
	}
	// The broker and hasher need the same plain text the user confirmed.
	if password != input["password"] {
		return "", accountError("password", "The password must be submitted unchanged.")
	}

	return password, nil
}

func accountError(field, message string) error {
	return &web.InputError{Fields: validation.Errors{{Field: field, Messages: []string{message}}}}
}

func (a *PanelLogin[U]) resendVerification(ctx *Context, _ struct{}) error {
	if err := a.sendVerification(ctx.Request(), auth.User[U](ctx)); err != nil {
		return err
	}
	ctx.Request().Session().Flash(a.sessionKey("status"), "A new verification link has been sent.")

	return nil
}

func (a *PanelLogin[U]) sendVerification(r *web.Request, user *U) error {
	return auth.SendVerificationLinkWith(r, user, func(ctx context.Context, user *U, link string) error {
		link, err := a.verifyRoute.panelLink(ctx, link)
		if err != nil {
			return err
		}

		return mail.To(any(user).(mail.Recipient)).Queue(ctx, auth.VerificationEmail{URL: link})
	})
}

func (a *PanelLogin[U]) verifyEmail(r *web.Request) *web.Response {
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
