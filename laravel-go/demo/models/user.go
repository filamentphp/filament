package models

import (
	"context"
	"strconv"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/mail"
	"go.laravel.com/model"
)

type User struct {
	ID              int64                                       `json:"id"`
	Name            string                                      `json:"name"`
	Email           string                                      `json:"email"`
	EmailVerifiedAt *time.Time                                  `json:"email_verified_at"`
	IsAdmin         bool                                        `json:"is_admin" db:",default"`
	ManagesPrices   bool                                        `json:"manages_prices" db:",default"`
	Password        string                                      `json:"-"`
	RememberToken   *string                                     `json:"-"`
	TwoFactor       *crypt.Encrypted[auth.TwoFactorCredentials] `json:"-"`
	CreatedAt       time.Time                                   `json:"created_at"`
	UpdatedAt       time.Time                                   `json:"updated_at"`
}

var (
	_ auth.MustVerifyEmail          = User{}
	_ auth.TwoFactorAuthenticatable = User{}
)

func (u User) TwoFactorAccount() string { return u.Email }

func (u User) TwoFactorCredentials() *auth.TwoFactorCredentials {
	if u.TwoFactor == nil {
		return nil
	}

	return &u.TwoFactor.Value
}

func (u User) AuthIdentifier() string {
	return strconv.FormatInt(u.ID, 10)
}

func (u User) AuthPassword() string {
	return u.Password
}

func (u User) AuthRememberToken() string {
	if u.RememberToken == nil {
		return ""
	}

	return *u.RememberToken
}

func (u User) HasVerifiedEmail() bool {
	return u.EmailVerifiedAt != nil
}

func (u User) EmailForVerification() string {
	return u.Email
}

func (u User) MailAddress() mail.Address {
	return mail.Address{Name: u.Name, Email: u.Email}
}

func CurrentUser(ctx context.Context) *User {
	return auth.User[User](ctx)
}

var _ filament.HasTenants[Organization] = (*User)(nil)

func (u *User) GetTenants(ctx context.Context, _ *filament.Panel) ([]Organization, error) {
	return model.Query[Organization]().WhereBelongsTo(u, "user").OrderBy("slug").Get(ctx)
}

func (u *User) CanAccessTenant(ctx context.Context, tenant *Organization) (bool, error) {
	return model.Query[Organization]().WhereBelongsTo(u, "user").WhereEq("id", tenant.ID).Exists(ctx)
}
