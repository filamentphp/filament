package filters

import (
	"context"
	"reflect"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// TextFilter compares a readable attribute to a scalar value.
type TextFilter struct {
	name          string
	attribute     string
	attributeCase filament.HasAttribute
}

var _ filament.ListFilter = (*TextFilter)(nil)

// NewTextFilter filters the attribute with the same name by default.
func NewTextFilter(name string) *TextFilter {
	return &TextFilter{name: name, attribute: name}
}

// NewTextFilterFromAttribute filters the case's attribute and keeps the case.
func NewTextFilterFromAttribute(attributeCase filament.HasAttribute) *TextFilter {
	filter := NewTextFilter(attributeCase.Attribute().Name())
	filter.attributeCase = attributeCase

	return filter
}

// AttributeCase returns the case the filter was built from, or nil for a
// filter made with a name.
func (f *TextFilter) AttributeCase() filament.HasAttribute { return f.attributeCase }

// Name returns the key callers pass in [filament.ListOptions.Filters].
func (f *TextFilter) Name() string { return f.name }

// Attribute changes which column this filter compares.
func (f *TextFilter) Attribute(column string) *TextFilter {
	f.attribute = column

	return f
}

// WithoutAttribute restores the attribute with the filter's name.
func (f *TextFilter) WithoutAttribute() *TextFilter {
	return f.Attribute(f.name)
}

// Column returns the attribute to compare.
func (f *TextFilter) Column() string { return f.attribute }

// ResolveValue accepts strings, numbers and booleans.
func (f *TextFilter) ResolveValue(_ context.Context, value any) (any, error) {
	kind := reflect.ValueOf(value).Kind()
	if keys.IsScalar(kind) || kind == reflect.Bool || kind == reflect.Float32 || kind == reflect.Float64 {
		return value, nil
	}

	return nil, filament.InvalidSelection("filters." + f.name)
}

// ForTable returns the context for ResolveValue and the filter's local input.
func (f *TextFilter) ForTable(ctx context.Context) (context.Context, filament.Field, error) {
	return ctx, forms.NewTextInput(f.name), nil
}

// Clone returns a copy for a list to customize.
func (f *TextFilter) Clone() filament.ListFilter { return new(*f) }
