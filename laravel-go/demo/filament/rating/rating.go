// Package rating is a custom field: a star rating. Its React component is
// resources/js/filament/rating.tsx, which resources/js/app.tsx registers
// under the type "rating".
package rating

import (
	"encoding/json"
	"fmt"
	"math"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

// Rating is a field that holds a number of stars, from 1 to Stars.
type Rating struct {
	filamentlaravel.FieldBase[*Rating]

	stars filamentlaravel.Prop[int]
}

// A method with the wrong signature would make Rating a plain component, so
// the compiler checks it's a field.
var _ filamentlaravel.Field = (*Rating)(nil)

// New returns a rating for the form value name, out of 5 stars.
func New(name string) *Rating {
	field := &Rating{stars: filamentlaravel.NewProp[int](5)}
	field.FieldBase = filamentlaravel.NewFieldBase(field, "rating", name)

	return field
}

// Stars sets how many stars the user chooses from: an int, a callback
// that works it out from ctx each time the form renders and validates, or a
// [filamentlaravel.Expression] that the browser follows as the user changes the form.
func (r *Rating) Stars[V int | func(ctx *filamentlaravel.Context) (int, error) | filamentlaravel.Expression[int]](stars V) *Rating {
	r.stars = filamentlaravel.NewProp[int](stars)

	return r
}

// Props returns how many stars the user chooses from.
func (r *Rating) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{"stars": r.stars}, nil
}

// BrowserState converts a filled whole number to an int.
func (r *Rating) BrowserState(_ *filamentlaravel.Context, value any) (any, error) {
	if number, ok := wholeNumber(value); ok {
		return number, nil
	}

	return value, nil
}

// ValidateState checks the value is a whole number of stars.
func (r *Rating) ValidateState(ctx *filamentlaravel.Context, value any, field filamentlaravel.ResolvedField) (string, error) {
	if value == nil {
		return field.RequiredError(nil), nil
	}

	stars, err := r.stars.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if number, ok := wholeNumber(value); !ok || number < 1 || number > stars {
		return fmt.Sprintf("The %s field must be between 1 and %d stars.", field.ValidationLabel(), stars), nil
	}

	return "", nil
}

// SubmittedState submits the value as an int.
func (r *Rating) SubmittedState(_ *filamentlaravel.Context, value any) (any, error) {
	if number, ok := wholeNumber(value); ok {
		return number, nil
	}

	return nil, nil
}

// Problems reports a rating with no stars.
func (r *Rating) Problems() []string {
	if stars, fixed := r.stars.Value(); fixed && stars < 1 {
		return []string{"it has Stars(0), which shows no stars"}
	}

	return nil
}

// wholeNumber returns value as an int when it's a whole number, however JSON
// decoded it.
func wholeNumber(value any) (int, bool) {
	switch value := value.(type) {
	case int:
		return value, true
	case float64:
		return int(value), value == math.Trunc(value)
	case json.Number:
		number, err := value.Int64()

		return int(number), err == nil
	}

	return 0, false
}
