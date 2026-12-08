package pages

import (
	"context"
	"strings"
	"time"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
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

	return siteSettings{SiteName: "Filament Demo", Tags: []string{}}, nil
}

var countries = []filamentlaravel.SelectOption{
	filamentlaravel.NewSelectOption("fr", "France"),
	filamentlaravel.NewSelectOption("gb", "United Kingdom"),
	filamentlaravel.NewSelectOption("us", "United States"),
}

var people = []filamentlaravel.SelectOption{
	filamentlaravel.NewSelectOption("1", "Ada Lovelace"),
	filamentlaravel.NewSelectOption("2", "Alan Turing"),
	filamentlaravel.NewSelectOption("3", "Grace Hopper"),
	filamentlaravel.NewSelectOption("4", "Katherine Johnson"),
	filamentlaravel.NewSelectOption("5", "Linus Torvalds"),
	filamentlaravel.NewSelectOption("6", "Margaret Hamilton"),
}

var citiesByCountry = map[string][]string{
	"fr": {"Lyon", "Marseille", "Paris"},
	"gb": {"Edinburgh", "London", "Manchester"},
	"us": {"Chicago", "New York", "San Francisco"},
}

func cities(country string) []filamentlaravel.SelectOption {
	names := citiesByCountry[country]

	options := make([]filamentlaravel.SelectOption, 0, len(names))
	for _, name := range names {
		options = append(options, filamentlaravel.NewSelectOption(name, name))
	}

	return options
}

func Settings() *filamentlaravel.Page {
	return filamentlaravel.NewPage("settings").Title("Settings").Schema([]filamentlaravel.Component{
		filamentlaravel.NewForm("settings").
			FillUsing(func(ctx *filamentlaravel.Context) (any, error) {
				return loadSettings(ctx)
			}).
			SubmitUsing(func(ctx *filamentlaravel.Context, submitted siteSettings) error {
				return cache.Put(ctx, settingsKey, submitted, settingsLifetime)
			}).
			Schema([]filamentlaravel.Component{
				filamentlaravel.NewSection("General").Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("site_name").Label("Site name").Required(true).MaxLength(255),
					filamentlaravel.NewTextInput("support_email").
						Label("Support email").
						Email().
						HelperText("Customers reply to this address."),
					rating.New("satisfaction").
						Label("Satisfaction").
						HelperText("A custom field, which the demo app defines."),
				}),
				// The browser follows these conditions as the user types, without a
				// request, and the server applies the same rules when it validates.
				filamentlaravel.NewSection("Contact").Schema([]filamentlaravel.Component{
					filamentlaravel.NewSelect("contact_by").
						Label("Contact by").
						Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("email", "Email"), filamentlaravel.NewSelectOption("phone", "Phone")}).
						Default("email"),
					filamentlaravel.NewTextInput("contact").
						Label(filamentlaravel.When(filamentlaravel.State("contact_by").Is("phone"), "Phone number", "Email address")).
						InputType(filamentlaravel.Switch(filamentlaravel.State("contact_by"), filamentlaravel.InputTypeEmail, filamentlaravel.Case("phone", filamentlaravel.InputTypeTel))).
						Required(filamentlaravel.State("contact_by").IsFilled()),
					filamentlaravel.NewTextInput("agency").Label("Agency").HelperText("Fill in to add its contact."),
					filamentlaravel.NewSection("Agency").
						Visible(filamentlaravel.State("agency").IsFilled()).
						Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("agency_contact").Label("Agency contact").Required(true)}),
				}),
				filamentlaravel.NewSection("Location").Schema([]filamentlaravel.Component{
					filamentlaravel.NewSelect("country").
						Label("Country").
						Placeholder("Select a country").
						Options(countries).
						Searchable(true).
						Required(true).
						Live(true).
						AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
							ctx.State.Set("city", nil)

							return nil
						}),
					filamentlaravel.NewSelect("city").
						Label("City").
						Placeholder("Select a city").
						Options(func(ctx *filamentlaravel.Context) ([]filamentlaravel.SelectOption, error) {
							return cities(ctx.State.String("country")), nil
						}).
						HelperText("The cities change with the country."),
				}),
				filamentlaravel.NewSection("Ownership").Schema([]filamentlaravel.Component{
					filamentlaravel.NewSelect("owner").
						Label("Owner").
						Placeholder("Search for a person").
						SearchUsing(func(_ *filamentlaravel.Context, search string) ([]filamentlaravel.SelectOption, error) {
							var matches []filamentlaravel.SelectOption
							for _, person := range people {
								if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
									matches = append(matches, person)
								}
							}

							return matches, nil
						}).
						OptionLabelUsing(func(_ *filamentlaravel.Context, id string) (string, bool, error) {
							for _, person := range people {
								if person.Value == id {
									return person.Label, true, nil
								}
							}

							return "", false, nil
						}),
					filamentlaravel.NewSelect("tags").
						Label("Tags").
						Multiple(true).
						Placeholder("Select tags").
						Options([]filamentlaravel.SelectOption{
							filamentlaravel.NewSelectOption("news", "News"),
							filamentlaravel.NewSelectOption("guides", "Guides"),
							filamentlaravel.NewSelectOption("releases", "Releases"),
						}),
				}),
				filamentlaravel.NewSection("Team").Schema([]filamentlaravel.Component{
					filamentlaravel.NewRepeater("members").
						Label("Members").
						AddLabel("Add member").
						Schema([]filamentlaravel.Component{
							filamentlaravel.NewTextInput("name").Label("Name").Required(true),
							filamentlaravel.NewSelect("role").
								Label("Role").
								Placeholder("Select a role").
								Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("admin", "Admin"), filamentlaravel.NewSelectOption("editor", "Editor")}),
							// A repeater inside each member's item.
							filamentlaravel.NewRepeater("links").
								Label("Links").
								AddLabel("Add link").
								Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("url").Label("URL").URL().Required(true)}),
						}),
				}),
				filamentlaravel.NewSection("Billing").
					Key("billing").
					Description(func(ctx *filamentlaravel.Context) (string, error) {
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
				filamentlaravel.NewSection("Mail server").Schema([]filamentlaravel.Component{
					filamentlaravel.NewSelect("mail_authentication").
						Label("Authentication").
						Options([]filamentlaravel.SelectOption{
							filamentlaravel.NewSelectOption("password", "Password"),
							filamentlaravel.NewSelectOption("token", "API token"),
							filamentlaravel.NewSelectOption("none", "None"),
						}).
						Default("password"),
					filamentlaravel.NewTextInput("mail_secret").
						Label("Secret").
						InputType(filamentlaravel.When(filamentlaravel.State("mail_authentication").Is("token"), filamentlaravel.InputTypeText, filamentlaravel.InputTypePassword)).
						Revealable(true).
						Disabled(filamentlaravel.State("mail_authentication").Is("none")),
				}),
			}),
	})
}

// billingFields returns the billing fields for the billing type the user
// chose.
func billingFields(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
	fields := []filamentlaravel.Component{
		filamentlaravel.NewSelect("billing_type").
			Label("Billing type").
			Placeholder("Select a billing type").
			Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("person", "Person"), filamentlaravel.NewSelectOption("company", "Company")}).
			Live(true),
	}

	switch ctx.String("billing_type") {
	case "person":
		fields = append(fields, filamentlaravel.NewTextInput("billing_name").Label("Full name").Required(true))
	case "company":
		fields = append(fields,
			filamentlaravel.NewTextInput("company_name").Label("Company name").Required(true),
			filamentlaravel.NewTextInput("vat_number").Label("VAT number"),
		)
	}

	return fields, nil
}
