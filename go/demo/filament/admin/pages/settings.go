package pages

import (
	"context"
	"strings"
	"sync"

	"github.com/filamentphp/filament-go"
)

// siteSettings are the site's settings. The demo keeps them in memory, so they
// reset when it restarts.
type siteSettings struct {
	SiteName     string   `json:"site_name"`
	SupportEmail string   `json:"support_email"`
	Country      *string  `json:"country"`
	City         *string  `json:"city"`
	Owner        *string  `json:"owner"`
	Tags         []string `json:"tags"`
}

var (
	settingsMu sync.Mutex
	settings   = siteSettings{SiteName: "Filament Demo", Tags: []string{}}
)

var countries = []filament.SelectOption{
	filament.Option("fr", "France"),
	filament.Option("gb", "United Kingdom"),
	filament.Option("us", "United States"),
}

var people = []filament.SelectOption{
	filament.Option("1", "Ada Lovelace"),
	filament.Option("2", "Alan Turing"),
	filament.Option("3", "Grace Hopper"),
	filament.Option("4", "Katherine Johnson"),
	filament.Option("5", "Linus Torvalds"),
	filament.Option("6", "Margaret Hamilton"),
}

func cities(country string) []filament.SelectOption {
	names := map[string][]string{
		"fr": {"Lyon", "Marseille", "Paris"},
		"gb": {"Edinburgh", "London", "Manchester"},
		"us": {"Chicago", "New York", "San Francisco"},
	}[country]

	options := make([]filament.SelectOption, 0, len(names))
	for _, name := range names {
		options = append(options, filament.Option(name, name))
	}

	return options
}

func Settings() *filament.Page {
	return filament.NewPage("settings").WithTitle("Settings").WithSchema(
		filament.NewForm("settings").
			WithFill(func(context.Context) (any, error) {
				settingsMu.Lock()
				defer settingsMu.Unlock()

				return settings, nil
			}).
			WithSubmit(func(_ context.Context, state filament.FormState) error {
				var submitted siteSettings
				if err := state.Decode(&submitted); err != nil {
					return err
				}

				settingsMu.Lock()
				defer settingsMu.Unlock()

				settings = submitted

				return nil
			}).
			WithSchema(
				filament.NewSection("General").WithSchema(
					filament.NewTextInput("site_name").WithLabel("Site name").Required().WithMaxLength(255),
					filament.NewTextInput("support_email").
						WithLabel("Support email").
						Email().
						WithHelperText("Customers reply to this address."),
				),
				filament.NewSection("Location").WithSchema(
					filament.NewSelect("country").
						WithLabel("Country").
						WithPlaceholder("Select a country").
						WithOptions(countries...).
						Searchable().
						Required(),
					filament.NewSelect("city").
						WithLabel("City").
						WithPlaceholder("Select a city").
						DependsOn("country").
						WithOptionsUsing(func(_ context.Context, state filament.FormState) ([]filament.SelectOption, error) {
							return cities(state.String("country")), nil
						}).
						WithHelperText("The cities change with the country."),
				),
				filament.NewSection("Ownership").WithSchema(
					filament.NewSelect("owner").
						WithLabel("Owner").
						WithPlaceholder("Search for a person").
						WithSearchUsing(func(_ context.Context, _ filament.FormState, search string) ([]filament.SelectOption, error) {
							var matches []filament.SelectOption
							for _, person := range people {
								if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
									matches = append(matches, person)
								}
							}

							return matches, nil
						}).
						WithOptionLabelUsing(func(_ context.Context, _ filament.FormState, id string) (string, bool, error) {
							for _, person := range people {
								if person.Value == id {
									return person.Label, true, nil
								}
							}

							return "", false, nil
						}),
					filament.NewSelect("tags").
						WithLabel("Tags").
						Multiple().
						WithPlaceholder("Select tags").
						WithOptions(
							filament.Option("news", "News"),
							filament.Option("guides", "Guides"),
							filament.Option("releases", "Releases"),
						),
				),
			),
	)
}
