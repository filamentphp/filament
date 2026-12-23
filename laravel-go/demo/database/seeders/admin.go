package seeders

import (
	"context"
	"errors"

	"github.com/acme/billing"
	"go.laravel.com/db"
	"go.laravel.com/hash"
	"go.laravel.com/model"
	"go.laravel.com/str"

	"app/database/factories"
	"app/models"
)

func admin(ctx context.Context) error {
	const email = "admin@example.com"
	slugs := []string{"north", "south"}
	organizations, err := model.Query[models.Organization]().WhereIn("slug", slugs).Get(ctx)
	if err != nil {
		return err
	}

	hasBothWorkspaces := len(organizations) == len(slugs)
	user, err := model.Query[models.User]().WhereEq("email", email).First(ctx)
	if hasBothWorkspaces && db.IsNotFound(err) {
		user, err = model.Find[models.User](ctx, organizations[0].UserID)
	}
	if err != nil && !db.IsNotFound(err) {
		return err
	}

	for _, organization := range organizations {
		if err != nil || organization.UserID != user.ID {
			return errors.New("resolve conflicting workspace ownership before seeding admin@example.com")
		}
	}

	if err == nil {
		matchesDemo := hasBothWorkspaces || (user.EmailVerifiedAt != nil && hash.Check("password", user.Password))
		if !user.IsAdmin || !matchesDemo {
			return errors.New("resolve the conflicting account before seeding admin@example.com")
		}
	} else {
		hasUsers, err := model.Query[models.User]().Exists(ctx)
		if err != nil {
			return err
		}
		user, err = factories.User.State(factories.Admin).Create(ctx, func(user *models.User) {
			user.Name = "Demo Admin"
			user.Email = email
		})
		if err != nil {
			return err
		}
		if !hasUsers {
			_, err = factories.User.State(factories.Admin).Create(ctx, func(user *models.User) {
				user.Name = "Demo Colleague"
				user.Email = "colleague@example.com"
			})
			if err != nil {
				return err
			}
		}
	}

	for _, slug := range slugs {
		if _, _, err := model.FirstOrCreate[models.Organization](ctx, db.Values{"user_id": user.ID, "slug": slug}, db.Values{"name": str.Title(slug)}); err != nil {
			return err
		}
	}
	if _, err := model.Query[models.User]().WhereEq("id", user.ID).Update(ctx, db.Values{"manages_prices": true}); err != nil {
		return err
	}
	if _, _, err := model.FirstOrCreate[models.Product](ctx, db.Values{"name": "Oak desk lamp"}, db.Values{"price": 89, "stock": 24}); err != nil {
		return err
	}
	for _, name := range []string{"Product launch", "Design review", "Team retreat"} {
		if _, _, err := model.FirstOrCreate[models.ProjectTemplate](ctx, db.Values{"name": name}, nil); err != nil {
			return err
		}
	}
	for _, invoice := range []billing.Invoice{{Customer: "Northwind Traders", Amount: 120000}, {Customer: "Contoso", Amount: 4550}} {
		if _, _, err := model.FirstOrCreate[billing.Invoice](ctx, db.Values{"customer": invoice.Customer}, db.Values{"amount": invoice.Amount, "currency": "GBP"}); err != nil {
			return err
		}
	}

	return nil
}
