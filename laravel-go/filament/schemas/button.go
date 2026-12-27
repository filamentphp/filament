package schemas

import "github.com/filamentphp/filament-laravel-go"

// Button draws a trigger as a button.
type Button = filament.Button

// NewButton returns a trigger drawn as a button, the default for an action,
// to pass to an action's or action group's Trigger.
func NewButton() *Button { return &Button{} }
