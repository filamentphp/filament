package models

import (
	"context"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/mail"
	"go.laravel.com/model"
)

type User struct {
	ID              int64      `json:"id"`
	Name            string     `json:"name"`
	Email           string     `json:"email"`
	EmailVerifiedAt *time.Time `json:"email_verified_at"`
	IsAdmin         bool       `json:"is_admin" db:",default"`
	Password        string     `json:"-"`
	RememberToken   *string    `json:"-"`
	CreatedAt       time.Time  `json:"created_at"`
	UpdatedAt       time.Time  `json:"updated_at"`
}

func (u User) MailAddress() mail.Address {
	return mail.Address{Name: u.Name, Email: u.Email}
}

func CurrentUser(ctx context.Context) *User {
	return auth.User[User](ctx)
}

var _ filament.HasTenants[Organization] = (*User)(nil)

func (u *User) GetTenants(ctx context.Context, _ *filament.Panel) ([]Organization, error) {
	return model.Query[Organization]().WhereBelongsTo("user", u).OrderBy("slug").Get(ctx)
}

func (u *User) CanAccessTenant(ctx context.Context, tenant *Organization) (bool, error) {
	return model.Query[Organization]().WhereBelongsTo("user", u).WhereEq("id", tenant.ID).Exists(ctx)
}
