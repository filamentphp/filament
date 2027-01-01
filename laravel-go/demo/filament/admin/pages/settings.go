package pages

import (
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/cache"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"app/filament/rating"
	"app/models"
)

// siteSettings are the site's settings. The demo keeps them in the cache, so
// each test app has its own.
type siteSettings struct {
	SiteName           string   `json:"site_name"`
	SupportEmail       *string  `json:"support_email"`
	Keywords           string   `json:"keywords"`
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

func loadSettings(ctx *filament.Context) (siteSettings, error) {
	settings, found, err := cache.Get[siteSettings](ctx, settingsKey)
	if err != nil || found {
		return settings, err
	}

	return siteSettings{
		SiteName:           "Filament Demo",
		Keywords:           "admin,laravel",
		Tags:               []string{},
		ContactBy:          new("email"),
		MailAuthentication: new("password"),
	}, nil
}

var countries = [][2]string{
	{"fr", "France"},
	{"gb", "United Kingdom"},
	{"us", "United States"},
}

var people = []forms.SelectOption{
	forms.NewSelectOption("1", "Ada Lovelace"),
	forms.NewSelectOption("2", "Alan Turing"),
	forms.NewSelectOption("3", "Grace Hopper"),
	forms.NewSelectOption("4", "Katherine Johnson"),
	forms.NewSelectOption("5", "Linus Torvalds"),
	forms.NewSelectOption("6", "Margaret Hamilton"),
}

var citiesByCountry = map[string][]string{
	"fr": {"Lyon", "Marseille", "Paris"},
	"gb": {"Edinburgh", "London", "Manchester"},
	"us": {"Chicago", "New York", "San Francisco"},
}

func cities(country string) []forms.SelectOption {
	names := citiesByCountry[country]

	options := make([]forms.SelectOption, 0, len(names))
	for _, name := range names {
		options = append(options, forms.NewSelectOption(name, name))
	}

	return options
}

func Settings() *filament.Page {
	return filament.NewPage("settings").Title("Settings").Content([]filament.Component{
		forms.NewForm("settings").
			FillUsing(loadSettings).
			SubmitUsing(func(ctx *filament.Context, submitted siteSettings) error {
				return cache.Put(ctx, settingsKey, submitted, settingsLifetime)
			}).
			Schema([]filament.Component{
				schemas.PresenceForPage().AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
					return auth.Allow(participant.IsAdmin)
				}),
				schemas.NewSection("General").Schema([]filament.Component{
					forms.NewTextInput("site_name").Trim(true).Required(true).MaxLength(255),
					forms.NewTextInput("support_email").
						Trim(true).
						Email().
						HelperText("Customers reply to this address."),
					forms.NewTagsInput("keywords").
						Separator(",").
						SplitKeys([]string{","}).
						Trim(true).
						Reorderable(true).
						Suggestions([]string{"admin", "dashboard", "filament", "laravel", "php"}).
						NestedRecursiveRules([]validation.Rule{rule.Max(30)}).
						HelperText("Search engines read these. Press Enter or type a comma to add one."),
					rating.New("satisfaction").
						HelperText("A custom field, which the demo app defines."),
				}),
				// The browser follows these conditions as the user types, without a
				// request, and the server applies the same rules when it validates.
				schemas.NewSection("Contact").Schema([]filament.Component{
					forms.NewSelect("contact_by").
						Options([][2]string{{"email", "Email"}, {"phone", "Phone"}}),
					forms.NewTextInput("contact").
						Label(filament.When(filament.State("contact_by").Is("phone"), "Phone number", "Email address")).
						Type(filament.Switch(filament.State("contact_by"), forms.InputTypeEmail, filament.Case("phone", forms.InputTypeTel))).
						Required(filament.State("contact_by").IsFilled()),
					forms.NewTextInput("agency").HelperText("Fill in to add its contact."),
					schemas.NewSection("Agency").
						Visible(filament.State("agency").IsFilled()).
						Schema([]filament.Component{forms.NewTextInput("agency_contact").Required(true)}),
				}),
				schemas.NewSection("Location").Schema([]filament.Component{
					forms.NewSelect("country").
						Placeholder("Select a country").
						Options(countries).
						Searchable(true).
						Required(true).
						Live(true).
						AfterStateUpdated(func(ctx *filament.Context) error {
							ctx.State.Set("city", nil)

							return nil
						}),
					forms.NewSelect("city").
						Placeholder("Select a city").
						Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
							return cities(ctx.State.String("country")), nil
						}).
						HelperText("The cities change with the country."),
				}),
				schemas.NewSection("Ownership").Schema([]filament.Component{
					forms.NewSelect("owner").
						Placeholder("Search for a person").
						Searchable(true).
						Options(func(_ *filament.Context, search *string) ([]forms.SelectOption, error) {
							if search == nil {
								return nil, nil
							}

							var matches []forms.SelectOption
							for _, person := range people {
								if strings.Contains(strings.ToLower(person.Label), strings.ToLower(*search)) {
									matches = append(matches, person)
								}
							}

							return matches, nil
						}).
						GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
							var matches []forms.SelectOption
							for _, person := range people {
								if slices.Contains(values, person.Value) {
									matches = append(matches, person)
								}
							}

							return matches, nil
						}),
					forms.NewSelect("tags").
						Multiple(true).
						Placeholder("Select tags").
						Options([][2]string{
							{"news", "News"},
							{"guides", "Guides"},
							{"releases", "Releases"},
						}).
						DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
							return value == "releases" && ctx.String("country") == "fr", nil
						}),
				}),
				schemas.NewSection("Team").Schema([]filament.Component{
					forms.NewRepeater("members").
						AddActionLabel("Add member").
						DefaultItems(0).
						Schema([]filament.Component{
							forms.NewTextInput("name").Required(true),
							forms.NewSelect("role").
								Placeholder("Select a role").
								Options([][2]string{{"admin", "Admin"}, {"editor", "Editor"}}),
							// A repeater inside each member's item.
							forms.NewRepeater("links").
								AddActionLabel("Add link").
								Schema([]filament.Component{forms.NewTextInput("url").Label("URL").URL().Required(true)}),
						}),
				}),
				schemas.NewSection("Billing").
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
				// The secret isn't one of the settings, so it's never submitted,
				// filled back into the form or saved.
				schemas.NewSection("Mail server").Schema([]filament.Component{
					forms.NewSelect("mail_authentication").
						Label("Authentication").
						Options([][2]string{
							{"password", "Password"},
							{"token", "API token"},
							{"none", "None"},
						}),
					forms.NewTextInput("mail_secret").
						Label("Secret").
						Type(filament.When(filament.State("mail_authentication").Is("token"), forms.InputTypeText, forms.InputTypePassword)).
						Revealable(true).
						Disabled(filament.State("mail_authentication").Is("none")).
						Submitted(false),
				}),
			}),
	})
}

// billingFields returns the billing fields for the billing type the user
// chose.
func billingFields(ctx *filament.Context) ([]filament.Component, error) {
	fields := []filament.Component{
		forms.NewSelect("billing_type").
			Placeholder("Select a billing type").
			Options([][2]string{{"person", "Person"}, {"company", "Company"}}).
			Live(true),
	}

	switch ctx.String("billing_type") {
	case "person":
		fields = append(fields, forms.NewTextInput("billing_name").Label("Full name").Required(true))
	case "company":
		fields = append(fields,
			forms.NewTextInput("company_name").Required(true),
			forms.NewTextInput("vat_number").Label("VAT number"),
		)
	}

	return fields, nil
}
