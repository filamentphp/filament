package filament_test

import (
	"errors"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
)

func entriesConformancePage() *filament.Page {
	data := map[string]any{
		"customer": map[string]any{
			"contacts": []any{map[string]any{"display_name": "Ada"}},
			"secret":   "not for the browser",
		},
		"plan": "Private",
	}

	return filament.NewPage("entries").Schema(filament.NewSchema([]filament.Component{
		filament.NewEntry("customer.contacts.0.display_name").Key("customer").Data(data).
			Default(func(*filament.Context) (any, error) { return nil, errors.New("unused default evaluated") }).
			InlineLabel(true).Alignment(filament.AlignmentEnd).
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Customer: %v", ctx.EntryValue()), nil }).
			URL("/customers/42").OpenURLInNewTab(true).
			Slot("belowLabel", []filament.Component{filament.NewText("Primary contact")}),
		filament.NewEntry("count").Value(0).Default(9).Placeholder("Unknown").HiddenLabel(true),
		filament.NewEntry("enabled").Value(false).Default(true),
		filament.NewEntry("plan").Data(data).Value(nil).Default("Standard").
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Plan: %v", ctx.EntryValue()), nil }),
		filament.NewEntry("missing").Data(data).Placeholder("Not provided"),
		filament.NewEntry("secret").Key("secret").Hidden(true).
			Value(func(*filament.Context) (any, error) { return nil, errors.New("hidden value evaluated") }).
			Slot("afterContent", func(*filament.Context) ([]filament.Component, error) {
				return nil, errors.New("hidden slot evaluated")
			}),
		newScore("rating").Value(4).Maximum(5),
		filament.NewEntry("boundary").Value(9007199254740991),
		filament.NewEntry("identifier").Value(9007199254740993),
		filament.NewEntry("negative").Default(-9007199254740993),
		recordingConformanceFormWithFill("edit", map[string]any{"city": "Bath"},
			filament.NewTextInput("city"),
			filament.NewEntry("summary").
				Value(func(ctx *filament.Context) (any, error) { return "City: " + ctx.String("city"), nil }).
				Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
		),
		filament.NewSection("Account").Key("account").Schema(filament.NewSchema([]filament.Component{
			filament.NewSection("Contacts").Schema(filament.NewSchema([]filament.Component{
				filament.NewEntry("name"),
				filament.NewEntry("region").Default("Local").
					Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Region: %v", ctx.EntryValue()), nil }),
				filament.NewEntry("name").Data(map[string]any{"name": "Override"}).InlineLabel(false),
				filament.NewEntry("name").Value("   ").Placeholder("Unknown"),
				newScore("rating").Value(4).Maximum(5),
				filament.NewEntry("secret").Hidden(func(*filament.Context) (bool, error) { return true, nil }).
					Value(func(*filament.Context) (any, error) { return nil, errors.New("hidden value evaluated") }),
			}).EntryDataPath("contacts.0")),
		}).EntryDataPath("account").InlineLabel(true)),
		filament.NewEntry("name"),
		filament.NewEntry("account.contacts.00.name"),
		filament.NewEntry("missing").Value("").Default("  ").Placeholder("Unknown"),
		filament.NewEntry("code").Value("0").Default("other"),
	}).EntryData(map[string]any{
		"account": map[string]any{
			"contacts": []any{map[string]any{"name": "Ada", "region": "  ", "secret": "Private"}},
		},
		"name":   "Root",
		"secret": "Private",
	}))
}
