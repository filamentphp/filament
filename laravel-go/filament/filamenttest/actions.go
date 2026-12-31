package filamenttest

import (
	"cmp"
	"context"
	"encoding/json"
	"maps"
	"net/http"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/str"
)

type actionResult struct {
	last              []*button
	outcome, redirect string
	errors            map[string][]string
	errorForm         *form
	notifications     []map[string]any
}

// MountAction opens the action relative to the current dialog, or runs it if
// there is no dialog. An optional map overrides the default mount arguments.
func (p *TestPage) MountAction[T actionTarget](target T, arguments ...map[string]any) *TestPage {
	p.t.Helper()

	return p.runAction(p.actionPath(target, p.arguments(arguments)), nil, false)
}

// CallAction runs the action, optionally filling its form first. Pass mount
// arguments on a TestAction or as a second map after the form data.
func (p *TestPage) CallAction[T actionTarget](target T, data ...map[string]any) *TestPage {
	p.t.Helper()

	var values, arguments map[string]any
	if len(data) != 0 {
		values, arguments = data[0], p.arguments(data[1:])
	}

	return p.runAction(p.actionPath(target, arguments), values, true)
}

// CallMountedAction submits the current dialog, optionally with extra arguments.
func (p *TestPage) CallMountedAction(arguments ...map[string]any) *TestPage {
	p.t.Helper()

	p.actionResult = actionResult{}

	return p.callMountedAction(nil, p.arguments(arguments))
}

// UnmountAction dismisses the current dialog. Pass true to dismiss all its
// parents or a name to dismiss through that ancestor, inclusive.
func (p *TestPage) UnmountAction(cancelParentActions ...any) *TestPage {
	p.t.Helper()

	if p.mounted == nil {
		p.fail("no action is mounted")
	}
	cancel := p.mounted.Props["cancelParentActionsOnClose"]
	if len(cancelParentActions) > 1 {
		p.fail("expected at most one parent action name or boolean")
	}
	if len(cancelParentActions) == 1 {
		cancel = cancelParentActions[0]
	}
	p.restoreScope(p.mounted.owner, cancel)

	return p
}

func (p *TestPage) restoreScope(owner scope, cancel any) {
	p.t.Helper()

	switch cancel.(type) {
	case nil, bool, string:
	default:
		p.fail("expected a parent action name or boolean, got %T", cancel)
	}
	p.scope = owner
	for parent := owner.mounted; parent != nil && cancel != nil && cancel != false; parent = parent.owner.mounted {
		if cancel == parent.name {
			p.scope = parent.owner

			break
		}
		if cancel == true {
			p.scope = parent.owner
		}
	}
}

func (p *TestPage) arguments(values []map[string]any) map[string]any {
	p.t.Helper()

	if len(values) > 1 {
		p.fail("expected at most one map of action arguments")
	}
	if len(values) == 0 {
		return nil
	}

	return values[0]
}

func (p *TestPage) runAction(path []*TestAction, data map[string]any, submit bool) *TestPage {
	p.t.Helper()

	p.actionResult = actionResult{}
	for index, target := range path {
		button := p.findAction(target)
		if button == nil {
			p.fail("action %q not found", target.name)
		}
		p.checkSubmission(append(p.mountedPath(), button))
		if button.Hidden && len(button.Props) == 0 && (len(data) != 0 || index != len(path)-1) {
			// A redacted dialog has no direct method. Probe the real preparation
			// endpoint without sending its fields or executing a write.
			if p.prepareAction(button, "modal") != nil {
				p.fail("unexpectedly prepared hidden action %q", button.Key)
			}

			return p
		}
		if button.modal != nil && button.Props["requiresConfirmation"] != false {
			if !p.openAction(button) {
				return p
			}

			continue
		}
		if index != len(path)-1 {
			p.fail("action %q has no dialog", button.Key)
		}
		if button.Props["submit"] != nil {
			return p.submitAction(button, data, button.arguments)
		}
		if button.Props["close"] == true && p.mounted != nil {
			return p.UnmountAction()
		}
		if !button.Hidden && len(data) != 0 {
			p.fail("action %q has no form", button.Key)
		}
		p.recordAction(button, p.executeAction(p.mounted, button, nil), false)

		return p
	}
	if submit {
		return p.callMountedAction(data, nil)
	}

	return p
}

func (p *TestPage) callMountedAction(data, arguments map[string]any) *TestPage {
	p.t.Helper()

	mounted := p.mounted
	if mounted == nil {
		p.fail("no action is mounted")
	}
	p.checkSubmission(p.mountedPath())
	if mounted.Props["submit"] != nil {
		// A confirmed submitter targets a form in the scope that opened it.
		p.scope = mounted.owner
		values := maps.Clone(mounted.arguments)
		maps.Copy(values, arguments)

		return p.submitAction(mounted.button, data, values)
	}
	var response *result
	if key := mounted.modal.ApplyForm; key != "" {
		response = p.submitActionForm(p.forms[key], data, arguments)
	} else {
		if len(data) != 0 {
			p.fail("action %q has no form", mounted.Key)
		}
		response = p.executeAction(mounted.owner.mounted, mounted.button, arguments)
	}
	p.recordAction(mounted.button, response, true)

	return p
}

func (p *TestPage) submitAction(button *button, data, arguments map[string]any) *TestPage {
	p.t.Helper()

	if button.Props["resetFormAfterSubmit"] != nil {
		p.fail("action %q resets its form after submission; test form resets in a browser", button.Key)
	}
	key, _ := button.Props["submit"].(string)
	if key == "" && button.form != nil {
		key = button.form.Key
	}
	if p.mounted != nil && (key == "" || key == p.mounted.modal.ApplyForm) {
		return p.callMountedAction(data, arguments)
	}
	p.AssertSchemaExists(key)
	button.form = p.forms[key]
	if button.form.Props["submitDirectly"] == true && len(arguments) != 0 {
		p.fail("direct form submissions do not support action arguments")
	}
	response := p.submitActionForm(button.form, data, arguments)
	if button.form.Props["submitDirectly"] == true {
		p.errors, p.errorForm = button.form.errors, button.form
		if p.errors != nil {
			p.formFeedback(button.form, len(p.errors) != 0)
		}

		return p
	}
	p.recordAction(button, response, false)

	return p
}

func (p *TestPage) submitActionForm(current *form, data, arguments map[string]any) *result {
	p.t.Helper()

	selected := p.selected
	p.selected = current.Key
	defer func() { p.selected = selected }()
	if len(data) != 0 {
		p.FillForm(data)
		if p.Response.Status != http.StatusOK {
			return nil
		}
	}
	if current.Props["submitDirectly"] == true {
		p.SubmitForm()

		return nil
	}
	current.errors = nil

	return p.call(p.mounted, current, nil, current.Key, "submit", arguments, write)
}

func (p *TestPage) checkSubmission(path []*button) {
	p.t.Helper()

	if p.failedStatus != 0 {
		p.fail("the last request failed with HTTP %d", p.failedStatus)
	}
	if p.blocked[actionAddress(path)] {
		p.fail("reload the page before repeating action %q", path[len(path)-1].Key)
	}
}

func actionAddress(path []*button) string {
	keys := make([]string, 0, 2*len(path))
	for _, button := range path {
		selection, _ := button.table["selection"].(string)
		keys = append(keys, button.Key, selection)
	}

	return strings.Join(keys, "\x00")
}

func (p *TestPage) openAction(button *button) bool {
	p.t.Helper()

	if button.Props["validateParentForm"] == true {
		response := p.call(p.mounted, button.form, button.table, button.Key, "validateParentForm", nil, write)
		if response == nil || response.interrupted() || response.Outcome != "" {
			p.recordAction(button, response, false)

			return false
		}
	}

	return p.loadActionDialog(button)
}

func (p *TestPage) loadActionDialog(button *button) bool {
	p.t.Helper()

	raw := button.modal.Content
	if raw == nil {
		prepared := p.prepareAction(button, button.modal.Key)
		if prepared == nil {
			return false
		}
		raw = prepared.Result
	}
	// Decode preloaded content afresh so a dismissed draft never becomes the next default.
	var content struct {
		Schema []*node                              `json:"schema"`
		Fill   map[string]map[string]map[string]any `json:"fill"`
	}
	if err := json.Unmarshal(raw, &content); err != nil {
		p.fail("decoding dialog for %q: %v", button.Key, err)
	}
	mounted := &mountedAction{button: button, owner: p.scope}
	p.scope = newScope(content.Schema)
	p.mounted = mounted
	if key := button.modal.ApplyForm; key != "" {
		p.AssertSchemaExists(key)
	}
	var values map[string]any
	if button.form != nil {
		values = button.form.shown()
	}
	for key, bindings := range content.Fill {
		p.AssertSchemaExists(key)
		for path, expression := range bindings {
			p.forms[key].state[path] = evaluate(expression, values)
		}
	}

	return true
}

func (p *TestPage) prepareAction(button *button, key string) *result {
	p.t.Helper()

	return p.call(p.mounted, button.form, button.table, button.Key, "prepareSurface", map[string]any{
		"surface": "modal", "key": key, "mount": button.arguments,
	}, read)
}

// Only applying a dialog writes to the owner's form. All other updates stay
// inside the dialog and must leave pending hooks in the owner untouched.
func (p *TestPage) callInModal(mounted *mountedAction, request map[string]any, mode callMode) *result {
	p.t.Helper()

	method, outerMode := "surface", isolated
	arguments := mounted.arguments
	if request["method"] == "submit" && request["component"] == mounted.modal.ApplyForm {
		method, outerMode = "applySurface", write
		arguments = maps.Clone(arguments)
		maps.Copy(arguments, request["arguments"].(map[string]any))
		if mounted.Props["retryable"] == true {
			arguments["requestId"] = str.Random(32)
		}
	} else if mode == read {
		method, outerMode = "readSurface", read
	}

	return p.call(mounted.owner.mounted, mounted.form, mounted.table, mounted.Key, method, map[string]any{
		"surface": "modal", "key": mounted.modal.Key, "mount": arguments, "request": request,
	}, outerMode)
}

func (p *TestPage) executeAction(mounted *mountedAction, button *button, extra map[string]any) *result {
	p.t.Helper()

	action, _ := button.Props["action"].(map[string]any)
	// A hidden action only exposes its key. Let the server refuse the write.
	if action == nil && !button.Hidden {
		p.fail("action %q has no server method", button.Key)
	}
	component, _ := action["component"].(string)
	method, _ := action["method"].(string)
	defaults, _ := action["arguments"].(map[string]any)
	arguments := map[string]any{}
	maps.Copy(arguments, defaults)
	maps.Copy(arguments, button.arguments)
	maps.Copy(arguments, extra)
	if button.Props["retryable"] == true {
		arguments["requestId"] = str.Random(32)
	}
	mode := write
	if action["writing"] == false {
		mode = read
	}

	return p.call(mounted, button.form, button.table, cmp.Or(component, button.Key), cmp.Or(method, "action"), arguments, mode)
}

func (p *TestPage) recordAction(button *button, response *result, mounted bool) {
	p.t.Helper()

	if response == nil {
		return
	}
	p.last = p.mountedPath()
	p.errorForm = button.form
	if !mounted {
		p.last = append(p.last, button)
	} else if button.modal.ApplyForm != "" {
		p.errorForm = p.forms[button.modal.ApplyForm]
	}
	submitter := button.Props["submit"] != nil
	p.errors = response.messages()
	if response.interrupted() {
		if len(p.errors) != 0 && (submitter || (mounted && button.modal.ApplyForm != "")) {
			p.formFeedback(p.errorForm, true)
		}

		return
	}
	currentTarget := true
	if button.table != nil {
		// Refresh the owning scope without replacing the action's HTTP response.
		owner := *p
		if mounted {
			owner.scope = p.mounted.owner
		}
		currentTarget = owner.finishTableAction(button.table, response)
	}
	p.outcome = cmp.Or(response.Outcome, "success")
	if p.outcome == "partialSuccess" || p.outcome == "unknown" || p.outcome == "accepted" {
		p.blocked[actionAddress(p.last)] = true
	}
	// A submitter delegates feedback to its target, not to the button.
	if submitter {
		switch p.outcome {
		case "success":
			p.formFeedback(button.form, false)
			if response.Replacement == nil && response.ActionSuccess != nil {
				p.redirect = response.ActionSuccess.RedirectURL
			}
		case "failure":
			p.actionFeedback(button.form.Props, response)
		}

		return
	}
	// A halted apply form shows the message beside its fields instead of sending a popup.
	if p.outcome != "halt" || !mounted || button.modal.ApplyForm == "" {
		p.actionFeedback(button.Props, response)
	}
	if p.outcome != "success" || !currentTarget && (mounted || response.Replacement != nil) {
		if mounted && (!currentTarget || p.outcome == "cancel" || p.outcome == "accepted") {
			p.UnmountAction(false)
		}

		return
	}
	owner := p.scope
	if mounted {
		closeAfter := button.modal.CloseAfterSubmit
		if response.Completion != nil {
			closeAfter = response.Completion.Close
		}
		if !closeAfter && response.Replacement == nil {
			return
		}
		owner = p.mounted.owner
	}
	p.restoreScope(owner, button.Props["cancelParentActions"])
	if replacement := response.Replacement; replacement != nil {
		key := strings.TrimSuffix(button.Key, button.name) + replacement.Action
		target := NewTestAction(key).Arguments(replacement.Arguments)
		if record := button.table["key"]; record != nil {
			target.Table(record)
		} else if button.table["selection"] != nil {
			target.Table().Bulk()
		} else if button.table != nil {
			target.Table()
		}
		next := p.findAction(target)
		if next != nil && !next.Hidden && next.Props["disabled"] != true && next.modal != nil {
			p.openAction(next)
		}
	}
}

func (p *TestPage) formFeedback(current *form, failed bool) {
	key, status := "successNotification", "success"
	if failed {
		key, status = "failureNotification", "danger"
	}
	if notification, ok := current.Props[key].(map[string]any); ok {
		popup := map[string]any{"status": status}
		maps.Copy(popup, notification)
		p.notifications = append(p.notifications, popup)
	}
}

func (p *TestPage) translate(key string, pairs ...any) string {
	text, translated := p.localization.Translations[key]
	locale := cmp.Or(p.localization.PluralLocales[key], p.localization.Locale)
	if !translated {
		text = localization.Get(context.Background(), key)
		locale = "en"
	}
	for index := 0; index < len(pairs); index += 2 {
		if count, ok := pairs[index+1].(int); ok && pairs[index] == "count" {
			text = localization.Choose(text, count, locale)

			break
		}
	}

	return localization.Replace(text, pairs...)
}

func (p *TestPage) actionFeedback(props map[string]any, response *result) {
	var message string
	if response.Message != nil {
		message = strings.TrimSpace(*response.Message)
	}
	status := "danger"
	switch p.outcome {
	case "success":
		if response.Replacement == nil {
			p.redirect, _ = props["successRedirectUrl"].(string)
			if response.ActionSuccess != nil {
				p.redirect = cmp.Or(response.ActionSuccess.RedirectURL, p.redirect)
			}
		}
		if response.ActionSuccess != nil {
			return
		}
		status = "success"
	case "accepted":
		if response.RequestID != "" {
			p.notifications = append(p.notifications, map[string]any{
				"title":  p.translate("filament-actions::status.notifications.accepted.title"),
				"body":   p.translate("filament-actions::status.notifications.accepted.body"),
				"status": "info",
			})
		}

		return
	case "partialSuccess", "unknown":
		fallback := "filament-actions::feedback.partial_success"
		if p.outcome == "unknown" {
			fallback = "filament-actions::feedback.unknown"
		}
		p.notifications = append(p.notifications, map[string]any{"title": cmp.Or(message, p.translate(fallback)), "status": "warning", "persistent": true})

		return
	case "halt", "failure":
		if message != "" {
			p.notifications = append(p.notifications, map[string]any{"title": message, "status": status})

			return
		}
		if p.outcome == "halt" {
			return
		}
	default:
		return
	}
	notification, _ := props[p.outcome+"Notification"].(map[string]any)
	popup := map[string]any{"status": status}
	if notification != nil {
		maps.Copy(popup, notification)
	} else if title := props[p.outcome+"NotificationTitle"]; title != nil && title != "" {
		popup["title"] = title
	} else if p.outcome == "failure" {
		popup["title"] = p.translate("filament-actions::feedback.failure")
	} else {
		return
	}
	p.notifications = append(p.notifications, popup)
}
