package filament_test

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func flexLayoutConformancePage() *filament.Page {
	return filament.NewPage("flex-layout").Content([]filament.Component{recordingConformanceForm("profile",
		forms.NewTextInput("mode").Default("wide").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"row"}),
		schemas.NewFlex(filament.NewSchema(
			forms.NewTextInput("name").Default("Ada").Required(true).Grow(filament.State("/mode").Is("wide")),
			newConformanceNode("custom", "custom", nil).Grow(func(ctx *filament.Context) (bool, error) {
				return ctx.String("/mode") != "wide", nil
			}).Schema([]filament.Component{
				forms.NewTextInput("city").Default("York").Required(true).Grow(false),
				forms.NewTextInput("secret").Default("Hidden").Hidden(true),
			}),
		).Dense(true)).Key("row").StatePath("details").
			From(filament.When(filament.State("/mode").Is("wide"), filament.BreakpointMd, filament.BreakpointXl)).
			Alignment(func(ctx *filament.Context) (filament.Alignment, error) {
				if ctx.String("/mode") == "wide" {
					return filament.AlignmentBetween, nil
				}

				return filament.AlignmentEnd, nil
			}).VerticallyAlignEnd(),
		schemas.NewFlex([]filament.Component{
			schemas.NewText("Intrinsic").Grow(false).WithoutGrow(),
			actions.NewAction("save"),
			actions.NewActionGroup("more").Grow(true),
		}).Key("defaults").
			From(filament.BreakpointXl).WithoutFrom().AlignCenter().AlignStart().VerticallyAlignEnd().VerticallyAlignStart(),
	)})
}
