package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addPublishedAtToProducts(ctx context.Context) error {
	return schema.Alter(ctx, "products", func(table *schema.Blueprint) {
		table.Date("published_at").Nullable()
	})
}
