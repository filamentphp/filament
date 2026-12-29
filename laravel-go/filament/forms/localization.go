package forms

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

func translated(key string) func(*filament.Context) (string, error) {
	return func(ctx *filament.Context) (string, error) {
		return localization.Get(ctx, key), nil
	}
}

func orTranslated(setting filament.Prop[string], key string) filament.Prop[string] {
	return filament.NewProp[string](fields.TranslatedSetting{Setting: setting, Key: key})
}
