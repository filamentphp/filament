package seeders

import (
	"context"
	"errors"

	"go.laravel.com/db"
	"go.laravel.com/hash"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
)

func admin(ctx context.Context) error {
	const email = "admin@example.com"
	user, err := model.Query[models.User]().Where("email", "=", email).First(ctx)
	if err == nil && (!user.IsAdmin || user.EmailVerifiedAt == nil || !hash.Check("password", user.Password)) {
		return errors.New("change the existing user’s email address before seeding admin@example.com")
	}
	if !db.IsNotFound(err) {
		return err
	}

	_, err = factories.User.State(factories.Admin).Create(ctx, func(user *models.User) {
		user.Name = "Demo Admin"
		user.Email = email
	})

	return err
}
