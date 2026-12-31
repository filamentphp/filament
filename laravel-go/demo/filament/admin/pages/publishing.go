package pages

import (
	"maps"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Publishing() *filament.Page {
	return filament.NewPage("publishing").Title("Publishing").Content([]filament.Component{
		schemas.NewSection("Publication settings").
			Description("Choose where your publication appears and who reviews it.").
			Schema([]filament.Component{
				forms.NewForm("publishing").
					SubmitActionLabel("Save publication").
					FillUsing(fillFromSession("publication", map[string]any{
						"status": "draft", "visibility": "public", "country": "gb", "city": "london", "reviewer": "1",
					})).
					SubmitUsing(saveToSession("publication")).
					Schema([]filament.Component{
						forms.NewSelect("status").Required(true).Options([]forms.SelectOption{
							forms.NewSelectOption("draft", "Draft"),
							forms.NewSelectOption("review", filament.HTMLString("<strong>In review</strong> · Awaiting feedback")),
							{Value: "published", Label: "Published", Disabled: true},
						}),
						forms.NewToggleButtons("visibility").Required(true).Inline(true).
							Options([][2]string{{"public", "Public"}, {"unlisted", "Unlisted"}, {"private", "Private"}}).
							Colors(map[string]filament.Color{"public": filament.ColorSuccess, "unlisted": filament.ColorWarning, "private": filament.ColorGray}).
							Icons(map[string]string{"public": filament.HeroiconOutlinedGlobeAlt, "unlisted": filament.HeroiconOutlinedLink, "private": filament.HeroiconOutlinedLockClosed}).
							Tooltips(map[string]string{"unlisted": "Only people with the link can find it."}),
						forms.NewSelect("country").Required(true).Live(true).Options([][2]string{
							{"gb", "United Kingdom"},
							{"fr", "France"},
						}),
						forms.NewSelect("city").Required(true).Placeholder("Choose a city").
							Options(filament.When(filament.State("country").Is("fr"),
								[]forms.SelectOption{forms.NewSelectOption("paris", "Paris"), forms.NewSelectOption("lyon", "Lyon")},
								[]forms.SelectOption{forms.NewSelectOption("london", "London"), forms.NewSelectOption("edinburgh", "Edinburgh")},
							)),
						forms.NewSelect("topics").Multiple(true).Default([]string{"guides"}).
							Placeholder("Choose topics").
							Options([][2]string{
								{"guides", "Guides"},
								{"news", "News"},
								{"releases", "Releases"},
							}).
							DisableOptionWhen(func(ctx *filament.Context, value, _ string) (bool, error) {
								return value == "releases" && ctx.String("country") == "fr", nil
							}),
						reviewerSelect(),
					}),
			}),
	})
}

func reviewerSelect() *forms.Select {
	type reviewer struct {
		Name string `json:"name"`
	}
	reviewers := func(ctx *filament.Context) map[string]string {
		if saved, ok := ctx.Request().Session().Value[map[string]string]("reviewers"); ok {
			return saved
		}

		return map[string]string{"1": "Ada Lovelace", "2": "Alan Turing", "3": "Grace Hopper"}
	}

	return forms.NewSelect("reviewer").
		Placeholder("Search for a reviewer").
		LoadingPlaceholder("Loading reviewers…").
		Searchable(true).
		Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
			if search == nil {
				return nil, nil
			}

			people := reviewers(ctx)
			var matches []forms.SelectOption
			for _, value := range slices.Sorted(maps.Keys(people)) {
				if strings.Contains(strings.ToLower(people[value]), strings.ToLower(*search)) {
					matches = append(matches, forms.NewSelectOption(value, people[value]))
				}
			}

			return matches, nil
		}).
		GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
			people := reviewers(ctx)
			var matches []forms.SelectOption
			for _, value := range values {
				if name, ok := people[value]; ok {
					matches = append(matches, forms.NewSelectOption(value, name))
				}
			}

			return matches, nil
		}).
		ManageOptionForm([]filament.Component{forms.NewTextInput("name").Required(true).MaxLength(100)}).
		CreateOptionModalHeading("Add reviewer").
		EditOptionModalHeading("Edit reviewer").
		CreateOptionAction(func(action *actions.Action) *actions.Action { return action.Label("Add reviewer") }).
		EditOptionAction(func(action *actions.Action) *actions.Action { return action.Label("Edit reviewer") }).
		CreateOptionUsing(func(ctx *filament.Context, data reviewer) (string, error) {
			people := reviewers(ctx)
			value := strconv.Itoa(len(people) + 1)
			people[value] = data.Name
			ctx.Request().Session().Put("reviewers", people)

			return value, nil
		}).
		FillEditOptionActionFormUsing(func(ctx *filament.Context, value string) (reviewer, error) {
			return reviewer{Name: reviewers(ctx)[value]}, nil
		}).
		UpdateOptionUsing(func(ctx *filament.Context, value string, data reviewer) error {
			people := reviewers(ctx)
			people[value] = data.Name
			ctx.Request().Session().Put("reviewers", people)

			return nil
		})
}
