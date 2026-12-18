package filament

import (
	"reflect"
	"strings"

	"go.laravel.com/hash"
	"go.laravel.com/routing"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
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
// while keeping the built-in operation.
type AuthFormPage struct {
	AuthPage
	Form *Form
}

type authScreen struct {
	name        string
	page        *Page
	redirectURL Prop[string]
}

// Build the schemas once at registration. Keep this application's mail routes
// with the callbacks, even if another application registers the same panel.
func (a *PanelLogin[U]) authScreens(brand string) ([]authScreen, func(*routing.Router, map[*Page]int64)) {
	pages := *a
	var screens []authScreen
	if pages.profile {
		screens = append(screens, pages.buildProfilePage(brand))
	}
	if !pages.login {
		return screens, nil
	}
	screens = append(screens, pages.buildLoginPage(brand))
	if pages.registration {
		screens = append(screens, pages.buildRegistrationPage(brand))
	}
	if pages.passwordReset {
		screens = append(screens, pages.buildRequestPasswordResetPage(brand), pages.buildResetPasswordPage(brand))
	}
	if pages.verification {
		screens = append(screens, pages.buildEmailVerificationPage(brand))
	}

	return screens, func(route *routing.Router, uploadLimits map[*Page]int64) {
		pages.registerRoutes(route, screens, uploadLimits)
	}
}

func (a *PanelLogin[U]) newAuthPage(brand, path, title string, body Component) AuthPage {
	status := func(ctx *Context) (string, error) {
		message, _ := ctx.Request().Session().Value[string](a.sessionKey("status"))

		return message, nil
	}
	account := AuthPage{page: NewSimplePage(path).Title(title)}
	account.Header = NewSimpleHeader(account.defaultTitle).Logo(brand)
	account.Status = NewText(status).Visible(func(ctx *Context) (bool, error) {
		message, err := status(ctx)

		return strings.TrimSpace(message) != "", err
	}).ExtraAttributes(map[string]string{"role": "status"})
	account.Section = NewSection("").ExtraAttributes(map[string]string{"class": "fi-simple-page-card"}).
		Schema(NewSchema(account.Header, body, account.Status))
	account.page.Content(NewSchema(NewCenter().MaxWidth(WidthMedium).Schema(NewSchema(account.Section))))

	return account
}

func (a *PanelLogin[U]) newAuthFormPage(brand, path, title string, fields ...Component) AuthFormPage {
	form := NewForm("form").SubmitDirectly(true).Schema(fields)
	account := a.newAuthPage(brand, path, title, form)
	form.SubmitActionLabel(account.defaultTitle)

	return AuthFormPage{AuthPage: account, Form: form}
}

func (a *PanelLogin[U]) loginAction() *Action {
	return NewAction("login").Link().Label("Back to login").URL(a.authURL("login"))
}

func authEmail() *TextInput {
	return NewTextInput("email").Label("Email address").Email().Autocomplete("email").Required(true)
}

func (a *PanelLogin[U]) passwordInput(name string) *TextInput {
	input := NewTextInput(name).Password().Autocomplete("new-password").Required(true)
	if revealable, fixed := a.revealablePasswords.Value(); fixed {
		return input.Revealable(revealable)
	}

	return input.Revealable(a.revealablePasswords.Resolve)
}

func (a *PanelLogin[U]) newPassword() *TextInput {
	return a.passwordInput("password").Rule(rule.Password).Rule(hash.Password).Confirmed()
}

func (a *PanelLogin[U]) passwordConfirmation() *TextInput {
	return a.passwordInput("password_confirmation").Label("Confirm password").Submitted(false)
}

// Persistence maps form strings to the model's string or *string fields.
func submittedString(values map[string]any, field string) (string, error) {
	value := reflect.Indirect(reflect.ValueOf(values[field]))
	if value.Kind() != reflect.String || strings.TrimSpace(value.String()) == "" {
		return "", accountError(field, "The "+field+" field is required.")
	}

	return value.String(), nil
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
