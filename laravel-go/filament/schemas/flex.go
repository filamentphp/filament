package schemas

import "github.com/filamentphp/filament-laravel-go"

// Flex arranges its schema in a flexible row from a breakpoint.
type Flex = filament.FlexComponent

// NewFlex takes the same content as [filament.ComponentBase.Schema].
func NewFlex[V filament.SchemaContent](schema V) *Flex { return filament.NewFlex(schema) }
