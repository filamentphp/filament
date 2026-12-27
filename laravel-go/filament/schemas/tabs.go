package schemas

import "github.com/filamentphp/filament-laravel-go"

// Tabs shows one of its child tabs at a time.
type Tabs = filament.Tabs

// NewTabs returns a horizontal group with an optional accessible label.
func NewTabs(label ...string) *Tabs { return filament.NewTabs(label...) }
