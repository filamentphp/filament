package filament

import (
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	laravel "go.laravel.com"
)

// RegisterTranslations registers Filament's translations for applications using schemas without a panel.
func RegisterTranslations(app *laravel.Registrar) error {
	app.Packages(localization.Translations{})

	return nil
}

// Built-in defaults are callbacks, not translations captured by shared builders.
func translated(key string) func(*Context) (string, error) {
	return func(ctx *Context) (string, error) {
		return localization.Get(ctx, key), nil
	}
}
