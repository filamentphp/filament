package schemas

import "github.com/filamentphp/filament-laravel-go"

// Wizard groups steps in one form, validating each before advancing.
type Wizard = filament.Wizard

// NewWizard accepts steps or a callback that builds them from the draft.
func NewWizard[V []*Step | func(*filament.Context) ([]*Step, error)](steps V) *Wizard {
	return filament.NewWizard(steps)
}
