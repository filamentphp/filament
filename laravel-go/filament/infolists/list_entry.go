package infolists

import (
	"reflect"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// A list entry accepts a scalar or a list of independently presented values.
type listEntry[Self any] struct {
	filament.EntryBase[Self]

	owner         Self
	wrap          filament.Prop[bool]
	serverDefault bool
}

// Only text and icon entries support styles and line breaks.
type styledListEntry[Self any] struct {
	listEntry[Self]

	style              enums.Style
	listWithLineBreaks filament.Prop[bool]
}

func newListEntry[Self any](owner Self, name string) listEntry[Self] {
	return listEntry[Self]{EntryBase: filament.NewEntryBase(owner, name), owner: owner, wrap: filament.NewProp[bool](true)}
}

// Default replaces a missing value. Lists and enum defaults need server presentation.
func (e *listEntry[Self]) Default(value any) Self {
	kind := reflect.ValueOf(value).Kind()
	e.serverDefault = kind == reflect.Array || kind == reflect.Slice || kind == reflect.Pointer || enums.Recognizes(value)

	return e.EntryBase.Default(value)
}

// DisplaysStateInBrowser reports whether a state expression can include the default.
func (e *listEntry[Self]) DisplaysStateInBrowser() bool { return !e.serverDefault }

// Wrap sets whether the content wraps, true by default.
func (e *listEntry[Self]) Wrap[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](wrap V) Self {
	e.wrap = filament.NewProp[bool](wrap)

	return e.owner
}

// Color sets the color. For a list, the callback runs for each item.
func (e *styledListEntry[Self]) Color[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) Self {
	e.style.Color, e.style.WithoutColor = filament.NewProp[filament.Color](color), false

	return e.owner
}

// WithoutColor suppresses the enum's color.
func (e *styledListEntry[Self]) WithoutColor() Self {
	e.style.Color, e.style.WithoutColor = filament.Prop[filament.Color]{}, true

	return e.owner
}

// Icon sets the icon. For a list, the callback runs for each item.
func (e *styledListEntry[Self]) Icon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) Self {
	e.style.Icon, e.style.WithoutIcon = filament.NewProp[string](icon), false

	return e.owner
}

// WithoutIcon suppresses the enum's icon.
func (e *styledListEntry[Self]) WithoutIcon() Self {
	e.style.Icon, e.style.WithoutIcon = filament.Prop[string]{}, true

	return e.owner
}

// ListWithLineBreaks puts each item of a list on its own line.
func (e *styledListEntry[Self]) ListWithLineBreaks[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](lineBreaks V) Self {
	e.listWithLineBreaks = filament.NewProp[bool](lineBreaks)

	return e.owner
}

func (e *styledListEntry[Self]) displayOptions(ctx *filament.Context) []filament.SelectOption {
	if attribute := e.AttributeCase(); attribute != nil {
		return fields.DisplayOptions(attribute.Attribute(), ctx.SubjectType()).([]filament.SelectOption)
	}

	return nil
}

func (e *styledListEntry[Self]) styleProps(ctx *filament.Context, props map[string]any, value any, component string) (filament.Color, string, error) {
	var defaultColor func() filament.Color
	if source, ok := value.(filament.HasColor); ok {
		defaultColor = source.Color
	}
	var defaultIcon func() string
	if source, ok := value.(filament.HasIcon); ok {
		defaultIcon = source.Icon
	}

	style := e.style
	var err error
	if style.Color, err = styleFallback(ctx, style.Color, defaultColor, component); err != nil {
		return "", "", err
	}
	if style.Icon, err = styleFallback(ctx, style.Icon, defaultIcon, component); err != nil {
		return "", "", err
	}
	color, icon, err := style.Resolve(ctx, value, component)
	if err != nil {
		return "", "", err
	}
	props["color"] = filament.OptionalProp(color, style.Color, "")
	props["icon"] = filament.OptionalProp(icon, style.Icon, "")

	return color, icon, nil
}

// The browser applies its defaults to null, not to an empty expression result.
func styleFallback[T ~string](ctx *filament.Context, setting filament.Prop[T], fallback func() T, component string) (filament.Prop[T], error) {
	expression, ok := fields.PropExpression(setting).(filament.Expression[T])
	if !ok {
		return setting, nil
	}
	err := fields.MapExpressionResults(&expression, func(result any) (any, error) {
		value := result.(T)
		if value == "" && fallback != nil {
			value = fallback()
		}
		if color, ok := any(value).(filament.Color); ok {
			if err := validateColor(ctx, color, component); err != nil {
				return nil, err
			}
		}

		return wire.TextOrNull(string(value)), nil
	})

	return filament.NewProp[T](expression), err
}

func normalizeList(state any, keepEmpty bool, normalizeItem func(any) (any, error)) (any, error) {
	list := reflect.ValueOf(state)
	if list.Kind() != reflect.Slice && list.Kind() != reflect.Array {
		return normalizeItem(state)
	}
	items := make([]any, 0, list.Len())
	for index := range list.Len() {
		item, err := normalizeItem(list.Index(index).Interface())
		if err != nil {
			return nil, err
		}
		if keepEmpty || item != nil {
			items = append(items, item)
		}
	}
	if len(items) == 0 {
		return nil, nil
	}

	return items, nil
}

func (e *listEntry[Self]) normalizeScalar(state any) (any, error) {
	state = enums.Indirect(state)
	if scalar, err := e.EntryWireState(state); scalar == nil || err != nil {
		return nil, err
	}

	return state, nil
}

// Only top-level props can carry browser expressions.
func prepareListItem(ctx *filament.Context, props map[string]any) (map[string]any, error) {
	prepared, err := filament.PrepareProps(ctx, props)
	if err != nil {
		return nil, err
	}

	return prepared["props"].(map[string]any), nil
}

// optional resolves setting into props, left out at the browser's default.
func optional[T comparable](ctx *filament.Context, props map[string]any, name string, setting filament.Prop[T], fallback T) (T, error) {
	value, err := setting.Resolve(ctx)
	if err != nil {
		return value, err
	}
	props[name] = filament.OptionalProp(value, setting, fallback)

	return value, nil
}

func optionalColor(ctx *filament.Context, props map[string]any, name string, setting filament.Prop[filament.Color], component string) error {
	color, err := optional(ctx, props, name, setting, "")
	if err != nil {
		return err
	}

	return validateColor(ctx, color, component)
}

func validateColor(ctx *filament.Context, color filament.Color, component string) error {
	if color == "" {
		return nil
	}
	_, err := filament.ColorProp(ctx, filament.NewProp[filament.Color](color), component)

	return err
}
