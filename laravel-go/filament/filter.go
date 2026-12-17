package filament

import "context"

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
