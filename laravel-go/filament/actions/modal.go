package actions

import "github.com/filamentphp/filament-laravel-go"

// Modal presents an independently mounted schema as a dialog or slideover.
type Modal struct {
	filament.ModalBase[*Modal, *Action]
}

// NewModal defaults to a centered dialog that closes on successful submission.
func NewModal() *Modal {
	modal := &Modal{}
	modal.ModalBase = filament.NewModalBase(modal, NewAction)

	return modal
}
