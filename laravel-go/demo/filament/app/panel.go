// Package app is the app panel, which only logged-in users can open.
package app

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

func Panel() *filament.Panel {
	return filament.NewPanel("app").
		BrandName("App").
		Middleware(auth.Authenticate{}).
		Pages(filament.NewPage("dashboard").Title("Dashboard"), posts())
}
