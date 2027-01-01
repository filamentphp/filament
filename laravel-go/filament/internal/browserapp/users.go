package main

import (
	"context"
	"strconv"

	"go.laravel.com/db"
	"go.laravel.com/hash"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/session"
)

// user signs in to the panel, which only admins may open.
type user struct {
	ID            int64
	Name          string
	Email         string
	IsAdmin       bool `db:",default"`
	Password      string
	RememberToken *string
}

func (u user) AuthIdentifier() string { return strconv.FormatInt(u.ID, 10) }

func (u user) AuthPassword() string { return u.Password }

func (u user) AuthRememberToken() string {
	if u.RememberToken == nil {
		return ""
	}

	return *u.RememberToken
}

var migrations = []db.Migration{{Name: "0001_01_01_000000_create_users_and_sessions", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "users", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.String("email").Unique()
		table.Boolean("is_admin").Default(false)
		table.String("password")
		table.RememberToken()
	}); err != nil {
		return err
	}

	return session.CreateTable(ctx)
}}}

// seedUsers creates an admin and a member, both with the password "password".
func seedUsers(ctx context.Context) error {
	password, err := hash.Make(ctx, "password")
	if err != nil {
		return err
	}

	for _, seeded := range []user{
		{Name: "Admin", Email: "admin@example.com", IsAdmin: true},
		{Name: "Member", Email: "member@example.com"},
	} {
		seeded.Password = password
		// tenantquery:allow model.Create: The seeder runs before any request, and the fixture has no tenants.
		if err := model.Create(ctx, &seeded); err != nil {
			return err
		}
	}

	return nil
}
