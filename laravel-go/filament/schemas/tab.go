package schemas

import "github.com/filamentphp/filament-laravel-go"

// Tab is one panel inside a group of tabs.
type Tab = filament.Tab

// NewTab returns a panel with an optional label. Set Key for a dynamic or absent label.
func NewTab(label ...string) *Tab { return filament.NewTab(label...) }
