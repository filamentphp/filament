package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createProjectProjectTemplate(ctx context.Context) error {
	return schema.Create(ctx, "project_project_template", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("project_id").Constrained().CascadeOnDelete()
		table.ForeignID("project_template_id").Constrained().CascadeOnDelete()
	})
}
