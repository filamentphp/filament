package filament

import (
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

// defaultTheme is the theme of panels that don't set their own, which the Vite
// plugin adds to the app's build.
const defaultTheme = "node_modules/@filament-hq/ui/core/theme.css"

// Panel is a set of pages under one path, such as /admin. Install each panel
// with laravel.Options.Packages.
type Panel struct {
	ID        string `json:"id"`
	Path      string `json:"path"`
	BrandName string `json:"brandName"`

	viteTheme string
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

// WithViteTheme loads this CSS file, a Vite input of the app, on the panel's
// pages instead of Filament's default theme. It usually imports
// @filament-hq/ui/theme.css and overrides parts of it.
func (p *Panel) WithViteTheme(path string) *Panel {
	p.viteTheme = path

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
	inertia.ViewData(r, "filament", p.viewData("node_modules/@filament-hq/ui/react/pages/dashboard.tsx"))

	return inertia.Render("filament/Dashboard", inertia.Props{"panel": p})
}

// viewData is what the root view loads on a panel page, in place of the app's
// CSS and page file.
func (p *Panel) viewData(page string) map[string]string {
	theme := p.viteTheme
	if theme == "" {
		theme = defaultTheme
	}

	return map[string]string{"theme": theme, "page": page}
}
