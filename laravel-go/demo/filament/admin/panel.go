// Package admin is the admin panel.
package admin

import (
	filamentlaravel "github.com/filamentphp/filament-laravel-go"

	"app/filament/admin/pages"
)

func Panel() *filamentlaravel.Panel {
	return filamentlaravel.NewPanel("admin").
		BrandName("Admin").
		ViteTheme("resources/css/filament/admin/theme.css").
		Pages(pages.Dashboard(), pages.Settings())
}
