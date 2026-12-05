package filament

import (
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

// Panel is a set of pages under one path, such as /admin. Install each panel
// with laravel.Options.Packages.
type Panel struct {
	ID        string `json:"id"`
	Path      string `json:"path"`
	BrandName string `json:"brandName"`
}

// NewPanel returns a panel served at /{id}, with the ID as its brand name.
func NewPanel(id string) *Panel {
	return &Panel{ID: id, Path: "/" + id, BrandName: id}
}

// WithPath serves the panel at another path, such as / or /app.
func (p *Panel) WithPath(path string) *Panel {
	p.Path = path

	return p
}

// WithBrandName sets the name shown at the top of the panel.
func (p *Panel) WithBrandName(brandName string) *Panel {
	p.BrandName = brandName

	return p
}

// Register installs the panel's routes in an application.
func (p *Panel) Register(app *laravel.Registrar) error {
	app.Web(func(route *routing.Router, cfg *config.Config) {
		route.Get(p.Path, p.dashboard).Name("filament." + p.ID + ".dashboard")
	})

	return nil
}

func (p *Panel) dashboard(r *web.Request) *web.Response {
	// The root view loads Filament's pages from the app's entry, not a page file of the app.
	inertia.ViewData(r, "filament", true)

	return inertia.Render("filament/Dashboard", inertia.Props{"panel": p})
}
