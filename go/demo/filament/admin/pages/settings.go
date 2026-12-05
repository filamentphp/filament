package pages

import (
	"context"
	"strings"
	"time"

	"github.com/filamentphp/filament-go"
	"go.laravel.com/cache"
)

// siteSettings are the site's settings. The demo keeps them in the cache, so
// each test app has its own.
type siteSettings struct {
	SiteName     string   `json:"site_name"`
	SupportEmail *string  `json:"support_email"`
	Country      *string  `json:"country"`
	City         *string  `json:"city"`
	Owner        *string  `json:"owner"`
	Tags         []string `json:"tags"`
}

const (
	settingsKey      = "admin.settings"
	settingsLifetime = 10 * 365 * 24 * time.Hour
)

func loadSettings(ctx context.Context) (siteSettings, error) {
	settings, found, err := cache.Get[siteSettings](ctx, settingsKey)
	if err != nil || found {
		return settings, err
	}

	return siteSettings{SiteName: "Filament Demo", Tags: []string{}}, nil
}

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
			WithFill(func(ctx *filament.Context) (any, error) {
				return loadSettings(ctx)
			}).
			WithSubmit(func(ctx *filament.Context) error {
				var submitted siteSettings
				if err := ctx.State.Decode(&submitted); err != nil {
					return err
				}

				return cache.Put(ctx, settingsKey, submitted, settingsLifetime)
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
						Required().
						Live().
						WithAfterStateUpdated(func(ctx *filament.Context) error {
							ctx.State.Set("city", nil)

							return nil
						}),
					filament.NewSelect("city").
						WithLabel("City").
						WithPlaceholder("Select a city").
						WithOptionsUsing(func(ctx *filament.Context) ([]filament.SelectOption, error) {
							return cities(ctx.State.String("country")), nil
						}).
						WithHelperText("The cities change with the country."),
				),
				filament.NewSection("Ownership").WithSchema(
					filament.NewSelect("owner").
						WithLabel("Owner").
						WithPlaceholder("Search for a person").
						WithSearchUsing(func(_ *filament.Context, search string) ([]filament.SelectOption, error) {
							var matches []filament.SelectOption
							for _, person := range people {
								if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
									matches = append(matches, person)
								}
							}

							return matches, nil
						}).
						WithOptionLabelUsing(func(_ *filament.Context, id string) (string, bool, error) {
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
