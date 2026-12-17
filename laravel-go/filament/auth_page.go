package filament

import (
	"strings"

	"go.laravel.com/hash"
	"go.laravel.com/routing"
	"go.laravel.com/validation/rule"
)

// AuthPage holds the components of an account page. Use Form.Schema and Content
// to change the fields and layout while keeping the form's SubmitUsing handler.
type AuthPage struct {
	Header  *SimpleHeader
	Form    *Form
	Section *Section
	page    *Page
}

// Title sets the default heading and, for login and registration, submit label.
func (a *AuthPage) Title(title string) *AuthPage {
	a.page.Title(title)

	return a
}

// Content replaces the default centered section around the header and form.
func (a *AuthPage) Content[V fixedSchemaContent](components V) *AuthPage {
	a.page.Content(components)

	return a
}

// LoginPage provides the login fields. Each link is nil unless its feature is enabled.
type LoginPage struct {
	AuthPage
	Email, Password                            *TextInput
	Remember                                   *Checkbox
	RegisterAction, RequestPasswordResetAction *Action
}

// RegistrationPage provides the sign-up fields and link back to login.
type RegistrationPage struct {
	AuthPage
	Name, Email, Password, PasswordConfirmation *TextInput
	LoginAction                                 *Action
}

// RequestPasswordResetPage provides the email field and link back to login.
type RequestPasswordResetPage struct {
	AuthPage
	Email       *TextInput
	LoginAction *Action
}

// ResetPasswordPage provides the reset fields and link back to login.
type ResetPasswordPage struct {
	AuthPage
	Email, Password, PasswordConfirmation *TextInput
	LoginAction                           *Action
}

type authScreen struct {
	name string
	page *Page
}

// Build the schemas once at registration. Keep this application's mail routes
// with the callbacks, even if another application registers the same panel.
func (a *PanelLogin[U]) authScreens(brand string) ([]authScreen, func(*routing.Router)) {
	pages := *a
	var screens []authScreen
	add := func(name, path, title string, fields ...Component) AuthPage {
		page := NewSimplePage(path).Title(title).SubmitFormDirectly(true)
		defaultTitle := func(*Context) (string, error) { return page.displayTitle(), nil }
		header := NewSimpleHeader(defaultTitle).Logo(brand)
		form := &Form{}
		form.FormBase = NewFormBase(form, "form")
		form.Schema(fields).SubmitActionLabel(defaultTitle)
		section := NewSection("").Schema(NewSchema(header, form))
		page.Content(NewSchema(NewCenter().MaxWidth(WidthMedium).Schema(NewSchema(section))))
		screens = append(screens, authScreen{name, page})

		return AuthPage{Header: header, Form: form, Section: section, page: page}
	}
	loginAction := func() *Action {
		return newAction("login").Link().Label("Back to login").URL(pages.authURL("login"))
	}
	email := func() *TextInput {
		return NewTextInput("email").Label("Email address").Email().Autocomplete("email").Required(true)
	}
	password := func(name string) *TextInput {
		input := NewTextInput(name).Password().Autocomplete("new-password").Required(true)
		input.revealable = pages.revealablePasswords

		return input
	}
	newPassword := func() *TextInput {
		return password("password").Rule(rule.Password).Rule(hash.Password).Confirmed()
	}
	confirmation := func() *TextInput {
		return password("password_confirmation").Label("Confirm password").Submitted(false)
	}

	login := LoginPage{
		Email: email().Autofocus(true), Password: password("password").Autocomplete("current-password"),
		Remember: NewCheckbox("remember").Label("Remember me"),
	}
	login.AuthPage = add("login", "login", "Sign in", login.Email, login.Password, login.Remember)
	login.Form.SubmitUsing(pages.authenticate)
	if pages.registration {
		login.RegisterAction = newAction("register").Link().Label("sign up for an account").URL(pages.authURL("register"))
		login.Header.Schema(Center(NewSchema(contentText[string]{"Or"}, login.RegisterAction)))
	}
	if pages.passwordReset {
		login.RequestPasswordResetAction = newAction("requestPasswordReset").Link().Label("Forgot password?").URL(pages.authURL(requestPath))
		login.Password.HintAction(login.RequestPasswordResetAction)
	}
	if pages.loginPage != nil {
		pages.loginPage(&login)
	}

	if pages.registration {
		register := RegistrationPage{
			Name:     NewTextInput("name").Autocomplete("name").Required(true).MaxLength(255).Autofocus(true),
			Email:    email().MaxLength(255).Unique[U](),
			Password: newPassword(), PasswordConfirmation: confirmation(), LoginAction: loginAction(),
		}
		register.AuthPage = add("register", "register", "Sign up", register.Name, register.Email, register.Password, register.PasswordConfirmation)
		register.Form.SubmitUsing(pages.register)
		register.Header.Schema(Center(NewSchema(register.LoginAction)))
		if pages.registrationPage != nil {
			pages.registrationPage(&register)
		}
	}

	if pages.passwordReset {
		request := RequestPasswordResetPage{Email: email().Autofocus(true), LoginAction: loginAction()}
		request.AuthPage = add("forgotPassword", requestPath, "Forgot password?", request.Email)
		request.Form.SubmitActionLabel("Send email").SubmitUsing(pages.requestPasswordReset)
		request.Header.Schema(Center(NewSchema(request.LoginAction)))
		if pages.requestPasswordResetPage != nil {
			pages.requestPasswordResetPage(&request)
		}

		hasEmail := func(ctx *Context) (bool, error) {
			return strings.TrimSpace(ctx.Request().URL.Query().Get("email")) != "", nil
		}
		reset := ResetPasswordPage{
			Email: email().Default(func(ctx *Context) (string, error) {
				return ctx.Request().URL.Query().Get("email"), nil
			}).ReadOnly(hasEmail).Autofocus(func(ctx *Context) (bool, error) {
				filled, err := hasEmail(ctx)

				return !filled, err
			}),
			Password: newPassword().Autofocus(hasEmail), PasswordConfirmation: confirmation(), LoginAction: loginAction(),
		}
		reset.AuthPage = add("resetPassword", resetPath, "Reset your password", reset.Email, reset.Password, reset.PasswordConfirmation)
		reset.Form.SubmitActionLabel("Reset password").SubmitUsing(pages.resetPassword)
		reset.Header.Schema(Center(NewSchema(reset.LoginAction)))
		if pages.resetPasswordPage != nil {
			pages.resetPasswordPage(&reset)
		}
	}

	if pages.verification {
		prompt := add("verifyEmail", promptPath, "Verify your email address")
		prompt.Form.SubmitActionLabel("Resend verification email").SubmitUsing(pages.resendVerification)
		prompt.Header.Schema(Center("Follow the link we sent to your email address to verify your account."))
		if pages.emailVerificationPage != nil {
			pages.emailVerificationPage(&prompt)
		}
	}

	return screens, func(route *routing.Router) { pages.registerRoutes(route, screens) }
}
