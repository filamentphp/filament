package workspace

import "github.com/filamentphp/filament-laravel-go"

type ProjectAttribute string

const (
	ProjectName      ProjectAttribute = "name"
	ProjectCreatedAt ProjectAttribute = "created_at"
)

var ProjectAttributes = []filament.HasAttribute{ProjectName, ProjectCreatedAt}

func (a ProjectAttribute) Attribute() *filament.Attribute {
	if a == ProjectCreatedAt {
		return filament.NewAttribute(string(a)).Label("Created").Sortable(true)
	}

	return filament.NewAttribute(string(a)).Label("Project").Sortable(true)
}
