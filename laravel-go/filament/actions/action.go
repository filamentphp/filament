// Package actions provides actions and action groups.
package actions

import "github.com/filamentphp/filament-laravel-go"

// Action connects a trigger to an operation or modal.
type Action = filament.Action

// NewAction uses its local key as the source of its default label.
func NewAction(key string) *Action {
	action := &Action{}
	action.ActionBase = filament.NewActionBase(action, key, NewAction)

	return action
}
