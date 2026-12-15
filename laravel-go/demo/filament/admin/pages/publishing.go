package pages

import (
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Publishing() *filament.Page {
	reviewers := []forms.SelectOption{
		forms.NewSelectOption("1", "Ada Lovelace"),
		forms.NewSelectOption("2", "Alan Turing"),
		forms.NewSelectOption("3", "Grace Hopper"),
	}

	return filament.NewPage("publishing").Title("Publishing").Content([]filament.Component{
		schemas.NewSection("Publication settings").
			Description("Choose where your publication appears and who reviews it.").
			Schema([]filament.Component{
				forms.NewForm("publishing").
					SubmitActionLabel("Save publication").
					FillUsing(fillFromSession("publication", map[string]any{
						"status": "draft", "country": "gb", "city": "london", "reviewer": "1",
					})).
					SubmitUsing(saveToSession("publication")).
					Schema([]filament.Component{
						forms.NewSelect("status").Required(true).Options([]forms.SelectOption{
							forms.NewSelectOption("draft", "Draft"),
							forms.NewSelectOption("review", "In review"),
							forms.NewSelectOption("published", "Published").Disabled(true),
						}),
						forms.NewSelect("country").Required(true).Live(true).Options([]forms.SelectOption{
							forms.NewSelectOption("gb", "United Kingdom"),
							forms.NewSelectOption("fr", "France"),
						}),
						forms.NewSelect("city").Required(true).Placeholder("Choose a city").
							Options(filament.When(filament.State("country").Is("fr"),
								[]forms.SelectOption{forms.NewSelectOption("paris", "Paris"), forms.NewSelectOption("lyon", "Lyon")},
								[]forms.SelectOption{forms.NewSelectOption("london", "London"), forms.NewSelectOption("edinburgh", "Edinburgh")},
							)),
						forms.NewSelect("topics").Multiple(true).Default([]string{"guides"}).Searchable(true).
							Placeholder("Choose topics").
							Options([]forms.SelectOption{
								forms.NewSelectOption("guides", "Guides"),
								forms.NewSelectOption("news", "News"),
								forms.NewSelectOption("releases", "Releases"),
							}).
							DisableOptionWhen(func(ctx *filament.Context, value, _ string) (bool, error) {
								return value == "releases" && ctx.String("country") == "fr", nil
							}),
						forms.NewSelect("reviewer").Placeholder("Search for a reviewer").
							GetSearchResultsUsing(func(_ *filament.Context, search string) ([]forms.SelectOption, error) {
								var matches []forms.SelectOption
								for _, reviewer := range reviewers {
									if strings.Contains(strings.ToLower(reviewer.Label), strings.ToLower(search)) {
										matches = append(matches, reviewer)
									}
								}

								return matches, nil
							}).
							GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
								var matches []forms.SelectOption
								for _, reviewer := range reviewers {
									if slices.Contains(values, reviewer.Value) {
										matches = append(matches, reviewer)
									}
								}

								return matches, nil
							}),
					}),
			}),
	})
}
