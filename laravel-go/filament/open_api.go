package filament

import (
	"cmp"
	"context"
	"encoding"
	"encoding/json/v2"
	"errors"
	"maps"
	"math"
	"net/http"
	"reflect"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/web"
)

const openAPIPath = "/openapi.json"

var openAPIParameter = regexp.MustCompile(`\{([^}:]+)(?::[^}]+)?\}`)

func openAPIResponse(r *web.Request, next web.Next) *web.Response {
	return apiResponse(next(r), "application/json").WithHeader("Cache-Control", "private, no-store")
}

func (p *Panel) openAPIDocument(r *web.Request) *web.Response {
	// Keep the application's API prefix, replacing model bindings such as
	// {organization:slug} with OpenAPI path parameters.
	prefix := strings.TrimSuffix(r.Route().URI, openAPIPath)
	prefix = openAPIParameter.ReplaceAllString(prefix, "{$1}")
	paths := map[string]any{}
	for _, api := range p.apis {
		routes := api.routes()
		if len(routes) == 0 {
			continue
		}
		allowed, err := api.resource.CanViewAny(r)
		if err != nil {
			return web.Fail(err)
		}
		if !allowed {
			continue
		}
		for _, endpoint := range routes {
			path := prefix + endpoint.path
			operation, err := api.resource.openAPIOperation(r, api.API, endpoint, path)
			if err != nil {
				return web.Fail(err)
			}
			operation["operationId"] = p.id + "." + api.resource.resourceSlug() + "." + endpoint.operation
			paths[path] = map[string]any{"get": operation}
		}
	}

	document := map[string]any{
		"openapi": "3.1.0",
		"info": map[string]any{
			"title": p.id + " API", "version": "1.0.0",
			"description": "Requires an authenticated panel user. Send Accept: " + jsonAPIMediaType + ".",
		},
		"paths":      paths,
		"components": map[string]any{"schemas": map[string]any{"Errors": openAPIErrors()}},
	}
	if p.HasTenancy() && p.tenancy.domain != "" {
		// Paths are relative to the tenant's domain, which the route URI omits.
		scheme, _, _ := strings.Cut(r.Root(), "://")
		port := strings.TrimPrefix(r.Host, r.Hostname())
		document["servers"] = []any{map[string]any{
			"url":       scheme + "://" + tenantParameter.ReplaceAllString(p.tenancy.domain, "{tenant}") + port,
			"variables": map[string]any{"tenant": map[string]any{"default": r.PathValue("tenant")}},
		}}
	}
	if p.modifyOpenAPI != nil {
		var err error
		document, err = p.modifyOpenAPI(r, document)
		if err != nil {
			return web.Fail(err)
		}
		if document == nil {
			return web.Fail(errors.New("filament: ModifyOpenAPIUsing must return a document"))
		}
	}

	return web.JSON(document)
}

func (r *Resource[T]) openAPIOperation(ctx context.Context, api API, endpoint apiRoute, path string) (map[string]any, error) {
	var attributes map[string]resourceField
	var selection *resolvedList
	var err error
	if endpoint.operation == "show" {
		attributes, err = r.fields(ctx, intersectAllowed(api.only, api.recordOnly))
		if err != nil {
			return nil, err
		}
	} else {
		read := api.listRead(endpoint.list)
		read.describe = true
		selection, err = r.resolveList(ctx, read, ListOptions{List: endpoint.list})
		if err != nil {
			return nil, err
		}
		attributes = selection.fields
	}

	properties := map[string]any{}
	var names, sorts []string
	ordered := slices.SortedFunc(maps.Keys(attributes), func(left, right string) int {
		return cmp.Compare(attributes[left].order, attributes[right].order)
	})
	for _, name := range ordered {
		field := attributes[name]
		if selection != nil && isJSONAPIMember(name) {
			allowed, err := selection.definition.canSort(ctx, field.attribute)
			if err != nil {
				return nil, err
			}
			if allowed {
				sorts = append(sorts, name, "-"+name)
			}
		}
		if !isJSONAPIAttribute(name) {
			continue
		}
		names = append(names, name)
		if schema := api.attributeSchemas[name]; schema != nil {
			properties[name] = cloneValue(schema)
		} else {
			properties[name] = openAPIType(reflect.TypeFor[T]().FieldByIndex(field.Index).Type)
		}
	}
	parameters, err := openAPIParameters(ctx, path, r.slug, names, sorts, selection)
	if err != nil {
		return nil, err
	}

	return map[string]any{
		"parameters": parameters,
		"responses":  openAPIResponses(r.slug, properties, selection != nil),
	}, nil
}

func openAPIType(field reflect.Type) map[string]any {
	nullable := field.Kind() == reflect.Pointer
	if nullable {
		field = field.Elem()
	}
	// Custom marshalers can emit a different JSON type from the field's kind.
	pointer := reflect.PointerTo(field)
	if field == reflect.TypeFor[time.Duration]() ||
		pointer.Implements(reflect.TypeFor[json.Marshaler]()) || pointer.Implements(reflect.TypeFor[json.MarshalerTo]()) ||
		pointer.Implements(reflect.TypeFor[encoding.TextMarshaler]()) || pointer.Implements(reflect.TypeFor[encoding.TextAppender]()) {
		return map[string]any{}
	}
	var name string
	switch field.Kind() {
	case reflect.Bool:
		name = "boolean"
	case reflect.String:
		name = "string"
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64,
		reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		name = "integer"
	case reflect.Float32, reflect.Float64:
		name = "number"
	default:
		return map[string]any{}
	}
	if nullable {
		return map[string]any{"type": []string{name, "null"}}
	}

	return map[string]any{"type": name}
}

func openAPIParameters(ctx context.Context, path, slug string, names, sorts []string, selection *resolvedList) ([]map[string]any, error) {
	parameters := []map[string]any{}
	for _, match := range openAPIParameter.FindAllStringSubmatch(path, -1) {
		parameters = append(parameters, map[string]any{
			"name": match[1], "in": "path", "required": true, "schema": map[string]any{"type": "string"},
		})
	}
	if len(names) > 0 {
		parameters = append(parameters, map[string]any{
			"name": "fields[" + slug + "]", "in": "query", "style": "form", "explode": false, "allowEmptyValue": true,
			"schema": map[string]any{"type": "array", "items": map[string]any{"type": "string", "enum": names}},
		})
	}
	if selection == nil {
		return parameters, nil
	}

	query := func(name string, schema map[string]any) {
		parameters = append(parameters, map[string]any{"name": name, "in": "query", "schema": schema})
	}
	for _, filter := range selection.filters {
		if !isJSONAPIMember(filter.Name()) {
			continue
		}
		if condition, ok := filter.(*Filter); ok {
			name := "filter[" + condition.name + "]"
			if condition.form == nil {
				query(name, map[string]any{"type": "boolean"})
				continue
			}
			form, err := condition.newForm(ctx)
			if err != nil {
				return nil, err
			}
			rendered, err := form.render(filterContext(ctx), "filters."+condition.name, nil)
			if err != nil {
				return nil, err
			}
			initial := rendered.Props.(formProps).State
			for _, field := range slices.Sorted(maps.Keys(initial)) {
				if !isJSONAPIMember(field) {
					continue
				}
				parameter := name + "[" + field + "]"
				schema := map[string]any{"type": "string"}
				if _, multiple := initial[field].([]any); multiple {
					parameter += "[]"
					schema = map[string]any{"type": "array", "items": schema}
				}
				query(parameter, schema)
			}

			continue
		}
		filterContext := ctx
		comparison := filter
		var selected []string
		if restricted, ok := filter.(restrictedFilter); ok {
			filter = restricted.ListFilter
			filterContext = fields.ShareSelectFilterOptions(ctx, filter, restricted.override)
			var err error
			filterContext, selected, err = fields.SelectFilterValues(filterContext, restricted.override)
			if err != nil {
				return nil, err
			}
		}
		filterContext, values, err := fields.SelectFilterValues(filterContext, filter)
		if err != nil {
			return nil, err
		}
		values = intersectAllowed(selected, values)
		schema := map[string]any{"type": "string"}
		if values != nil {
			accepted := values[:0]
			for _, value := range values {
				if _, err := comparison.ResolveValue(filterContext, value); err != nil {
					if _, invalid := errors.AsType[InvalidSelection](err); invalid {
						continue
					}

					return nil, err
				}
				accepted = append(accepted, value)
			}
			if len(accepted) == 0 {
				continue
			}
			schema["enum"] = accepted
		}
		query("filter["+filter.Name()+"]", schema)
	}
	if len(sorts) > 0 {
		schema := map[string]any{"type": "string", "enum": sorts}
		if column := selection.options.Sort; isJSONAPIMember(column) && slices.Contains(sorts, column) {
			if selection.options.Direction == "desc" {
				column = "-" + column
			}
			schema["default"] = column
		}
		query("sort", schema)
	}
	// A list can use larger native sizes than the HTTP parser accepts.
	smallest := selection.options.PerPage
	var sizes []int
	for _, size := range selection.sizes {
		if size <= math.MaxUint32 && !slices.Contains(sizes, size) {
			sizes = append(sizes, size)
			smallest = min(smallest, size)
		}
	}
	maximum := min(math.MaxUint32, math.MaxInt/smallest)
	query("page[number]", map[string]any{"type": "integer", "minimum": 1, "maximum": maximum, "default": 1})
	if len(sizes) > 0 {
		schema := map[string]any{"type": "integer", "enum": sizes}
		if slices.Contains(sizes, selection.options.PerPage) {
			schema["default"] = selection.options.PerPage
		}
		query("page[size]", schema)
	}

	return parameters, nil
}

func openAPIResponses(slug string, properties map[string]any, list bool) map[string]any {
	record := map[string]any{
		"type": "object", "required": []string{"type", "id", "attributes"},
		"properties": map[string]any{
			"type":       map[string]any{"type": "string", "const": slug},
			"id":         map[string]any{"type": "string"},
			"attributes": map[string]any{"type": "object", "properties": properties, "additionalProperties": false},
		},
	}
	body := map[string]any{"data": record}
	required := []string{"data"}
	if list {
		required = append(required, "meta")
		body["data"] = map[string]any{"type": "array", "items": record}
		body["meta"] = map[string]any{
			"type": "object", "required": []string{"page", "perPage", "total"},
			"properties": map[string]any{
				"page":    map[string]any{"type": "integer", "minimum": 1},
				"perPage": map[string]any{"type": "integer", "minimum": 1},
				"total":   map[string]any{"type": "integer", "minimum": 0},
			},
		}
	}
	response := func(description string, schema map[string]any) map[string]any {
		return map[string]any{
			"description": description,
			"content":     map[string]any{jsonAPIMediaType: map[string]any{"schema": schema}},
		}
	}
	responses := map[string]any{"200": response("OK", map[string]any{"type": "object", "required": required, "properties": body})}
	for _, status := range []int{400, 401, 403, 404, 406, 415} {
		responses[strconv.Itoa(status)] = response(http.StatusText(status), map[string]any{"$ref": "#/components/schemas/Errors"})
	}
	responses["default"] = response("Error", map[string]any{"$ref": "#/components/schemas/Errors"})

	return responses
}

func openAPIErrors() map[string]any {
	problem := map[string]any{
		"type": "object", "required": []string{"status", "title"},
		"properties": map[string]any{
			"status": map[string]any{"type": "string"},
			"title":  map[string]any{"type": "string"},
			"detail": map[string]any{"type": "string"},
			"source": map[string]any{"type": "object", "properties": map[string]any{"parameter": map[string]any{"type": "string"}}},
		},
	}

	return map[string]any{
		"type": "object", "required": []string{"errors"},
		"properties": map[string]any{"errors": map[string]any{"type": "array", "minItems": 1, "items": problem}},
	}
}
