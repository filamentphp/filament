package filament

import "context"

// field is a component whose value a form submits.
type field interface {
	Component
	renderer
	fieldName() string
	isDisabled() bool
	defaultValue() any
	// dehydrate returns the value the submit handler receives.
	dehydrate(value any) any
	// validate returns the validation message for value, or "" when it's valid.
	validate(ctx context.Context, value any, state FormState) (string, error)
}

// nullable sends an empty string as null, like an unset option.
func nullable(text string) any {
	if text == "" {
		return nil
	}

	return text
}
