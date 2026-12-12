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
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Customer: %v", ctx.EntryValue()), nil }).
			URL("/customers/42").OpenURLInNewTab(true).
			Slot("belowLabel", []filament.Component{filament.NewText("Primary contact")}),
		filament.NewTextEntry("count").Value(0).Default(9).Placeholder("Unknown").HiddenLabel(true),
		filament.NewTextEntry("enabled").Value(false).Default(true),
		filament.NewTextEntry("plan").Value(nil).Default("Standard").
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Plan: %v", ctx.EntryValue()), nil }),
		filament.NewTextEntry("missing").Placeholder("Not provided"),
		filament.NewTextEntry("secret").Key("secret").Hidden(true).
			Value(func(*filament.Context) (any, error) { return nil, errors.New("hidden value evaluated") }).
			Slot("afterContent", func(*filament.Context) ([]filament.Component, error) {
				return nil, errors.New("hidden slot evaluated")
			}),
		newScore("rating").Value(4).Maximum(5),
		filament.NewTextEntry("boundary").Value(9007199254740991),
		filament.NewTextEntry("identifier").Value(9007199254740993),
		filament.NewTextEntry("negative").Default(-9007199254740993),
		recordingConformanceFormWithFill("edit", map[string]any{"city": "Bath"},
			filament.NewTextInput("city"),
			filament.NewTextEntry("summary").
				Value(func(ctx *filament.Context) (any, error) { return "City: " + ctx.String("city"), nil }).
				Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
			filament.NewSection("Preview").Schema(filament.NewSchema([]filament.Component{
				filament.NewTextEntry("city"),
				filament.NewTextEntry("city").Default("Unknown"),
				filament.NewTextEntry("city").Value("Original"),
				filament.NewTextEntry("summary").Placeholder("Missing"),
				filament.NewTextEntry("delivery").
					Value(filament.When(filament.State("city").Is("York"), "Local", "")).
					Default(filament.When(filament.State("city").Is("Bath"), "Courier", "Standard")),
			}).FromState(true)),
		),
		filament.NewSection("Account").Key("account").Schema(filament.NewSchema([]filament.Component{
			filament.NewSection("Contacts").Schema(filament.NewSchema([]filament.Component{
				filament.NewTextEntry("name").ColumnSpanFull(),
				filament.NewTextEntry("region").Default("Local").
					Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Region: %v", ctx.EntryValue()), nil }),
				filament.NewTextEntry("name").Value("Override").InlineLabel(false),
				filament.NewTextEntry("name").Value("   ").Placeholder("Unknown"),
				newScore("rating").Value(4).Maximum(5),
				filament.NewTextEntry("secret").Hidden(func(*filament.Context) (bool, error) { return true, nil }).
					Value(func(*filament.Context) (any, error) { return nil, errors.New("hidden value evaluated") }),
			}).DataPath("contacts.0").Columns(filament.Columns{"md": 2}).Gap(filament.GapCompact)),
		}).DataPath("account").InlineLabel(true)),
		filament.NewTextEntry("name"),
		filament.NewTextEntry("account.contacts.00.name"),
		filament.NewTextEntry("missing").Value("").Default("  ").Placeholder("Unknown"),
		filament.NewTextEntry("code").Value("0").Default("other"),
	}).Data(map[string]any{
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
	}))
}
