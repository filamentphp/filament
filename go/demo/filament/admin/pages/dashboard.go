// Package pages holds the admin panel's pages, one per file.
package pages

import "github.com/filamentphp/filament-go"

func Dashboard() *filament.Page {
	return filament.NewPage("dashboard").Title("Dashboard").WithSchema(
		filament.NewSection("Welcome").
			Description("This page is a schema the Go backend sends.").
			WithSchema(filament.NewText("Add pages to a panel with Pages(), and content to a page with WithSchema().")),
	)
}
