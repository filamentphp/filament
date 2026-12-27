package billing

import (
	"context"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/schema"
)

// Package adds the invoices table to an app. Install it once with
// laravel.Options.Packages, whichever panels use the plugin.
type Package struct{}

var _ laravel.Package = Package{}

// Register adds the module's migrations.
func (Package) Register(app *laravel.Registrar) error {
	app.Migrations(db.Migration{Name: "2026_12_23_000001_create_invoices_table", Run: createInvoicesTable})

	return nil
}

func createInvoicesTable(ctx context.Context) error {
	return schema.Create(ctx, "invoices", func(table *schema.Blueprint) {
		table.ID()
		table.String("customer")
		table.BigInteger("amount").Unsigned()
		table.String("currency").Length(3)
		table.Timestamps()
	})
}
