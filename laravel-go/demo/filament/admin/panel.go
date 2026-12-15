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
		NavigationGroups(filament.NewNavigationGroup("Settings").Icon(filament.HeroiconOutlinedCog6Tooth)).
		Pages(
			pages.Dashboard().
				NavigationIcon(filament.HeroiconOutlinedHome).
				ActiveNavigationIcon(filament.HeroiconHome).
				Subheading("Your workspace at a glance."),
			pages.Sections(),
			pages.Contact(),
			pages.Publishing(),
			pages.Teams(),
			pages.Projects(),
			pages.FileUploads(documents),
			pages.Site().NavigationGroup("Settings"),
			pages.Billing().NavigationGroup("Settings"),
			pages.Settings().NavigationGroup("Settings").NavigationLabel("Preferences"),
		)
}
