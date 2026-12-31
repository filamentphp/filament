package fields

// QueryBuilderField describes a select or date picker in a built-in query
// builder operator's settings form.
type QueryBuilderField struct {
	Name, Label string
	// Options are a select's choices. Without them, the field is a date picker.
	Options [][2]string
	// Default makes a select's placeholder unselectable.
	Default string
	// Time adds a time to a date picker, which then displays Timezone.
	Time     bool
	Timezone string
	// Hidden is a filament.Expression[bool], or nil.
	Hidden                   any
	Required, ColumnSpanFull bool
}

// NewQueryBuilderField returns the filament.Component that field describes.
// Package forms sets it.
var NewQueryBuilderField func(field QueryBuilderField) any
