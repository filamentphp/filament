package schemas

import "github.com/filamentphp/filament-laravel-go"

// Action is a keyed button. Its presentation, operation and modal are independent.
type Action struct{ filament.ActionBase[*Action] }

// NewAction uses its local key as the source of its default label.
func NewAction(key string) *Action {
	action := &Action{}
	action.ActionBase = filament.NewActionBase(action, key, NewAction)

	return action
}
