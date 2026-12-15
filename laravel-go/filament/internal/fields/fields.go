// Package fields lets the forms package reach field behaviour that isn't part
// of the public API.
package fields

import "context"

// SiblingRepeaterItemStates returns field's value in each other item of the
// repeater around it, keyed by the field's state path in that item, which
// Context.Set takes with a leading "/". Package filament sets it.
var SiblingRepeaterItemStates func(ctx context.Context, field any) map[string]any

// DistinctWhen adds field's distinct rule, which applies while condition, a
// filament.Prop[bool], holds. Package filament sets it.
var DistinctWhen func(field any, condition any)
