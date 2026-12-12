package filament_test

import "github.com/filamentphp/filament-laravel-go"

func schemaLayoutConformancePage() *filament.Page {
	return filament.NewPage("schema-layout").Schema(filament.NewSchema([]filament.Component{
		filament.NewSection("Empty").Key("empty").Schema(filament.NewSchema(nil).Columns(4)),
		filament.NewSection("Hidden").Key("hidden").Hidden(true).ColumnSpanFull().
			Schema(filament.NewSchema([]filament.Component{filament.NewText("Never sent")}).Columns(4)),
		filament.NewForm("layout").ColumnSpanFull().
			FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"contacts": map[string]any{"i1": map[string]any{}}}, nil
			}).
			Schema(filament.NewSchema([]filament.Component{
				filament.NewTextInput("mode").Default("wide").Live(true).RendersOnly([]string{"details"}),
				filament.NewSection("Details").Key("details").
					ColumnSpan(filament.ColumnSpans{"md": {Count: 2}, "xl": {Full: true}}).
					Schema(func(ctx *filament.Context) (*filament.Schema, error) {
						schema := filament.NewSchema([]filament.Component{
							filament.NewTextInput("first").Default("Ada").ColumnSpan(2),
							filament.NewTextInput("last").Default("Lovelace"),
						})
						if ctx.String("mode") == "wide" {
							schema.Columns(3).Gap(filament.GapCompact)
						}

						return schema, nil
					}),
				filament.NewRepeater("contacts").Schema(filament.NewSchema([]filament.Component{
					filament.NewTextInput("city").Default("York"),
					filament.NewTextInput("country").Default("GB"),
				}).Columns(2)),
			}).Columns(filament.Columns{"md": 2}).Gap(filament.GapNone)),
		filament.NewForm("other").Schema([]filament.Component{filament.NewTextInput("first").Default("Separate")}),
	}).Columns(filament.Columns{"md": 2, "xl": 3}).Gap(filament.GapCompact))
}
