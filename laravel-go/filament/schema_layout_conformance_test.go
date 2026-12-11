package filament_test

import "github.com/filamentphp/filament-laravel-go"

func schemaLayoutConformancePage() *filament.Page {
	return filament.NewPage("schema-layout").Schema(filament.NewSchema([]filament.Component{
		filament.NewSection("Empty").Key("empty").Schema(filament.NewSchema(nil).Columns(4)),
		filament.NewSection("Hidden").Key("hidden").Hidden(true).
			Schema(filament.NewSchema([]filament.Component{filament.NewText("Never sent")}).Columns(4)),
		filament.NewForm("layout").
			FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"contacts": map[string]any{"i1": map[string]any{}}}, nil
			}).
			Schema(filament.NewSchema([]filament.Component{
				filament.NewTextInput("mode").Default("wide").Live(true).RendersOnly([]string{"details"}),
				filament.NewSection("Details").Key("details").Schema(func(ctx *filament.Context) (*filament.Schema, error) {
					columns := 1
					if ctx.String("mode") == "wide" {
						columns = 3
					}

					return filament.NewSchema([]filament.Component{
						filament.NewTextInput("first").Default("Ada"),
						filament.NewTextInput("last").Default("Lovelace"),
					}).Columns(columns), nil
				}),
				filament.NewRepeater("contacts").Schema(filament.NewSchema([]filament.Component{
					filament.NewTextInput("city").Default("York"),
					filament.NewTextInput("country").Default("GB"),
				}).Columns(2)),
			}).Columns(2)),
		filament.NewForm("other").Schema([]filament.Component{filament.NewTextInput("first").Default("Separate")}),
	}).Columns(2))
}
