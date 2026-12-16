package schemas

import "github.com/filamentphp/filament-laravel-go/internal/dialog"

// Modal presents an independently mounted schema as a dialog or slideover.
type Modal = dialog.Modal

// NewModal defaults to a centered dialog that closes on successful submission.
func NewModal() *Modal { return dialog.NewModal() }
