package pages

import (
	"net/url"
	"path"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Images() *filament.Page {
	team := []string{"team/ada.svg", "team/lin.svg", "team/sam.svg", "team/noor.svg", "team/eli.svg", "team/mia.svg"}
	names := map[string]string{"ada": "Ada Brooks", "lin": "Lin Chen", "sam": "Sam Rivera", "noor": "Noor Haddad", "eli": "Eli Kovacs", "mia": "Mia Okafor"}
	name := func(ctx *filament.Context) (string, error) {
		image, _ := ctx.EntryState().(string)
		if full, ok := names[strings.TrimSuffix(path.Base(image), ".svg")]; ok {
			return full, nil
		}

		return "Colleague", nil
	}
	defaultImage := "data:image/svg+xml," + url.PathEscape(`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 480 270"><rect width="480" height="270" fill="#e5e7eb"/><path d="M190 170l40-50 30 35 20-20 40 35z" fill="#9ca3af"/><circle cx="300" cy="100" r="16" fill="#9ca3af"/></svg>`)

	return filament.NewPage("images").Title("Images").Content([]filament.Component{
		schemas.NewSection("Office").
			Description("A private file, shown through a temporary URL.").
			Schema(filament.NewSchema(
				infolists.NewImageEntry("photo").
					Label("Headquarters").
					Disk("images").
					Alt("Our London office").
					ImageHeight("10rem").
					Tooltip("London, opened in 2019"),
				infolists.NewImageEntry("missing").
					Label("Branch office").
					State("offices/paris.svg").
					Disk("images").
					Alt("No photo of the Paris office yet").
					ImageHeight("10rem").
					DefaultImageURL(defaultImage),
			).Subject(filament.NewMapSubject(map[string]any{"photo": "offices/london.svg"})).Columns(2)),
		schemas.NewSection("Team").
			Description("Avatars stacked with a limit. Hover over or use Tab to check each name.").
			Schema(filament.NewSchema(
				infolists.NewImageEntry("lead").
					Label("Team lead").
					State("team/ada.svg").
					Disk("images").
					Alt(name).
					ImageSize(40).
					Circular(true),
				infolists.NewImageEntry("members").
					State(team).
					Disk("images").
					Alt(name).
					Tooltip(name).
					Circular(true).
					Stacked(true).
					Limit(4).
					LimitedRemainingText(true).
					LimitedRemainingTextTooltip(names["eli"]+", "+names["mia"]),
			).Columns(2)),
		schemas.NewSection("Offices").
			Schema(filament.NewSchema(
				infolists.NewImageEntry("gallery").
					State([]string{"offices/london.svg", "offices/lisbon.svg", "offices/tokyo.svg"}).
					Disk("images").
					Alt(func(ctx *filament.Context) (string, error) {
						office, _ := ctx.EntryState().(string)
						city := strings.TrimSuffix(path.Base(office), ".svg")

						return "Our " + strings.ToUpper(city[:1]) + city[1:] + " office", nil
					}).
					Square(true).
					ImageHeight(80).
					Limit(2).
					LimitedRemainingText(true),
				infolists.NewImageEntry("banner").
					Placeholder("No banner uploaded").
					EmptyTooltip("Upload a banner from the site settings"),
			).Columns(2)),
	})
}
