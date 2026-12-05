package migrations

import (
	"context"

	"go.laravel.com/queue"
)

func createJobsTable(ctx context.Context) error {
	return queue.CreateTables(ctx)
}
