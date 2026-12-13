package filament

import (
	"context"
	"strconv"
	"strings"
)

// itemCount validates how many items a field holds, unlike [FieldBase.ItemLimit],
// which bounds a request. Its limits may follow the state, so they never raise it.
type itemCount struct {
	min Prop[int]
	max Prop[int]
}

// props returns the limits as the browser receives them.
func (c itemCount) props() map[string]any {
	return map[string]any{
		"minItems": MapProp(c.min, positiveOrNull),
		"maxItems": MapProp(c.max, positiveOrNull),
	}
}

// problems reports fixed limits that no count can satisfy.
func (c itemCount) problems() []string {
	minimum, minFixed := c.min.Value()
	maximum, maxFixed := c.max.Value()

	switch {
	case minFixed && minimum < 0:
		return []string{"its MinItems is negative; use 0 for no minimum"}
	case maxFixed && maximum < 0:
		return []string{"its MaxItems is negative; use 0 for no maximum"}
	case minFixed && maxFixed && maximum > 0 && minimum > maximum:
		return []string{"its MinItems is greater than its MaxItems"}
	}

	return nil
}

// error returns the "min_items" or "max_items" message when count is outside
// the limits for the form's state, or "".
func (c itemCount) error(ctx context.Context, state *FormState, field ResolvedField, count int) (string, error) {
	minimum, err := c.min.resolve(ctx, state)
	if err != nil {
		return "", err
	}

	if minimum > 0 && count < minimum {
		message := field.ValidationMessage("min_items", "The :attribute field must have at least :min items.")

		return strings.ReplaceAll(message, ":min", strconv.Itoa(minimum)), nil
	}

	maximum, err := c.max.resolve(ctx, state)
	if err != nil {
		return "", err
	}

	if maximum > 0 && count > maximum {
		message := field.ValidationMessage("max_items", "The :attribute field must not have more than :max items.")

		return strings.ReplaceAll(message, ":max", strconv.Itoa(maximum)), nil
	}

	return "", nil
}
