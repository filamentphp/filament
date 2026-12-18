package filament

import (
	"context"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
)

// ListFilter compares a readable attribute on a [RecordList] with a caller's value.
type ListFilter interface {
	// Name is the key callers pass in [ListOptions.Filters].
	Name() string
	// Column identifies the attribute that must be readable before resolving a value.
	Column() string
	// ResolveValue returns the value to compare or an error if it isn't permitted.
	ResolveValue(ctx context.Context, value any) (any, error)
	// Clone returns a copy of the same concrete type for lists to amend.
	Clone() ListFilter
}

// The override can reject a value, but the source comparison determines its
// native database value. Both comparisons receive the original input.
type restrictedFilter struct {
	ListFilter
	override ListFilter
}

func (f restrictedFilter) ResolveValue(ctx context.Context, value any) (any, error) {
	ctx = fields.ShareSelectFilterOptions(ctx, f.ListFilter, f.override)
	if _, err := f.override.ResolveValue(ctx, value); err != nil {
		return nil, err
	}

	return f.ListFilter.ResolveValue(ctx, value)
}
