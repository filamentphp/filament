// Package dialog keeps the mutually dependent action and modal builders together:
// actions open modals, and modals build typed footer actions.
package dialog

import (
	"cmp"

	"github.com/filamentphp/filament-laravel-go"
)

// Action is a keyed button. Its presentation, operation and modal are independent.
type Action struct{ filament.ActionBase[*Action] }

// NewAction uses its local key as the source of its default label.
func NewAction(key string) *Action {
	action := &Action{}
	action.ActionBase = filament.NewActionBase(action, key, NewAction)

	return action
}

// WithoutModal clears the dialog without changing the action's schema, fill,
// operation or confirmation condition.
func (a *Action) WithoutModal() *Action { return a.WithoutSurface("modal") }

// Modal replaces the dialog, or immediately customizes a copy of the current
// or default dialog. Returning nil keeps that copy.
func (a *Action) Modal[V *Modal | func(*Modal) *Modal | func(*Modal)](modal V) *Action {
	if replacement, ok := any(modal).(*Modal); ok {
		return a.ActionBase.Modal(replacement)
	}

	current := &Modal{}
	current.ModalBase = filament.NewActionModalBase(current, &a.ActionBase)
	switch configure := any(modal).(type) {
	case func(*Modal) *Modal:
		current = cmp.Or(configure(current), current)
	case func(*Modal):
		configure(current)
	}

	return a.ActionBase.Modal(current)
}
