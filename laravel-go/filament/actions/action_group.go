package actions

import "github.com/filamentphp/filament-laravel-go"

// ActionGroup namespaces a schema of actions and nested action groups.
type ActionGroup struct {
	filament.ActionGroupBase[*ActionGroup]
}

// NewActionGroup uses the required local key as the source of the default label.
func NewActionGroup(key string) *ActionGroup {
	group := &ActionGroup{}
	group.ActionGroupBase = filament.NewActionGroupBase(group, key)

	return group
}
