package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Callouts() *filament.Page {
	reviewed := filament.State("reviewed").IsTrue()

	return filament.NewPage("callouts").Title("Callouts").Content([]filament.Component{
		schemas.NewCallout("Scheduled maintenance").
			Description("The workspace will be read-only on Sunday from 2 AM to 4 AM.").
			Info(),
		schemas.NewCallout("Your trial ends in 3 days").
			Key("trial").
			Description("Upgrade now to keep access to all premium features.").
			Warning().
			Actions([]filament.ActionGroupItem{
				actions.NewAction("upgrade").Label("Upgrade to Pro").Button().URL("/admin/billing"),
				actions.NewAction("comparePlans").URL("/admin/billing"),
			}).
			ControlActions([]filament.ActionGroupItem{
				actions.NewAction("help").Icon(filament.HeroiconQuestionMarkCircle).IconButton().Color(filament.ColorGray).URL("/admin/contact"),
			}),
		schemas.NewCallout("Pro tip").
			Description("Press ? to see all keyboard shortcuts.").
			Color(filament.ColorIndigo).
			Icon(filament.HeroiconOutlinedLightBulb).
			IconSize(filament.IconSizeMedium),
		schemas.NewSection("Publishing").
			Description("Review the content to update the callouts.").
			Schema([]filament.Component{
				forms.NewForm("publishing").SubmitAction(false).Schema([]filament.Component{
					forms.NewCheckbox("reviewed").Label("Content has been reviewed"),
					schemas.NewCallout(filament.When(reviewed, "Ready to publish", "Review required")).
						HeadingLevel(schemas.HeadingLevelH3).
						Status(filament.When(reviewed, "success", "warning")),
					schemas.NewCallout("").
						Description("Marked as reviewed.").
						Success().
						WithoutColor().
						Visible(reviewed).
						ExtraAttributes(map[string]string{"role": "status"}),
				}),
			}),
	})
}
