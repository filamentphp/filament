package filament

import (
	"cmp"
	"net/http"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/hash"
	"go.laravel.com/routing"
	"go.laravel.com/validation/rule"
)

// AuthPage holds the layout and status message shared by account pages.
type AuthPage struct {
	Header  *SimpleHeader
	Section *Section
	Status  *Text
	page    *Page
}

// Title sets the default heading and, for login and registration, submit label.
func (a *AuthPage) Title(title string) *AuthPage {
	a.page.Title(title)

	return a
}

// Content replaces the default centered section.
func (a *AuthPage) Content[V fixedSchemaContent](components V) *AuthPage {
	a.page.Content(components)

	return a
}

func (a *AuthPage) defaultTitle(*Context) (string, error) {
	return a.page.displayTitle(), nil
}

// AuthFormPage provides the account form. Use Form.Schema to change the fields
// while keeping the form's SubmitUsing handler.
type AuthFormPage struct {
	AuthPage
	Form *Form
}

// LoginPage provides the login fields. Each link is nil unless its feature is enabled.
type LoginPage struct {
	AuthFormPage
	Email, Password                            *TextInput
	Remember                                   *Checkbox
	RegisterAction, RequestPasswordResetAction *Action
}

// RegistrationPage provides the sign-up fields and link back to login.
type RegistrationPage struct {
	AuthFormPage
	Name, Email, Password, PasswordConfirmation *TextInput
	LoginAction                                 *Action
}

// RequestPasswordResetPage provides the email field and link back to login.
type RequestPasswordResetPage struct {
	AuthFormPage
	Email       *TextInput
	LoginAction *Action
}

// ResetPasswordPage provides the reset fields and link back to login.
type ResetPasswordPage struct {
	AuthFormPage
	Email, Password, PasswordConfirmation *TextInput
	Token                                 *Hidden
	LoginAction                           *Action
}

// EmailVerificationPage provides the action to resend the verification link.
type EmailVerificationPage struct {
	AuthPage
	ResendAction *Action
}

type authScreen struct {
	name string
	page *Page
}

// Build the schemas once at registration. Keep this application's mail routes
// with the callbacks, even if another application registers the same panel.
func (a *PanelLogin[U]) authScreens(brand string) ([]authScreen, func(*routing.Router, map[*Page]int64)) {
	pages := *a
	var screens []authScreen
	status := func(ctx *Context) (string, error) {
		message, _ := ctx.Request().Session().Value[string](pages.sessionKey("status"))

		return message, nil
	}
	add := func(name, path, title string, body Component) AuthPage {
		account := AuthPage{page: NewSimplePage(path).Title(title)}
		account.Header = NewSimpleHeader(account.defaultTitle).Logo(brand)
		account.Status = NewText(status).Visible(func(ctx *Context) (bool, error) {
			message, err := status(ctx)

			return strings.TrimSpace(message) != "", err
		}).ExtraAttributes(map[string]string{"role": "status"})
		account.Section = NewSection("").ExtraAttributes(map[string]string{"class": "fi-simple-page-card"}).
			Schema(NewSchema(account.Header, body, account.Status))
		account.page.Content(NewSchema(NewCenter().MaxWidth(WidthMedium).Schema(NewSchema(account.Section))))
		screens = append(screens, authScreen{name: name, page: account.page})

		return account
	}
	addForm := func(name, path, title string, fields ...Component) AuthFormPage {
		form := NewForm("form").SubmitDirectly(true).Schema(fields)
		account := add(name, path, title, form)
		form.SubmitActionLabel(account.defaultTitle)

		return AuthFormPage{AuthPage: account, Form: form}
	}
	loginAction := func() *Action {
		return NewAction("login").Link().Label("Back to login").URL(pages.authURL("login"))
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
	login.AuthFormPage = addForm("login", "login", "Sign in", login.Email, login.Password, login.Remember)
	login.Form.SubmitUsing(pages.authenticate)
	if pages.registration {
		login.RegisterAction = NewAction("register").Link().Label("sign up for an account").URL(pages.authURL("register"))
		login.Header.Schema(Center(NewSchema(NewText("Or"), login.RegisterAction)))
	}
	if pages.passwordReset {
		login.RequestPasswordResetAction = NewAction("requestPasswordReset").Link().Label("Forgot password?").URL(pages.authURL(requestPath))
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
		register.AuthFormPage = addForm("register", "register", "Sign up", register.Name, register.Email, register.Password, register.PasswordConfirmation)
		register.Form.SubmitUsing(pages.register)
		register.Header.Schema(Center(NewSchema(register.LoginAction)))
		if pages.registrationPage != nil {
			pages.registrationPage(&register)
		}
	}

	if pages.passwordReset {
		request := RequestPasswordResetPage{Email: email().Autofocus(true), LoginAction: loginAction()}
		request.AuthFormPage = addForm("forgotPassword", requestPath, "Forgot password?", request.Email)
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
			Token: NewHidden("token").Required(true).Default(func(ctx *Context) (any, error) {
				request := ctx.Request()
				if request.Method != http.MethodGet {
					return nil, nil
				}

				return cmp.Or(request.PathValue("token"), request.URL.Query().Get("token")), nil
			}),
		}
		reset.AuthFormPage = addForm("resetPassword", resetPath, "Reset your password", reset.Email, reset.Password, reset.PasswordConfirmation, reset.Token)
		reset.Form.SubmitActionLabel("Reset password").SubmitUsing(pages.resetPassword)
		reset.Header.Schema(Center(NewSchema(reset.LoginAction)))
		if pages.resetPasswordPage != nil {
			pages.resetPasswordPage(&reset)
		}
	}

	if pages.verification {
		resend := NewAction("resend").Label("Resend verification email").
			ExtraAttributes(map[string]string{"class": "fi-simple-page-action"}).
			Action(NewWriteMethod(func(ctx *Context, _ struct{}) (any, error) {
				return nil, pages.sendVerification(ctx.Request(), auth.User[U](ctx))
			})).SuccessNotificationTitle("A new verification link has been sent.")
		prompt := EmailVerificationPage{
			AuthPage:     add("verifyEmail", promptPath, "Verify your email address", resend),
			ResendAction: resend,
		}
		prompt.Header.Schema(Center("Follow the link we sent to your email address to verify your account."))
		if pages.emailVerificationPage != nil {
			pages.emailVerificationPage(&prompt)
		}
	}

	return screens, func(route *routing.Router, uploadLimits map[*Page]int64) {
		pages.registerRoutes(route, screens, uploadLimits)
	}
}
