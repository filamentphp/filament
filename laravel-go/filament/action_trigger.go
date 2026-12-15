package filament

import (
	"errors"
	"fmt"
	"reflect"
	"slices"
)

// ActionTriggerBase holds how an action or an action group is drawn: its
// [Trigger], the default trigger it gives itself and the callbacks that
// customize the trigger it ends up with. [ActionBase] and [ActionGroupBase]
// embed it.
type ActionTriggerBase[Self any] struct {
	owner          Self
	options        actionOptions
	trigger        Trigger
	defaultTrigger Trigger
	callbacks      []func(Trigger) (Trigger, error)
}

// triggerSetting is a trigger, or a callback that customizes the trigger an
// action ends up with: any kind, or one kind only.
type triggerSetting interface {
	*Button | *Link | *IconButton | *Badge | *DropdownItem | func(Trigger) Trigger |
		func(*Button) *Button | func(*Link) *Link | func(*IconButton) *IconButton | func(*Badge) *Badge | func(*DropdownItem) *DropdownItem
}

// Trigger replaces the trigger, or adds a callback that customizes the
// trigger the action ends up with when it renders, after shortcuts such as
// Link() and the default of the slot the action is in. A trigger value also
// drops the callbacks added before it. A callback that returns nil keeps the
// trigger it got. A callback for one kind, such as
// func(*DropdownItem) *DropdownItem, fails the render when the action ends up
// with another kind.
func (t *ActionTriggerBase[Self]) Trigger[V triggerSetting](trigger V) Self {
	if reflect.ValueOf(trigger).IsNil() {
		panic("filament: a trigger or trigger callback cannot be nil")
	}
	var callback func(Trigger) (Trigger, error)
	switch trigger := any(trigger).(type) {
	case Trigger:
		t.trigger, t.callbacks = trigger, nil

		return t.owner
	case func(Trigger) Trigger:
		callback = func(current Trigger) (Trigger, error) {
			if result := trigger(current); result != nil && !reflect.ValueOf(result).IsNil() {
				return result, nil
			}

			return current, nil
		}
	case func(*Button) *Button:
		callback = triggerCallbackFor(trigger)
	case func(*Link) *Link:
		callback = triggerCallbackFor(trigger)
	case func(*IconButton) *IconButton:
		callback = triggerCallbackFor(trigger)
	case func(*Badge) *Badge:
		callback = triggerCallbackFor(trigger)
	case func(*DropdownItem) *DropdownItem:
		callback = triggerCallbackFor(trigger)
	}
	// Clip so copies of the action, such as a footer action's, never share additions.
	t.callbacks = append(slices.Clip(t.callbacks), callback)

	return t.owner
}

// triggerCallbackFor runs a callback for one kind of trigger, and fails when
// the action ends up with another kind.
func triggerCallbackFor[T interface {
	comparable
	Trigger
}](callback func(T) T) func(Trigger) (Trigger, error) {
	return func(current Trigger) (Trigger, error) {
		typed, ok := current.(T)
		if !ok {
			var want T

			return nil, fmt.Errorf("filament: a trigger callback for a %s got a %s trigger", triggerName(want), triggerName(current))
		}
		var none T
		if result := callback(typed); result != none {
			return result, nil
		}

		return current, nil
	}
}

// DefaultTrigger sets the trigger a slot gives its actions. An explicit
// Trigger() or shortcut wins regardless of order.
func (t *ActionTriggerBase[Self]) DefaultTrigger(trigger Trigger) Self {
	t.defaultTrigger = trigger

	return t.owner
}

// Button draws the trigger as a button, the default for an action.
func (t *ActionTriggerBase[Self]) Button() Self { t.trigger = &Button{}; return t.owner }

// Link draws the trigger as a text link, even for server operations.
func (t *ActionTriggerBase[Self]) Link() Self { t.trigger = &Link{}; return t.owner }

// IconButton shows only the icon, the default for an action group. An action
// needs an Icon for it.
func (t *ActionTriggerBase[Self]) IconButton() Self { t.trigger = &IconButton{}; return t.owner }

// Badge draws the trigger as a badge.
func (t *ActionTriggerBase[Self]) Badge() Self { t.trigger = &Badge{}; return t.owner }

// resolveTrigger returns a copy of the trigger the action or group ends up
// with where ctx renders it, after its callbacks ran.
func (t *ActionTriggerBase[Self]) resolveTrigger(ctx *Context, group bool) (Trigger, error) {
	inMenu := ctx.where.inMenu
	var trigger Trigger
	switch {
	case inMenu:
		// Actions in a dropdown, or listed in place of one, are always its items, as in Classic.
		trigger = &DropdownItem{}
		if _, ok := t.defaultTrigger.(*DropdownItem); ok {
			trigger = t.defaultTrigger
		}
		if _, ok := t.trigger.(*DropdownItem); ok {
			trigger = t.trigger
		}
	case t.trigger != nil:
		trigger = t.trigger
	case t.defaultTrigger != nil:
		trigger = t.defaultTrigger
	case group && ctx.where.triggers.group != nil:
		trigger = ctx.where.triggers.group
	case !group && ctx.where.triggers.action != nil:
		trigger = ctx.where.triggers.action
	case group:
		trigger = &IconButton{}
	default:
		trigger = &Button{}
	}
	trigger = cloneTrigger(trigger)
	for _, callback := range t.callbacks {
		result, err := callback(trigger)
		if err != nil {
			return nil, err
		}
		trigger = result
	}

	_, item := trigger.(*DropdownItem)
	switch {
	case inMenu && !item:
		return nil, errors.New("filament: an action in a dropdown menu must use a dropdown item trigger")
	case !inMenu && item:
		return nil, errors.New("filament: a dropdown item trigger must be in an action group's dropdown menu")
	}

	return trigger, nil
}

// slotTriggers are the triggers a component gives the actions and action
// groups directly inside it, unless they set their own.
type slotTriggers struct{ action, group Trigger }

// defaultTriggers gives the actions and action groups directly inside the
// component these triggers, unless they set their own. Pass nil for either
// to leave that kind to its built-in default.
func (c *ComponentBase[Self]) defaultTriggers(action, group Trigger) Self {
	c.triggers = slotTriggers{action, group}

	return c.self
}

// withDefaultTriggers returns a copy of the context whose actions and action
// groups default to these triggers. Pass nil for both to clear them.
func (c *Context) withDefaultTriggers(action, group Trigger) *Context {
	copied := *c
	copied.where.triggers = slotTriggers{action, group}

	return &copied
}
