package seeders

import (
	"context"
	"errors"
	"strconv"
	"time"

	"github.com/acme/billing"
	"go.laravel.com/date"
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

	var websiteTemplates []int64
	for _, name := range []string{"Product launch", "Design review", "Team retreat"} {
		template, _, err := model.FirstOrCreate[models.ProjectTemplate](ctx, db.Values{"name": name}, nil)
		if err != nil {
			return err
		}
		if name != "Team retreat" {
			websiteTemplates = append(websiteTemplates, template.ID)
		}
	}
	type brief struct{ project, summary string }
	projects := map[string][]brief{
		"north": {
			{"Website redesign", "Refresh the marketing site"},
			{"Mobile app", ""},
			{"Customer portal", "Self-service billing and support"},
			{"Data warehouse", ""},
			{"Brand guidelines", "One voice across every channel"},
			{"Partner API", ""},
		},
		"south": {{"Office move", "Relocate the team in March"}, {"Hiring plan", ""}},
	}
	for _, slug := range slugs {
		organization, _, err := model.FirstOrCreate[models.Organization](ctx, db.Values{"user_id": user.ID, "slug": slug}, db.Values{"name": str.Title(slug)})
		if err != nil {
			return err
		}
		for _, seeded := range projects[slug] {
			project, _, err := model.FirstOrCreate[models.Project](ctx, db.Values{"organization_id": organization.ID, "name": seeded.project}, db.Values{"owner": strconv.FormatInt(user.ID, 10)})
			if err != nil {
				return err
			}
			if project.Name == "Website redesign" {
				for index, name := range []string{"Review wireframes", "Prepare launch copy", "Schedule accessibility review"} {
					if _, _, err := model.FirstOrCreate[models.Task](ctx, db.Values{"project_id": project.ID, "name": name}, db.Values{"position": index + 1}); err != nil {
						return err
					}
				}
				if _, err := model.AttachMissingTo(ctx, &project, "templates", websiteTemplates...); err != nil {
					return err
				}
			}
			if seeded.summary == "" {
				continue
			}
			if _, _, err := model.FirstOrCreate[models.ProjectBrief](ctx, db.Values{"project_id": project.ID}, db.Values{"summary": seeded.summary}); err != nil {
				return err
			}
		}
	}
	if _, err := model.Query[models.User]().WhereEq("id", user.ID).Update(ctx, db.Values{"manages_prices": true}); err != nil {
		return err
	}
	for _, product := range []struct {
		models.Product
		publishedAt any
		isFeatured  any
	}{
		{models.Product{Name: "Oak desk lamp", Price: 89, Stock: 24}, date.Date{Year: 2026, Month: time.March, Day: 2}, true},
		{models.Product{Name: "Felt desk mat", Price: 29.50, Stock: 0}, date.Date{Year: 2025, Month: time.November, Day: 14}, false},
		{models.Product{Name: "Walnut bookends", Price: 45, Stock: 12}, nil, nil},
	} {
		created, _, err := model.FirstOrCreate[models.Product](ctx, db.Values{"name": product.Name}, db.Values{"price": product.Price, "stock": product.Stock})
		if err != nil {
			return err
		}
		if _, err := model.Query[models.Product]().WhereEq("id", created.ID).Update(ctx, db.Values{"published_at": product.publishedAt, "is_featured": product.isFeatured}); err != nil {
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
