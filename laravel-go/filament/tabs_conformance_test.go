package filament_test

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func tabsConformancePage() *filament.Page {
	return filament.NewPage("tabs").Content([]filament.Component{
		forms.NewForm("edit").Schema([]filament.Component{
			schemas.NewTabs("Settings").ID("account-settings").PersistTab(true).PersistTabInQueryStringKey("settings").
				ActiveTab(2).Vertical(true).Scrollable(false).Contained(false).ActivateTabOnFocus(true).
				Tabs([]*schemas.Tab{
					schemas.NewTab("Profile").ID("profile-panel").ExtraAttributes(map[string]string{"id": "profile-header"}).
						Columns(2).Icon(filament.HeroiconOutlinedUser).IconPosition(filament.IconPositionAfter).Badge(0).
						Schema([]filament.Component{forms.NewTextInput("name").Default("Ada")}),
					schemas.NewTab("Billing").Key("billing").
						Badge(func(ctx *filament.Context) (string, error) { return ctx.String("name"), nil }).
						BadgeColor(func(ctx *filament.Context, badge string) (filament.Color, error) {
							if badge == "Grace" {
								return filament.ColorSuccess, nil
							}

							return filament.ColorWarning, nil
						}).
						BadgeIcon(filament.HeroiconOutlinedCheck).BadgeIconPosition(filament.IconPositionAfter).
						BadgeTooltip(filament.When(filament.State("name").Is("Grace"), "Account owner", "Member")).LazyLoadedBadge(true).
						Schema(filament.NewSchema(forms.NewTextInput("email").Required(true)).LazyLoaded(true)),
					schemas.NewTab("Stats").Key("project.stats").LazyLoaded(true),
					schemas.NewTab("Secret").Hidden(true).Badge("Private").LazyLoadedBadge(true),
				}),
		}),
	})
}
