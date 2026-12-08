// Package app is the app panel, which only logged-in users can open.
package app

import (
	filamentlaravel "github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

func Panel() *filamentlaravel.Panel {
	return filamentlaravel.NewPanel("app").
		BrandName("App").
		Middleware(auth.Authenticate{}).
		Pages(filamentlaravel.NewPage("dashboard").Title("Dashboard"), posts())
}
