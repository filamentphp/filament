package tables

import "github.com/filamentphp/filament-laravel-go"

// Filters places some or all of a table's filter controls together.
type Filters = filament.TableFilters

// NewFilters displays the named filters inline. Omit the names for all filters
// not named in another placement.
func NewFilters(names ...string) *Filters { return filament.NewTableFilters(names...) }
