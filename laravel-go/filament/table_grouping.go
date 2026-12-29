package filament

import (
	"cmp"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

type groupingSettings struct {
	collapsedGroups, hideGrouping, hideGroupDirection, groupingDropdown Prop[bool]
	groupTrigger                                                        func(*Context, *Action) (*Action, error)
}

// CollapsedGroupsByDefault starts collapsible groups closed.
func (t *Table) CollapsedGroupsByDefault[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.collapsedGroups = NewProp[bool](condition)

	return t
}

// GroupingSettingsHidden hides both grouping controls.
func (t *Table) GroupingSettingsHidden[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.hideGrouping = NewProp[bool](condition)

	return t
}

// GroupingDirectionSettingHidden hides just the direction control.
func (t *Table) GroupingDirectionSettingHidden[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.hideGroupDirection = NewProp[bool](condition)

	return t
}

// GroupingSettingsInDropdownOnDesktop uses the mobile dropdown on larger screens too.
func (t *Table) GroupingSettingsInDropdownOnDesktop[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.groupingDropdown = NewProp[bool](condition)

	return t
}

// GroupRecordsTriggerAction customizes the button that opens the grouping dropdown.
func (t *Table) GroupRecordsTriggerAction[V func(*Action) | func(*Action) *Action | func(*Context, *Action) (*Action, error)](modify V) *Table {
	if modify == nil {
		panic("filament: use WithoutGroupRecordsTriggerAction to reset the grouping trigger")
	}
	switch callback := any(modify).(type) {
	case func(*Action):
		t.groupTrigger = func(_ *Context, action *Action) (*Action, error) { callback(action); return action, nil }
	case func(*Action) *Action:
		t.groupTrigger = func(_ *Context, action *Action) (*Action, error) { return callback(action), nil }
	case func(*Context, *Action) (*Action, error):
		t.groupTrigger = callback
	}

	return t
}

// WithoutGroupRecordsTriggerAction restores the standard grouping trigger.
func (t *Table) WithoutGroupRecordsTriggerAction() *Table { t.groupTrigger = nil; return t }

func (t *Table) groupingProps(ctx *Context, selection *resolvedList, props map[string]any) error {
	if len(selection.groups) == 0 {
		return nil
	}
	choices := make([]map[string]string, len(selection.groups))
	for index, group := range selection.groups {
		label, err := group.GetLabel(ctx)
		if err != nil {
			return err
		}
		choices[index] = map[string]string{"id": group.id, "label": label}
	}
	props["groups"], props["grouping"], props["groupingDirection"] = choices, "", selection.options.GroupingDirection
	if group := selection.grouping; group != nil {
		props["grouping"] = group.id
		if !group.prefix {
			props["titlePrefixedWithLabel"] = false
		}
		if group.collapsible {
			props["collapsible"] = true
			collapsed, err := t.collapsedGroups.Resolve(ctx)
			if err != nil {
				return err
			}
			if collapsed {
				props["collapsedGroupsByDefault"] = true
			}
		}
	}
	hidden := selection.fixedGrouping
	if !hidden {
		var err error
		hidden, err = t.hideGrouping.Resolve(ctx)
		if err != nil {
			return err
		}
	}
	if hidden {
		props["groupingSettingsHidden"] = true
		return nil
	}
	for name, setting := range map[string]Prop[bool]{"groupingDirectionSettingHidden": t.hideGroupDirection, "groupingSettingsInDropdownOnDesktop": t.groupingDropdown} {
		enabled, err := setting.Resolve(ctx)
		if err != nil {
			return err
		}
		if enabled {
			props[name] = true
		}
	}
	if t.groupTrigger == nil {
		return nil
	}
	action := NewAction("groupRecords").Label(localization.Get(ctx, "filament-tables::table.actions.group.label")).IconButton().Icon("tables::actions.group").Color(ColorGray)
	modified, err := t.groupTrigger(ctx.Clone(), action)
	if err != nil {
		return err
	}
	action = cmp.Or(modified, action)
	trigger, err := action.resolveTrigger(ctx, false)
	if err != nil {
		return err
	}
	button := triggerProps(trigger)
	button["label"], button["icon"] = action.label, action.icon
	if action.color != nil {
		button["color"], err = ColorProp(ctx, *action.color, "action")
		if err != nil {
			return err
		}
	}
	if len(action.extraAttributes) > 0 {
		button["extraAttributes"], err = resolveAttributes(ctx, action.extraAttributes)
		if err != nil {
			return err
		}
	}
	button["disabled"] = action.disabled
	props["groupRecordsTriggerAction"], _, err = resolveProps(ctx, button)

	return err
}
