package schemas

import "github.com/filamentphp/filament-laravel-go"

// Step contains one wizard panel and its validation hooks.
type Step = filament.Step

// NewStep creates a wizard step with this label.
func NewStep(label string) *Step { return filament.NewStep(label) }
