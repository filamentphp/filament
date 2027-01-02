package filament

import (
	"context"
	"reflect"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/rate"
)

// inspectionFacts describes the restrictions each interface applies to a
// registered action, without running it. api is nil when the resource API doesn't expose it.
func (r registeredAction) inspectionFacts(run *inspectionRun, resource ResourceReader, placements *inspectionPlacements, api map[string]string) map[string]any {
	action := r.template
	facts := map[string]any{"handler": r.inspectHandler()}
	var policy map[string]any
	switch {
	case resource == nil || action.resourceAction == nil:
	case action.resourceAction.ability != abilityRelationship:
		policy = resource.inspectPolicy(run, action.resourceAction.ability)
	default:
		// A relationship action checks the parent's update policy and any option restriction.
		policy = resource.inspectPolicy(run, abilityEdit)
		if action.resourceAction.picker.AuthorizesOptions {
			sources := []string{"AuthorizeOptionUsing() callback"}
			if source, ok := policy["source"].(string); ok {
				sources = append([]string{source}, sources...)
			}
			policy = run.dynamic(strings.Join(sources, " and "), nil)
		}
	}
	retries := noneFact()
	if action.retryable {
		retries = fixedFact(true)
	}
	approval := noneFact()
	if action.approval != nil {
		approval = fixedFact(true)
		if len(action.approval.sharedPanels) > 0 {
			facts["approvalPanels"] = action.approval.sharedPanels
		}
		if action.approval.authorizeDirectRun.call != nil {
			approval = run.dynamic("AuthorizeDirectRunUsing() callback", nil)
		}
	}

	var source ActionSource = run.panel
	if resource != nil {
		source = resource
	}
	found := placements.actions[actionLookup{source: source, name: action.GetKey(), template: action}]
	if ui := placements.uiFact(found.pages); ui != nil {
		if len(found.actions) == 0 {
			found.actions = []actionPlacement{action}
		}
		// A toolbar placement does not inherit the record action's UI safeguards.
		for _, placement := range found.actions {
			for name, fact := range placement.inspectPlacement(run) {
				if previous, set := ui[name]; set && !reflect.DeepEqual(previous, fact) {
					fact = unknownFact("The action's UI placements have different settings.")
					if name == "fields" {
						fact = map[string]any{"*": fact}
					}
				}
				ui[name] = fact
			}
		}
		if len(ui["fields"].(map[string]any)) == 0 {
			delete(ui, "fields")
		}
		if policy != nil {
			ui["policy"] = policy
		}
		ui["approval"] = approval
		ui["readIdentifier"] = noneFact()
		if action.requiresReadIdentifier {
			ui["readIdentifier"] = fixedFact("required")
		}
		facts["ui"] = ui
	}

	if api != nil {
		exposed := map[string]any{
			"route":     api["route"],
			"input":     action.inspectInput(run),
			"authorize": noneFact(),
			// The API runs the action without checking Hidden or Disabled.
			"hidden":         noneFact(),
			"disabled":       noneFact(),
			"confirmation":   noneFact(),
			"approval":       approval,
			"rateLimit":      noneFact(),
			"readIdentifier": noneFact(),
			"retries":        retries,
		}
		if policy != nil {
			exposed["policy"] = policy
		}
		if action.api == nil && action.authorize != nil {
			exposed["authorize"] = allowedFact(run, "AuthorizeUsing() callback", func(ctx context.Context) error { return action.authorize(run.context(ctx)) })
		}
		switch {
		case action.requiresReadIdentifier:
			exposed["readIdentifier"] = fixedFact("required")
		case action.create == nil && resource != nil && resource.hasReadIdentifier():
			exposed["readIdentifier"] = fixedFact("optional")
		}
		if results := api["results"]; results != "" {
			exposed["results"] = map[string]any{
				"route":     results,
				"authorize": run.dynamic("AuthorizeResultUsing() callback", nil),
			}
		}
		facts["api"] = exposed
	}

	return facts
}

func (a *ActionBase[Self]) inspectPlacement(run *inspectionRun) map[string]any {
	facts := map[string]any{
		"authorize":    noneFact(),
		"hidden":       settingFact(run, a.hidden, "Hidden"),
		"disabled":     settingFact(run, a.disabled, "Disabled"),
		"confirmation": a.inspectConfirmation(run),
		"rateLimit":    rateLimitFact(a.limits),
		"retries":      noneFact(),
		"fields":       a.inspectFields(run),
	}
	if authorize := a.authorize; authorize != nil {
		facts["authorize"] = allowedFact(run, "AuthorizeUsing() callback", func(ctx context.Context) error { return authorize(run.context(ctx)) })
	}
	if a.retryable {
		facts["retries"] = fixedFact(true)
	}

	return facts
}

func (r registeredAction) inspectHandler() map[string]any {
	action := r.template
	switch {
	case action.bulkHandler != "":
		return unknownFact("[" + action.bulkHandler + "] runs its own checks and writes for the selection.")
	case action.resourceAction != nil && action.resourceAction.using != nil:
		return unknownFact("The Using() callback runs its own checks and writes.")
	case action.resourceAction != nil:
		return fixedFact(action.resourceAction.builtIn)
	case anonymousFunction.MatchString(r.handler):
		return unknownFact("The handler callback runs its own checks and writes.")
	case r.handler != "":
		return unknownFact("[" + r.handler + "] runs its own checks and writes.")
	case action.handler.call != nil:
		return unknownFact("The Action() method runs its own checks and writes.")
	}

	return noneFact()
}

func (a *ActionBase[Self]) inspectConfirmation(run *inspectionRun) map[string]any {
	switch {
	case a.isView():
		return fixedFact("dialog")
	case a.actionSchema != nil:
		return fixedFact("form")
	case a.surfaces["modal"] != nil:
		return fixedFact("dialog")
	case a.requiresConfirmation == nil:
		return noneFact()
	}

	confirmation := settingFact(run, *a.requiresConfirmation, "RequiresConfirmation")
	if confirmation["state"] == "fixed" {
		return fixedFact("dialog")
	}

	return confirmation
}

// rateLimitFact describes a limit by its attempts and window in seconds,
// and several limits as a list of them.
func rateLimitFact(limits []rate.Limit) map[string]any {
	described := make([]map[string]any, len(limits))
	for index, limit := range limits {
		attempts, span, _ := strings.Cut(limit.String(), "/")
		count, _ := strconv.Atoi(attempts)
		window, _ := time.ParseDuration(span)
		var seconds any = int(window / time.Second)
		if window%time.Second != 0 {
			seconds = window.Seconds()
		}
		described[index] = map[string]any{"attempts": count, "seconds": seconds}
	}

	switch len(described) {
	case 0:
		return noneFact()
	case 1:
		return fixedFact(described[0])
	}

	return fixedFact(described)
}

// inspectFields describes the field settings of the action's form that a
// callback or expression decides, by field name.
func (a *ActionBase[Self]) inspectFields(run *inspectionRun) map[string]any {
	if a.actionSchema == nil {
		return nil
	}
	schema, fixed := a.getActionSchema().Value()
	if !fixed {
		return map[string]any{"*": unknownFact("Schema() builds the form in a callback.")}
	}

	fields := map[string]any{}
	collectFieldSettings(run, schema.children(), fields)

	return fields
}

func collectFieldSettings(run *inspectionRun, components []Component, fields map[string]any) {
	for _, component := range components {
		field, ok := component.(Field)
		if !ok {
			// Layout components group fields without changing their names.
			settings := settingsOf(component)
			if settings == nil {
				continue
			}
			children, fixed := settings.schema.Value()
			if !fixed {
				fields["*"] = unknownFact("A layout in the form builds its fields in a callback.")

				continue
			}
			collectFieldSettings(run, children.children(), fields)

			continue
		}

		base := field.base()
		inspected := map[string]Prop[bool]{"required": base.required, "hidden": base.hidden, "disabled": base.disabled}
		if base.inspectedSettings != nil {
			for name, setting := range base.inspectedSettings() {
				inspected[name], _ = setting.(Prop[bool])
			}
		}
		settings := map[string]any{}
		for name, setting := range inspected {
			if setting.dynamic() {
				settings[name] = settingFact(run, setting, strings.ToUpper(name[:1])+name[1:])
			}
		}
		if len(settings) > 0 {
			fields[base.name] = settings
		}
	}
}

// inspectInput describes the input the action's API route accepts.
func (a *Action) inspectInput(run *inspectionRun) map[string]any {
	if a.api == nil {
		if a.save != nil {
			return run.dynamic("Attribute update access", nil)
		}

		return noneFact()
	}
	if a.api.inputUsing != nil && a.api.inputSchema == nil {
		return unknownFact("InputUsing() validates the input.")
	}
	schema := a.api.inputJSONSchema(a)
	if reflect.DeepEqual(schema, map[string]any{"type": "object"}) {
		return unknownFact("Filament can't describe the fields of this action's form.")
	}

	return fixedFact(schema)
}

// anonymousFunction matches the name Go gives a function literal, such as
// `projects.Register.func2` or `projects.Register.func2.1`.
var anonymousFunction = regexp.MustCompile(`\.func\d+(\.\d+)*$`)

// functionName returns the package-qualified name of a function, such as
// `projects.Rename`, without its import path.
func functionName(function any) string {
	name := runtime.FuncForPC(reflect.ValueOf(function).Pointer()).Name()

	return name[strings.LastIndex(name, "/")+1:]
}
