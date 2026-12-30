// Package pages holds the admin panel's pages, one per file.
package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func Dashboard() *filament.Page {
	return filament.NewPage("dashboard").Title("Dashboard").Content([]filament.Component{
		schemas.NewSection("Welcome").
			Description("Your workspace, built with Laravel Go.").
			Schema([]filament.Component{schemas.NewText("Choose a page from the navigation to get started.")}),
		schemas.NewSection("This month").
			Description("Stats load their values on each request.").
			Contained(false).
			Columns(filament.Columns{"md": 2, "xl": 4}).
			Schema([]filament.Component{
				schemas.NewStat("Projects", func(ctx *filament.Context) (int, error) {
					query, err := ctx.NewQuery[models.Project]()
					if err != nil {
						return 0, err
					}

					return query.Count(ctx)
				}).
					Icon(filament.HeroiconOutlinedFolder).
					Numeric(),
				schemas.NewStat("Tasks", func(ctx *filament.Context) (int, error) {
					query, err := ctx.NewQuery[models.Task]()
					if err != nil {
						return 0, err
					}

					return query.Count(ctx)
				}).
					Numeric().
					Suffix(" total").
					Chart([]int{4, 6, 5, 9, 8, 12}).
					Color(filament.ColorSuccess),
				schemas.NewStat("Refunds", 0).
					Money("usd").
					Description("3% fewer than last month").
					DescriptionIcon(filament.HeroiconArrowTrendingDown).
					DescriptionIconPosition(filament.IconPositionBefore).
					Chart([]float64{9, 7, 8, 4, 3, 2}).
					Color(filament.ColorSuccess),
				schemas.NewStat("Satisfaction", nil).
					Suffix("%"),
			}),
		schemas.NewSection("Publication status").
			Description("Text styling follows form values without a server request.").
			Schema([]filament.Component{
				forms.NewForm("publication").
					FillUsing(fillFromSession("dashboard-publication", map[string]any{})).
					SubmitUsing(saveToSession("dashboard-publication")).
					Schema([]filament.Component{
						forms.NewSelect("status").Options([][2]string{
							{"draft", "Draft"},
							{"published", "Published"},
							{"hidden", "Hidden"},
						}).Default("draft"),
						schemas.NewText(filament.When(filament.State("status").Is("published"), "Ready for readers", "Not published yet")).
							Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning)).
							Size(filament.When(filament.State("status").Is("published"), filament.TextSizeLarge, filament.TextSizeSmall)).
							Weight(filament.When(filament.State("status").Is("published"), filament.FontWeightSemiBold, filament.FontWeightNormal)).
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
				schemas.NewText("Extra small").Size(filament.TextSizeExtraSmall),
				schemas.NewText("Small (default)").Size(filament.TextSizeSmall),
				schemas.NewText("Medium").Size(filament.TextSizeMedium).Weight(filament.FontWeightMedium),
				schemas.NewText("Large").Size(filament.TextSizeLarge).Weight(filament.FontWeightSemiBold),
				schemas.NewText("Extra large").Size(filament.TextSizeExtraLarge).Weight(filament.FontWeightBold),
				schemas.NewText("Awaiting editorial approval before this article is published to all readers.").Color(filament.ColorWarning).Badge(true),
			}),
	})
}
