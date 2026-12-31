package forms

import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Textarea is a multiline text field.
type Textarea struct {
	filament.FieldBase[*Textarea]

	value             filament.Prop[string]
	placeholder       filament.Prop[string]
	lengths           fields.TextLengths[filament.Context, filament.Prop[int]]
	autocomplete      filament.Prop[string]
	readOnly          filament.Prop[bool]
	rows              filament.Prop[int]
	cols              filament.Prop[int]
	autosize          filament.Prop[bool]
	grammarlyDisabled filament.Prop[bool]
}

var _ filament.Field = (*Textarea)(nil)

// NewTextarea returns a textarea for the form value name.
func NewTextarea(name string) *Textarea {
	field := &Textarea{}
	field.FieldBase = filament.NewFieldBase(field, "textarea", name)
	fields.DescribeInputUsing(field, field.lengths.JSONSchema, nil, func() bool {
		value, fixed := field.value.Value()

		return !fixed || value != ""
	})

	return field
}

// NewTextareaFromAttribute returns a textarea named after the case, with its
// attribute's label and rules.
func NewTextareaFromAttribute(attributeCase filament.HasAttribute) *Textarea {
	return filament.FromAttribute(attributeCase, NewTextarea)
}

// NewTextareaFromPivotAttribute returns a textarea for a value on the link
// to the parent record, named pivot.{name}, with its attribute's label and
// rules, as [filament.FromPivotAttribute] describes.
func NewTextareaFromPivotAttribute(attributeCase filament.HasAttribute) *Textarea {
	return filament.FromPivotAttribute(attributeCase, NewTextarea)
}

// Default sets the text the field starts with when the form has none.
func (t *Textarea) Default[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](value V) *Textarea {
	t.value = filament.NewProp[string](value)

	return t
}

// Placeholder sets the text shown while the textarea is empty.
func (t *Textarea) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *Textarea {
	t.placeholder = filament.NewProp[string](placeholder)

	return t
}

// Rows sets the initial number of lines, or the minimum when autosizing.
func (t *Textarea) Rows[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](rows V) *Textarea {
	t.rows = filament.NewProp[int](rows)

	return t
}

// Cols sets the HTML cols attribute. The textarea fills its container.
func (t *Textarea) Cols[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](cols V) *Textarea {
	t.cols = filament.NewProp[int](cols)

	return t
}

// Autosize grows and shrinks the textarea with its content instead of allowing manual resizing.
func (t *Textarea) Autosize[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *Textarea {
	t.autosize = filament.NewProp[bool](condition)

	return t
}

// DisableGrammarly asks Grammarly to leave the field alone.
func (t *Textarea) DisableGrammarly[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *Textarea {
	t.grammarlyDisabled = filament.NewProp[bool](condition)

	return t
}

// Autocomplete sets the browser's autocomplete attribute, such as "street-address" or "off".
func (t *Textarea) Autocomplete[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](autocomplete V) *Textarea {
	t.autocomplete = filament.NewProp[string](autocomplete)

	return t
}

// ReadOnly allows focus and copying but prevents editing. The value still validates and submits.
func (t *Textarea) ReadOnly[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *Textarea {
	t.readOnly = filament.NewProp[bool](condition)

	return t
}

// Length requires exactly this many characters, setting both length limits.
func (t *Textarea) Length[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *Textarea {
	t.lengths.Exact = filament.NewProp[int](length)
	t.lengths.Max = t.lengths.Exact
	t.lengths.Min = t.lengths.Exact

	return t
}

// MinLength requires at least this many characters.
func (t *Textarea) MinLength[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *Textarea {
	t.lengths.Min = filament.NewProp[int](length)

	return t
}

// MaxLength limits the text to this many characters.
func (t *Textarea) MaxLength[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *Textarea {
	t.lengths.Max = filament.NewProp[int](length)

	return t
}

// LocalItemSupport lets the browser add rows when their settings need no callbacks.
func (t *Textarea) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(t.placeholder, t.lengths.Exact, t.lengths.Max, t.lengths.Min, t.autocomplete,
		t.readOnly, t.rows, t.cols, t.autosize, t.grammarlyDisabled) {
		return filament.LocalItemSupport{}
	}
	_, fixed := t.value.Value()

	return filament.LocalItemSupport{Component: t, FixedDefault: fixed}
}

// ShowsConflictValues allows comparing the text with a newer version.
func (t *Textarea) ShowsConflictValues(*filament.Context) (bool, error) {
	return true, nil
}

// AgentDraft is internal to Filament components.
func (t *Textarea) AgentDraft(ctx *filament.Context) (share, suggest bool, err error) {
	readOnly, err := t.readOnly.Resolve(ctx)

	return !readOnly, !readOnly, err
}

// DefaultState starts with empty text unless Default sets another value.
func (t *Textarea) DefaultState(ctx *filament.Context) (any, error) {
	return t.value.Resolve(ctx)
}

// BrowserState converts filled numbers and booleans to text.
func (t *Textarea) BrowserState(_ *filament.Context, value any) (any, error) {
	return wire.TextOf(value), nil
}

// SubmittedState submits empty text as nil.
func (t *Textarea) SubmittedState(_ *filament.Context, value any) (any, error) {
	if value == "" {
		return nil, nil
	}

	return value, nil
}

// ValidateState checks the cleaned text against the length limits.
func (t *Textarea) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	text, ok := value.(string)
	if !ok && value != nil {
		return field.ValidationMessage("string", localization.Get(ctx, "The :attribute field must be a string.")), nil
	}

	if strings.TrimSpace(text) == "" {
		return field.RequiredError(nil), nil
	}

	return t.lengths.Validate(ctx, field.ValidationMessage, len([]rune(text)), true, false)
}

// Props returns the textarea settings for the current form state.
func (t *Textarea) Props(*filament.Context, filament.ResolvedField) (any, error) {
	props := map[string]any{
		"placeholder":       filament.MapProp(t.placeholder, wire.TextOrNull),
		"maxLength":         filament.MapProp(t.lengths.Max, wire.PositiveOrNull),
		"minLength":         filament.MapProp(t.lengths.Min, wire.PositiveOrNull),
		"autocomplete":      filament.MapProp(t.autocomplete, wire.TextOrNull),
		"readOnly":          t.readOnly,
		"rows":              filament.MapProp(t.rows, wire.PositiveOrNull),
		"cols":              filament.MapProp(t.cols, wire.PositiveOrNull),
		"autosize":          t.autosize,
		"grammarlyDisabled": t.grammarlyDisabled,
	}
	if t.HasStateCleanup() {
		props["hasStateCleanup"] = true
	}

	return props, nil
}
