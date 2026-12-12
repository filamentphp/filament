package pages

import (
	"context"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/cache"

	"app/filament/rating"
)

// siteSettings are the site's settings. The demo keeps them in the cache, so
// each test app has its own.
type siteSettings struct {
	SiteName           string   `json:"site_name"`
	SupportEmail       *string  `json:"support_email"`
	Satisfaction       *int     `json:"satisfaction"`
	Country            *string  `json:"country"`
	City               *string  `json:"city"`
	Owner              *string  `json:"owner"`
	Tags               []string `json:"tags"`
	Members            []member `json:"members"`
	MailAuthentication *string  `json:"mail_authentication"`
	BillingType        *string  `json:"billing_type"`
	// Only the fields of the billing type are submitted.
	BillingName *string `json:"billing_name"`
	CompanyName *string `json:"company_name"`
	VATNumber   *string `json:"vat_number"`
	// A hidden field isn't submitted.
	ContactBy     *string `json:"contact_by"`
	Contact       *string `json:"contact"`
	Agency        *string `json:"agency"`
	AgencyContact *string `json:"agency_contact"`
}

type member struct {
	Name  *string `json:"name"`
	Role  *string `json:"role"`
	Links []link  `json:"links"`
}

type link struct {
	URL *string `json:"url"`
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

	return siteSettings{
		SiteName:           "Filament Demo",
		Tags:               []string{},
		ContactBy:          new("email"),
		MailAuthentication: new("password"),
	}, nil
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
	return filament.NewPage("settings").Title("Settings").Schema([]filament.Component{
		filament.NewForm("settings").
			FillUsing(func(ctx *filament.Context) (any, error) {
				return loadSettings(ctx)
			}).
			SubmitUsing(func(ctx *filament.Context, submitted siteSettings) error {
				return cache.Put(ctx, settingsKey, submitted, settingsLifetime)
			}).
			Schema([]filament.Component{
				filament.NewSection("General").Schema([]filament.Component{
					filament.NewTextInput("site_name").Label("Site name").Required(true).MaxLength(255),
					filament.NewTextInput("support_email").
						Label("Support email").
						Email().
						HelperText("Customers reply to this address."),
					rating.New("satisfaction").
						Label("Satisfaction").
						HelperText("A custom field, which the demo app defines."),
				}),
				// The browser follows these conditions as the user types, without a
				// request, and the server applies the same rules when it validates.
				filament.NewSection("Contact").Schema([]filament.Component{
					filament.NewSelect("contact_by").
						Label("Contact by").
						Options([]filament.SelectOption{filament.NewSelectOption("email", "Email"), filament.NewSelectOption("phone", "Phone")}),
					filament.NewTextInput("contact").
						Label(filament.When(filament.State("contact_by").Is("phone"), "Phone number", "Email address")).
						InputType(filament.Switch(filament.State("contact_by"), filament.InputTypeEmail, filament.Case("phone", filament.InputTypeTel))).
						Required(filament.State("contact_by").IsFilled()),
					filament.NewTextInput("agency").Label("Agency").HelperText("Fill in to add its contact."),
					filament.NewSection("Agency").
						Visible(filament.State("agency").IsFilled()).
						Schema([]filament.Component{filament.NewTextInput("agency_contact").Label("Agency contact").Required(true)}),
				}),
				filament.NewSection("Location").Schema([]filament.Component{
					filament.NewSelect("country").
						Label("Country").
						Placeholder("Select a country").
						Options(countries).
						Searchable(true).
						Required(true).
						Live(true).
						AfterStateUpdated(func(ctx *filament.Context) error {
							ctx.State.Set("city", nil)

							return nil
						}),
					filament.NewSelect("city").
						Label("City").
						Placeholder("Select a city").
						Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
							return cities(ctx.State.String("country")), nil
						}).
						HelperText("The cities change with the country."),
				}),
				filament.NewSection("Ownership").Schema([]filament.Component{
					filament.NewSelect("owner").
						Label("Owner").
						Placeholder("Search for a person").
						SearchOptionsUsing(func(_ *filament.Context, search string) ([]filament.SelectOption, error) {
							var matches []filament.SelectOption
							for _, person := range people {
								if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
									matches = append(matches, person)
								}
							}

							return matches, nil
						}).
						ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
							var matches []filament.SelectOption
							for _, person := range people {
								for _, value := range values {
									if person.Value == value {
										matches = append(matches, person)
									}
								}
							}

							return matches, nil
						}),
					filament.NewSelect("tags").
						Label("Tags").
						Multiple(true).
						Placeholder("Select tags").
						Options([]filament.SelectOption{
							filament.NewSelectOption("news", "News"),
							filament.NewSelectOption("guides", "Guides"),
							filament.NewSelectOption("releases", "Releases"),
						}).
						DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
							return value == "releases" && ctx.String("country") == "fr", nil
						}),
				}),
				filament.NewSection("Team").Schema([]filament.Component{
					filament.NewRepeater("members").
						Label("Members").
						AddActionLabel("Add member").
						Schema([]filament.Component{
							filament.NewTextInput("name").Label("Name").Required(true),
							filament.NewSelect("role").
								Label("Role").
								Placeholder("Select a role").
								Options([]filament.SelectOption{filament.NewSelectOption("admin", "Admin"), filament.NewSelectOption("editor", "Editor")}),
							// A repeater inside each member's item.
							filament.NewRepeater("links").
								Label("Links").
								AddActionLabel("Add link").
								Schema([]filament.Component{filament.NewTextInput("url").Label("URL").URL().Required(true)}),
						}),
				}),
				filament.NewSection("Billing").
					Key("billing").
					Description(func(ctx *filament.Context) (string, error) {
						switch ctx.String("billing_type") {
						case "company":
							return "Billing a company.", nil
						case "person":
							return "Billing a person.", nil
						default:
							return "The fields change with the billing type.", nil
						}
					}).
					Schema(billingFields),
				// The secret isn't one of the settings, so it's never filled back
				// into the form or saved.
				filament.NewSection("Mail server").Schema([]filament.Component{
					filament.NewSelect("mail_authentication").
						Label("Authentication").
						Options([]filament.SelectOption{
							filament.NewSelectOption("password", "Password"),
							filament.NewSelectOption("token", "API token"),
							filament.NewSelectOption("none", "None"),
						}),
					filament.NewTextInput("mail_secret").
						Label("Secret").
						InputType(filament.When(filament.State("mail_authentication").Is("token"), filament.InputTypeText, filament.InputTypePassword)).
						Revealable(true).
						Disabled(filament.State("mail_authentication").Is("none")),
				}),
			}),
	})
}

// billingFields returns the billing fields for the billing type the user
// chose.
func billingFields(ctx *filament.Context) ([]filament.Component, error) {
	fields := []filament.Component{
		filament.NewSelect("billing_type").
			Label("Billing type").
			Placeholder("Select a billing type").
			Options([]filament.SelectOption{filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")}).
			Live(true),
	}

	switch ctx.String("billing_type") {
	case "person":
		fields = append(fields, filament.NewTextInput("billing_name").Label("Full name").Required(true))
	case "company":
		fields = append(fields,
			filament.NewTextInput("company_name").Label("Company name").Required(true),
			filament.NewTextInput("vat_number").Label("VAT number"),
		)
	}

	return fields, nil
}
