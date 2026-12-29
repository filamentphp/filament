package filament_test

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func schemaLayoutConformancePage() *filament.Page {
	return filament.NewPage("schema-layout").Content(filament.NewSchema(
		schemas.NewSection("Empty").Key("empty").Columns(4),
		schemas.NewSection("Hidden").Key("hidden").Hidden(true).ColumnSpanFull().
			Columns(4).Schema([]filament.Component{schemas.NewText("Never sent")}),
		forms.NewForm("layout").ColumnSpan(2).ColumnSpanFull().
			FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"contacts": map[string]any{"i1": map[string]any{}}}, nil
			}).
			Columns(filament.Columns{"md": 2}).Gap(false).
			Schema([]filament.Component{
				forms.NewTextInput("mode").Default("wide").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"details"}),
				schemas.NewSection("Details").Key("details").
					ColumnSpan(filament.ColumnSpans{"md": {Count: 2}, "xl": {Full: true}}).
					Schema(func(ctx *filament.Context) (*filament.Schema, error) {
						schema := filament.NewSchema(
							forms.NewTextInput("first").Default("Ada").ColumnSpan(2),
							forms.NewTextInput("last").Default("Lovelace"),
						)
						if ctx.String("mode") == "wide" {
							schema.Columns(3).Dense(true)
						}

						return schema, nil
					}),
				forms.NewRepeater("contacts").DefaultItems(0).Cloneable(true).Columns(2).Schema([]filament.Component{
					forms.NewTextInput("city").Default("York"),
					forms.NewTextInput("country").Default("GB"),
				}),
			}),
		forms.NewForm("other").Schema([]filament.Component{forms.NewTextInput("first").Default("Separate")}),
	).Columns(filament.Columns{"md": 2, "xl": 3}).Dense(true))
}

func gridConformancePage() *filament.Page {
	wide := filament.State("mode").Is("wide")
	isWide := func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "wide", nil }
	byMode := func(wide, narrow int) func(*filament.Context) (int, error) {
		return func(ctx *filament.Context) (int, error) {
			if ctx.String("mode") == "wide" {
				return wide, nil
			}

			return narrow, nil
		}
	}

	return filament.NewPage("grid").Content(filament.NewSchema(
		forms.NewForm("profile").Columns(func(ctx *filament.Context) (int, error) {
			if ctx.String("address.mode") == "wide" {
				return 3, nil
			}

			return 1, nil
		}).Schema([]filament.Component{
			schemas.NewGroup([]filament.Component{
				forms.NewTextInput("mode").Default("wide").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"fields"}),
				schemas.NewGrid().Key("fields").GridContainer(isWide).
					Columns(filament.Columns{"@md": 2, "!@md": 2}).Columns(byMode(4, 1)).Gap(isWide).Dense(true).
					Schema([]filament.Component{
						forms.NewTextInput("city").Default("York").
							ColumnSpan(filament.ColumnSpans{"sm": {Count: 1}}).
							ColumnSpan(filament.When(wide, filament.ColumnSpans{"default": {Count: 1}, "lg": {Count: 2}}, filament.ColumnSpans{"default": {Full: true}})).
							ColumnStart(byMode(2, 1)).ColumnOrder(filament.Columns{"@md": -1, "!@md": 0}),
						newConformanceNode("custom", "summary", nil).ColumnSpan(byMode(1, 2)).ColumnOrder(byMode(0, -1)).
							Columns(filament.When(wide, filament.Columns{"@lg": 2}, filament.Columns{"lg": 1})).
							Schema([]filament.Component{schemas.NewSection("Address").HeadingLevel(schemas.HeadingLevelH2)}),
					}),
			}).Key("contact").StatePath("address").ExtraAttributes(map[string]string{"data-group": "contact"}),
			schemas.NewGrid().Schema([]filament.Component{schemas.NewSection("Notes")}),
		}),
	).RootHeadingLevel(3))
}
