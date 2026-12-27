package filament

import (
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
		LoginAction:          a.loginAction().Label(translated("filament-panels::auth/pages/register.actions.login.label")),
	}
	register.AuthFormPage = a.newAuthFormPage(brand, "register", "filament-panels::auth/pages/register.title", register.Name, register.Email, register.Password, register.PasswordConfirmation)
	register.Form.Persistence(NewModelPersistence[U]().
		AuthorizeUsing(func(ctx *Context, operation PersistenceOperation) error {
			return auth.Allow(operation == PersistenceOperationCreate && !auth.Check(ctx))
		}).
		MutateDataBeforeCreateUsing(mutateFormDataBeforeRegister).
		// FirstOrCreate handles concurrent registrations and preserves database
		// defaults for omitted columns without dropping explicit zero values.
		CreateUsing(func(ctx *Context, user *U, attributes db.Values) error {
			// tenantquery:allow model.FirstOrCreate: Registration must reject an existing login address in any tenant.
			created, inserted, err := model.FirstOrCreate[U](ctx, db.Values{"email": attributes["email"]}, attributes)
			if err != nil {
				return err
			}
			if !inserted {
				return accountValidationError(ctx, "email", "The :attribute has already been taken.")
			}
			*user = created

			return nil
		}).
		AfterCreate(func(_ *Context, _ map[string]any, user *U) error {
			return auth.Allow(a.allows(user))
		}).
		AfterSave(a.afterRegister))
	register.Header.Schema(Center(NewSchema(register.LoginAction)))
	if a.registrationPage != nil {
		a.registrationPage(&register)
	}

	return authScreen{name: "register", page: register.page}
}

func mutateFormDataBeforeRegister(ctx *Context, values map[string]any) (map[string]any, error) {
	if _, err := submittedString(ctx, values, "name"); err != nil {
		return nil, err
	}
	if _, err := submittedString(ctx, values, "email"); err != nil {
		return nil, err
	}
	input, err := ctx.Request().Bind[map[string]any]()
	if err != nil {
		return nil, err
	}
	password, err := accountNewPassword(ctx, values, input)
	if err != nil {
		return nil, err
	}
	values["password"], err = hash.Make(ctx, password)

	return values, err
}

func (a *PanelLogin[U]) afterRegister(ctx *Context) error {
	user, err := ctx.Subject[U]()
	if err != nil {
		return err
	}

	if a.verification {
		if err := a.sendVerification(ctx.Request(), user); err != nil {
			return err
		}
	}

	return auth.Login(ctx.Request(), user, false)
}
