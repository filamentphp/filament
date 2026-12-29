package filament

import (
	"context"
	"errors"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/mail"
)

// RequestPasswordResetPage provides the email field and link back to login.
type RequestPasswordResetPage struct {
	AuthFormPage
	Email       *TextInput
	LoginAction *Action
}

func (a *PanelLogin[U]) buildRequestPasswordResetPage(brand string) authScreen {
	request := RequestPasswordResetPage{Email: authEmail().Autofocus(true), LoginAction: a.loginAction()}
	request.AuthFormPage = a.newAuthFormPage(brand, requestPath, "filament-panels::auth/pages/password-reset/request-password-reset.title", request.Email)
	request.Form.SubmitActionLabel(translated("filament-panels::auth/pages/password-reset/request-password-reset.form.actions.request.label")).SubmitUsing(a.requestPasswordReset)
	request.Header.Schema(Center(NewSchema(request.LoginAction)))
	if a.requestPasswordResetPage != nil {
		a.requestPasswordResetPage(&request)
	}

	return authScreen{name: "forgotPassword", page: request.page}
}

func (a *PanelLogin[U]) requestPasswordReset(ctx *Context, values map[string]any) error {
	email, err := submittedString(ctx, values, "email")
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

	return NewNotification().
		Title(localization.Get(ctx, "filament-panels::auth/pages/password-reset/request-password-reset.notifications.sent.title")).
		Body(localization.Get(ctx, "filament-panels::auth/pages/password-reset/request-password-reset.notifications.sent.body")).
		Success().
		Send(ctx.Request())
}
