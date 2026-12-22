package actions

import "github.com/filamentphp/filament-laravel-go"

// NewDeleteAction deletes the current resource record after confirmation.
func NewDeleteAction() *Action { return filament.NewDeleteAction() }
