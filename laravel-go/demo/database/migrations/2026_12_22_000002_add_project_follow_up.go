package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addProjectFollowUp(ctx context.Context) error {
	return schema.Alter(ctx, "projects", func(table *schema.Blueprint) {
		table.String("follow_up").Default("sales")
	})
}
