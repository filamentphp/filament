package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Icons() *filament.Page {
	approved := filament.State("approved").IsTrue()

	sizes := []filament.Component{}
	for _, size := range []filament.IconSize{
		filament.IconSizeExtraSmall, filament.IconSizeSmall, filament.IconSizeMedium,
		filament.IconSizeLarge, filament.IconSizeExtraLarge, filament.IconSizeTwoExtraLarge,
	} {
		sizes = append(sizes, schemas.NewIcon(filament.HeroiconStar).Size(size))
	}

	return filament.NewPage("icons").Title("Icons").Content([]filament.Component{
		schemas.NewSection("Icon sizes").
			Description("From extra small to double extra large, with medium as the default.").
			Schema(filament.Start(sizes)),
		schemas.NewSection("Release checks").
			Description("Hover over an icon or use Tab to check the result.").
			Schema(filament.Start([]filament.Component{
				schemas.NewIcon(filament.HeroiconCheckCircle).Color(filament.ColorSuccess).Size(filament.IconSizeLarge).
					ExtraAttributes(map[string]string{"aria-label": "Tests passed"}).Tooltip("All 24 tests passed"),
				schemas.NewIcon(filament.HeroiconExclamationTriangle).Color(filament.ColorWarning).Size(filament.IconSizeLarge).
					Tooltip("Release notes missing"),
				schemas.NewIcon(filament.HeroiconXCircle).Color(filament.ColorDanger).Size(filament.IconSizeLarge).
					Tooltip("Deployment blocked"),
			})),
		schemas.NewSection("Order status").
			Schema(filament.NewSchema(
				infolists.NewIconEntry("paid").State(true).Boolean(true),
				infolists.NewIconEntry("shipped").State(false).Boolean(true),
				infolists.NewIconEntry("delivered").Boolean(true).Placeholder("Not checked"),
				infolists.NewIconEntry("checks").State([]bool{true, false, true}).
					TrueIcon(filament.HeroiconCheckBadge).FalseIcon(filament.HeroiconClock).FalseColor(filament.ColorWarning).
					Tooltip(func(ctx *filament.Context) (string, error) {
						if ctx.EntryState() == true {
							return "Passed", nil
						}

						return "Pending", nil
					}),
			).Columns(4)),
		schemas.NewSection("Review status").
			Description("Approve the changes to update the icon and its tooltip.").
			Schema([]filament.Component{
				forms.NewForm("review").SubmitAction(false).Schema(filament.Start([]filament.Component{
					forms.NewCheckbox("approved").Label("Approve changes"),
					schemas.NewIcon(filament.When(approved, filament.HeroiconCheckCircle, filament.HeroiconClock)).
						Color(filament.When(approved, filament.ColorSuccess, filament.ColorIndigo)).
						Size(filament.IconSizeLarge).
						Tooltip(filament.When(approved, "Approved", "Awaiting review")),
				})),
			}),
	})
}
