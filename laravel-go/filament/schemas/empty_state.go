package schemas

import "github.com/filamentphp/filament-laravel-go"

// EmptyState explains why a schema has no content and what the user can do next.
type EmptyState = filament.EmptyState

// NewEmptyState returns an empty state with the given [EmptyState.Heading].
func NewEmptyState[V filament.TextContent](heading V) *EmptyState {
	return filament.NewEmptyState(heading)
}
