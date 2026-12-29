package filament

import (
	"cmp"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/http"
	"reflect"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/hash"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

// ProfilePage provides the signed-in user's fields and the link back to the panel.
type ProfilePage struct {
	AuthFormPage
	Name, Email, Password, PasswordConfirmation, CurrentPassword *TextInput
	BackAction                                                   *Action
	MultiFactorAuthentication                                    *Section
	redirectURL                                                  Prop[string]
}

// RedirectURL sets the destination after a successful submission unless
// the user still needs to verify their email address.
func (p *ProfilePage) RedirectURL[V string | func(*Context) (string, error)](url V) *ProfilePage {
	p.redirectURL = NewProp[string](url)

	return p
}

// WithoutRedirectURL restores the default redirect back to the profile.
func (p *ProfilePage) WithoutRedirectURL() *ProfilePage { return p.RedirectURL("") }

// Profile adds a personal profile page for users admitted by CanAccessPanel.
func (p *Panel) Profile() *Panel {
	p.profile = true

	return p.SimpleProfilePage(true)
}

// WithoutProfile removes the profile page, its action and email change routes.
func (p *Panel) WithoutProfile() *Panel {
	p.profile = false
	p.profilePage = nil
	p.profileAction = nil

	return p.EmailChangeVerification(false)
}

// ProfileURL returns the profile page's URL or an empty string if disabled.
func (p *Panel) ProfileURL() string {
	if !p.profile {
		return ""
	}

	return p.authURL("profile")
}

// ProfilePage customizes the page enabled by [Panel.Profile].
func (p *Panel) ProfilePage(configure func(*ProfilePage)) *Panel {
	p.profilePage = configure

	return p
}

// SimpleProfilePage switches between the centered page and the panel layout.
func (p *Panel) SimpleProfilePage(condition bool) *Panel {
	p.simpleProfilePage = condition

	return p
}

// ProfileAction customizes the link on protected panel pages.
func (p *Panel) ProfileAction(configure func(*Action)) *Panel {
	p.profileAction = configure

	return p
}

// WithoutProfileAction restores the default profile link.
func (p *Panel) WithoutProfileAction() *Panel {
	p.profileAction = nil

	return p
}

func (a *PanelLogin[U]) buildProfilePage(brand string) authScreen {
	changingPassword := State("password").IsFilled()
	profile := ProfilePage{
		Name:  NewTextInput("name").Autocomplete("name").Required(true).MaxLength(255).Autofocus(true),
		Email: authEmail().MaxLength(255).NotRegex("[<>]").Unique[U](),
		Password: a.newPassword().Required(false).ShowAllValidationMessages(true).
			FillUsing(func(*Context, any) (any, error) { return nil, nil }).Submitted(changingPassword),
		PasswordConfirmation: a.passwordConfirmation().Visible(changingPassword),
		CurrentPassword: a.passwordInput("current_password").Autocomplete("current-password").CurrentPassword().
			ValidationMessages(func(ctx *Context) (map[string]string, error) {
				return map[string]string{"current_password": localization.Get(ctx, "filament-panels::auth/validation.current_password")}, nil
			}).
			Visible(changingPassword.Or(State("email").IsNot(State("original_email")))).Submitted(false),
		BackAction: NewAction("back").Link().Label(translated("filament-panels::auth/pages/edit-profile.actions.back.label")).URL(a.path),
	}
	profile.AuthFormPage = a.newAuthFormPage(brand, "profile", "filament-panels::auth/pages/edit-profile.label", profile.Name, profile.Email, profile.Password, profile.PasswordConfirmation, profile.CurrentPassword)
	if len(a.pages) > 0 {
		profile.Header.Schema(Center(NewSchema(profile.BackAction)))
	}
	if !a.simpleProfilePage {
		profile.page.simple = false
		profile.Section = NewSection("").Schema(NewSchema(profile.Form))
		profile.Content(NewSchema(profile.Section))
	}
	if a.HasMultiFactorAuthentication() {
		profile.MultiFactorAuthentication = NewSection(translated("filament-panels::auth/pages/edit-profile.multi_factor_authentication.label")).
			Compact(true).
			Secondary(true).
			Schema(NewSchema(a.multiFactorComponent("profile"))).
			Visible(func(ctx *Context) (bool, error) {
				methods, err := a.multiFactorMethodsFor(auth.User[U](ctx))

				return len(methods.order) > 0, err
			})
		sections := NewSchema(profile.Section, profile.MultiFactorAuthentication)
		if a.simpleProfilePage {
			sections = NewSchema(NewCenter().MaxWidth(WidthMedium).Schema(sections))
		}
		profile.Content(sections)
	}
	mapping := NewModelPersistence[U]().AuthorizeUsing(func(ctx *Context, operation PersistenceOperation) error {
		user, err := ctx.Subject[U]()
		if err != nil {
			return err
		}

		return auth.Allow((operation == PersistenceOperationRead || operation == PersistenceOperationUpdate) && user != nil && persistenceKey(user) == auth.ID(ctx))
	}).MutateDataBeforeSaveUsing(a.mutateProfileData).AfterUpdate(a.afterProfileUpdate).AfterSave(a.afterProfileSave)
	profile.Form.Subject(NewSubject[U]().ResolveUsing(func(ctx *Context) (*U, error) {
		user := auth.User[U](ctx)
		// Do not fill credentials, even when another field maps to the password column.
		for _, name := range []string{"Password", "RememberToken", "TwoFactor"} {
			if field := reflect.ValueOf(user).Elem().FieldByName(name); field.CanSet() {
				field.SetZero()
			}
		}

		return user, nil
	})).Persistence(mapping).SubmitActionLabel(translated("filament-panels::auth/pages/edit-profile.form.actions.save.label")).SubmitAction(func(action *Action) *Action {
		return action.KeyBindings("mod+s").ResetFormAfterSubmit()
	})
	if a.profilePage != nil {
		a.profilePage(&profile)
	}
	// Keep the browser's password visibility check independent of the field layout.
	schema := profile.Form.schema
	schema.components = append(schema.components, NewHidden("original_email").Label(translated("filament-panels::auth/pages/edit-profile.form.original_email.label")).Attribute("email").Disabled(true).Submitted(false))

	return authScreen{name: "profile", page: profile.page, redirectURL: profile.redirectURL}
}

// A form opened in another tab remains bound to its original account, even
// when the browser starts sending another user's session and CSRF token.
func (a *PanelLogin[U]) profileScope(r *web.Request) (string, error) {
	submitted, ok := methodsSignature(r)
	if !ok {
		return "", auth.Deny(localization.Get(r.Context(), "filament::errors.http.403"))
	}
	encrypter, err := crypt.From(r)
	if err != nil {
		return "", err
	}
	mac := hmac.New(sha256.New, encrypter.Keys()[0])
	_, _ = fmt.Fprintf(mac, "filament.profile:%q:%q:%q:%q", a.id, reflect.TypeFor[U](), auth.ID(r), r.URL.RawQuery)
	scope := hex.EncodeToString(mac.Sum(nil))
	if r.Method == http.MethodPost && !hmac.Equal([]byte(submitted), []byte(scope)) {
		return "", auth.Deny(localization.Get(r.Context(), "filament::errors.http.403"))
	}

	return scope, nil
}

type profileSaveKey struct{}

// profileSave holds what one submission's persistence hooks share.
type profileSave[U any] struct {
	user *U
	// previousEmail and previousPassword copy the locked account's fields.
	previousEmail, previousPassword any
	// directEmail is the new address written without confirmation, and
	// password the new hash.
	directEmail, password string
	emailChange           pendingEmailChange
	passwordChanged       bool
}

func (a *PanelLogin[U]) registerProfileRoutes(route *routing.Router, screen authScreen, uploadLimit int64) {
	page := screen.page
	profile := a.pageRoutes(route, page)
	path := a.url(page)
	name := "filament." + a.id + ".auth.profile"
	profile.Get(path, func(r *web.Request) *web.Response {
		scope, err := a.profileScope(r)
		if err != nil {
			return web.Fail(err)
		}
		view := pageView{url: methodsURL(r, scope), actions: a.logoutOnly}
		if !page.simple && !a.HasTenancy() {
			view.current = page
		}

		return a.renderPage(r, page, view)
	}).Name(name).Middleware(a.assets())
	submitProfile := a.callMethod(page, func(r *web.Request) *web.Response {
		user := r.Value(profileSaveKey{}).(*profileSave[U]).user
		if user == nil {
			user = auth.User[U](r)
		}
		if verified, _ := emailVerified(user); a.verification && !verified && a.verificationRequired(user) {
			return web.Redirect(a.authURL(promptPath))
		}
		redirect, err := screen.redirectURL.Resolve(recordContext(newContext(a.withMemo(r, page), nil), user))
		if err != nil {
			return web.Fail(err)
		}

		return web.Redirect(cmp.Or(redirect, withQuery(r, path)))
	})
	profile.Post(path, func(r *web.Request) *web.Response {
		if _, err := a.profileScope(r); err != nil {
			return web.Fail(err)
		}

		return submitProfile(r.WithContext(context.WithValue(r.Context(), profileSaveKey{}, &profileSave[U]{})))
	}).Name(name + ".methods").Middleware(authThrottle("profile")).Limits(web.Limits{Body: maxMethodBody, Uploads: uploadLimit, Files: 1})
	if a.hasEmailChangeRoutes() {
		a.registerEmailChangeRoutes(route)
	}
}

func (a *PanelLogin[U]) lockedAccount(ctx context.Context) (*U, error) {
	// tenantquery:allow model.Query: Profile changes lock the signed-in user's account independently of tenant membership.
	user, err := model.Query[U]().LockForUpdate().Find(ctx, auth.ID(ctx))
	if db.IsNotFound(err) {
		return nil, auth.Deny(localization.Get(ctx, "filament::errors.http.403"))
	}
	if err != nil {
		return nil, err
	}
	verified, _ := emailVerified(&user)
	if !a.allows(&user) || a.verification && !verified && a.verificationRequired(&user) {
		return nil, auth.Deny(localization.Get(ctx, "filament::errors.http.403"))
	}

	return &user, nil
}

// accountField returns a copy of the account's field name, including what a
// pointer or slice holds, or nil without one.
func accountField[U any](user *U, name string) any {
	field := reflect.ValueOf(user).Elem().FieldByName(name)
	switch {
	case !field.IsValid():
		return nil
	case field.Kind() == reflect.Pointer && !field.IsNil():
		copied := reflect.New(field.Type().Elem())
		copied.Elem().Set(field.Elem())

		return copied.Interface()
	case field.Kind() == reflect.Slice && !field.IsNil():
		return reflect.AppendSlice(reflect.MakeSlice(field.Type(), 0, field.Len()), field).Interface()
	}

	return field.Interface()
}

func accountString[U any](user *U, name string) string {
	field := reflect.Indirect(reflect.ValueOf(user).Elem().FieldByName(name))
	if field.Kind() != reflect.String {
		return ""
	}

	return field.String()
}

// mutateProfileData locks the account for the rest of the save and checks
// the credentials it changes before the native write.
func (a *PanelLogin[U]) mutateProfileData(ctx *Context, data map[string]any) (map[string]any, error) {
	user, err := ctx.Subject[U]()
	if err != nil {
		return nil, err
	}
	account, err := a.lockedAccount(ctx)
	if err != nil {
		return nil, err
	}
	previous := accountString(account, "Email")
	if !reflect.DeepEqual(accountField(account, "Email"), accountField(user, "Email")) || !reflect.DeepEqual(accountField(account, "Password"), accountField(auth.User[U](ctx), "Password")) {
		return nil, auth.Deny(localization.Get(ctx, "filament-panels::auth/validation.account_changed"))
	}
	input, err := ctx.Request().Bind[map[string]any]()
	if err != nil {
		return nil, err
	}
	save := ctx.Value(profileSaveKey{}).(*profileSave[U])
	save.previousEmail, save.previousPassword = accountField(account, "Email"), accountField(account, "Password")
	address := previous
	if _, present := data["email"]; present {
		address, err = submittedString(ctx, data, "email")
		if err != nil {
			return nil, err
		}
	}
	// afterProfileUpdate writes a direct change in a savepoint, so a conflict
	// can be reported, and leaves a confirmed change to the confirmation link.
	delete(data, "email")
	changingEmail := address != previous
	_, changingPassword := data["password"]
	if changingEmail || changingPassword {
		current, ok := input["current_password"].(string)
		if !ok || !auth.CheckPassword(ctx.Request(), current) {
			return nil, accountError("current_password", localization.Get(ctx, "filament-panels::auth/validation.current_password"))
		}
	}
	if changingEmail {
		if address != input["email"] {
			return nil, accountError("email", localization.Get(ctx, "filament-panels::auth/validation.email_unchanged"))
		}
		if strings.ContainsAny(address, "<>") || rule.Email.Validate(ctx, validation.Field{Value: address}) != nil {
			return nil, accountError("email", localization.Get(ctx, "filament-panels::auth/validation.email"))
		}
		verify, err := a.emailChangeVerification.Resolve(recordContext(ctx, account))
		if err != nil {
			return nil, err
		}
		if verify {
			save.emailChange = pendingEmailChange{Token: rand.Text(), PreviousEmail: previous, NewEmail: address}
		} else {
			save.directEmail = address
		}
	}
	if changingPassword {
		password, err := accountNewPassword(ctx, data, input)
		if err != nil {
			return nil, err
		}
		if password != input["password_confirmation"] {
			return nil, accountError("password", localization.Get(ctx, "filament-panels::auth/validation.password_confirmation"))
		}
		field := validation.Field{Value: password}
		if rule.Password.Validate(ctx, field) != nil || hash.Password.Validate(ctx, field) != nil {
			return nil, accountError("password", localization.Get(ctx, "filament-panels::auth/validation.password_requirements"))
		}
		// auth.UpdatePassword also refreshes the session before an outer
		// transaction can roll back. Save the hash here and log in after commit.
		if save.password, err = hash.Make(ctx, password); err != nil {
			return nil, err
		}
		data["password"] = save.password
	}
	save.passwordChanged = changingPassword

	return data, nil
}

func (a *PanelLogin[U]) afterProfileUpdate(ctx *Context, _ map[string]any, user *U) error {
	save := ctx.Value(profileSaveKey{}).(*profileSave[U])
	// The subject omits credentials, and the native write refreshes only what it wrote.
	// tenantquery:allow model.Refresh: Reload the signed-in account that the profile locked and updated.
	if err := model.Refresh(ctx, user); err != nil {
		return err
	}
	// Another field mapped to a credential column must not bypass the checks.
	password := save.previousPassword
	if save.passwordChanged {
		password = accountValue[U]("Password", save.password)
	}
	if !reflect.DeepEqual(accountField(user, "Email"), save.previousEmail) || !reflect.DeepEqual(accountField(user, "Password"), password) {
		return auth.Deny(localization.Get(ctx, "filament::errors.http.403"))
	}

	if save.directEmail != "" {
		// A savepoint keeps PostgreSQL usable after a conflict.
		err := db.Transaction(ctx, func(ctx context.Context) error {
			// tenantquery:allow model.Update: A direct email change applies to the locked account across all tenants.
			return model.Update(ctx, user, db.Values{"email": accountValue[U]("Email", save.directEmail)})
		})
		if isEmailConflict[U](ctx, save.directEmail, err) {
			return accountValidationError(ctx, "email", "The :attribute has already been taken.")
		}
		if err != nil {
			return err
		}
		if verified, _ := emailVerified(user); verified {
			// tenantquery:allow model.Update: The old address's verification must be cleared for every panel.
			if err := model.Update(ctx, user, verificationValues(ctx, user, false)); err != nil {
				return err
			}
		}
	}
	if save.directEmail != "" || save.emailChange.NewEmail != "" {
		var err error
		if save.emailChange.Version, err = reserveEmailChangeVersion(ctx, emailChangeKey(user)); err != nil {
			return err
		}
	}
	save.user = user

	return nil
}

// accountValue returns value as the account's field name holds it, decoded
// as persistence decodes a submitted value.
func accountValue[U any](name, value string) any {
	field, ok := reflect.TypeFor[U]().FieldByName(name)
	if !ok {
		return value
	}
	converted := reflect.New(field.Type)
	raw, err := json.Marshal(value)
	if err != nil || json.Unmarshal(raw, converted.Interface()) != nil {
		return value
	}

	return converted.Elem().Interface()
}

func (a *PanelLogin[U]) afterProfileSave(ctx *Context) error {
	user, err := ctx.Subject[U]()
	if err != nil {
		return err
	}
	save := ctx.Value(profileSaveKey{}).(*profileSave[U])
	if save.passwordChanged {
		if err := auth.Login(ctx.Request(), user, false); err != nil {
			return err
		}
		ctx.Request().Session().DestroyOtherSessions(auth.ID(ctx))
	}
	notification := NewNotification().Title(localization.Get(ctx, "filament-panels::auth/pages/edit-profile.notifications.saved.title")).Success()
	if change := save.emailChange; change.Version != 0 {
		// An outer transaction may commit after the HTTP request has ended.
		committed, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
		defer cancel()

		published, err := publishEmailChange(committed, user, change)
		if err != nil || !published {
			return err
		}
		if change.NewEmail != "" {
			if err := a.sendEmailChange(committed, user, change); err != nil {
				return err
			}
			notification = NewNotification().
				Title(localization.Get(ctx, "filament-panels::auth/pages/edit-profile.notifications.email_change_verification_sent.title")).
				Body(localization.Get(ctx, "filament-panels::auth/pages/edit-profile.notifications.email_change_verification_sent.body", "email", change.NewEmail)).
				Success()
		} else if a.verification {
			if err := a.sendVerification(ctx.Request().WithContext(committed), user); err != nil {
				return err
			}
		}
	}

	return notification.Send(ctx.Request())
}
