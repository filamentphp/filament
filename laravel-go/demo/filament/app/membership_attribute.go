package app

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"app/models"
)

type MembershipAttribute string

const MembershipRole MembershipAttribute = "role"

func (a MembershipAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).
		Label(func(ctx *filament.Context) (string, error) { return lang.Get(ctx, "Role"), nil }).
		Rules([]validation.Rule{rule.Required}).
		Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
			return []filament.SelectOption{
				filament.NewSelectOption("manager", lang.Get(ctx, "Manager")),
				filament.NewSelectOption("contributor", lang.Get(ctx, "Contributor")),
			}, nil
		}).
		AuthorizeUpdate(func(ctx *filament.Context) error {
			organization, err := ctx.Subject[models.Organization]()
			if err != nil {
				return err
			}
			user := models.CurrentUser(ctx)

			return auth.Allow(user != nil && user.IsAdmin && organization != nil && organization.UserID == user.ID)
		})
}
