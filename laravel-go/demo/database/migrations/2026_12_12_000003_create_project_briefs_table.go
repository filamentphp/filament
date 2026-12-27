package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createProjectBriefsTable(ctx context.Context) error {
	return schema.Create(ctx, "project_briefs", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("project_id").Constrained()
		table.Unique("project_id")
		table.String("summary")
		table.Boolean("is_locked").Default(false)
		table.Timestamps()
	})
}
