package filament

import (
	"context"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/hash"
	"go.laravel.com/routing"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

// AuthPage holds the layout shared by account pages.
type AuthPage struct {
	Header     *SimpleHeader
	Section    *Section
	page       *Page
	headingKey string
}

// AuthorizeAccess adds a [Page.AuthorizeAccess] check to this account page.
func (a *AuthPage) AuthorizeAccess(authorization any) *AuthPage {
	a.page.AuthorizeAccess(authorization)

	return a
}

// WithoutAuthorizeAccess removes only this page's own restriction.
func (a *AuthPage) WithoutAuthorizeAccess() *AuthPage {
	a.page.WithoutAuthorizeAccess()

	return a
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

func (a *AuthPage) defaultHeading(ctx *Context) (string, error) {
	if a.page.title != "" || a.headingKey == "" {
		return a.page.localizedTitle(ctx), nil
	}

	return localization.Get(ctx, a.headingKey), nil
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
	if pages.HasMultiFactorAuthentication() {
		screens = append(screens, pages.multiFactorScreens(brand)...)
	}
	if pages.login {
		screens = append(screens, pages.buildLoginPage(brand))
	} else if !pages.HasMultiFactorAuthentication() {
		return screens, nil
	}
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

func (p *Panel) newAuthPage(brand, path, title string, body Component) AuthPage {
	page := NewSimplePage(path)
	page.titleKey = title
	account := AuthPage{page: page}
	if prefix, found := strings.CutSuffix(title, ".title"); found {
		account.headingKey = prefix + ".heading"
	}
	account.Header = NewSimpleHeader(account.defaultHeading).Logo(brand)
	account.Section = NewSection("").ExtraAttributes(map[string]string{"class": "fi-simple-page-card"}).
		Schema(NewSchema(account.Header, body))
	account.page.Content(NewSchema(NewCenter().MaxWidth(WidthMedium).Schema(NewSchema(account.Section))))

	return account
}

func (p *Panel) newAuthFormPage(brand, path, title string, fields ...Component) AuthFormPage {
	prefix := "filament-panels::auth/pages/" + map[string]string{
		"login": "login", "register": "register", "profile": "edit-profile",
		requestPath: "password-reset/request-password-reset", resetPath: "password-reset/reset-password",
	}[path]
	for _, component := range fields {
		if field, ok := component.(Field); ok {
			field.base().label = NewProp[string](translated(prefix + ".form." + field.base().name + ".label"))
		}
	}
	form := NewForm("form").SubmitDirectly(true).Schema(fields)
	account := p.newAuthPage(brand, path, title, form)
	action := map[string]string{"login": "authenticate", "register": "register", "profile": "save", requestPath: "request", resetPath: "reset"}[path]
	form.SubmitActionLabel(func(ctx *Context) (string, error) {
		if (path == "login" || path == "register") && account.page.title != "" {
			return account.page.title, nil
		}

		return localization.Get(ctx, prefix+".form.actions."+action+".label"), nil
	})

	return AuthFormPage{AuthPage: account, Form: form}
}

func (a *PanelLogin[U]) loginAction() *Action {
	return NewAction("login").Link().Label(translated("filament-panels::auth/pages/password-reset/request-password-reset.actions.login.label")).URL(a.authURL("login"))
}

func authEmail() *TextInput {
	return NewTextInput("email").Label(translated("filament-panels::auth/pages/login.form.email.label")).Email().Autocomplete("email").Required(true)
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
	return a.passwordInput("password_confirmation").Label(translated("filament-panels::auth/pages/register.form.password_confirmation.label")).Submitted(false)
}

// Persistence maps form strings to the model's string or *string fields.
func submittedString(ctx context.Context, values map[string]any, field string) (string, error) {
	value := reflect.Indirect(reflect.ValueOf(values[field]))
	if value.Kind() != reflect.String || strings.TrimSpace(value.String()) == "" {
		return "", accountValidationError(ctx, field, "The :attribute field is required.")
	}

	return value.String(), nil
}

func accountNewPassword(ctx context.Context, values, input map[string]any) (string, error) {
	password, err := submittedString(ctx, values, "password")
	if err != nil {
		return "", err
	}
	// The broker and hasher need the same plain text the user confirmed.
	if password != input["password"] {
		return "", accountError("password", localization.Get(ctx, "filament-panels::auth/validation.password_unchanged"))
	}

	return password, nil
}

func accountValidationError(ctx context.Context, field, template string) error {
	attribute := localization.Get(ctx, "filament-panels::auth/validation.attributes."+field)

	return accountError(field, localization.Get(ctx, template, "attribute", attribute))
}

func accountError(field, message string) error {
	return &web.InputError{Fields: validation.Errors{{Field: field, Messages: []string{message}}}}
}
