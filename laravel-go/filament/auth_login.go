package filament

import (
	"strconv"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/validation"
)

// LoginPage provides the login fields. Each link is nil unless its feature is enabled.
type LoginPage struct {
	AuthFormPage
	Email, Password                            *TextInput
	Remember                                   *Checkbox
	RegisterAction, RequestPasswordResetAction *Action
}

func (a *PanelLogin[U]) buildLoginPage(brand string) authScreen {
	login := LoginPage{
		Email:    authEmail().Autofocus(true),
		Password: a.passwordInput("password").Autocomplete("current-password"),
		Remember: NewCheckbox("remember").Label(translated("filament-panels::auth/pages/login.form.remember.label")),
	}
	login.AuthFormPage = a.newAuthFormPage(brand, "login", "filament-panels::auth/pages/login.title", login.Email, login.Password, login.Remember)
	login.page.isLogin = true
	login.Form.SubmitUsing(a.authenticate)
	login.Form.throttlesSubmission = true

	if a.registration {
		login.RegisterAction = NewAction("register").Link().Label(translated("filament-panels::auth/pages/login.actions.register.label")).URL(a.authURL("register"))
		login.Header.Schema(Center(NewSchema(NewText(translated("filament-panels::auth/pages/login.actions.register.before")), login.RegisterAction)))
	}
	if a.passwordReset {
		login.RequestPasswordResetAction = NewAction("requestPasswordReset").Link().Label(translated("filament-panels::auth/pages/login.actions.request_password_reset.label")).URL(a.authURL(requestPath))
		login.Password.HintAction(login.RequestPasswordResetAction)
	}
	if a.loginPage != nil {
		a.loginPage(&login)
	}

	return authScreen{name: "login", page: login.page}
}

func (a *PanelLogin[U]) authenticate(ctx *Context, values map[string]any) error {
	email, err := submittedString(ctx, values, "email")
	if err != nil {
		return err
	}
	password, err := submittedString(ctx, values, "password")
	if err != nil {
		return err
	}
	user, err := auth.Validate[U](ctx.Request(), email, password)
	if err != nil {
		return err
	}
	if user == nil || !a.allows(user) {
		return accountError("email", localization.Get(ctx, "filament-panels::auth/pages/login.messages.failed"))
	}
	remember, _ := strconv.ParseBool((validation.Field{Value: values["remember"]}).String())
	state, err := a.multiFactorState(ctx.Request(), user)
	if err != nil {
		return err
	}
	target, err := state.requiredScreen()
	if err != nil {
		return err
	}
	if target == "challenge" {
		return state.startChallenge(remember)
	}

	return auth.LoginWithTwoFactor(ctx.Request(), user, remember)
}
