package schemas

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

// Modal presents an independently mounted schema as a dialog or slideover.
type Modal = filament.Modal

// NewModal defaults to a centered dialog that closes on successful submission.
func NewModal() *Modal {
	modal := &Modal{}
	modal.ModalBase = filament.NewModalBase(modal, actions.NewAction)

	return modal
}
