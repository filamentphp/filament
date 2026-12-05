package filament

import (
	"encoding/json"
	"net/http"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

// defaultTheme is the theme of panels that don't set their own, which the Vite
// plugin adds to the app's build.
const defaultTheme = "node_modules/@filament-hq/ui/core/theme.css"

// pageComponent is the frontend component that renders every panel page.
const pageComponent = "node_modules/@filament-hq/ui/react/pages/page.tsx"

// Panel is a set of pages under one path, such as /admin. Install each panel
// with laravel.Options.Packages.
type Panel struct {
	id        string
	path      string
	brandName string
	viteTheme string
	pages     []*Page
}

// NewPanel returns a panel served at /{id}, with the ID as its brand name and
// one empty "Dashboard" page.
func NewPanel(id string) *Panel {
	return &Panel{
		id:        id,
		path:      "/" + id,
		brandName: id,
		pages:     []*Page{NewPage("dashboard").WithTitle("Dashboard")},
	}
}

// ID returns the panel's ID.
func (p *Panel) ID() string {
	return p.id
}

// WithPath serves the panel at another path, such as / or /app.
func (p *Panel) WithPath(path string) *Panel {
	p.path = path

	return p
}

// WithBrandName sets the name shown at the top of the panel.
func (p *Panel) WithBrandName(brandName string) *Panel {
	p.brandName = brandName

	return p
}

// WithViteTheme loads this CSS file, a Vite input of the app, on the panel's
// pages instead of Filament's default theme. It usually imports
// @filament-hq/ui/theme.css and overrides parts of it.
func (p *Panel) WithViteTheme(path string) *Panel {
	p.viteTheme = path

	return p
}

// WithPages replaces the panel's pages. They appear in the navigation in this
// order, and the panel's own path redirects to the first.
func (p *Panel) WithPages(pages ...*Page) *Panel {
	p.pages = pages

	return p
}

// Register installs the panel's routes in an application.
func (p *Panel) Register(app *laravel.Registrar) error {
	app.Web(func(route *routing.Router, cfg *config.Config) {
		if len(p.pages) > 0 {
			first := p.url(p.pages[0])

			route.Get(p.path, func(*web.Request) *web.Response {
				return web.Redirect(first)
			})
		}

		for _, page := range p.pages {
			url := p.url(page)

			for _, form := range page.forms() {
				action := url + "/forms/" + form.key
				route.Post(action, submitForm(form))
				route.Get(action+"/options", formOptions(form))
			}

			route.Get(url, func(r *web.Request) *web.Response {
				props, err := page.props(r, url)
				if err != nil {
					return web.Fail(err)
				}

				inertia.ViewData(r, "filament", p.viewData())

				return inertia.Render("filament/Page", inertia.Props{
					"panel": p.props(page),
					"page":  props,
				})
			}).Name("filament." + p.id + ".pages." + page.slug)
		}
	})

	return nil
}

func (p *Panel) url(page *Page) string {
	return strings.TrimRight(p.path, "/") + "/" + page.slug
}

// panelProps is the panel prop of one of the panel's pages.
type panelProps struct {
	ID         string           `json:"id"`
	Path       string           `json:"path"`
	BrandName  string           `json:"brandName"`
	Navigation []navigationItem `json:"navigation"`
}

type navigationItem struct {
	Label    string `json:"label"`
	URL      string `json:"url"`
	IsActive bool   `json:"isActive"`
}

func (p *Panel) props(current *Page) panelProps {
	navigation := make([]navigationItem, 0, len(p.pages))
	for _, page := range p.pages {
		navigation = append(navigation, navigationItem{
			Label:    page.title,
			URL:      p.url(page),
			IsActive: page == current,
		})
	}

	return panelProps{ID: p.id, Path: p.path, BrandName: p.brandName, Navigation: navigation}
}

// viewData is what the root view loads on a panel page, in place of the app's
// CSS and page file.
func (p *Panel) viewData() map[string]string {
	theme := p.viteTheme
	if theme == "" {
		theme = defaultTheme
	}

	return map[string]string{"theme": theme, "page": pageComponent}
}

// submitForm validates a submission of form and passes it to its handler.
func submitForm(form *Form) web.Handler {
	return func(r *web.Request) *web.Response {
		input, err := r.JSON[map[string]any]()
		if err != nil {
			return web.Fail(err)
		}

		invalid, err := form.handleSubmit(r, input)
		if err != nil {
			return web.Fail(err)
		}

		if len(invalid) > 0 {
			return web.InvalidErrors(invalid)
		}

		return web.Back()
	}
}

// formOptions loads the options of one of form's selects, for the query's
// field, search, and state (the form's values as a JSON object).
func formOptions(form *Form) web.Handler {
	return func(r *web.Request) *web.Response {
		query := r.URL.Query()

		state := FormState{}
		if raw := query.Get("state"); raw != "" {
			if err := json.Unmarshal([]byte(raw), &state); err != nil {
				return web.Abort(http.StatusBadRequest)
			}
		}

		var search *string
		if query.Has("search") {
			text := query.Get("search")
			search = &text
		}

		options, found, err := form.options(r, query.Get("field"), search, state)
		if err != nil {
			return web.Fail(err)
		}

		if !found {
			return web.Abort(http.StatusNotFound)
		}

		return web.JSON(map[string]any{"options": options})
	}
}
