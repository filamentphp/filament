// Package billing is the plugin that the examples in
// `laravel-go/docs/02-panels/07-plugins.md` build up, as the module
// `github.com/acme/billing`.
package billing

import (
	"github.com/filamentphp/filament-laravel-go"
	laravel "go.laravel.com"
	"go.laravel.com/db"
)

type Plugin struct {
	currency string
}

var _ filament.Plugin = (*Plugin)(nil)

func New() *Plugin {
	return &Plugin{currency: "USD"}
}

func (p *Plugin) Currency(currency string) *Plugin {
	p.currency = currency

	return p
}

func (p *Plugin) Register(panel *filament.Panel) {
	panel.Resources(Invoices()).Pages(Revenue())
}

type Package struct{}

func (Package) Register(app *laravel.Registrar) error {
	app.Migrations(db.Migration{Name: "2026_12_23_000001_create_invoices_table", Run: createInvoicesTable})

	return nil
}
