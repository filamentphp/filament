// Package app is the app panel, which only logged-in users can open.
package app

import (
	"github.com/filamentphp/filament-go"
	"go.laravel.com/auth"
)

func Panel() *filament.Panel {
	return filament.NewPanel("app").
		WithBrandName("App").
		WithMiddleware(auth.Authenticate{})
}
