package filament

import (
	"fmt"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// hintSettings is the hint beside a field's or an entry's label: its text,
// icon, tooltip, color and actions.
type hintSettings struct {
	hint            Prop[string]
	hintIcon        Prop[string]
	hintIconTooltip Prop[string]
	hintColor       Prop[Color]
	hintActions     []Prop[[]ActionGroupItem]
}

// hintBase gives fields and entries the hint setters. owner is the
// component, which the setters return. The settings stay shared when the
// base is copied into its component.
type hintBase[Self any] struct {
	*hintSettings

	owner Self
}

// Hint sets the text shown beside the label: a string, a callback that works
// it out from ctx, or an [Expression] the browser follows. An empty text
// shows none.
func (h *hintBase[Self]) Hint[V string | func(ctx *Context) (string, error) | Expression[string]](hint V) Self {
	h.hint = NewProp[string](hint)

	return h.owner
}

// HintIcon sets the icon shown beside the hint, such as
// [HeroiconOutlinedInformationCircle], as Hint takes it. An empty name shows
// none.
func (h *hintBase[Self]) HintIcon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) Self {
	h.hintIcon = NewProp[string](icon)

	return h.owner
}

// HintIconTooltip sets the tooltip of the hint's icon, as Hint takes it.
func (h *hintBase[Self]) HintIconTooltip[V string | func(ctx *Context) (string, error) | Expression[string]](tooltip V) Self {
	h.hintIconTooltip = NewProp[string](tooltip)

	return h.owner
}

// HintColor sets the color of the hint and its icon, as Hint takes it. The
// hint is gray until it's set.
func (h *hintBase[Self]) HintColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) Self {
	h.hintColor = NewProp[Color](color)

	return h.owner
}

// HintAction adds an action, or an action group, beside the hint. Each call
// adds another, after the earlier ones.
func (h *hintBase[Self]) HintAction(action ActionGroupItem) Self {
	return h.HintActions([]ActionGroupItem{action})
}

// HintActions adds actions, or action groups, beside the hint, after the
// earlier ones: a list, or a callback that works them out from ctx each time
// the page renders or runs a method.
func (h *hintBase[Self]) HintActions[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](actions V) Self {
	h.hintActions = append(h.hintActions, actionsSetting(actions))

	return h.owner
}

func actionsSetting[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](actions V) Prop[[]ActionGroupItem] {
	if fixedActions, ok := any(actions).([]ActionGroupItem); ok {
		return fixed(slices.Clone(fixedActions))
	}

	return NewProp[[]ActionGroupItem](actions)
}

func newHintBase[Self any](owner Self) hintBase[Self] {
	return hintBase[Self]{hintSettings: &hintSettings{}, owner: owner}
}

// hintSlots returns the slot of the hint's actions, keyed prefix + `@hintActions`,
// or none.
func (h *hintSettings) hintSlots(prefix string) []*slot {
	if h == nil || len(h.hintActions) == 0 {
		return nil
	}

	return []*slot{actionsSlot("hintActions", prefix, h.hintActions)}
}

func actionsSlot(name, prefix string, registrations []Prop[[]ActionGroupItem]) *slot {
	settings := slices.Clone(registrations)
	var components []Component
	for _, setting := range settings {
		for _, action := range setting.value {
			components = append(components, action)
		}
	}
	if slices.ContainsFunc(settings, func(setting Prop[[]ActionGroupItem]) bool { return setting.dynamic() }) {
		child := newOwnedSlot(name, prefix, Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
			var components []Component
			for _, setting := range settings {
				actions, err := setting.Resolve(ctx)
				if err != nil {
					return nil, err
				}
				for _, action := range actions {
					components = append(components, action)
				}
			}

			return NewSchema(components...), nil
		}})
		// Startup can check fixed registrations without resolving the dynamic ones.
		child.fixedActions = NewSchema(components...)

		return child
	}

	return newOwnedSlot(name, prefix, schemaSetting(components))
}

// hasCallbacks reports whether the hint needs the server.
func (h *hintSettings) hasCallbacks() bool {
	return h != nil && HasCallbacks(h.hint, h.hintIcon, h.hintIconTooltip, h.hintColor)
}

// hintProps adds the hint's props for resolveProps to props, each only when
// it's set.
func (h *hintSettings) hintProps(ctx *Context, props map[string]any) error {
	if h == nil {
		return nil
	}
	for name, setting := range map[string]Prop[string]{"hint": h.hint, "hintIcon": h.hintIcon, "hintIconTooltip": h.hintIconTooltip} {
		if setting.dynamic() || setting.value != "" {
			props[name] = MapProp(setting, wire.TextOrNull)
		}
	}
	if h.hintColor.dynamic() || h.hintColor.value != "" {
		color, err := h.hintColor.Resolve(ctx)
		if err != nil {
			return err
		}
		// A callback without a color restores gray, as an expression does in the browser.
		if color == "" {
			color = ColorGray
		}
		if !colorName.MatchString(string(color)) {
			return fmt.Errorf("filament: unsupported hint color [%q]", color)
		}
		props["hintColor"] = ResolvedProp(color, h.hintColor)
	}

	return nil
}

// newOwnedSlot returns a slot keyed prefix + `@<name>` inside its owner,
// without a state path, so the components inside it read the owner's siblings.
func newOwnedSlot(name, prefix string, schema Prop[*Schema]) *slot {
	child := &slot{name: name}
	child.ComponentBase = NewComponentBase(child)
	child.key = prefix + "@" + name
	child.schema = schema
	if name != "action" {
		child.smallTriggers()
	}

	return child
}

// slotOwner is a component whose settings add slots after those of
// [ComponentBase.Slot], such as an entry's hint actions.
type slotOwner interface {
	ownedSlots() []*slot
}

// slotsOf returns the slots of a component that embeds a [ComponentBase].
func slotsOf(component Component, settings *componentSettings) []*slot {
	if owner, ok := component.(slotOwner); ok {
		return slices.Concat(settings.slots, owner.ownedSlots())
	}

	return settings.slots
}
