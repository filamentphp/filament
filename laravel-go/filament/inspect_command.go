package filament

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io/fs"
	"maps"
	"os"
	"slices"

	laravel "go.laravel.com"
	"go.laravel.com/console"
)

// inspectCommand prints a panel's inspection, one dotted path per fact.
type inspectCommand struct {
	user, state, compare string
	json                 bool
}

func (*inspectCommand) Name() string { return "filament:inspect" }

func (*inspectCommand) Description() string {
	return "Show which interfaces expose a panel's reads and actions, and their restrictions"
}

func (c *inspectCommand) Flags(flags *flag.FlagSet) {
	flags.StringVar(&c.user, "user", "", "Resolve dynamic settings for the user with this `ID`")
	flags.StringVar(&c.state, "state", "", "Form `state` as JSON, used with --user")
	flags.BoolVar(&c.json, "json", false, "Print the inspection as JSON")
	flags.StringVar(&c.compare, "compare", "", "List the changes since the JSON inspection saved at this `path`")
}

func (*inspectCommand) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "panel", Description: "The panel ID", Required: true}}
}

func (c *inspectCommand) Run(ctx context.Context, output *console.Console) error {
	var panel *Panel
	if registry, found := optionalServices[*inspectedPanels](ctx); found {
		panel = registry.panels[output.Args[0]]
	}
	if panel == nil {
		return fail(output, "There is no panel with that ID.")
	}

	if c.state != "" && c.user == "" {
		return fail(output, "Pass --user with --state.")
	}

	var state map[string]any
	if c.state != "" {
		if err := json.Unmarshal([]byte(c.state), &state); err != nil || state == nil {
			return fail(output, "The form state must be a JSON object.")
		}
	}

	inspection := panel.Inspect()
	if c.user != "" {
		if panel.auth == nil {
			return fail(output, "This panel can't look up users by ID.")
		}
		resolved, err := panel.auth.inspectAs(ctx, inspection, c.user)
		if err != nil {
			return err
		}
		if resolved == nil {
			return fail(output, "There is no user with the ID ["+c.user+"].")
		}
		inspection = resolved.State(state)
	}

	facts, err := inspection.Facts(ctx)
	if err != nil {
		return err
	}

	if c.compare != "" {
		saved, err := os.ReadFile(c.compare)
		if errors.Is(err, fs.ErrNotExist) {
			return fail(output, "There is no inspection at ["+c.compare+"].")
		}
		if err != nil {
			return err
		}
		var before InspectionFacts
		if err := json.Unmarshal(saved, &before); err != nil {
			return fmt.Errorf("filament: --compare must name a JSON inspection: %w", err)
		}
		changes := before.Compare(facts)
		if len(changes) == 0 {
			output.Info("Nothing changed.")
		}
		for _, change := range changes {
			output.Linef("%s  %s → %s", change.Path, describeFact(change.Before), describeFact(change.After))
		}

		return nil
	}

	if c.json {
		var encoded bytes.Buffer
		encoder := json.NewEncoder(&encoded)
		encoder.SetEscapeHTML(false)
		encoder.SetIndent("", "    ")
		if err := encoder.Encode(facts); err != nil {
			return err
		}
		output.Line(string(bytes.TrimSpace(encoded.Bytes())))

		return nil
	}

	listFacts(output, map[string]any(facts), "")

	return nil
}

// fail prints message as the command's error and exits with status 1.
func fail(output *console.Console, message string) error {
	output.Error(message)

	return console.Exit(1)
}

func listFacts(output *console.Console, facts map[string]any, prefix string) {
	for _, key := range slices.Sorted(maps.Keys(facts)) {
		if group, ok := inspectionGroup(facts[key]); ok {
			listFacts(output, group, prefix+key+".")
		} else {
			output.Linef("%s  %s", prefix+key, describeFact(facts[key]))
		}
	}
}

func describeFact(value any) string {
	fact, ok := value.(map[string]any)
	if !ok || fact["state"] == nil {
		if value == nil {
			return "absent"
		}

		return describeValue(value)
	}

	switch fact["state"] {
	case "none":
		return "none"
	case "fixed":
		return describeValue(fact["value"])
	case "dynamic":
		description := "dynamic: " + describeValue(fact["source"])
		if resolved, ok := fact["resolved"]; ok {
			description += ", resolves to " + describeValue(resolved)
		}

		return description
	}

	return "unknown: " + describeValue(fact["reason"])
}

func describeValue(value any) string {
	if text, ok := value.(string); ok {
		return text
	}
	var encoded bytes.Buffer
	encoder := json.NewEncoder(&encoded)
	encoder.SetEscapeHTML(false)
	_ = encoder.Encode(value)

	return string(bytes.TrimSpace(encoded.Bytes()))
}
