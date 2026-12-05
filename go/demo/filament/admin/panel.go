// Package admin is the admin panel.
package admin

import (
	"github.com/filamentphp/filament-go"

	"app/filament/admin/pages"
)

func Panel() *filament.Panel {
	return filament.NewPanel("admin").
		WithBrandName("Admin").
		WithViteTheme("resources/css/filament/admin/theme.css").
		WithPages(pages.Dashboard(), pages.Settings())
}
