package infolists

import (
	"encoding/json"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// IconEntry displays a value or a list of values as status icons.
type IconEntry struct {
	listEntry[*IconEntry]

	boolean       *filament.Prop[bool]
	whenTrue      booleanIcon
	whenFalse     booleanIcon
	size          filament.Prop[filament.IconSize]
	serverDefault bool
}

type booleanIcon struct {
	icon        filament.Prop[string]
	withoutIcon bool
	color       filament.Prop[filament.Color]
}

var _ filament.EntryStateNormalizer = (*IconEntry)(nil)

// NewIconEntry uses name as the lookup path and the source of the default label.
func NewIconEntry(name string) *IconEntry {
	entry := &IconEntry{}
	entry.listEntry = newListEntry(entry, name)

	return entry
}

// NewIconEntryFromAttribute uses the attribute's name, label and enum choices.
func NewIconEntryFromAttribute(attributeCase filament.HasAttribute) *IconEntry {
	return filament.FromAttribute(attributeCase, NewIconEntry)
}

// Default replaces a missing value. Lists and enum defaults need server presentation.
func (e *IconEntry) Default(value any) *IconEntry {
	kind := reflect.ValueOf(value).Kind()
	e.serverDefault = kind == reflect.Array || kind == reflect.Slice || kind == reflect.Pointer || enums.Recognizes(value)

	return e.EntryBase.Default(value)
}

// Size sets each icon's size. The browser defaults to [filament.IconSizeLarge].
func (e *IconEntry) Size[V filament.IconSize | func(ctx *filament.Context) (filament.IconSize, error) | filament.Expression[filament.IconSize]](size V) *IconEntry {
	e.size = filament.NewProp[filament.IconSize](size)

	return e
}

// Boolean displays a check or a cross by default. Without an explicit setting,
// only bool and nullable bool model attributes enable it.
func (e *IconEntry) Boolean[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *IconEntry {
	e.boolean = new(filament.NewProp[bool](condition))

	return e
}

// TrueIcon enables boolean mode and replaces the check icon.
func (e *IconEntry) TrueIcon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *IconEntry {
	e.whenTrue.icon, e.whenTrue.withoutIcon = filament.NewProp[string](icon), false

	return e.Boolean(true)
}

// WithoutTrueIcon enables boolean mode and hides the check icon.
func (e *IconEntry) WithoutTrueIcon() *IconEntry {
	e.whenTrue.icon, e.whenTrue.withoutIcon = filament.Prop[string]{}, true

	return e.Boolean(true)
}

// FalseIcon enables boolean mode and replaces the cross icon.
func (e *IconEntry) FalseIcon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *IconEntry {
	e.whenFalse.icon, e.whenFalse.withoutIcon = filament.NewProp[string](icon), false

	return e.Boolean(true)
}

// WithoutFalseIcon enables boolean mode and hides the cross icon.
func (e *IconEntry) WithoutFalseIcon() *IconEntry {
	e.whenFalse.icon, e.whenFalse.withoutIcon = filament.Prop[string]{}, true

	return e.Boolean(true)
}

// TrueColor enables boolean mode and replaces the success color.
func (e *IconEntry) TrueColor[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *IconEntry {
	e.whenTrue.color = filament.NewProp[filament.Color](color)

	return e.Boolean(true)
}

// WithoutTrueColor restores the default boolean success color.
func (e *IconEntry) WithoutTrueColor() *IconEntry { return e.TrueColor(filament.Color("")) }

// FalseColor enables boolean mode and replaces the danger color.
func (e *IconEntry) FalseColor[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *IconEntry {
	e.whenFalse.color = filament.NewProp[filament.Color](color)

	return e.Boolean(true)
}

// WithoutFalseColor restores the default boolean danger color.
func (e *IconEntry) WithoutFalseColor() *IconEntry { return e.FalseColor(filament.Color("")) }

// Node returns the entry's type.
func (e *IconEntry) Node() filament.Node { return filament.Node{Type: "icon-entry"} }

// LocalItemSupport lets a repeater preview icons without running server callbacks.
func (e *IconEntry) LocalItemSupport() filament.LocalItemSupport {
	if e.HasEntryCallbacks() || !e.DisplaysStateInBrowser() || e.boolean != nil && filament.HasCallbacks(*e.boolean) || filament.HasCallbacks(
		e.style.Icon, e.style.Color, e.size, e.wrap, e.listWithLineBreaks,
		e.whenTrue.icon, e.whenFalse.icon, e.whenTrue.color, e.whenFalse.color,
	) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: e}
}

// DisplaysStateInBrowser reports whether a state expression can include the default.
func (e *IconEntry) DisplaysStateInBrowser() bool { return !e.serverDefault }

// NormalizeEntryState keeps false and zero but skips blank statuses.
func (e *IconEntry) NormalizeEntryState(_ *filament.Context, state any) (any, error) {
	return normalizeList(state, func(item any) (any, error) {
		if flag, ok := item.(*bool); ok {
			if flag == nil {
				return nil, nil
			}

			return *flag, nil
		}

		return e.normalizeScalar(item)
	})
}

// Render returns the entry with the presentation of each status.
func (e *IconEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	props["wrap"], props["listWithLineBreaks"] = e.wrap, e.listWithLineBreaks
	options := e.displayOptions(ctx)
	boolean := e.boolean
	if boolean == nil {
		boolean = new(filament.NewProp[bool](e.EntryAttributeType(ctx) == reflect.TypeFor[bool]()))
	}

	state := ctx.EntryState()
	if list, ok := state.([]any); ok {
		props["state"], props["url"], props["tooltip"] = nil, nil, nil
		delete(props, "emptyTooltip")
		items := make([]map[string]any, len(list))
		for index, item := range list {
			if items[index], err = e.listItem(e.EntryValueContext(ctx, item), item, options, *boolean); err != nil {
				return filament.Node{}, err
			}
		}
		props["items"] = items
	} else {
		if slices.ContainsFunc(options, enums.IsOption) {
			// A new stored key needs its label and style resolved on the server.
			if props["state"], err = e.EntryWireState(state); err != nil {
				return filament.Node{}, err
			}
		}
		if err := e.itemProps(ctx, props, state, options, *boolean); err != nil {
			return filament.Node{}, err
		}
	}

	return filament.Node{Type: "icon-entry", Props: props}, nil
}

func (e *IconEntry) listItem(ctx *filament.Context, state any, options []filament.SelectOption, boolean filament.Prop[bool]) (map[string]any, error) {
	value, err := e.EntryWireState(state)
	if err != nil {
		return nil, err
	}
	url, tooltip, err := e.EntryLink(ctx)
	if err != nil {
		return nil, err
	}
	props := map[string]any{"state": value, "url": wire.TextOrNull(url), "tooltip": wire.TextOrNull(tooltip)}
	if err := e.itemProps(ctx, props, state, options, boolean); err != nil {
		return nil, err
	}
	// Only top-level props can carry browser expressions.
	prepared, err := filament.PrepareProps(ctx, props)
	if err != nil {
		return nil, err
	}

	return prepared["props"].(map[string]any), nil
}

func (e *IconEntry) itemProps(ctx *filament.Context, props map[string]any, state any, options []filament.SelectOption, boolean filament.Prop[bool]) error {
	value, label := enums.Resolve(ctx, state, options)
	if label != "" {
		props["state"] = label
	}
	_, live := props["state"].(filament.Prop[any])
	if state == nil && !live {
		if !filament.HasCallbacks(boolean) {
			props["boolean"] = boolean
		}
		props["tooltip"] = nil

		return nil
	}

	enabled, err := boolean.Resolve(ctx)
	if err != nil {
		return err
	}
	props["boolean"] = filament.ResolvedProp(enabled, boolean)
	color, icon, err := e.styleProps(ctx, props, value, "icon entry")
	if err != nil {
		return err
	}
	props["size"], err = filament.IconSizeProp(ctx, e.size, "entry",
		filament.IconSizeExtraSmall, filament.IconSizeSmall, filament.IconSizeMedium,
		filament.IconSizeLarge, filament.IconSizeExtraLarge, filament.IconSizeTwoExtraLarge)
	if err != nil || !enabled && fields.PropExpression(boolean) == nil {
		return err
	}

	// Only a state expression can switch the selected branch in the browser.
	yes := live || iconTruthy(props["state"])
	for _, branch := range []struct {
		name     string
		selected bool
		settings booleanIcon
	}{{"true", yes, e.whenTrue}, {"false", !yes, e.whenFalse}} {
		if !live && !branch.selected {
			continue
		}
		if strings.TrimSpace(icon) == "" || fields.PropExpression(e.style.Icon) != nil {
			if branch.settings.withoutIcon {
				props[branch.name+"Icon"] = false
			} else if setting, err := styleFallback(ctx, branch.settings.icon, nil, "icon entry"); err != nil {
				return err
			} else if _, err := optional(ctx, props, branch.name+"Icon", setting, ""); err != nil {
				return err
			}
		}
		if color == "" || fields.PropExpression(e.style.Color) != nil {
			setting, err := styleFallback(ctx, branch.settings.color, nil, "icon entry")
			if err != nil {
				return err
			}
			if err := optionalColor(ctx, props, branch.name+"Color", setting, "icon entry"); err != nil {
				return err
			}
		}
	}

	return nil
}

func iconTruthy(value any) bool {
	if number, ok := value.(json.Number); ok {
		parsed, _ := number.Float64()

		return parsed != 0
	}

	return value != "0" && !reflect.ValueOf(value).IsZero()
}
