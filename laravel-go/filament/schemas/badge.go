package schemas

import "github.com/filamentphp/filament-laravel-go"

// Badge draws a trigger as a tinted badge.
type Badge = filament.Badge

// NewBadge returns a trigger drawn as a badge.
func NewBadge() *Badge { return &Badge{} }
