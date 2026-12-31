package filament

import (
	"errors"
	"fmt"
	"maps"
	"net/http"
	"net/url"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/routing"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

// Name identifies the schema under /_schemas when registered for embedding.
func (s *Schema) Name(name string) *Schema {
	s.name = name

	return s
}

// Inputs replaces the allowed query parameters and their validation rules.
func (s *Schema) Inputs(inputs map[string][]validation.Rule) *Schema {
	s.inputs = make(map[string][]validation.Rule, len(inputs))
	for name, rules := range inputs {
		s.inputs[name] = slices.Clone(rules)
	}

	return s
}

// EmbeddableSchemas replaces the named schemas served behind the panel's middleware.
func (p *Panel) EmbeddableSchemas(schemas ...*Schema) *Panel {
	p.embeddableSchemas = make([]*Schema, len(schemas))
	for index, schema := range schemas {
		p.embeddableSchemas[index] = schema.snapshot()
	}

	return p
}

// Register serves a standalone schema on the application's web routes.
// Pass a router with the middleware required to access this schema.
func (s *Schema) Register(route *routing.Router) {
	standalone := (&Panel{}).EmbeddableSchemas(s)
	if err := standalone.checkSchemas(); err != nil {
		panic(err)
	}
	standalone.schemaRoutes(route, "", nil)
}

func (p *Panel) checkSchemas() error {
	seen := map[string]bool{}
	for _, schema := range p.embeddableSchemas {
		if !apiSegment.MatchString(schema.name) || seen[schema.name] {
			return fmt.Errorf("filament: invalid or duplicate embeddable schema name %q", schema.name)
		}
		seen[schema.name] = true
		resolved, err := resolveTree(schema, nil, resolveMode{page: true})
		if err != nil {
			return err
		}
		problems, err := resolved.check(location{"schema", schema.name}, true)
		if err != nil || len(problems) > 0 {
			return errors.Join(append(problems, err)...)
		}
	}
	for _, resource := range p.orderedResources {
		if slug := resource.resourceSlug(); !resourcePagePath.MatchString(slug) || strings.Contains(slug, "{") {
			return fmt.Errorf("filament: invalid resource slug %q", slug)
		}
	}

	return nil
}

// schemaRoutes records each resource table's route in routes, unless it's nil.
func (p *Panel) schemaRoutes(route *routing.Router, path string, routes *inspectedRoutes) {
	prefix := "filament."
	if p.id != "" {
		prefix += p.id + "."
	}
	register := func(slug, location string, handler web.Handler) *routing.Route {
		path := strings.TrimSuffix(path, "/") + "/_schemas/" + location
		name := prefix + "schemas." + strings.ReplaceAll(slug, "/", ".")
		read := route.Get(path, handler).Name(name)
		route.Post(path, handler).Name(name + ".methods").Limits(web.Limits{Body: maxMethodBody})

		return read
	}
	for _, schema := range p.embeddableSchemas {
		register(schema.name, schema.name, func(r *web.Request) *web.Response {
			if err := schema.validateInputs(r); err != nil {
				return web.Fail(err)
			}

			return p.serveSchema(r, schema.name, schema)
		})
	}
	for _, resource := range p.orderedResources {
		slug := "resources/" + resource.resourceSlug()
		read := register(slug, "resources/"+routePath(resource), withCurrentResource(resource, func(r *web.Request) *web.Response {
			// A public panel may have no authentication guard at all.
			if auth.ID(r) == "" {
				return localization.Abort(r.Context(), http.StatusUnauthorized)
			}
			if r.URL.RawQuery != "" {
				return localization.Abort(r.Context(), http.StatusUnprocessableEntity)
			}
			ctx := p.withMemo(r, nil)
			if err := resource.AuthorizeViewAny(ctx); err != nil {
				return web.Fail(err)
			}
			table := resource.embeddedTable()
			if table == nil {
				return localization.Abort(r.Context(), http.StatusNotFound)
			}
			allowed, err := table.embeddable.Resolve(at(ctx, where{}, NewFormState(nil)))
			if err != nil {
				return web.Fail(err)
			}
			if !allowed {
				return localization.Abort(r.Context(), http.StatusNotFound)
			}

			return p.serveSchema(r, slug, NewSchema(table))
		}))
		if routes != nil {
			routes.byName["embedded."+resource.resourceSlug()] = read
		}
	}
}

func (s *Schema) validateInputs(r *web.Request) error {
	query, err := url.ParseQuery(r.URL.RawQuery)
	if err != nil {
		return web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(r.Context(), "filament-schemas::validation.invalid_query"))
	}
	for name, values := range query {
		if _, ok := s.inputs[name]; !ok || len(values) != 1 {
			return web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(r.Context(), "filament-schemas::validation.unexpected_input"))
		}
	}
	var failures validation.Errors
	for _, name := range slices.Sorted(maps.Keys(s.inputs)) {
		var input struct{ Value string }
		input.Value = query.Get(name)
		failed, err := validation.Validate(r, &input, rule.Field(&input.Value, s.inputs[name]...).Label(name))
		if err != nil {
			return err
		}
		for _, failure := range failed {
			failure.Field = name
			failures = append(failures, failure)
		}
	}
	if len(failures) > 0 {
		return &web.InputError{Fields: failures}
	}

	return nil
}

func (p *Panel) serveSchema(r *web.Request, slug string, schema *Schema) *web.Response {
	page := &Page{slug: "_schemas/" + slug, content: schema, embedded: true}
	if r.Method == http.MethodPost {
		return p.callMethod(page, nil)(r)
	}
	props, err := page.props(p.withMemo(r, page), methodsURL(r, tenantSignature(r)))
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(struct {
		MethodsURL   string             `json:"methodsUrl"`
		Schema       []wireNode         `json:"schema"`
		SchemaLayout schemaLayout       `json:"schemaLayout,omitzero"`
		Localization localization.Props `json:"localization"`
	}{props.MethodsURL, props.Schema, props.SchemaLayout, localization.ForRequest(r)}).WithHeader("Cache-Control", "private, no-store")
}
