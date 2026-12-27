package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createPostNotesTable(ctx context.Context) error {
	return schema.Create(ctx, "post_notes", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("post_id").Constrained().CascadeOnDelete()
		table.Text("body")
		table.Integer("position").Default(0)
	})
}
