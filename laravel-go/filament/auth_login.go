package filament

import (
	"strconv"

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
		Remember: NewCheckbox("remember").Label("Remember me"),
	}
	login.AuthFormPage = a.newAuthFormPage(brand, "login", "Sign in", login.Email, login.Password, login.Remember)
	login.page.isLogin = true
	login.Form.SubmitUsing(a.authenticate)
	login.Form.throttlesSubmission = true

	if a.registration {
		login.RegisterAction = NewAction("register").Link().Label("sign up for an account").URL(a.authURL("register"))
		login.Header.Schema(Center(NewSchema(NewText("Or"), login.RegisterAction)))
	}
	if a.passwordReset {
		login.RequestPasswordResetAction = NewAction("requestPasswordReset").Link().Label("Forgot password?").URL(a.authURL(requestPath))
		login.Password.HintAction(login.RequestPasswordResetAction)
	}
	if a.loginPage != nil {
		a.loginPage(&login)
	}

	return authScreen{name: "login", page: login.page}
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

	return auth.LoginWithTwoFactor(ctx.Request(), user, remember)
}
