// Package enums resolves presentation without changing the value used for comparisons.
package enums

import (
	"reflect"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// Recognizes reports whether the value supplies its own enum presentation.
func Recognizes(value any) bool {
	switch value.(type) {
	case filament.HasLabel, filament.HasLabelContext, filament.HasColor, filament.HasIcon, filament.HasDescription, filament.HasDescriptionContext, interface {
		Options() []filament.SelectOption
	}:
		return true
	}

	return false
}

// IsOption distinguishes enum choices from arbitrary value-label pairs.
func IsOption(option filament.SelectOption) bool {
	return fields.IsEnumOption(option) || Recognizes(option.Key())
}

// Indirect accepts nullable enums without changing how other pointer types
// (including dates) are handled by a column or entry.
func Indirect(value any) any {
	pointer := reflect.ValueOf(value)
	if pointer.Kind() != reflect.Pointer || !Recognizes(value) {
		return value
	}
	if pointer.IsNil() {
		return nil
	}

	return pointer.Elem().Interface()
}

// Resolve recovers a typed option from a stored key, but never looks up an
// attribute by name. A custom option label overrides the value's own label.
func Resolve(ctx *filament.Context, value any, options []filament.SelectOption) (any, string) {
	key := reflect.ValueOf(value)
	if !keys.IsScalar(key.Kind()) && key.Kind() != reflect.Bool {
		return value, ""
	}
	if len(options) > 0 {
		stored := keys.String(key)
		for _, option := range options {
			if option.Options != nil || option.Value != stored || !IsOption(option) {
				continue
			}
			typed := option.Key()
			if option.Label != "" {
				return typed, option.Label
			}

			return typed, keys.Label(ctx, typed)
		}
	}
	if Recognizes(value) {
		return value, keys.Label(ctx, value)
	}

	return value, ""
}

// Style keeps suppression distinct from an empty override, which restores
// the enum's default. Each setting is evaluated with the original item.
type Style struct {
	Color        filament.Prop[filament.Color]
	Icon         filament.Prop[string]
	WithoutColor bool
	WithoutIcon  bool
}

// Resolve applies component overrides before consulting the enum's defaults.
func (s Style) Resolve(ctx *filament.Context, value any, component string) (filament.Color, string, error) {
	color, err := s.Color.Resolve(ctx)
	if err != nil {
		return "", "", err
	}
	if source, ok := value.(filament.HasColor); ok && color == "" && !s.WithoutColor {
		color = source.Color()
	}
	if color != "" {
		if _, err := filament.ColorProp(ctx, filament.NewProp[filament.Color](color), component); err != nil {
			return "", "", err
		}
	}
	icon, err := s.Icon.Resolve(ctx)
	if err != nil {
		return "", "", err
	}
	if source, ok := value.(filament.HasIcon); ok && icon == "" && !s.WithoutIcon {
		icon = source.Icon()
	}

	return color, icon, nil
}
