package filament_test

import (
	"errors"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
)

func entriesConformancePage() *filament.Page {
	return filament.NewPage("entries").Schema(filament.NewSchema([]filament.Component{
		filament.NewTextEntry("customer.contacts.0.display_name").Key("customer").
			Default(func(*filament.Context) (any, error) { return nil, errors.New("unused default evaluated") }).
			InlineLabel(true).Alignment(filament.AlignmentEnd).
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Customer: %v", ctx.EntryState()), nil }).
			URL("/customers/42").OpenURLInNewTab(true).
			Slot("belowLabel", []filament.Component{filament.NewText("Primary contact")}),
		filament.NewTextEntry("count").State(0).Default(9).Placeholder("Unknown").HiddenLabel(true),
		filament.NewTextEntry("enabled").State(false).Default(true),
		filament.NewTextEntry("plan").State(nil).Default("Standard").
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Plan: %v", ctx.EntryState()), nil }),
		filament.NewTextEntry("missing").Placeholder("Not provided"),
		filament.NewTextEntry("secret").Key("secret").Hidden(true).
			State(func(*filament.Context) (any, error) { return nil, errors.New("hidden state evaluated") }).
			Slot("afterContent", func(*filament.Context) ([]filament.Component, error) {
				return nil, errors.New("hidden slot evaluated")
			}),
		newScore("rating").State(4).Maximum(5),
		filament.NewTextEntry("boundary").State(9007199254740991),
		filament.NewTextEntry("identifier").State(9007199254740993),
		filament.NewTextEntry("negative").Default(-9007199254740993),
		recordingConformanceFormWithFill("edit", map[string]any{"city": "Bath"},
			filament.NewTextInput("city"),
			filament.NewTextEntry("summary").
				State(func(ctx *filament.Context) (any, error) { return "City: " + ctx.String("city"), nil }).
				Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
			filament.NewSection("Preview").Schema(filament.NewSchema([]filament.Component{
				filament.NewTextEntry("city"),
				filament.NewTextEntry("city").Default("Unknown"),
				filament.NewTextEntry("city").State("Original"),
				filament.NewTextEntry("summary").Placeholder("Missing"),
				filament.NewTextEntry("delivery").
					State(filament.When(filament.State("city").Is("York"), "Local", "")).
					Default(filament.When(filament.State("city").Is("Bath"), "Courier", "Standard")),
			}).FromState(true)),
		),
		filament.NewSection("Account").Key("account").StatePath("account").Schema(filament.NewSchema([]filament.Component{
			filament.NewSection("Contacts").StatePath("contacts.0").Schema(filament.NewSchema([]filament.Component{
				filament.NewTextEntry("name").ColumnSpanFull(),
				filament.NewTextEntry("region").Default("Local").
					Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Region: %v", ctx.EntryState()), nil }),
				filament.NewTextEntry("name").State("Override").InlineLabel(false),
				filament.NewTextEntry("name").State("   ").Placeholder("Unknown"),
				newScore("rating").State(4).Maximum(5),
				filament.NewTextEntry("secret").Hidden(func(*filament.Context) (bool, error) { return true, nil }).
					State(func(*filament.Context) (any, error) { return nil, errors.New("hidden state evaluated") }),
			}).Columns(filament.Columns{"md": 2}).Gap(filament.GapCompact)),
		}).InlineLabel(true)),
		filament.NewTextEntry("name"),
		filament.NewTextEntry("account.contacts.00.name"),
		filament.NewTextEntry("missing").State("").Default("  ").Placeholder("Unknown"),
		filament.NewTextEntry("code").State("0").Default("other"),
		filament.NewSection("Breakdown").StatePath("summary").Schema(filament.NewSchema([]filament.Component{
			filament.NewTextEntry("total").Tooltip(func(ctx *filament.Context) (string, error) {
				breakdown, err := ctx.Subject[map[string]any]()
				if err != nil || breakdown == nil {
					return "", err
				}
				parent, err := ctx.ParentSubject[map[string]any]()
				if err != nil || parent == nil {
					return "", err
				}

				return fmt.Sprintf("%v: %v", (*parent)["name"], (*breakdown)["total"]), nil
			}),
		}).Subject(filament.NewMapSubject(map[string]any{"total": 42}))),
	}).Subject(filament.NewMapSubject(map[string]any{
		"customer": map[string]any{
			"contacts": []any{map[string]any{"display_name": "Ada"}},
			"secret":   "not for the browser",
		},
		"plan": "Private",
		"account": map[string]any{
			"contacts": []any{map[string]any{"name": "Ada", "region": "  ", "secret": "Private"}},
		},
		"name":   "Root",
		"secret": "Private",
	})))
}
