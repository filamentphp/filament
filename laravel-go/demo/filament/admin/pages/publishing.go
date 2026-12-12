package pages

import (
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

func Publishing() *filament.Page {
	reviewers := []filament.SelectOption{
		filament.NewSelectOption("1", "Ada Lovelace"),
		filament.NewSelectOption("2", "Alan Turing"),
		filament.NewSelectOption("3", "Grace Hopper"),
	}

	return filament.NewPage("publishing").Title("Publishing").Schema([]filament.Component{
		filament.NewSection("Publication settings").
			Description("Choose where your publication appears and who reviews it.").
			Schema([]filament.Component{
				filament.NewForm("publishing").
					SubmitActionLabel("Save publication").
					FillUsing(fillFromSession("publication", map[string]any{
						"status": "draft", "country": "gb", "city": "london", "reviewer": "1",
					})).
					SubmitUsing(saveToSession("publication")).
					Schema([]filament.Component{
						filament.NewSelect("status").Required(true).Options([]filament.SelectOption{
							filament.NewSelectOption("draft", "Draft"),
							filament.NewSelectOption("review", "In review"),
							{Value: "published", Label: "Published", Disabled: true},
						}),
						filament.NewSelect("country").Required(true).Live(true).Options([]filament.SelectOption{
							filament.NewSelectOption("gb", "United Kingdom"),
							filament.NewSelectOption("fr", "France"),
						}),
						filament.NewSelect("city").Required(true).Placeholder("Choose a city").
							Options(filament.When(filament.State("country").Is("fr"),
								[]filament.SelectOption{filament.NewSelectOption("paris", "Paris"), filament.NewSelectOption("lyon", "Lyon")},
								[]filament.SelectOption{filament.NewSelectOption("london", "London"), filament.NewSelectOption("edinburgh", "Edinburgh")},
							)),
						filament.NewSelect("topics").Multiple(true).Default([]string{"guides"}).Searchable(true).
							Placeholder("Choose topics").
							Options([]filament.SelectOption{
								filament.NewSelectOption("guides", "Guides"),
								filament.NewSelectOption("news", "News"),
								filament.NewSelectOption("releases", "Releases"),
							}).
							DisableOptionWhen(func(ctx *filament.Context, value, _ string) (bool, error) {
								return value == "releases" && ctx.String("country") == "fr", nil
							}),
						filament.NewSelect("reviewer").Placeholder("Search for a reviewer").
							SearchOptionsUsing(func(_ *filament.Context, search string) ([]filament.SelectOption, error) {
								var matches []filament.SelectOption
								for _, reviewer := range reviewers {
									if strings.Contains(strings.ToLower(reviewer.Label), strings.ToLower(search)) {
										matches = append(matches, reviewer)
									}
								}

								return matches, nil
							}).
							ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
								var matches []filament.SelectOption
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
