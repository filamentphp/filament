// Package pages holds the admin panel's pages, one per file.
package pages

import "github.com/filamentphp/filament-laravel-go"

func Dashboard() *filament.Page {
	return filament.NewPage("dashboard").Title("Dashboard").Schema([]filament.Component{
		filament.NewSection("Welcome").
			Description("Your workspace, built with Laravel Go.").
			Schema([]filament.Component{filament.NewText("Choose a page from the navigation to get started.")}),
		filament.NewSection("Publication status").
			Description("Text styling follows form values without a server request.").
			Schema([]filament.Component{
				filament.NewForm("publication").
					FillUsing(fillFromSession("dashboard-publication", map[string]any{})).
					SubmitUsing(saveToSession("dashboard-publication")).
					Schema([]filament.Component{
						filament.NewSelect("status").Options([]filament.SelectOption{
							filament.NewSelectOption("draft", "Draft"),
							filament.NewSelectOption("published", "Published"),
							filament.NewSelectOption("hidden", "Hidden"),
						}).Default("draft"),
						filament.NewText("").
							Content(filament.When(filament.State("status").Is("published"), "Ready for readers", "Not published yet")).
							Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning)).
							Size(filament.When(filament.State("status").Is("published"), filament.TextSizeLg, filament.TextSizeSm)).
							Weight(filament.When(filament.State("status").Is("published"), filament.TextWeightSemibold, filament.TextWeightNormal)).
							Badge(filament.State("status").Is("published")).
							Hidden(filament.State("status").Is("hidden")),
					}),
			}),
		filament.NewSection("Text presentation").
			Description("Semantic colors work for ordinary text and passive badges.").
			Schema([]filament.Component{
				filament.NewText("Neutral").Badge(true),
				filament.NewText("Primary").Color(filament.ColorPrimary).Badge(true),
				filament.NewText("Published").Color(filament.ColorSuccess).Badge(true),
				filament.NewText("Information").Color(filament.ColorInfo).Badge(true),
				filament.NewText("Needs review").Color(filament.ColorWarning).Badge(true),
				filament.NewText("Changes required").Color(filament.ColorDanger).Badge(true),
				filament.NewText("Extra small").Size(filament.TextSizeXs),
				filament.NewText("Small (default)").Size(filament.TextSizeSm),
				filament.NewText("Medium").Size(filament.TextSizeMd).Weight(filament.TextWeightMedium),
				filament.NewText("Large").Size(filament.TextSizeLg).Weight(filament.TextWeightSemibold),
				filament.NewText("Extra large").Size(filament.TextSizeXl).Weight(filament.TextWeightBold),
				filament.NewText("Awaiting editorial approval before this article is published to all readers.").Color(filament.ColorWarning).Badge(true),
			}),
	})
}
