package workspace

import (
	"net/url"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/urls"

	"app/models"
)

// ProjectViews gives the browser the data sources its views read, never their
// schemas. Its React component is resources/js/filament/project-views.tsx.
type ProjectViews struct{}

var _ filament.Renderer = ProjectViews{}

func (ProjectViews) Node() filament.Node {
	return filament.Node{Type: "project-views", Props: map[string]any{}}
}

func (ProjectViews) Render(ctx *filament.Context) (filament.Node, error) {
	projects, err := urls.Route(ctx, "filament.workspace.data.projects", "tenant", filament.Tenant[models.Organization](ctx))
	if err != nil {
		return filament.Node{}, err
	}
	countries, err := urls.Route(ctx, "filament.data.countries")
	if err != nil {
		return filament.Node{}, err
	}

	props := map[string]any{}
	for name, link := range map[string]string{"projects": projects, "countries": countries} {
		parsed, err := url.Parse(link)
		if err != nil {
			return filament.Node{}, err
		}
		props[name] = parsed.RequestURI()
	}

	return filament.Node{Type: "project-views", Props: props}, nil
}
