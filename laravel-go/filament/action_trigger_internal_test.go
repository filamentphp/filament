package filament

import (
	"context"
	"testing"
)

type triggerTestAction struct{ ActionBase[*triggerTestAction] }

func newTriggerTestAction(key string) *triggerTestAction {
	action := &triggerTestAction{}
	action.ActionBase = NewActionBase(action, key, newTriggerTestAction)

	return action
}

type triggerTestGroup struct {
	ActionGroupBase[*triggerTestGroup]
}

func newTriggerTestGroup(key string) *triggerTestGroup {
	group := &triggerTestGroup{}
	group.ActionGroupBase = NewActionGroupBase(group, key)

	return group
}

type triggerTestSection struct {
	ComponentBase[*triggerTestSection]
}

func (s *triggerTestSection) Node() Node { return Node{Type: "section"} }

func newTriggerTestSection() *triggerTestSection {
	section := &triggerTestSection{}
	section.ComponentBase = NewComponentBase(section)

	return section
}

func TestDefaultTriggersReachOnlyTheActionsDirectlyInsideTheirOwner(t *testing.T) {
	inner := newTriggerTestSection().Schema([]Component{newTriggerTestAction("deeper")})
	owner := newTriggerTestSection().Key("owner").Schema([]Component{
		newTriggerTestAction("direct"),
		newTriggerTestAction("explicit").Link(),
		inner,
		newTriggerTestGroup("tools").Actions([]Component{newTriggerTestAction("item")}),
	}).defaultTriggers(&Badge{}, &Button{})

	ctx := &Context{Context: context.Background(), State: NewFormState(nil)}
	resolved, err := resolveTree(NewSchema(owner), nil, resolveMode{live: true, ctx: ctx, state: ctx.State})
	if err != nil {
		t.Fatal(err)
	}
	for key, want := range map[string]string{
		"owner.direct": "badge", "owner.explicit": "link", "owner.deeper": "button", "owner.tools": "button", "owner.tools.item": "dropdownItem",
	} {
		node, err := resolved.render(ctx, resolved.indexOf(key), ctx.State, nil)
		if err != nil {
			t.Fatalf("%s: %v", key, err)
		}
		if got := node.Props.(map[string]any)["trigger"]; got != want {
			t.Errorf("%s: got trigger %v, want %s", key, got, want)
		}
	}
}
