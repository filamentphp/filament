// Package filters defines the conditions callers may request on a resource list.
package filters

import "github.com/filamentphp/filament-laravel-go"

// Filter applies a named condition when enabled.
type Filter = filament.Filter

// NewFilter starts an unchecked condition.
func NewFilter(name string) *Filter { return filament.NewFilter(name) }
