package history

import (
	"context"
	"slices"

	store "github.com/filamentphp/filament-laravel-go/internal/history"
)

// Tracking selects the columns and writes to keep for a model.
type Tracking[T any] struct {
	fields, withoutValues []string
	condition             func(context.Context, *T) (bool, error)
}

// NewTracking starts with no tracked fields.
func NewTracking[T any]() *Tracking[T] { return &Tracking[T]{} }

// Fields replaces the columns whose values should be kept.
func (t *Tracking[T]) Fields(fields ...string) *Tracking[T] {
	t.fields = slices.Clone(fields)

	return t
}

// WithoutValues tracks changes to these columns without storing either value.
func (t *Tracking[T]) WithoutValues(fields ...string) *Tracking[T] {
	t.withoutValues = slices.Clone(fields)

	return t
}

// When restricts which writes produce history entries.
func (t *Tracking[T]) When(condition func(context.Context, *T) (bool, error)) *Tracking[T] {
	t.condition = condition

	return t
}

// GetFields returns each tracked column once in declaration order.
func (t *Tracking[T]) GetFields() []string {
	var fields []string
	for _, name := range slices.Concat(t.fields, t.withoutValues) {
		if !slices.Contains(fields, name) {
			fields = append(fields, name)
		}
	}

	return fields
}

// GetFieldsWithoutValues returns the columns tracked by name only.
func (t *Tracking[T]) GetFieldsWithoutValues() []string { return slices.Clone(t.withoutValues) }

func (t *Tracking[T]) hasCondition() bool { return t.condition != nil }

func init() {
	store.HasCondition = func(tracking store.Fields) bool {
		conditional, ok := tracking.(interface{ hasCondition() bool })

		return ok && conditional.hasCondition()
	}
}

// ShouldTrack evaluates the condition against the model at write time.
func (t *Tracking[T]) ShouldTrack(ctx context.Context, record *T) (bool, error) {
	if t.condition == nil {
		return true, nil
	}

	return t.condition(ctx, record)
}
