package schemas

import "github.com/filamentphp/filament-laravel-go"

// SimpleHeader displays a heading with optional brand text and a schema below it.
type SimpleHeader = filament.SimpleHeader

// NewSimpleHeader returns a header with this heading.
func NewSimpleHeader[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](heading V) *SimpleHeader {
	return filament.NewSimpleHeader(heading)
}
