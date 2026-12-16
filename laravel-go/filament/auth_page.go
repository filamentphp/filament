package filament

import "strings"

func newAuthLink(key string) *Action {
	link := &Action{}
	link.ActionBase = NewActionBase(link, key, newAuthLink)

	return link.Link()
}

// AuthPage holds the components of an account page. Configure them in place,
// or use Form.Schema and Content to arrange them in another schema. The form
// posts to the panel's authentication handler, not a component method.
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

// Build the schemas once at registration, when all opt-ins, paths and the
// application name are known. Only component settings vary with the request.
func (p *Panel) authScreens(brand string) []authScreen {
	if p.auth == nil {
		return nil
	}

	var screens []authScreen
	add := func(name, path, title string, fields ...Component) AuthPage {
		page := NewSimplePage(path).Title(title)
		page.account = true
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
		return newAuthLink("login").Label("Back to login").URL(p.authURL("login"))
	}
	email := func() *TextInput {
		return NewTextInput("email").Label("Email address").Email().Autocomplete("email").Required(true)
	}
	password := func(name string) *TextInput {
		input := NewTextInput(name).Password().Autocomplete("new-password").Required(true)
		input.revealable = p.revealablePasswords

		return input
	}
	confirmation := func() *TextInput { return password("password_confirmation").Label("Confirm password") }

	login := LoginPage{
		Email: email().Autofocus(true), Password: password("password").Autocomplete("current-password"),
		Remember: NewCheckbox("remember").Label("Remember me"),
	}
	login.AuthPage = add("login", "login", "Sign in", login.Email, login.Password, login.Remember)
	if p.registration {
		login.RegisterAction = newAuthLink("register").Label("sign up for an account").URL(p.authURL("register"))
		login.Header.Schema(Center(NewSchema(contentText[string]{"Or"}, login.RegisterAction)))
	}
	if p.passwordReset {
		login.RequestPasswordResetAction = newAuthLink("requestPasswordReset").Label("Forgot password?").URL(p.authURL(requestPath))
		login.Password.HintAction(login.RequestPasswordResetAction)
	}
	if p.loginPage != nil {
		p.loginPage(&login)
	}

	if p.registration {
		register := RegistrationPage{
			Name:  NewTextInput("name").Autocomplete("name").Required(true).Autofocus(true),
			Email: email(), Password: password("password"), PasswordConfirmation: confirmation(), LoginAction: loginAction(),
		}
		register.AuthPage = add("register", "register", "Sign up", register.Name, register.Email, register.Password, register.PasswordConfirmation)
		register.Header.Schema(Center(NewSchema(register.LoginAction)))
		if p.registrationPage != nil {
			p.registrationPage(&register)
		}
	}

	if p.passwordReset {
		request := RequestPasswordResetPage{Email: email().Autofocus(true), LoginAction: loginAction()}
		request.AuthPage = add("forgotPassword", requestPath, "Forgot password?", request.Email)
		request.Form.SubmitActionLabel("Send email")
		request.Header.Schema(Center(NewSchema(request.LoginAction)))
		if p.requestPasswordResetPage != nil {
			p.requestPasswordResetPage(&request)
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
			Password: password("password").Autofocus(hasEmail), PasswordConfirmation: confirmation(), LoginAction: loginAction(),
		}
		reset.AuthPage = add("resetPassword", resetPath, "Reset your password", reset.Email, reset.Password, reset.PasswordConfirmation)
		reset.Form.SubmitActionLabel("Reset password")
		reset.Header.Schema(Center(NewSchema(reset.LoginAction)))
		if p.resetPasswordPage != nil {
			p.resetPasswordPage(&reset)
		}
	}

	if p.verification {
		prompt := add("verifyEmail", promptPath, "Verify your email address")
		prompt.Form.SubmitActionLabel("Resend verification email")
		prompt.Header.Schema(Center("Follow the link we sent to your email address to verify your account."))
		if p.emailVerificationPage != nil {
			p.emailVerificationPage(&prompt)
		}
	}

	return screens
}
