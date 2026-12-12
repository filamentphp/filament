package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addPositionToPostNotes(ctx context.Context) error {
	return schema.Alter(ctx, "post_notes", func(table *schema.Blueprint) {
		table.Integer("position").Default(0)
	})
}
