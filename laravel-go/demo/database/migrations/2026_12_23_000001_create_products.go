package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createProducts(ctx context.Context) error {
	if err := schema.Create(ctx, "products", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.Decimal("price", 10, 2)
		table.Integer("stock").Unsigned()
		table.Timestamps()
	}); err != nil {
		return err
	}

	return schema.Alter(ctx, "users", func(table *schema.Blueprint) {
		table.Boolean("manages_prices").Default(false)
	})
}
