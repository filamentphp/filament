package models

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

type MembershipAttribute string

const MembershipRole MembershipAttribute = "role"

var _ filament.HasAttribute = MembershipRole

func (a MembershipAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).
		Label("Role").
		Rules([]validation.Rule{rule.Required, rule.String}).
		Options([][2]string{{"manager", "Manager"}, {"contributor", "Contributor"}}).
		AuthorizeView(canManageRoles).
		AuthorizeUpdate(canManageRoles)
}

func canManageRoles(ctx *filament.Context) error {
	project, err := ctx.Subject[Project]()
	if err != nil {
		return err
	}
	user := auth.User[User](ctx)

	return auth.Allow(project != nil && user != nil && project.OwnerID == user.ID)
}
