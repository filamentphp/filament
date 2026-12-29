package filamenttest

import (
	"maps"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

// AssertActionExists optionally checks the rendered properties. A second
// callback can provide a failure message given the action name and page URL.
func (p *TestPage) AssertActionExists[T actionTarget](target T, checks ...any) *TestPage {
	p.t.Helper()

	return p.actionExists(target, true, checks)
}

// AssertActionDoesNotExist checks that no action matches the target and predicate.
func (p *TestPage) AssertActionDoesNotExist[T actionTarget](target T, checks ...any) *TestPage {
	p.t.Helper()

	return p.actionExists(target, false, checks)
}

// AssertActionVisible checks the trigger and all its parents.
func (p *TestPage) AssertActionVisible[T actionTarget](target T, arguments ...map[string]any) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "hidden", false, true, arguments...)
}

// AssertActionHidden checks that the trigger exists but is hidden.
func (p *TestPage) AssertActionHidden[T actionTarget](target T, arguments ...map[string]any) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "hidden", true, true, arguments...)
}

// AssertActionEnabled checks that the rendered trigger is enabled.
func (p *TestPage) AssertActionEnabled[T actionTarget](target T) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "disabled", false, true)
}

// AssertActionDisabled checks that the rendered trigger is disabled.
func (p *TestPage) AssertActionDisabled[T actionTarget](target T) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "disabled", true, true)
}

// AssertActionHasLabel checks the rendered trigger label.
func (p *TestPage) AssertActionHasLabel[T actionTarget](target T, label string) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "label", label, true)
}

// AssertActionDoesNotHaveLabel checks that the rendered label differs.
func (p *TestPage) AssertActionDoesNotHaveLabel[T actionTarget](target T, label string) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "label", label, false)
}

// AssertActionHasIcon checks the rendered trigger icon.
func (p *TestPage) AssertActionHasIcon[T actionTarget](target T, icon string) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "icon", icon, true)
}

// AssertActionDoesNotHaveIcon checks that the trigger omits this icon.
func (p *TestPage) AssertActionDoesNotHaveIcon[T actionTarget](target T, icon string) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "icon", icon, false)
}

// AssertActionHasColor checks the rendered trigger color.
func (p *TestPage) AssertActionHasColor[T actionTarget](target T, color filament.Color) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "color", string(color), true)
}

// AssertActionDoesNotHaveColor checks that the trigger does not use this color.
func (p *TestPage) AssertActionDoesNotHaveColor[T actionTarget](target T, color filament.Color) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "color", string(color), false)
}

// AssertActionHasURL checks the trigger's destination without opening it.
func (p *TestPage) AssertActionHasURL[T actionTarget](target T, url string) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "url", url, true)
}

// AssertActionDoesNotHaveURL checks that the trigger does not point to this destination.
func (p *TestPage) AssertActionDoesNotHaveURL[T actionTarget](target T, url string) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "url", url, false)
}

// AssertActionShouldOpenURLInNewTab checks for a new-tab target.
func (p *TestPage) AssertActionShouldOpenURLInNewTab[T actionTarget](target T) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "openUrlInNewTab", true, true)
}

// AssertActionShouldNotOpenURLInNewTab checks that the trigger does not request a new tab.
func (p *TestPage) AssertActionShouldNotOpenURLInNewTab[T actionTarget](target T) *TestPage {
	p.t.Helper()

	return p.actionProperty(target, "openUrlInNewTab", false, true)
}

// AssertActionMounted checks the innermost action and any specified parents,
// or, without a target, that at least one dialog is open.
func (p *TestPage) AssertActionMounted(target ...any) *TestPage {
	p.t.Helper()

	if !p.matchesActions(target, p.mountedPath()) {
		p.fail("expected action %v is not mounted", target)
	}

	return p
}

// AssertActionNotMounted checks that the named path, or any dialog, is not open.
func (p *TestPage) AssertActionNotMounted(target ...any) *TestPage {
	p.t.Helper()

	if p.matchesActions(target, p.mountedPath()) {
		p.fail("unexpected mounted action %v", target)
	}

	return p
}

// AssertActionOutcome checks the reported outcome, independently of the handler's return value.
func (p *TestPage) AssertActionOutcome(outcome string) *TestPage {
	p.t.Helper()

	if p.outcome == "" || p.outcome != outcome {
		p.fail("action outcome: got %q, want %q", p.outcome, outcome)
	}

	return p
}

// AssertActionHalted checks that the action actually halted, not just that its dialog stayed open.
func (p *TestPage) AssertActionHalted(target ...any) *TestPage {
	p.t.Helper()

	if !p.matchesActions(target, p.last) {
		p.fail("expected a response from action %v", target)
	}

	return p.AssertActionOutcome("halt")
}

// AssertHasActionErrors checks for any validation error, field names or exact messages.
func (p *TestPage) AssertHasActionErrors(keys ...any) *TestPage {
	p.t.Helper()

	return p.assertErrors(p.errorForm, p.errors, true, keys)
}

// AssertHasNoActionErrors checks that the action returned no matching validation errors.
func (p *TestPage) AssertHasNoActionErrors(keys ...any) *TestPage {
	p.t.Helper()

	return p.assertErrors(p.errorForm, p.errors, false, keys)
}

// AssertNotified checks for any popup, one with a given title or an exact Notification except its ID.
func (p *TestPage) AssertNotified(notification ...any) *TestPage {
	p.t.Helper()

	if !p.wasNotified(notification) {
		p.fail("notifications: got %v, want a match for %v", p.notifications, notification)
	}

	return p
}

// AssertNotNotified checks that the last action sent no matching popup.
func (p *TestPage) AssertNotNotified(notification ...any) *TestPage {
	p.t.Helper()

	if p.wasNotified(notification) {
		p.fail("unexpected notification: %v", p.notifications)
	}

	return p
}

func (p *TestPage) inspectAction(path []*TestAction) *button {
	p.t.Helper()

	inspection := *p
	for _, parent := range path[:len(path)-1] {
		button := inspection.findAction(parent)
		if button == nil || button.Hidden || button.modal == nil {
			return nil
		}
		if !inspection.loadActionDialog(button) {
			p.fail("could not open action %q (HTTP %d)", button.Key, inspection.Response.Status)
		}
		p.Response = inspection.Response
	}

	return inspection.findAction(path[len(path)-1])
}

func (p *TestPage) actionExists(target any, want bool, checks []any) *TestPage {
	p.t.Helper()

	var arguments map[string]any
	var predicate func(map[string]any) bool
	var message func(string, string) string
	for _, check := range checks {
		switch check := check.(type) {
		case map[string]any:
			arguments = check
		case func(map[string]any) bool:
			predicate = check
		case func(string, string) string:
			message = check
		default:
			p.fail("expected a property check, failure message callback or arguments, got %T", check)
		}
	}
	path := p.actionPath(target, arguments)
	button := p.inspectAction(path)
	if (button != nil && (predicate == nil || predicate(p.copyValues(button.Props)))) == want {
		return p
	}
	names := make([]string, len(path))
	for index, step := range path {
		names[index] = step.name
	}
	name := strings.Join(names, " > ")
	if message != nil {
		p.fail("%s", message(name, p.url))
	}
	p.fail("action %q on %q: got match %t, want %t", name, p.url, !want, want)

	return p
}

func (p *TestPage) actionProperty(target any, property string, expected any, matches bool, arguments ...map[string]any) *TestPage {
	p.t.Helper()

	path := p.actionPath(target, p.arguments(arguments))
	button := p.inspectAction(path)
	if button == nil {
		p.fail("action %q not found", path[len(path)-1].name)
	}
	actual := button.Props[property]
	if property == "hidden" {
		actual = button.Hidden || button.Props["hiddenTrigger"] == true
	} else if len(button.Props) == 0 {
		p.fail("action %q has no rendered properties", button.Key)
	} else if _, boolean := expected.(bool); boolean && actual == nil {
		actual = false
	}
	if (actual == expected) != matches {
		p.fail("action %q property %q: got %v, want match with %v: %t", button.Key, property, actual, expected, matches)
	}

	return p
}

func (p *TestPage) matchesActions(target []any, buttons []*button) bool {
	p.t.Helper()

	if len(target) == 0 {
		return len(buttons) != 0
	}
	path := p.actionPath(target, nil)
	if len(buttons) < len(path) {
		return false
	}
	buttons = buttons[len(buttons)-len(path):]
	for index, step := range path {
		button := buttons[index]
		var key any
		if step.record != nil {
			key = p.tableRecordKey(step.record)
		}
		if key != button.table["key"] || !step.matches(button.node, button.name, button.form) {
			return false
		}
		if step.check != nil && !step.check(p.copyValues(button.arguments)) {
			return false
		}
		for key, expected := range step.arguments {
			if actual, ok := button.arguments[key]; !ok || !p.equal(actual, expected) {
				return false
			}
		}
	}

	return true
}

func (p *TestPage) wasNotified(notification []any) bool {
	p.t.Helper()

	if len(notification) == 0 {
		return len(p.notifications) != 0
	}
	if len(notification) != 1 {
		p.fail("expected a single notification or title")
	}
	switch expected := notification[0].(type) {
	case string:
		for _, sent := range p.notifications {
			if sent["title"] == expected {
				return true
			}
		}
	case *filament.Notification:
		popup := p.copyValues(expected)
		if expected.IsPersistent() {
			popup["persistent"] = true
		}
		for _, sent := range p.notifications {
			actual := maps.Clone(sent)
			delete(actual, "id")
			if p.equal(actual, popup) {
				return true
			}
		}
	default:
		p.fail("expected a notification or title, got %T", expected)
	}

	return false
}
