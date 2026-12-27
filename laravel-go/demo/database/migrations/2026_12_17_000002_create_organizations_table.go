package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createOrganizationsTable(ctx context.Context) error {
	return schema.Create(ctx, "organizations", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("user_id").Constrained()
		table.String("slug").Unique()
		table.Timestamps()
	})
}
