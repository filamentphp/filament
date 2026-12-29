package infolists

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
)

func orTranslated(setting filament.Prop[string], key string) filament.Prop[string] {
	return filament.NewProp[string](fields.TranslatedSetting{Setting: setting, Key: key})
}
