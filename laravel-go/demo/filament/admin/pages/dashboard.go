// Package pages holds the admin panel's pages, one per file.
package pages

import "github.com/filamentphp/filament-laravel-go"

func Dashboard() *filament.Page {
	return filament.NewPage("dashboard").Title("Dashboard").Schema([]filament.Component{
		filament.NewSection("Welcome").
			Description("This page is a schema the Laravel Go backend sends.").
			Schema([]filament.Component{filament.NewText("Add pages to a panel with Pages(), and content to a page with Schema().")}),
	})
}
