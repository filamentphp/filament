// Package fields shares field behaviour that isn't part of the public API.
package fields

import "context"

// SelectFilterValues returns the enabled option keys in declaration order,
// or nil for other filters. Package filters sets it when imported.
var SelectFilterValues = func(context.Context, any) ([]string, error) { return nil, nil }

// ShareSelectFilterOptions resolves a loader shared by a list and its API
// override only once. Package filters sets it when imported.
var ShareSelectFilterOptions = func(ctx context.Context, source, override any) context.Context { return ctx }

// SiblingRepeaterItemStates returns field's value in each other item of the
// repeater around it, keyed by the field's state path in that item, which
// Context.Set takes with a leading "/". Package filament sets it.
var SiblingRepeaterItemStates func(ctx context.Context, field any) map[string]any

// DistinctWhen adds field's distinct rule, which applies while condition, a
// filament.Prop[bool], holds. Package filament sets it.
var DistinctWhen func(field any, condition any)

// CollectionActionUsing binds configure to the built-in button of operation on
// collection, a field embedding filament.CollectionBase, or restores the
// default with a nil configure. label is a *filament.Prop[string] for add and
// addBetween, newAction makes the button's action, and configure returns a
// replacement component, or nil to keep the action. Package filament sets it.
var CollectionActionUsing func(collection any, operation string, label any, newAction func() any, configure func(ctx context.Context, action any) (any, error))

// CollectionGuards gives collection, a field embedding
// filament.CollectionBase, the checks its own methods make before deleting an
// item, in the item's *filament.Context, and reordering items, in the
// collection's, so saving its relationship applies them to the submitted
// items. Package filament sets it.
var CollectionGuards func(collection any, canDeleteItem func(itemContext context.Context) (bool, error), canReorderItems func(ctx context.Context) (bool, error))
