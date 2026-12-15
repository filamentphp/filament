package filament_test

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func schemaLayoutConformancePage() *filament.Page {
	return filament.NewPage("schema-layout").Content(filament.NewSchema([]filament.Component{
		schemas.NewSection("Empty").Key("empty").Columns(4),
		schemas.NewSection("Hidden").Key("hidden").Hidden(true).ColumnSpanFull().
			Columns(4).Schema([]filament.Component{schemas.NewText("Never sent")}),
		forms.NewForm("layout").ColumnSpanFull().
			FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"contacts": map[string]any{"i1": map[string]any{}}}, nil
			}).
			Columns(filament.Columns{"md": 2}).Gap(false).
			Schema([]filament.Component{
				forms.NewTextInput("mode").Default("wide").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"details"}),
				schemas.NewSection("Details").Key("details").
					ColumnSpan(filament.ColumnSpans{"md": {Count: 2}, "xl": {Full: true}}).
					Schema(func(ctx *filament.Context) (*filament.Schema, error) {
						schema := filament.NewSchema([]filament.Component{
							forms.NewTextInput("first").Default("Ada").ColumnSpan(2),
							forms.NewTextInput("last").Default("Lovelace"),
						})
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
	}).Columns(filament.Columns{"md": 2, "xl": 3}).Dense(true))
}
