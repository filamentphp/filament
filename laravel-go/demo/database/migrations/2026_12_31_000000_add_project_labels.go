package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addProjectLabels(ctx context.Context) error {
	return schema.Alter(ctx, "projects", func(table *schema.Blueprint) {
		table.JSON("labels").Nullable()
	})
}
