package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createProjectTemplatesTable(ctx context.Context) error {
	return schema.Create(ctx, "project_templates", func(table *schema.Blueprint) {
		table.ID()
		table.String("name").Unique()
		table.Timestamps()
	})
}
