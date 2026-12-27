package schemas

import "github.com/filamentphp/filament-laravel-go"

// IconButton draws a trigger with an icon and an accessible label.
type IconButton = filament.IconButton

// NewIconButton returns a trigger that shows only its icon, with the label as
// its accessible name. It is the default for an action group, and an action
// needs an icon for it.
func NewIconButton() *IconButton { return &IconButton{} }
