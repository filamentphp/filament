// Package admin is the admin panel, with a file per page.
package admin

import "github.com/filamentphp/filament-go"

func Panel() *filament.Panel {
	return filament.NewPanel("admin").
		WithBrandName("Admin").
		WithViteTheme("resources/css/filament/admin/theme.css").
		WithPages(Dashboard(), Settings())
}
