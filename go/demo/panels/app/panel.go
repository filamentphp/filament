// Package app is the app panel.
package app

import "github.com/filamentphp/filament-go"

func Panel() *filament.Panel {
	return filament.NewPanel("app").WithBrandName("App")
}
