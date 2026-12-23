package filament

import (
	"context"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Indicator describes an applied filter or one of its fields.
type Indicator struct {
	label, removeField func(context.Context) (string, error)
	removable          func(context.Context) (bool, error)
	color              func(context.Context) (Color, error)
}

// NewIndicator starts a removable filter indicator.
func NewIndicator[V string | func(context.Context) (string, error)](label V) *Indicator {
	return (&Indicator{}).Label(label).Removable(true).RemoveField("").Color(Color(""))
}

// Label replaces the displayed text.
func (i *Indicator) Label[V string | func(context.Context) (string, error)](label V) *Indicator {
	i.label = resourceSetting[string](label)
	return i
}

// Removable controls whether the indicator offers a remove button.
func (i *Indicator) Removable[V bool | func(context.Context) (bool, error)](condition V) *Indicator {
	i.removable = resourceSetting[bool](condition)
	return i
}

// RemoveField clears just this field instead of the entire filter.
func (i *Indicator) RemoveField[V string | func(context.Context) (string, error)](name V) *Indicator {
	i.removeField = resourceSetting[string](name)
	return i
}

// Color chooses the indicator's color.
func (i *Indicator) Color[V Color | func(context.Context) (Color, error)](color V) *Indicator {
	i.color = resourceSetting[Color](color)
	return i
}

func (i *Indicator) render(ctx context.Context, name string) (map[string]any, error) {
	label, err := i.label(ctx)
	if err != nil || blank(label) {
		return nil, err
	}
	removable, err := i.removable(ctx)
	if err != nil {
		return nil, err
	}
	field, err := i.removeField(ctx)
	if err != nil {
		return nil, err
	}
	color, err := i.color(ctx)
	if err != nil {
		return nil, err
	}

	return map[string]any{"filter": name, "label": label, "removable": removable, "removeField": wire.TextOrNull(field), "color": wire.TextOrNull(string(color))}, nil
}
