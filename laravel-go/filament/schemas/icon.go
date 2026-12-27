package schemas

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Icon shows a standalone icon without an action or form value.
type Icon struct {
	filament.ComponentBase[*Icon]

	icon    filament.Prop[string]
	color   filament.Prop[filament.Color]
	size    *filament.Prop[filament.IconSize]
	tooltip *filament.Prop[string]
}

// NewIcon returns an icon with the given [Icon.Icon] name.
func NewIcon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *Icon {
	component := &Icon{color: filament.NewProp[filament.Color](filament.ColorPrimary)}
	component.ComponentBase = filament.NewLeafComponentBase(component, "icon")

	return component.Icon(icon)
}

// Icon sets an icon name, such as a Heroicon constant, a callback or an expression.
// An empty name hides the icon.
func (i *Icon) Icon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *Icon {
	i.icon = filament.NewProp[string](icon)

	return i
}

// Color sets the icon's color. Defaults to [filament.ColorPrimary].
func (i *Icon) Color[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *Icon {
	i.color = filament.NewProp[filament.Color](color)

	return i
}

// Size sets the icon's size. Defaults to [filament.IconSizeMedium].
func (i *Icon) Size[V filament.IconSize | func(ctx *filament.Context) (filament.IconSize, error) | filament.Expression[filament.IconSize]](size V) *Icon {
	setting := filament.NewProp[filament.IconSize](size)
	i.size = &setting

	return i
}

// Tooltip sets the text shown on hover and focus. It names the icon unless it already has a label.
func (i *Icon) Tooltip[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](tooltip V) *Icon {
	setting := filament.NewProp[string](tooltip)
	i.tooltip = &setting

	return i
}

// Node returns the icon's type.
func (i *Icon) Node() filament.Node {
	return filament.Node{Type: "icon"}
}

// Render returns the icon for the request and the form's state in ctx.
func (i *Icon) Render(ctx *filament.Context) (filament.Node, error) {
	color, err := filament.ColorProp(ctx, i.color, "icon")
	if err != nil {
		return filament.Node{}, err
	}

	props := map[string]any{"color": color}
	if icon, isFixed := i.icon.Value(); !isFixed || icon != "" {
		props["icon"] = filament.MapProp(i.icon, wire.TextOrNull)
	}
	if i.size != nil {
		size, err := filament.IconSizeProp(ctx, *i.size, "standalone",
			filament.IconSizeExtraSmall, filament.IconSizeSmall, filament.IconSizeMedium,
			filament.IconSizeLarge, filament.IconSizeExtraLarge, filament.IconSizeTwoExtraLarge)
		if err != nil {
			return filament.Node{}, err
		}
		props["size"] = size
	}
	if i.tooltip != nil {
		props["tooltip"] = *i.tooltip
	}

	return filament.Node{Type: "icon", Props: props}, nil
}
