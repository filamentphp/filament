package filament

import (
	"fmt"
	"maps"
	"regexp"
	"slices"
)

// dropdownPlacements are the sides and alignments a dropdown can open at.
var dropdownPlacements = []string{
	"top", "top-start", "top-end", "right", "right-start", "right-end",
	"bottom", "bottom-start", "bottom-end", "left", "left-start", "left-end", "auto",
}

var widths = []Width{
	WidthThreeExtraSmall, WidthTwoExtraSmall, WidthExtraSmall, WidthSmall, WidthMedium, WidthLarge,
	WidthExtraLarge, WidthTwoExtraLarge, WidthThreeExtraLarge, WidthFourExtraLarge, WidthFiveExtraLarge,
	WidthSixExtraLarge, WidthSevenExtraLarge, WidthNone, WidthFull, WidthMinContent, WidthMaxContent,
	WidthFitContent, WidthProse, WidthContainer, WidthScreenSmall, WidthScreenMedium, WidthScreenLarge,
	WidthScreenExtraLarge, WidthScreenTwoExtraLarge, WidthScreen,
}

// The max height reaches a style property, so only a single CSS length passes.
var cssLength = regexp.MustCompile(`^\d+(\.\d+)?(px|rem|em|vh|dvh|svh|lvh|%)$`)

// Dropdown is how a dropdown opens from its trigger: where, how wide and how
// tall. An action group opens its actions in one. schemas.NewDropdown() makes
// one.
type Dropdown struct {
	options         actionOptions
	maxHeight       *Prop[string]
	extraAttributes []Prop[map[string]string]
}

// Placement opens the dropdown at a side, with an optional -start or -end
// alignment, such as "bottom-end".
func (d *Dropdown) Placement[V textSetting](placement V) *Dropdown {
	d.options.set("dropdownPlacement", actionChoice[string]{NewProp[string](placement), dropdownPlacements})
	return d
}

// AutoPlacement opens the dropdown on the side with more room.
func (d *Dropdown) AutoPlacement() *Dropdown { return d.Placement("auto") }

// Width sets the dropdown's maximum width.
func (d *Dropdown) Width[V Width | func(ctx *Context) (Width, error) | Expression[Width]](width V) *Dropdown {
	d.options.set("dropdownWidth", actionChoice[Width]{NewProp[Width](width), widths})
	return d
}

// Offset sets the gap between the trigger and the dropdown in pixels.
func (d *Dropdown) Offset[V int | func(ctx *Context) (int, error)](offset V) *Dropdown {
	d.options.set("dropdownOffset", NewProp[int](offset))
	return d
}

// MaxHeight limits the dropdown's height to one CSS length, such as "20rem",
// after which its content scrolls. Rendering fails for anything else; a
// callback returning "" leaves it unlimited.
func (d *Dropdown) MaxHeight[V string | func(ctx *Context) (string, error)](height V) *Dropdown {
	d.maxHeight = new(NewProp[string](height))
	return d
}

// ExtraAttributes replaces the additional attributes of the dropdown menu,
// from the UI's allowlist: a map, or a callback that works them out from ctx.
func (d *Dropdown) ExtraAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) *Dropdown {
	d.extraAttributes = []Prop[map[string]string]{attributeSetting(attributes)}
	return d
}

// MergeExtraAttributes adds to the earlier dropdown attributes. A later class
// joins an earlier one, and other names replace earlier values.
func (d *Dropdown) MergeExtraAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) *Dropdown {
	d.extraAttributes = append(slices.Clip(d.extraAttributes), attributeSetting(attributes))
	return d
}

// clone copies a dropdown that several groups and requests can share.
func (d *Dropdown) clone() *Dropdown {
	clone := *d
	clone.options = maps.Clone(d.options)
	clone.extraAttributes = slices.Clip(d.extraAttributes)

	return &clone
}

// props adds the dropdown's settings to an action group's props, flat.
func (d *Dropdown) props(ctx *Context, props map[string]any) error {
	maps.Copy(props, d.options)
	if d.maxHeight != nil {
		height, err := d.maxHeight.Resolve(ctx)
		if err != nil {
			return err
		}
		if height != "" && !cssLength.MatchString(height) {
			return fmt.Errorf("filament: unsupported dropdown max height %q", height)
		}
		if height != "" {
			props["dropdownMaxHeight"] = height
		}
	}
	if len(d.extraAttributes) > 0 {
		attributes, err := resolveAttributes(ctx, d.extraAttributes)
		if err != nil {
			return err
		}
		if attributes != nil {
			props["extraDropdownAttributes"] = attributes
		}
	}

	return nil
}
