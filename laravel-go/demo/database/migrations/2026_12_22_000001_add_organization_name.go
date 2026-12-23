package migrations

import (
	"context"

	"go.laravel.com/db"
	"go.laravel.com/schema"
)

func addOrganizationName(ctx context.Context) error {
	if err := schema.Alter(ctx, "organizations", func(table *schema.Blueprint) {
		table.String("name").Default("")
	}); err != nil {
		return err
	}

	_, err := db.Table("organizations").Update(ctx, db.Values{"name": db.Raw("slug")})

	return err
}
