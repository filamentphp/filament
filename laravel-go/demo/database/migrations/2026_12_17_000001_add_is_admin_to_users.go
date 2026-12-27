package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addIsAdminToUsers(ctx context.Context) error {
	return schema.Alter(ctx, "users", func(table *schema.Blueprint) {
		table.Boolean("is_admin").Default(false)
	})
}
