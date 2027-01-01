package filament

import (
	"context"
	"errors"
	"maps"
	"net/http"
	"net/url"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

type resourceAPI struct {
	resource ResourceReader
	panel    *Panel
	actions  actionRegistry
	writes   []apiWriteRoute
	API
}

var (
	apiSegment      = regexp.MustCompile(`^[A-Za-z0-9_-]+$`)
	apiColumnSearch = regexp.MustCompile(`^columnSearches\[([^\[\]]+)\]$`)
	apiSummaries    = regexp.MustCompile(`^summaries\[(all|page|groups)\]$`)
	apiFilter       = regexp.MustCompile(`^filter\[([^\[\]]+)\](?:\[([^\[\]]+)\](\[\])?)?$`)
	apiFilterList   = regexp.MustCompile(`^filter\[([^\[\]]+)\]\[\]$`)
)

func (a resourceAPI) check(panel string) []error {
	var problems []error
	slug := a.resource.resourceSlug()
	at := location{"panel", panel}.and("resource", slug)
	if !apiSegment.MatchString(slug) || !isJSONAPIMember(slug) {
		problems = append(problems, at.problem("invalid API resource slug"))
	}
	problems = append(problems, a.checkLists(at, a.resource.hasList, "API lists need unique, valid names of registered lists")...)
	for _, route := range a.writes {
		template := route.action.template
		if template == nil || template.resourceAction == nil || template.resourceAction.ability != route.ability {
			problems = append(problems, at.and("action", route.name).problem("API writes require the corresponding registered built-in action"))
		} else if parent := template.parentRelationship(); parent != nil {
			slug := parent.resource.resourceSlug()
			if !apiSegment.MatchString(slug) || !isJSONAPIMember(slug) || a.panel.resources[slug] != parent.resource {
				problems = append(problems, at.and("action", route.name).problem("related writes require a registered parent resource with a valid API slug"))
			}
		}
	}
	for name, action := range a.actions {
		where := at.and("action", name)
		if !apiSegment.MatchString(name) || action.binding == nil {
			problems = append(problems, where.problem("API actions need a valid name and a shared record handler"))
		} else if err := action.template.checkAPI(); err != nil {
			problems = append(problems, where.problem(err.Error()))
		}
	}

	return problems
}

type apiRoute struct {
	path, operation, list string
}

// actionPath is the route template that runs the action name.
func actionPath(base, name string) string { return base + "/{key}/actions/" + name }

// actionResultsPath is the route template that reads a stored result of the action name.
func actionResultsPath(base, name string) string {
	return base + "/actions/" + name + "/results/{requestId}"
}

func (p *Panel) hasAPIRoutes() bool {
	return p.hasOpenAPI || slices.ContainsFunc(p.apis, func(api resourceAPI) bool {
		return len(api.actions) > 0 || len(api.writes) > 0 || len(api.routes()) > 0
	})
}

type apiWriteRoute struct {
	method, path, name string
	ability            resourceAbility
	action             registeredAction
}

func (a API) writeRoutes(resource ResourceReader) []apiWriteRoute {
	path := "/" + routePath(resource)
	var routes []apiWriteRoute
	if a.create {
		routes = append(routes, apiWriteRoute{http.MethodPost, path, "create", abilityCreate, resource.action("create")})
	}
	if a.update {
		routes = append(routes, apiWriteRoute{http.MethodPatch, path + "/{key}", "edit", abilityEdit, resource.action("edit")})
	}
	if a.delete {
		routes = append(routes, apiWriteRoute{http.MethodDelete, path + "/{key}", "delete", abilityDelete, resource.action("delete")})
	}

	return routes
}

func (a resourceAPI) routes() []apiRoute {
	path := "/" + routePath(a.resource)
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

func (p *Panel) registerAPIRoutes(route *routing.Router, routes *inspectedRoutes) {
	requireUser := web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		// Shared middleware may assume the session guard is installed on web routes.
		if auth.ID(r) == "" {
			return localization.Abort(r.Context(), http.StatusUnauthorized)
		}

		return next(r)
	})
	protected := func(response web.MiddlewareFunc) *routing.Router {
		router := route.Middleware(response, web.MiddlewareFunc(p.identifyPanel), web.MiddlewareFunc(markAPIRequest)).Middleware(p.apiMiddleware...).Middleware(requireUser).Middleware(p.middleware...)
		if p.auth != nil {
			router = router.Middleware(p.auth.protect("api"))
		}
		// On a tenant panel, the API follows the tenant route, domain and
		// middleware that pages do, outside page routing and its signing.
		router, prefix := p.tenantGroup(router, "/"+p.id)

		return router.Prefix(prefix)
	}
	if p.hasOpenAPI {
		routes.add("openapi", openAPIPath, protected(openAPIResponse).Get(openAPIPath, p.openAPIDocument))
	}
	reads := protected(jsonAPIResponse)
	for _, api := range p.apis {
		slug := api.resource.resourceSlug()
		base := "/" + routePath(api.resource)
		registerResult := func(router *routing.Router, name string, action registeredAction) {
			if action.receipts != nil {
				path := actionResultsPath(base, name)
				routes.add(slug+".results."+name, path, router.Get(path, withCurrentResource(api.resource, api.result(action))))
			}
		}
		for _, endpoint := range api.writes {
			router := protected(writeAPIResponse)
			routes.add(slug+".actions."+endpoint.name, endpoint.path, router.Match([]string{endpoint.method}, endpoint.path, withCurrentResource(api.resource, api.run(endpoint.action))))
			registerResult(router, endpoint.name, endpoint.action)
		}
		for name, action := range api.actions {
			router := protected(action.template.api.response)
			path := actionPath(base, name)
			routes.add(slug+".actions."+name, path, router.Post(path, withCurrentResource(api.resource, api.run(action))))
			registerResult(router, name, action)
		}
		for _, endpoint := range api.routes() {
			handler := api.list(endpoint.list)
			if endpoint.operation == "show" {
				handler = api.find
			}
			routes.add(api.resource.resourceSlug()+"."+endpoint.operation, endpoint.path, reads.Get(endpoint.path, withCurrentResource(api.resource, handler)))
		}
	}
}

func (a resourceAPI) find(r *web.Request) *web.Response {
	return a.findRecord(r, r.PathValue("key"), r.URL.RawQuery)
}

// findRecord reads the record with key from the parameters of an API query
// string, which agent tools share with the HTTP route.
func (a resourceAPI) findRecord(r *web.Request, key, query string) *web.Response {
	selection, invalid := a.selection(query, false)
	if invalid != "" {
		return invalidAPISelection(invalid)
	}

	// Laravel's Find parses the route text as the model's key type, including
	// custom text unmarshallers, and treats unparseable keys as not found.
	ctx := a.panel.withMemo(r, nil)
	reader := a.resource.apiReader()
	record, err := reader.Find(ctx, key, intersectAllowed(a.only, a.recordOnly)...)
	if err != nil {
		return web.Fail(err)
	}
	if record == nil {
		return localization.Abort(r.Context(), http.StatusNotFound)
	}
	pivot, err := a.pivotValues(ctx, reader, *record)
	if err != nil {
		return web.Fail(err)
	}
	data, err := a.object(*record, selection.fields, pivot)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]any{"data": data})
}

func (a resourceAPI) list(name string) web.Handler {
	return func(r *web.Request) *web.Response { return a.listRecords(r, name, r.URL.RawQuery) }
}

// listRecords reads a page of the named list, or the default list without a
// name, from the parameters of an API query string.
func (a resourceAPI) listRecords(r *web.Request, name, query string) *web.Response {
	selection, invalid := a.selection(query, true)
	if invalid != "" {
		return invalidAPISelection(invalid)
	}
	selection.List = name
	read := a.listRead(name)
	read.summaries = selection.summaries
	ctx := a.panel.withMemo(r, nil)
	reader := a.resource.apiReader()
	page, list, err := reader.paginate(ctx, read, selection.ListOptions)
	if invalid, ok := errors.AsType[InvalidSelection](err); ok {
		return invalidAPISelection(apiParameter(string(invalid)))
	}
	if err != nil {
		return web.Fail(err)
	}

	items := page.Items()
	pivot, err := a.pivotValues(ctx, reader, items...)
	if err != nil {
		return web.Fail(err)
	}
	data := make([]apiObject, len(items))
	for index, record := range items {
		data[index], err = a.object(record, selection.fields, pivot)
		if err != nil {
			return web.Fail(err)
		}
	}

	meta := page.metadata()
	if len(list.apiSummaries) > 0 {
		meta["summaries"] = list.apiSummaries
	}

	return web.JSON(map[string]any{"data": data, "meta": meta})
}

type apiObject struct {
	Type       string         `json:"type"`
	ID         string         `json:"id"`
	Attributes map[string]any `json:"attributes"`
	Meta       map[string]any `json:"meta,omitempty"`
}

// pivotValues reads, by record ID, the values on each record's link to the
// request's parent that the caller may view, in one query for the page.
func (a resourceAPI) pivotValues(ctx context.Context, reader ResourceReader, records ...Record) (map[string]map[string]any, error) {
	recordKeys := make([]any, len(records))
	for index, record := range records {
		recordKeys[index] = record.Key
	}

	return reader.parentPivotValues(ctx, recordKeys)
}

// object returns the record's resource object. Its meta.pivot holds its
// values in pivot, which sparse fieldsets don't affect.
func (a resourceAPI) object(record Record, fields map[string]bool, pivot map[string]map[string]any) (apiObject, error) {
	// Narrow the projected record, not the attributes available to sorts and filters.
	maps.DeleteFunc(record.Attributes, func(name string, _ any) bool {
		return !isJSONAPIAttribute(name) || fields != nil && !fields[name]
	})

	id, err := keys.Model(record.Key)
	if err != nil {
		return apiObject{}, err
	}

	object := apiObject{Type: a.resource.resourceSlug(), ID: id, Attributes: record.Attributes, Meta: map[string]any{}}
	if record.ReadIdentifier != "" {
		object.Meta["readIdentifier"] = record.ReadIdentifier
	}
	if record.Group != nil {
		object.Meta["group"] = record.Group
	}
	if values := pivot[id]; len(values) != 0 {
		object.Meta["pivot"] = values
	}

	return object, nil
}

type apiSelection struct {
	ListOptions
	fields    map[string]bool
	summaries map[string][]string
}

func isAPIGrouping(name string) bool {
	for part := range strings.SplitSeq(name, ".") {
		if !isJSONAPIMember(part) {
			return false
		}
	}

	return true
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
		if len(entries) != 1 && !strings.HasSuffix(field, "[]") {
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
		case "searchTerm":
			if !validSearchTerm(value) {
				return selection, field
			}
			selection.Search = &value
		case "sort":
			selection.Sort = strings.TrimPrefix(value, "-")
			if !isJSONAPIMember(selection.Sort) {
				return selection, field
			}
			if selection.Sort != value {
				selection.Direction = "desc"
			}
		case "groupBy":
			name := strings.TrimPrefix(value, "-")
			if value != "" && !isAPIGrouping(name) {
				return selection, field
			}
			selection.Grouping = &name
			if name != value {
				selection.GroupingDirection = "desc"
			}
		case "page[cursor]":
			if value == "" {
				return selection, field
			}
			selection.Cursor = value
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
			if match := apiSummaries.FindStringSubmatch(field); match != nil {
				var ids []string
				for id := range strings.SplitSeq(value, ",") {
					if !summaryID.MatchString(id) {
						return selection, field
					}
					if !slices.Contains(ids, id) {
						ids = append(ids, id)
					}
				}
				if selection.summaries == nil {
					selection.summaries = map[string][]string{}
				}
				selection.summaries[match[1]] = ids

				continue
			}
			if match := apiColumnSearch.FindStringSubmatch(field); match != nil && isJSONAPIMember(match[1]) {
				if !validSearchTerm(value) {
					return selection, field
				}
				if selection.ColumnSearches == nil {
					selection.ColumnSearches = map[string]string{}
				}
				selection.ColumnSearches[match[1]] = value

				continue
			}
			// A multiple select filter lists its choices.
			if match := apiFilterList.FindStringSubmatch(field); match != nil && isJSONAPIMember(match[1]) {
				// Name the filter, as the query's order doesn't say which form came first.
				if _, exists := selection.Filters[match[1]]; exists {
					return selection, "filter[" + match[1] + "]"
				}
				items := make([]any, len(entries))
				for index, item := range entries {
					if !utf8.ValidString(item) {
						return selection, "query"
					}
					items[index] = item
				}
				selection.Filters[match[1]] = items

				continue
			}
			match := apiFilter.FindStringSubmatch(field)
			if match == nil || !isJSONAPIMember(match[1]) {
				return selection, field
			}
			name, path := match[1], match[2]
			previous, exists := selection.Filters[name]
			if path == "" {
				if exists {
					return selection, field
				}
				selection.Filters[name] = value

				continue
			}
			input, ok := previous.(map[string]any)
			if !isJSONAPIMember(path) {
				return selection, field
			}
			if exists && !ok {
				return selection, "filter[" + name + "]"
			}
			if !exists {
				input = map[string]any{}
				selection.Filters[name] = input
			}
			if _, duplicate := input[path]; duplicate {
				return selection, field
			}
			if match[3] == "" {
				input[path] = value

				continue
			}
			items := make([]any, len(entries))
			for index, item := range entries {
				if !utf8.ValidString(item) {
					return selection, "query"
				}
				items[index] = item
			}
			input[path] = items
		}
	}

	return selection, ""
}

func apiParameter(field string) string {
	switch field {
	case "search":
		return "searchTerm"
	case "direction":
		return "sort"
	case "grouping", "groupingDirection":
		return "groupBy"
	case "page":
		return "page[number]"
	case "perPage":
		return "page[size]"
	case "cursor":
		return "page[cursor]"
	}
	if name, ok := strings.CutPrefix(field, "filters."); ok {
		return "filter[" + name + "]"
	}
	if name, ok := strings.CutPrefix(field, "columnSearches."); ok {
		return "columnSearches[" + name + "]"
	}
	if scope, ok := strings.CutPrefix(field, "summaries."); ok {
		return "summaries[" + scope + "]"
	}

	return field
}

func invalidAPISelection(field string) *web.Response {
	return web.Fail(&web.Error{Status: http.StatusBadRequest, Err: InvalidSelection(field)})
}
