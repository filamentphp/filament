package schemas

import "github.com/filamentphp/filament-laravel-go"

// DropdownItem draws a trigger inside an action group's menu.
type DropdownItem = filament.DropdownItem

// NewDropdownItem returns a trigger drawn as an item in a dropdown menu, for
// an action inside an action group's dropdown.
func NewDropdownItem() *DropdownItem { return &DropdownItem{} }
