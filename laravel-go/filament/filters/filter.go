// Package filters defines the comparisons callers may request on a resource list.
package filters

import (
	"context"
	"errors"
	"reflect"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// Filter compares a readable attribute to a scalar value.
type Filter struct {
	name      string
	attribute string
}

var _ filament.ListFilter = (*Filter)(nil)

// NewFilter filters the attribute with the same name by default.
func NewFilter(name string) *Filter {
	return &Filter{name: name, attribute: name}
}

// Name returns the key callers pass in [filament.ListOptions.Filters].
func (f *Filter) Name() string { return f.name }

// Attribute changes which column this filter compares.
func (f *Filter) Attribute(column string) *Filter {
	f.attribute = column

	return f
}

// WithoutAttribute restores the attribute with the filter's name.
func (f *Filter) WithoutAttribute() *Filter {
	return f.Attribute(f.name)
}

// Column returns the attribute to compare.
func (f *Filter) Column() string { return f.attribute }

// ResolveValue accepts strings, numbers and booleans.
func (f *Filter) ResolveValue(_ context.Context, value any) (any, error) {
	kind := reflect.ValueOf(value).Kind()
	if keys.IsScalar(kind) || kind == reflect.Bool || kind == reflect.Float32 || kind == reflect.Float64 {
		return value, nil
	}

	return nil, errors.New("filament: invalid filter")
}

// Clone returns a copy for a named list to customize.
func (f *Filter) Clone() filament.ListFilter { return new(*f) }
