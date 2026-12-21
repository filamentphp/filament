package filament

// HasLabel is a value that labels itself, such as a constant of an enum-like
// type passed to forms.SelectOptions.
type HasLabel interface {
	Label() string
}
