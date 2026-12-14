// Package forms provides forms and their editable fields.
package forms

import "github.com/filamentphp/filament-laravel-go"

// Form is a form in a page's schema. Its submit method, which the browser
// calls when the user saves, runs the hooks of the changes not yet sent,
// validates the fields' values and passes them to the [Form.SubmitUsing]
// handler.
type Form struct{ filament.FormBase[*Form] }

// NewForm returns a form. key addresses it and, after it, the components
// inside it, such as `settings.city`. Its fields' state paths start again from
// the form, which holds their state.
func NewForm(key string) *Form {
	form := &Form{}
	form.FormBase = filament.NewFormBase(form, key)

	return form
}
