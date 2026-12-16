// Package slots lets built-in components configure their named slots.
package slots

// Without removes the slot called name from component, which embeds
// filament.ComponentBase. Package filament sets it.
var Without func(component any, name string)

// SmallTriggers gives a slot small default triggers for actions and groups.
var SmallTriggers func(component any, name string)

// BindLabel ties the visibility of the two label slots to their owner's label.
var BindLabel func(component, label any)

// AddActions appends an action setting to a field's affix slot.
var AddActions func(field any, name string, setting any)

// SetSuffixActions registers the built-in actions for startup checks and
// resolves the available actions after user suffix actions on each request.
var SetSuffixActions func(field, declared, resolve any)

// AppendEntryActions adds components if the entry already has this affix slot.
var AppendEntryActions func(entry any, name string, setting any) bool
