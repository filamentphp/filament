// Package admin is the admin panel.
package admin

import (
	"github.com/filamentphp/filament-laravel-go"

	"app/filament/admin/pages"
)

func Panel(documents *filament.Upload) *filament.Panel {
	return filament.NewPanel("admin").
		BrandName("Admin").
		ViteTheme("resources/css/filament/admin/theme.css").
		Pages(
			pages.Dashboard(),
			pages.Sections(),
			pages.Site(),
			pages.Contact(),
			pages.Publishing(),
			pages.Billing(),
			pages.Teams(),
			pages.Projects(),
			pages.FileUploads(documents),
			pages.Settings(),
		)
}
