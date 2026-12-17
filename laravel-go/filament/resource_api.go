package filament

import (
	"encoding"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"net/url"
	"reflect"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

type resourceAPI struct {
	resource ResourceReader
	API
}

var (
	apiSegment = regexp.MustCompile(`^[A-Za-z0-9_-]+$`)
	apiFilter  = regexp.MustCompile(`^filter\[([^\[\]]+)\]$`)
)

func (a resourceAPI) check(panel string) []error {
	var problems []error
	slug := a.resource.resourceSlug()
	at := location{"panel", panel}.and("resource", slug)
	if !apiSegment.MatchString(slug) || !isJSONAPIMember(slug) {
		problems = append(problems, at.problem("invalid API resource slug"))
	}
	seen := map[string]bool{}
	for _, name := range a.lists {
		if !apiSegment.MatchString(name) || seen[name] || !a.resource.hasList(name) {
			problems = append(problems, at.and("list", name).problem("API lists need unique, valid names of registered lists"))
		}
		seen[name] = true
	}

	return problems
}

type apiRoute struct {
	path, operation, list string
}

func (a resourceAPI) routes() []apiRoute {
	path := "/" + a.resource.resourceSlug()
	var routes []apiRoute
	if a.record {
		routes = append(routes, apiRoute{path: path + "/{key}", operation: "show"})
	}
	if a.defaultList {
		routes = append(routes, apiRoute{path: path, operation: "index"})
	}
	for _, name := range a.lists {
		routes = append(routes, apiRoute{path + "/lists/" + name, "lists." + name, name})
	}

	return routes
}

func (p *Panel) registerAPIRoutes(route *routing.Router, _ *config.Config) {
	route = route.Prefix("/" + p.id)
	requireUser := web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		// Shared middleware may assume the session guard is installed on web routes.
		if auth.ID(r) == "" {
			return web.Abort(http.StatusUnauthorized)
		}

		return next(r)
	})
	protected := func(response web.MiddlewareFunc) *routing.Router {
		router := route.Middleware(response).Middleware(p.apiMiddleware...).Middleware(requireUser).Middleware(p.middleware...)
		if p.auth != nil {
			router = router.Middleware(p.auth.protect(""))
		}

		return router
	}
	if p.hasOpenAPI {
		protected(openAPIResponse).Get(openAPIPath, p.openAPIDocument)
	}
	reads := protected(jsonAPIResponse)
	for _, api := range p.apis {
		for _, endpoint := range api.routes() {
			if endpoint.operation == "show" {
				reads.Get(endpoint.path, api.find)
			} else {
				reads.Get(endpoint.path, api.list(endpoint.list))
			}
		}
	}
}

func (a resourceAPI) find(r *web.Request) *web.Response {
	selection, invalid := a.selection(r.URL.RawQuery, false)
	if invalid != "" {
		return invalidAPISelection(invalid)
	}

	// Laravel's Find parses the route text as the model's key type, including
	// custom text unmarshallers, and treats unparseable keys as not found.
	record, err := a.resource.Find(r, r.PathValue("key"), intersectAllowed(a.only, a.recordOnly)...)
	if err != nil {
		return web.Fail(err)
	}
	if record == nil {
		return web.Abort(http.StatusNotFound)
	}
	data, err := a.object(*record, selection.fields)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]any{"data": data})
}

func (a resourceAPI) list(name string) web.Handler {
	return func(r *web.Request) *web.Response {
		selection, invalid := a.selection(r.URL.RawQuery, true)
		if invalid != "" {
			return invalidAPISelection(invalid)
		}
		selection.List = name
		page, _, err := a.resource.paginate(r, a.listRead(name), selection.ListOptions)
		if invalid, ok := errors.AsType[InvalidSelection](err); ok {
			return invalidAPISelection(apiParameter(string(invalid)))
		}
		if err != nil {
			return web.Fail(err)
		}

		items := page.Items()
		data := make([]apiObject, len(items))
		for index, record := range items {
			data[index], err = a.object(record, selection.fields)
			if err != nil {
				return web.Fail(err)
			}
		}

		return web.JSON(map[string]any{
			"data": data,
			"meta": map[string]int{"page": page.CurrentPage(), "perPage": page.PerPage(), "total": page.Total()},
		})
	}
}

type apiObject struct {
	Type       string         `json:"type"`
	ID         string         `json:"id"`
	Attributes map[string]any `json:"attributes"`
}

type apiTextKey interface {
	encoding.TextMarshaler
	encoding.TextUnmarshaler
}

func (a resourceAPI) object(record Record, fields map[string]bool) (apiObject, error) {
	// Narrow the projected record, not the attributes available to sorts and filters.
	maps.DeleteFunc(record.Attributes, func(name string, _ any) bool {
		return !isJSONAPIAttribute(name) || fields != nil && !fields[name]
	})

	var id string
	key := reflect.Indirect(reflect.ValueOf(record.Key))
	switch {
	case reflect.PointerTo(key.Type()).Implements(reflect.TypeFor[apiTextKey]()):
		// Match Laravel's preference for UnmarshalText over the underlying scalar.
		pointer := reflect.New(key.Type())
		pointer.Elem().Set(key)
		text, err := pointer.Interface().(apiTextKey).MarshalText()
		if err != nil {
			return apiObject{}, err
		}
		id = string(text)
	case keys.IsScalar(key.Kind()):
		id = keys.String(key)
	default:
		// Use Laravel's route formatting for non-scalar keys such as UUIDs.
		id = fmt.Sprint(record.Key)
	}

	return apiObject{Type: a.resource.resourceSlug(), ID: id, Attributes: record.Attributes}, nil
}

type apiSelection struct {
	ListOptions
	fields map[string]bool
}

func (a resourceAPI) selection(query string, list bool) (apiSelection, string) {
	var selection apiSelection
	values, err := url.ParseQuery(query)
	if err != nil {
		return selection, "query"
	}
	selection.Filters = map[string]any{}
	for field, entries := range values {
		value := entries[0]
		if field == "" || !utf8.ValidString(field) || !utf8.ValidString(value) {
			return selection, "query"
		}
		if len(entries) != 1 {
			return selection, field
		}

		if field == "fields["+a.resource.resourceSlug()+"]" {
			selection.fields = map[string]bool{}
			if value == "" {
				continue
			}
			for name := range strings.SplitSeq(value, ",") {
				if !isJSONAPIMember(name) {
					return selection, field
				}
				selection.fields[name] = true
			}

			continue
		}
		if !list {
			return selection, field
		}
		switch field {
		case "sort":
			selection.Sort = strings.TrimPrefix(value, "-")
			if !isJSONAPIMember(selection.Sort) {
				return selection, field
			}
			if selection.Sort != value {
				selection.Direction = "desc"
			}
		case "page[number]", "page[size]":
			number, err := strconv.ParseUint(value, 10, 32)
			if err != nil || number == 0 {
				return selection, field
			}
			if field == "page[number]" {
				selection.Page = int(number)
			} else {
				selection.PerPage = int(number)
			}
		default:
			match := apiFilter.FindStringSubmatch(field)
			if match == nil || !isJSONAPIMember(match[1]) {
				return selection, field
			}
			selection.Filters[match[1]] = value
		}
	}

	return selection, ""
}

func apiParameter(field string) string {
	switch field {
	case "direction":
		return "sort"
	case "page":
		return "page[number]"
	case "perPage":
		return "page[size]"
	}
	if name, ok := strings.CutPrefix(field, "filters."); ok {
		return "filter[" + name + "]"
	}

	return field
}

func invalidAPISelection(field string) *web.Response {
	return web.Fail(&web.Error{Status: http.StatusBadRequest, Err: InvalidSelection(field)})
}
