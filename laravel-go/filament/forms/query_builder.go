package forms

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
)

func init() {
	fields.NewQueryBuilderField = func(settings fields.QueryBuilderField) any {
		hidden, conditional := settings.Hidden.(filament.Expression[bool])
		switch {
		case settings.Options != nil:
			field := NewSelect(settings.Name).Label(settings.Label).Options(settings.Options).Required(settings.Required)
			if settings.Default != "" {
				field.Default(settings.Default).SelectablePlaceholder(false)
			}
			if settings.ColumnSpanFull {
				field.ColumnSpanFull()
			}
			if conditional {
				field.Hidden(hidden)
			}

			return field
		case settings.Time:
			field := NewDateTimePicker(settings.Name).Timezone(settings.Timezone).Label(settings.Label).Required(settings.Required)
			if conditional {
				field.Hidden(hidden)
			}

			return field
		default:
			field := NewDatePicker(settings.Name).Label(settings.Label).Required(settings.Required)
			if conditional {
				field.Hidden(hidden)
			}

			return field
		}
	}
}
