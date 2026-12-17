package filament

import (
	"context"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/hash"
	"go.laravel.com/model"
)

// RegistrationPage provides the sign-up fields and link back to login.
type RegistrationPage struct {
	AuthFormPage
	Name, Email, Password, PasswordConfirmation *TextInput
	LoginAction                                 *Action
}

func (a *PanelLogin[U]) buildRegistrationPage(brand string) authScreen {
	register := RegistrationPage{
		Name:                 NewTextInput("name").Autocomplete("name").Required(true).MaxLength(255).Autofocus(true),
		Email:                authEmail().MaxLength(255).Unique[U](),
		Password:             a.newPassword(),
		PasswordConfirmation: a.passwordConfirmation(),
		LoginAction:          a.loginAction(),
	}
	register.AuthFormPage = a.newAuthFormPage(brand, "register", "Sign up", register.Name, register.Email, register.Password, register.PasswordConfirmation)
	register.Form.SubmitUsing(a.register)
	register.Header.Schema(Center(NewSchema(register.LoginAction)))
	if a.registrationPage != nil {
		a.registrationPage(&register)
	}

	return authScreen{name: "register", page: register.page}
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
