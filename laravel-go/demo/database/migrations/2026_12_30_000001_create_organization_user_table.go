package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createOrganizationUserTable(ctx context.Context) error {
	return schema.Create(ctx, "organization_user", func(table *schema.Blueprint) {
		table.ForeignID("organization_id").Constrained().CascadeOnDelete()
		table.ForeignID("user_id").Constrained().CascadeOnDelete()
		table.String("role")
		table.Primary("organization_id", "user_id")
	})
}
