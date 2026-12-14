// Package pages holds the admin panel's pages, one per file.
package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Dashboard() *filament.Page {
	return filament.NewPage("dashboard").Title("Dashboard").Schema([]filament.Component{
		schemas.NewSection("Welcome").
			Description("Your workspace, built with Laravel Go.").
			Schema([]filament.Component{schemas.NewText("Choose a page from the navigation to get started.")}),
		schemas.NewSection("Publication status").
			Description("Text styling follows form values without a server request.").
			Schema([]filament.Component{
				forms.NewForm("publication").
					FillUsing(fillFromSession("dashboard-publication", map[string]any{})).
					SubmitUsing(saveToSession("dashboard-publication")).
					Schema([]filament.Component{
						forms.NewSelect("status").Options([]forms.SelectOption{
							forms.NewSelectOption("draft", "Draft"),
							forms.NewSelectOption("published", "Published"),
							forms.NewSelectOption("hidden", "Hidden"),
						}).Default("draft"),
						schemas.NewText("").
							Content(filament.When(filament.State("status").Is("published"), "Ready for readers", "Not published yet")).
							Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning)).
							Size(filament.When(filament.State("status").Is("published"), schemas.TextSizeLg, schemas.TextSizeSm)).
							Weight(filament.When(filament.State("status").Is("published"), schemas.TextWeightSemibold, schemas.TextWeightNormal)).
							Badge(filament.State("status").Is("published")).
							Hidden(filament.State("status").Is("hidden")),
					}),
			}),
		schemas.NewSection("Text presentation").
			Description("Semantic colors work for ordinary text and passive badges.").
			Schema([]filament.Component{
				schemas.NewText("Neutral").Badge(true),
				schemas.NewText("Primary").Color(filament.ColorPrimary).Badge(true),
				schemas.NewText("Published").Color(filament.ColorSuccess).Badge(true),
				schemas.NewText("Information").Color(filament.ColorInfo).Badge(true),
				schemas.NewText("Needs review").Color(filament.ColorWarning).Badge(true),
				schemas.NewText("Changes required").Color(filament.ColorDanger).Badge(true),
				schemas.NewText("Extra small").Size(schemas.TextSizeXs),
				schemas.NewText("Small (default)").Size(schemas.TextSizeSm),
				schemas.NewText("Medium").Size(schemas.TextSizeMd).Weight(schemas.TextWeightMedium),
				schemas.NewText("Large").Size(schemas.TextSizeLg).Weight(schemas.TextWeightSemibold),
				schemas.NewText("Extra large").Size(schemas.TextSizeXl).Weight(schemas.TextWeightBold),
				schemas.NewText("Awaiting editorial approval before this article is published to all readers.").Color(filament.ColorWarning).Badge(true),
			}),
	})
}
