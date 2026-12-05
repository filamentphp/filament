package migrations

import (
	"context"

	"go.laravel.com/cache"
)

func createCacheTable(ctx context.Context) error {
	return cache.CreateTables(ctx)
}
