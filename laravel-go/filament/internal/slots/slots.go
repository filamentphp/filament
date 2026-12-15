// Package slots lets the schemas package remove a component's named slot
// without making slot removal part of the public API.
package slots

// Without removes the slot called name from component, which embeds
// filament.ComponentBase. Package filament sets it.
var Without func(component any, name string)
