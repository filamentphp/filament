// Package account is the workspace panel, with self-service account pages.
package account

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func Panel() *filament.Panel {
	return filament.NewPanel("account").
		BrandName("Workspace").
		BrandLogo("/images/account-logo.svg").
		DarkModeBrandLogo("/images/account-logo-dark.svg").
		Favicon("/images/account-favicon.svg").
		Login[models.User]().
		CanAccessPanel(true).
		MultiFactorAuthentication(filament.NewAppAuthentication[models.User]().Recoverable(true)).
		Profile().
		SimpleProfilePage(false).
		Registration().
		RegistrationPage(func(page *filament.RegistrationPage) {
			page.Name.Label("Full name")
		}).
		PasswordReset().
		EmailVerification[models.User]().
		EmailVerificationPage(func(page *filament.EmailVerificationPage) {
			page.Content(filament.NewSchema(
				schemas.NewCenter().MaxWidth(filament.WidthMedium).Schema([]filament.Component{
					page.Header,
					schemas.NewSection("").Schema([]filament.Component{page.ResendAction}),
				}),
			))
		})
}
