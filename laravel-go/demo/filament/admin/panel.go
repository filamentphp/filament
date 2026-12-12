// Package admin is the admin panel.
package admin

import (
	"github.com/filamentphp/filament-laravel-go"

	"app/filament/admin/pages"
)

func Panel() *filament.Panel {
	return filament.NewPanel("admin").
		BrandName("Admin").
		ViteTheme("resources/css/filament/admin/theme.css").
		Pages(pages.Dashboard(), pages.Settings(), pages.Teams())
}
