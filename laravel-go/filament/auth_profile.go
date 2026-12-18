package filament

import (
	"cmp"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"database/sql"
	"encoding/hex"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"strings"
	"time"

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
		Password: a.newPassword().Label("New password").Required(false).ShowAllValidationMessages(true).
			FillUsing(func(*Context, any) (any, error) { return nil, nil }).Submitted(changingPassword),
		PasswordConfirmation: a.passwordConfirmation().Label("Confirm new password").Visible(changingPassword),
		CurrentPassword: a.passwordInput("current_password").Autocomplete("current-password").CurrentPassword().
			ValidationMessages(map[string]string{"current_password": "The current password is incorrect."}).
			Visible(changingPassword.Or(State("email").IsNot(State("original_email")))).Submitted(false),
		BackAction: NewAction("back").Link().Label("Back").URL(a.path),
	}
	profile.AuthFormPage = a.newAuthFormPage(brand, "profile", "Profile", profile.Name, profile.Email, profile.Password, profile.PasswordConfirmation, profile.CurrentPassword)
	if len(a.pages) > 0 {
		profile.Header.Schema(Center(NewSchema(profile.BackAction)))
	}
	if !a.simpleProfilePage {
		profile.page.simple = false
		profile.Section = NewSection("").Schema(NewSchema(profile.Form, profile.Status))
		profile.Content(NewSchema(profile.Section))
	}
	mapping := NewModelPersistence[U]().AuthorizeUsing(func(ctx *Context, operation PersistenceOperation) error {
		user, err := ctx.Subject[U]()
		if err != nil {
			return err
		}

		return auth.Allow((operation == PersistenceOperationRead || operation == PersistenceOperationUpdate) && user != nil && persistenceKey(user) == auth.ID(ctx))
	}).AfterSave(a.afterProfileSave)
	// Inspect mapped columns, not field names: a field can override its Attribute.
	mapping.update = a.updateProfile
	profile.Form.Subject(NewSubject[U]().ResolveUsing(func(ctx *Context) (*U, error) {
		user := auth.User[U](ctx)
		// Do not fill credentials, even when another field maps to the password column.
		for _, name := range []string{"Password", "RememberToken"} {
			if field := reflect.ValueOf(user).Elem().FieldByName(name); field.CanSet() {
				field.SetZero()
			}
		}

		return user, nil
	})).Persistence(mapping).SubmitActionLabel("Save changes").SubmitAction(func(action *Action) *Action {
		return action.KeyBindings("mod+s").ResetFormAfterSubmit()
	})
	if a.profilePage != nil {
		a.profilePage(&profile)
	}
	// Keep the browser's password visibility check independent of the field layout.
	schema := profile.Form.schema
	schema.components = append(schema.components, NewHidden("original_email").Attribute("email").Disabled(true).Submitted(false))

	return authScreen{name: "profile", page: profile.page, redirectURL: profile.redirectURL}
}

// A form opened in another tab remains bound to its original account, even
// when the browser starts sending another user's session and CSRF token.
func (a *PanelLogin[U]) profileScope(r *web.Request) (string, error) {
	submitted, ok := methodsSignature(r)
	if !ok {
		return "", auth.Deny("Forbidden")
	}
	encrypter, err := crypt.From(r)
	if err != nil {
		return "", err
	}
	mac := hmac.New(sha256.New, encrypter.Keys()[0])
	_, _ = fmt.Fprintf(mac, "filament.profile:%q:%q:%q:%q", a.id, reflect.TypeFor[U](), auth.ID(r), r.URL.RawQuery)
	scope := hex.EncodeToString(mac.Sum(nil))
	if r.Method == http.MethodPost && !hmac.Equal([]byte(submitted), []byte(scope)) {
		return "", auth.Deny("Forbidden")
	}

	return scope, nil
}

type profileSaveKey struct{}

type profileSave[U any] struct {
	user            *U
	emailChange     pendingEmailChange
	passwordChanged bool
}

func (a *PanelLogin[U]) registerProfileRoutes(route *routing.Router, screen authScreen, uploadLimit int64) {
	page := screen.page
	path := a.url(page)
	name := "filament." + a.id + ".auth.profile"
	route.Get(path, func(r *web.Request) *web.Response {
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
	route.Post(path, func(r *web.Request) *web.Response {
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
	if errors.Is(err, sql.ErrNoRows) {
		return nil, auth.Deny("Forbidden")
	}
	if err != nil {
		return nil, err
	}
	verified, _ := emailVerified(&user)
	if !a.allows(&user) || a.verification && !verified && a.verificationRequired(&user) {
		return nil, auth.Deny("Forbidden")
	}

	return &user, nil
}

func accountString[U any](user *U, name string) string {
	field := reflect.Indirect(reflect.ValueOf(user).Elem().FieldByName(name))
	if field.Kind() != reflect.String {
		return ""
	}

	return field.String()
}

func (a *PanelLogin[U]) updateProfile(ctx *Context, user *U, updates db.Values) error {
	account, err := a.lockedAccount(ctx)
	if err != nil {
		return err
	}
	previous := accountString(account, "Email")
	if previous != accountString(user, "Email") || accountString(account, "Password") != accountString(auth.User[U](ctx), "Password") {
		return auth.Deny("The account has changed. Reload your profile.")
	}
	input, err := ctx.Request().Bind[map[string]any]()
	if err != nil {
		return err
	}
	save := ctx.Value(profileSaveKey{}).(*profileSave[U])
	address := previous
	if _, present := updates["email"]; present {
		address, err = submittedString(updates, "email")
		if err != nil {
			return err
		}
	}
	changingEmail := address != previous
	_, changingPassword := updates["password"]
	if changingEmail || changingPassword {
		current, ok := input["current_password"].(string)
		if !ok || !auth.CheckPassword(ctx.Request(), current) {
			return accountError("current_password", "The current password is incorrect.")
		}
	}
	if changingEmail {
		if address != input["email"] {
			return accountError("email", "The email must be submitted unchanged.")
		}
		if strings.ContainsAny(address, "<>") || rule.Email.Validate(ctx, validation.Field{Value: address}) != nil {
			return accountError("email", "The email must be a valid email address.")
		}
		verify, err := a.emailChangeVerification.Resolve(recordContext(ctx, account))
		if err != nil {
			return err
		}
		if verify {
			save.emailChange = pendingEmailChange{Token: rand.Text(), PreviousEmail: previous, NewEmail: address}
			delete(updates, "email")
		}
	}
	if changingPassword {
		password, err := accountNewPassword(updates, input)
		if err != nil {
			return err
		}
		if password != input["password_confirmation"] {
			return accountError("password", "The password confirmation does not match.")
		}
		field := validation.Field{Value: password}
		if rule.Password.Validate(ctx, field) != nil || hash.Password.Validate(ctx, field) != nil {
			return accountError("password", "The password does not meet the password requirements.")
		}
		// auth.UpdatePassword also refreshes the session before an outer
		// transaction can roll back. Save the hash here and log in after commit.
		updates["password"], err = hash.Make(ctx, password)
		if err != nil {
			return err
		}
	}

	if changingEmail && save.emailChange.NewEmail == "" {
		// A savepoint keeps PostgreSQL usable after a conflict.
		err = db.Transaction(ctx, func(ctx context.Context) error {
			// tenantquery:allow model.Update: A direct email change applies to the locked account across all tenants.
			return model.Update(ctx, account, updates)
		})
		if isEmailConflict[U](ctx, address, err) {
			return accountError("email", "The email has already been taken.")
		}
	} else {
		// tenantquery:allow model.Update: The profile belongs to the locked account, not a tenant.
		err = model.Update(ctx, account, updates)
	}
	if err != nil {
		return err
	}
	emailChanged := accountString(account, "Email") != previous
	if emailChanged {
		if verified, _ := emailVerified(account); verified {
			// tenantquery:allow model.Update: The old address's verification must be cleared for every panel.
			if err := model.Update(ctx, account, verificationValues(ctx, account, false)); err != nil {
				return err
			}
		}
	}
	if emailChanged || save.emailChange.NewEmail != "" {
		save.emailChange.Version, err = reserveEmailChangeVersion(ctx, emailChangeKey(account))
		if err != nil {
			return err
		}
	}
	save.passwordChanged = changingPassword
	save.user = account
	*user = *account

	return nil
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
	status := "Saved"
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
			status = "Check your new email address to confirm the change."
		} else if a.verification {
			if err := a.sendVerification(ctx.Request().WithContext(committed), user); err != nil {
				return err
			}
		}
	}
	ctx.Request().Session().Flash(a.sessionKey("status"), status)

	return nil
}
