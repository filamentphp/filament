package schemas

import "github.com/filamentphp/filament-laravel-go"

// Dropdown configures the menu opened by an action group.
type Dropdown = filament.Dropdown

// NewDropdown returns how a dropdown opens from its trigger, to pass to an
// action group's Dropdown.
func NewDropdown() *Dropdown { return &Dropdown{} }
