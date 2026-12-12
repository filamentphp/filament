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

	return filament.NewPage("entries").Schema([]filament.Component{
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
	})
}
