package filament

import (
	"cmp"
	"net/http"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
)

// ResetPasswordPage provides the reset fields and link back to login.
type ResetPasswordPage struct {
	AuthFormPage
	Email, Password, PasswordConfirmation *TextInput
	Token                                 *Hidden
	LoginAction                           *Action
}

func (a *PanelLogin[U]) buildResetPasswordPage(brand string) authScreen {
	hasEmail := func(ctx *Context) (bool, error) {
		return strings.TrimSpace(ctx.Request().URL.Query().Get("email")) != "", nil
	}
	reset := ResetPasswordPage{
		Email: authEmail().Default(func(ctx *Context) (string, error) {
			return ctx.Request().URL.Query().Get("email"), nil
		}).ReadOnly(hasEmail).Autofocus(func(ctx *Context) (bool, error) {
			filled, err := hasEmail(ctx)

			return !filled, err
		}),
		Password:             a.newPassword().Autofocus(hasEmail),
		PasswordConfirmation: a.passwordConfirmation(),
		LoginAction:          a.loginAction(),
		Token: NewHidden("token").Required(true).Default(func(ctx *Context) (any, error) {
			request := ctx.Request()
			if request.Method != http.MethodGet {
				return nil, nil
			}

			return cmp.Or(request.PathValue("token"), request.URL.Query().Get("token")), nil
		}),
	}
	reset.AuthFormPage = a.newAuthFormPage(brand, resetPath, "filament-panels::auth/pages/password-reset/reset-password.title", reset.Email, reset.Password, reset.PasswordConfirmation, reset.Token)
	reset.Form.SubmitActionLabel(translated("filament-panels::auth/pages/password-reset/reset-password.form.actions.reset.label")).SubmitUsing(a.resetPassword)
	reset.Header.Schema(Center(NewSchema(reset.LoginAction)))
	if a.resetPasswordPage != nil {
		a.resetPasswordPage(&reset)
	}

	return authScreen{name: "resetPassword", page: reset.page}
}

func (a *PanelLogin[U]) resetPassword(ctx *Context, values map[string]any) error {
	request := ctx.Request()
	input, err := request.Bind[map[string]any]()
	if err != nil {
		return err
	}
	token, err := submittedString(ctx, values, "token")
	if err != nil {
		return err
	}
	email, err := submittedString(ctx, values, "email")
	if err != nil {
		return err
	}
	password, err := accountNewPassword(ctx, values, input)
	if err != nil {
		return err
	}
	user, err := auth.ValidateResetToken[U](request, email, token)
	if err != nil {
		return err
	}
	if user == nil {
		return accountError("email", localization.Get(ctx, "filament-panels::auth/pages/password-reset/reset-password.messages.invalid"))
	}
	if !a.allows(user) {
		return auth.Allow(false)
	}
	if _, err := auth.ResetPassword[U](request, email, token, password); err != nil {
		return err
	}

	return NewNotification().Title(localization.Get(ctx, "filament-panels::auth/pages/password-reset/reset-password.notifications.reset.title")).Success().Send(request)
}
