package forms

import (
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// itemCount validates how many items a field holds, unlike [filament.FieldBase.MaxItemsForProcessing],
// which bounds a request. Its limits may follow the state, so they never raise it.
type itemCount struct {
	min filament.Prop[int]
	max filament.Prop[int]
}

// props returns the limits as the browser receives them.
func (c itemCount) props() map[string]any {
	return map[string]any{
		"minItems": filament.MapProp(c.min, wire.PositiveOrNull),
		"maxItems": filament.MapProp(c.max, wire.PositiveOrNull),
	}
}

// problems reports fixed limits that no count can satisfy.
func (c itemCount) problems() []string {
	minimum, minFixed := c.min.Value()
	maximum, maxFixed := c.max.Value()

	var problems []string

	if minFixed && minimum < 0 {
		problems = append(problems, "its MinItems is negative; use 0 for no minimum")
	}

	if maxFixed && maximum < 0 {
		problems = append(problems, "its MaxItems is negative; use 0 for no maximum")
	}

	if minFixed && maxFixed && maximum > 0 && minimum > maximum {
		problems = append(problems, "its MinItems is greater than its MaxItems")
	}

	return problems
}

// error returns the "min" or "max" message when count is outside
// the limits for the form's state, or "".
func (c itemCount) error(ctx *filament.Context, field filament.ResolvedField, count int) (string, error) {
	minimum, err := c.min.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if minimum > 0 && count < minimum {
		message := field.ValidationMessage("min", localization.Get(ctx, "The :attribute field must have at least :min items."))

		return strings.ReplaceAll(message, ":min", strconv.Itoa(minimum)), nil
	}

	maximum, err := c.max.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if maximum > 0 && count > maximum {
		message := field.ValidationMessage("max", localization.Get(ctx, "The :attribute field must not have more than :max items."))

		return strings.ReplaceAll(message, ":max", strconv.Itoa(maximum)), nil
	}

	return "", nil
}
