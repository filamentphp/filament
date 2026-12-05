package filament

import (
	"errors"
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
	id         string
	path       string
	brandName  string
	viteTheme  string
	middleware []web.Middleware
	pages      []*Page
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

// WithMiddleware runs middleware on every route of the panel, after the app's
// web middleware, such as auth.Authenticate{} to let only logged-in users in.
// Panels have no access control of their own.
func (p *Panel) WithMiddleware(middleware ...web.Middleware) *Panel {
	p.middleware = append(p.middleware, middleware...)

	return p
}

// WithPages replaces the panel's pages. They appear in the navigation in this
// order, and the panel's own path redirects to the first.
func (p *Panel) WithPages(pages ...*Page) *Panel {
	p.pages = pages

	return p
}

// Register installs the panel's routes in an application. It fails when a
// field can't work as configured, such as a select that searches the server
// without [Select.WithOptionLabelUsing], so the app fails when it starts
// instead of on a request.
func (p *Panel) Register(app *laravel.Registrar) error {
	for _, page := range p.pages {
		for _, form := range page.forms() {
			for _, field := range form.fields() {
				if selectField, ok := field.(*Select); ok {
					if problem := selectField.misconfiguration(); problem != "" {
						return errors.New(problem)
					}
				}
			}
		}
	}

	app.Web(func(route *routing.Router, cfg *config.Config) {
		route = route.Middleware(p.middleware...)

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
				route.Post(action+"/options", formOptions(form))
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

// input reads a request's JSON body as an object, with the app's input
// transforms, such as trimming strings, applied.
func input(r *web.Request) (map[string]any, error) {
	if !r.IsJSON() {
		return nil, web.Errorf(http.StatusBadRequest, "The request body must be JSON.")
	}

	return r.Bind[map[string]any]()
}

// submitForm validates a submission of form and passes it to its handler.
func submitForm(form *Form) web.Handler {
	return func(r *web.Request) *web.Response {
		values, err := input(r)
		if err != nil {
			return web.Fail(err)
		}

		invalid, err := form.handleSubmit(r, values)
		if err != nil {
			return web.Fail(err)
		}

		if len(invalid) > 0 {
			return web.InvalidErrors(invalid)
		}

		return web.Back()
	}
}

// formOptions loads the options of one of form's selects. A POST keeps the
// form's values, which may be sensitive, out of URLs and logs. The body is
// {"field": ..., "search": ..., "state": {...}}.
func formOptions(form *Form) web.Handler {
	return func(r *web.Request) *web.Response {
		body, err := input(r)
		if err != nil {
			return web.Fail(err)
		}

		field, ok := body["field"].(string)
		if !ok {
			return web.Abort(http.StatusNotFound)
		}

		var search *string

		switch value := body["search"].(type) {
		case string:
			search = &value
		case nil:
		default:
			return web.Abort(http.StatusBadRequest)
		}

		state := map[string]any{}

		switch value := body["state"].(type) {
		case map[string]any:
			state = value
		case nil:
		default:
			return web.Abort(http.StatusBadRequest)
		}

		options, found, err := form.options(r, field, search, state)
		if err != nil {
			return web.Fail(err)
		}

		if !found {
			return web.Abort(http.StatusNotFound)
		}

		return web.JSON(map[string]any{"options": options})
	}
}
