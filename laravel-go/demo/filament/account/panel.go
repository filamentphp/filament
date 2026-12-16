// Package account is the workspace panel, with self-service account pages.
package account

import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func Panel() *filament.Panel {
	return filament.NewPanel("account").
		BrandName("Workspace").
		Login[models.User]().
		CanAccessPanel(true).
		Registration().
		RegistrationPage(func(page *filament.RegistrationPage) {
			page.Name.Label("Full name")
		}).
		PasswordReset().
		EmailVerification()
}
