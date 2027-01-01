package actions

import "github.com/filamentphp/filament-laravel-go"

// NewReplicateAction copies the current record and saves the copy as a new record.
func NewReplicateAction() *Action { return filament.NewReplicateAction() }
