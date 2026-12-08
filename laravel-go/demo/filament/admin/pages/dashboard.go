// Package pages holds the admin panel's pages, one per file.
package pages

import filamentlaravel "github.com/filamentphp/filament-laravel-go"

func Dashboard() *filamentlaravel.Page {
	return filamentlaravel.NewPage("dashboard").Title("Dashboard").Schema([]filamentlaravel.Component{
		filamentlaravel.NewSection("Welcome").
			Description("This page is a schema the Laravel Go backend sends.").
			Schema([]filamentlaravel.Component{filamentlaravel.NewText("Add pages to a panel with Pages(), and content to a page with Schema().")}),
	})
}
