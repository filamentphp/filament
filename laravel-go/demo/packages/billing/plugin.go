// Package billing is an example Filament plugin that adds invoices to a panel.
// Its React components are in ui/, which apps copy with the Filament Vite
// plugin's packages option.
package billing

import (
	"errors"

	"github.com/filamentphp/filament-laravel-go"
)

// Plugin adds invoices to the panels that use it. Add it with
// filament.Panel.Plugin.
type Plugin struct {
	currency string
}

var _ filament.Plugin = (*Plugin)(nil)

// New returns the plugin, with invoices in US dollars.
func New() *Plugin {
	return &Plugin{currency: "USD"}
}

// Currency sets the currency of the panel's new invoices, such as GBP.
func (p *Plugin) Currency(currency string) *Plugin {
	p.currency = currency

	return p
}

// Register adds the invoice resource to the panel.
func (p *Plugin) Register(panel *filament.Panel) {
	panel.Resources(invoices())
}

func currency(ctx *filament.Context) (string, error) {
	plugin, ok := filament.CurrentPlugin[*Plugin](ctx)
	if !ok {
		return "", errors.New("billing: the panel doesn't use the billing plugin")
	}

	return plugin.currency, nil
}
