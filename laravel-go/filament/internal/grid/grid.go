// Package grid resolves the item layout shared by repeaters and repeatable entries.
package grid

import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
)

// Setting checks fixed columns immediately and validates callback results on each request.
func Setting[V int | filament.Columns | func(ctx *filament.Context) (filament.Columns, error)](columns V) filament.Prop[filament.Columns] {
	switch columns := any(columns).(type) {
	case int:
		return filament.NewProp[filament.Columns](filament.NewColumns(columns))
	case filament.Columns:
		return filament.NewProp[filament.Columns](filament.NewColumns(columns))
	case func(*filament.Context) (filament.Columns, error):
		if columns == nil {
			panic("filament: a grid callback cannot be nil")
		}

		return filament.NewProp[filament.Columns](func(ctx *filament.Context) (filament.Columns, error) {
			resolved, err := columns(ctx)
			if err != nil {
				return nil, err
			}

			return checkedColumns(resolved)
		})
	}

	panic("filament: invalid grid setting")
}

// checkedColumns reports invalid counts and breakpoints as an error instead
// of panicking during the request.
func checkedColumns(columns filament.Columns) (checked filament.Columns, err error) {
	if len(columns) == 0 {
		return nil, nil
	}
	defer func() {
		if recovered := recover(); recovered != nil {
			err = fmt.Errorf("%v", recovered)
		}
	}()

	return filament.NewColumns(columns), nil
}
