package pages

import (
	"maps"

	"github.com/filamentphp/filament-laravel-go"
)

func fillFromSession(key string, defaults map[string]any) func(*filament.Context) (map[string]any, error) {
	return func(ctx *filament.Context) (map[string]any, error) {
		values := maps.Clone(defaults)
		saved, _ := ctx.Request().Session().Value[map[string]any](key)
		maps.Copy(values, saved)

		return values, nil
	}
}

func saveToSession(key string) func(*filament.Context, map[string]any) error {
	return func(ctx *filament.Context, submitted map[string]any) error {
		ctx.Request().Session().Put(key, submitted)

		return nil
	}
}
