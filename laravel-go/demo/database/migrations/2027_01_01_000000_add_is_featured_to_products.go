package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addIsFeaturedToProducts(ctx context.Context) error {
	return schema.Alter(ctx, "products", func(table *schema.Blueprint) {
		table.Boolean("is_featured").Nullable()
	})
}
