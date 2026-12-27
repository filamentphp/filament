package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addOrganizationIDToProjects(ctx context.Context) error {
	return schema.Alter(ctx, "projects", func(table *schema.Blueprint) {
		table.ForeignID("organization_id").Nullable().Constrained()
	})
}
