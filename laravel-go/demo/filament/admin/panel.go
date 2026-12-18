// Package admin is the admin panel.
package admin

import (
	"github.com/filamentphp/filament-laravel-go"

	"app/filament/admin/pages"
	"app/models"
)

func Panel(documents *filament.Upload, projects *filament.Page) *filament.Panel {
	return filament.NewPanel("admin").
		BrandName("Admin").
		Login[models.User]().
		CanAccessPanel(func(user *models.User) bool { return user.IsAdmin }).
		Profile().
		EmailChangeVerification(true).
		LoginPage(func(page *filament.LoginPage) {
			page.Email.HelperText("Demo: admin@example.com / password")
		}).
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
			projects,
			pages.FileUploads(documents),
			pages.Site().NavigationGroup("Settings"),
			pages.Billing().NavigationGroup("Settings"),
			pages.Settings().NavigationGroup("Settings").NavigationLabel("Preferences"),
		)
}
