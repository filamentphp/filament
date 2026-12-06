package pages

import (
	"context"
	"strings"
	"time"

	"github.com/filamentphp/filament-go"
	"go.laravel.com/cache"

	"app/filament/rating"
)

// siteSettings are the site's settings. The demo keeps them in the cache, so
// each test app has its own.
type siteSettings struct {
	SiteName     string   `json:"site_name"`
	SupportEmail *string  `json:"support_email"`
	Satisfaction *int     `json:"satisfaction"`
	Country      *string  `json:"country"`
	City         *string  `json:"city"`
	Owner        *string  `json:"owner"`
	Tags         []string `json:"tags"`
	Members      []member `json:"members"`
	BillingType  *string  `json:"billing_type"`
	// Only the fields of the billing type are submitted.
	BillingName *string `json:"billing_name"`
	CompanyName *string `json:"company_name"`
	VATNumber   *string `json:"vat_number"`
}

type member struct {
	Name *string `json:"name"`
	Role *string `json:"role"`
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
	filament.NewSelectOption("fr", "France"),
	filament.NewSelectOption("gb", "United Kingdom"),
	filament.NewSelectOption("us", "United States"),
}

var people = []filament.SelectOption{
	filament.NewSelectOption("1", "Ada Lovelace"),
	filament.NewSelectOption("2", "Alan Turing"),
	filament.NewSelectOption("3", "Grace Hopper"),
	filament.NewSelectOption("4", "Katherine Johnson"),
	filament.NewSelectOption("5", "Linus Torvalds"),
	filament.NewSelectOption("6", "Margaret Hamilton"),
}

var citiesByCountry = map[string][]string{
	"fr": {"Lyon", "Marseille", "Paris"},
	"gb": {"Edinburgh", "London", "Manchester"},
	"us": {"Chicago", "New York", "San Francisco"},
}

func cities(country string) []filament.SelectOption {
	names := citiesByCountry[country]

	options := make([]filament.SelectOption, 0, len(names))
	for _, name := range names {
		options = append(options, filament.NewSelectOption(name, name))
	}

	return options
}

func Settings() *filament.Page {
	return filament.NewPage("settings").WithTitle("Settings").WithSchema(
		filament.NewForm("settings").
			WithFillUsing(func(ctx *filament.Context) (any, error) {
				return loadSettings(ctx)
			}).
			WithSubmit(func(ctx *filament.Context, submitted siteSettings) error {
				return cache.Put(ctx, settingsKey, submitted, settingsLifetime)
			}).
			WithSchema(
				filament.NewSection("General").WithSchema(
					filament.NewTextInput("site_name").WithLabel("Site name").Required().WithMaxLength(255),
					filament.NewTextInput("support_email").
						WithLabel("Support email").
						Email().
						WithHelperText("Customers reply to this address."),
					rating.New("satisfaction").
						WithLabel("Satisfaction").
						WithHelperText("A custom field, which the demo app defines."),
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
							filament.NewSelectOption("news", "News"),
							filament.NewSelectOption("guides", "Guides"),
							filament.NewSelectOption("releases", "Releases"),
						),
				),
				filament.NewSection("Team").WithSchema(
					filament.NewRepeater("members").
						WithLabel("Members").
						WithAddLabel("Add member").
						WithSchema(
							filament.NewTextInput("name").WithLabel("Name").Required(),
							filament.NewSelect("role").
								WithLabel("Role").
								WithPlaceholder("Select a role").
								WithOptions(filament.NewSelectOption("admin", "Admin"), filament.NewSelectOption("editor", "Editor")),
						),
				),
				filament.NewSection("Billing").
					WithKey("billing").
					WithDescriptionUsing(func(ctx *filament.Context) (string, error) {
						switch ctx.String("billing_type") {
						case "company":
							return "Billing a company.", nil
						case "person":
							return "Billing a person.", nil
						default:
							return "The fields change with the billing type.", nil
						}
					}).
					WithSchemaUsing(billingFields),
			),
	)
}

// billingFields returns the billing fields for the billing type the user
// chose.
func billingFields(ctx *filament.Context) ([]filament.Component, error) {
	fields := []filament.Component{
		filament.NewSelect("billing_type").
			WithLabel("Billing type").
			WithPlaceholder("Select a billing type").
			WithOptions(filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")).
			Live(),
	}

	switch ctx.String("billing_type") {
	case "person":
		fields = append(fields, filament.NewTextInput("billing_name").WithLabel("Full name").Required())
	case "company":
		fields = append(fields,
			filament.NewTextInput("company_name").WithLabel("Company name").Required(),
			filament.NewTextInput("vat_number").WithLabel("VAT number"),
		)
	}

	return fields, nil
}
