package workspace

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/lang"
)

type ProjectAttribute string

const (
	ProjectName      ProjectAttribute = "name"
	ProjectCreatedAt ProjectAttribute = "created_at"
	ProjectLabels    ProjectAttribute = "labels"
)

var ProjectAttributes = []filament.HasAttribute{ProjectName, ProjectCreatedAt, ProjectLabels}

// projectLabels hold each label's English text, which each request translates.
var projectLabels = [][2]string{
	{"bug", "Bug"},
	{"feature", "Feature"},
	{"enhancement", "Enhancement"},
	{"documentation", "Documentation"},
	{"design", "Design"},
	{"testing", "Testing"},
	{"refactor", "Refactor"},
	{"urgent", "Urgent"},
}

func (a ProjectAttribute) Attribute() *filament.Attribute {
	switch a {
	case ProjectCreatedAt:
		return filament.NewAttribute(string(a)).Label("Created").Sortable(true)
	case ProjectLabels:
		return filament.NewAttribute(string(a)).
			Label(func(ctx *filament.Context) (string, error) { return lang.Get(ctx, "Labels"), nil }).
			Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
				options := make([]filament.SelectOption, len(projectLabels))
				for index, label := range projectLabels {
					options[index] = filament.NewSelectOption(label[0], lang.Get(ctx, label[1]))
				}

				return options, nil
			})
	}

	return filament.NewAttribute(string(a)).Label("Project").Sortable(true)
}
