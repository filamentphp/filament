package filament

import (
	"net/http"
	"slices"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/routing"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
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
		path:      normalizePath(id),
		brandName: id,
		pages:     []*Page{NewPage("dashboard").WithTitle("Dashboard")},
	}
}

// WithPath serves the panel at another path, such as / or /app. A missing
// leading / is added and a trailing one removed.
func (p *Panel) WithPath(path string) *Panel {
	p.path = normalizePath(path)

	return p
}

// normalizePath returns path with a leading / and without a trailing one, or
// / for the root.
func normalizePath(path string) string {
	return "/" + strings.Trim(path, "/")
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
	p.pages = slices.Clone(pages)

	return p
}

// Register installs the panel's routes in an application. It fails when the
// panel can't work as configured, such as with a select that searches the
// server without [Select.WithOptionLabelUsing] or two pages with the same
// slug, so the app fails when it starts instead of on a request. The error
// lists every problem.
func (p *Panel) Register(app *laravel.Registrar) error {
	if err := p.check(); err != nil {
		return err
	}

	app.Web(func(route *routing.Router, _ *config.Config) {
		route = route.Middleware(p.middleware...)
		name := "filament." + p.id

		if len(p.pages) > 0 {
			first := p.url(p.pages[0])

			route.Get(p.path, func(*web.Request) *web.Response {
				return web.Redirect(first)
			}).Name(name)
		}

		for _, page := range p.pages {
			url := p.url(page)
			pageName := name + ".pages." + page.slug

			for _, form := range page.forms() {
				action := formURL(url, form.key)
				formName := pageName + ".forms." + form.key
				route.Post(action, submitForm(form)).Name(formName)
			}

			route.Post(methodsURL(url), callMethod(page)).Name(pageName + ".methods")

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
			}).Name(pageName)
		}
	})

	return nil
}

func (p *Panel) url(page *Page) string {
	return strings.TrimSuffix(p.path, "/") + "/" + page.slug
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

// requireJSON fails a request whose body isn't JSON. A JSON body that isn't
// an object, or an empty one, reads as an empty object, as in Laravel PHP.
func requireJSON(r *web.Request) error {
	if !r.IsJSON() {
		return web.Errorf(http.StatusUnsupportedMediaType, "The request body must be JSON.")
	}

	return nil
}

// submitForm validates a submission of form and passes it to its handler.
func submitForm(form *Form) web.Handler {
	return func(r *web.Request) *web.Response {
		if err := requireJSON(r); err != nil {
			return web.Fail(err)
		}

		values, err := r.Bind[map[string]any]()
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

// methodRequest is the body of a request that calls a component's method.
type methodRequest struct {
	// Component is the component's address, such as `settings.city`.
	Component string `json:"component"`
	// Method is the name of the method.
	Method string `json:"method"`
	// Arguments are the method's named arguments.
	Arguments map[string]any `json:"arguments"`
	// State holds the values of the form around the component, as the
	// browser has them.
	State map[string]any `json:"state"`
	// Updated names, for afterStateUpdated, the fields the user changed since
	// the browser's last request, in the order of their last change, whose
	// hooks run. Other methods ignore it.
	Updated []string `json:"updated"`
	// Old holds, for afterStateUpdated, the value each field in Updated had
	// when the server last saw it.
	Old map[string]any `json:"old"`
}

// Rules requires the component and the method.
func (request *methodRequest) Rules() validation.Rules {
	return validation.For(request,
		rule.Field(&request.Component, rule.Required),
		rule.Field(&request.Method, rule.Required),
	)
}

// callMethod runs a method of one of page's components, such as the search
// of a select. A POST keeps the form's values, which may be sensitive, out of
// URLs and logs. An unknown component or method is a 404.
func callMethod(page *Page) web.Handler {
	return func(r *web.Request) *web.Response {
		if err := requireJSON(r); err != nil {
			return web.Fail(err)
		}

		body, err := r.Validate[methodRequest]()
		if err != nil {
			return web.Fail(err)
		}

		response, found, err := page.call(r, &body)
		if err != nil {
			return web.Fail(err)
		}

		if !found {
			return web.Abort(http.StatusNotFound)
		}

		return web.JSON(response)
	}
}
