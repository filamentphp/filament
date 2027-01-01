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
	return apiResponse(r.Context(), next(r), "application/json", false).WithHeader("Cache-Control", "private, no-store")
}

func (p *Panel) openAPIDocument(r *web.Request) *web.Response {
	// Keep the application's API prefix, replacing model bindings such as
	// {organization:slug} with OpenAPI path parameters.
	prefix := strings.TrimSuffix(r.Route().URI, openAPIPath)
	prefix = openAPIParameter.ReplaceAllString(prefix, "{$1}")
	paths := map[string]any{}
	hasActions := false
	// Attribute checks read the panel, as they do for the API's reads.
	ctx := p.withMemo(r, nil)
	for _, api := range p.apis {
		routes := api.routes()
		if len(routes) == 0 && len(api.actions) == 0 {
			continue
		}
		allowed, err := api.resource.canViewAnyWithoutParent(r)
		if err != nil {
			return web.Fail(err)
		}
		if !allowed {
			continue
		}
		api.resource = api.resource.apiReader()
		for _, endpoint := range routes {
			path := prefix + endpoint.path
			operation, err := api.resource.openAPIOperation(ctx, api.API, endpoint, path)
			if err != nil {
				return web.Fail(err)
			}
			operation["operationId"] = p.id + "." + api.resource.resourceSlug() + "." + endpoint.operation
			paths[path] = map[string]any{"get": operation}
		}
		for _, name := range slices.Sorted(maps.Keys(api.actions)) {
			action := api.actions[name]
			if !action.isRegistered(nil) {
				continue
			}
			hasActions = true
			if err := api.describeAction(ctx, prefix, name, action, paths); err != nil {
				return web.Fail(err)
			}
		}
	}
	schemas := map[string]any{"Errors": openAPIErrors()}
	if hasActions {
		schemas["RejectedAction"] = openAPIRejectedAction()
	}

	document := map[string]any{
		"openapi": "3.1.0",
		"info": map[string]any{
			"title": p.id + " API", "version": "1.0.0",
			"description": "Requires an authenticated panel user. Send Accept: " + jsonAPIMediaType + ".",
		},
		"paths":      paths,
		"components": map[string]any{"schemas": schemas},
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
		attributes, _, err = r.fields(ctx, intersectAllowed(api.only, api.recordOnly), nil)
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
	if selection != nil {
		for _, name := range selection.namedSorts {
			if isJSONAPIMember(name) {
				sorts = append(sorts, name, "-"+name)
			}
		}
	}
	ordered := slices.SortedFunc(maps.Keys(attributes), func(left, right string) int {
		return cmp.Compare(attributes[left].order, attributes[right].order)
	})
	for _, name := range ordered {
		field := attributes[name]
		if selection != nil && isJSONAPIMember(name) {
			if _, custom := selection.sortable[name]; !custom {
				allowed, err := selection.definition.canSort(ctx, field.attribute)
				if err != nil {
					return nil, err
				}
				if allowed {
					sorts = append(sorts, name, "-"+name)
				}
			}
		}
		if !isJSONAPIAttribute(name) {
			continue
		}
		names = append(names, name)
		properties[name], err = api.openAPIProperty(ctx, field)
		if err != nil {
			return nil, err
		}
	}
	parameters, err := openAPIParameters(ctx, path, r.slug, names, sorts, selection)
	if err != nil {
		return nil, err
	}
	pivot, err := r.openAPIPivotProperties(ctx)
	if err != nil {
		return nil, err
	}
	var summaries map[string]any
	if selection != nil {
		var summaryParameters []map[string]any
		summaryParameters, summaries, err = openAPISummaries(ctx, selection)
		if err != nil {
			return nil, err
		}
		parameters = append(parameters, summaryParameters...)
	}

	return map[string]any{
		"parameters": parameters,
		"responses":  openAPIResponses(r.slug, properties, selection, summaries, r.version != nil, pivot),
	}, nil
}

// openAPIPivotProperties describes the pivot values that a nested resource's
// parent registration allows, which a record's meta.pivot holds when the
// caller may view them.
func (r *Resource[T]) openAPIPivotProperties(ctx context.Context) (map[string]any, error) {
	if r.parent == nil || len(r.parent.pivotAttributes) == 0 || r.source != nil {
		return nil, nil
	}

	return openAPIPivotAttributes(ctx, r.recordsForActions().bindParent(r.parentForActions()), r.parent.pivotAttributes)
}

// openAPIPivotAttributes describes each of the attributes on the link to the
// parent of a many-to-many relationship.
func openAPIPivotAttributes(ctx context.Context, parent *parentRelationship, attributes []*Attribute) (map[string]any, error) {
	if err := checkPivotRelationship(parent, attributes); err != nil {
		return nil, err
	}
	join := reflect.New(parent.pivot.join).Interface()
	properties := map[string]any{}
	for _, attribute := range attributes {
		var err error
		properties[attribute.name], err = API{}.openAPIProperty(ctx, resourceField{attribute: attribute, columnType: attribute.fieldType(join)})
		if err != nil {
			return nil, err
		}
	}

	return properties, nil
}

// openAPISummaries describes the summaries a list offers for each scope and their raw values.
func openAPISummaries(ctx context.Context, selection *resolvedList) ([]map[string]any, map[string]any, error) {
	entries, err := selection.summaryEntries(ctx, nil, nil, nil)
	if err != nil || len(entries) == 0 {
		return nil, nil, err
	}
	showPage, showAll, err := selection.definition.summaryScopes(ctx, selection.mode)
	if err != nil {
		return nil, nil, err
	}
	showGroups := selection.summarizesGroups
	ids := make([]string, len(entries))
	values := map[string]any{}
	for index, entry := range entries {
		ids[index] = entry.id
		// A custom calculation may return any JSON value.
		values[entry.id] = map[string]any{}
		if entry.settings.using != nil {
			continue
		}
		switch entry.settings.kind {
		case summaryCount:
			values[entry.id] = map[string]any{"type": "integer", "minimum": 0}
		case summarySum, summaryAverage:
			values[entry.id] = map[string]any{"type": []string{"number", "null"}}
		case summaryRange:
			values[entry.id] = map[string]any{"type": "array", "minItems": 2, "maxItems": 2}
		}
	}
	object := map[string]any{"type": "object", "properties": values, "additionalProperties": false}
	var parameters []map[string]any
	properties := map[string]any{}
	for _, scope := range summaryScopes {
		if !map[string]bool{"all": showAll, "page": showPage, "groups": showGroups}[scope] {
			continue
		}
		parameters = append(parameters, map[string]any{
			"name": "summaries[" + scope + "]", "in": "query", "style": "form", "explode": false,
			"schema": map[string]any{"type": "array", "items": map[string]any{"type": "string", "enum": ids}, "minItems": 1, "uniqueItems": true},
		})
		properties[scope] = object
		if scope == "groups" {
			properties[scope] = map[string]any{"type": "array", "items": map[string]any{
				"type": "object", "required": []string{"id", "key", "values"},
				"properties": map[string]any{"id": map[string]any{"type": "string"}, "key": map[string]any{"type": []string{"string", "null"}}, "values": object},
			}}
		}
	}
	if len(parameters) == 0 {
		return nil, nil, nil
	}

	return parameters, map[string]any{"type": "object", "properties": properties, "additionalProperties": false}, nil
}

// openAPIRecordProperties describes the attributes the record route returns.
func (r *Resource[T]) openAPIRecordProperties(ctx context.Context, api API) (map[string]any, error) {
	attributes, _, err := r.fields(ctx, intersectAllowed(api.only, api.recordOnly), nil)
	if err != nil {
		return nil, err
	}
	properties := map[string]any{}
	for name, field := range attributes {
		if isJSONAPIAttribute(name) {
			properties[name], err = api.openAPIProperty(ctx, field)
			if err != nil {
				return nil, err
			}
		}
	}

	return properties, nil
}

func (a API) openAPIProperty(ctx context.Context, field resourceField) (any, error) {
	if schema := a.attributeSchemas[field.Column]; schema != nil {
		return cloneValue(schema), nil
	}

	schema := openAPIType(field.columnType)
	attribute := field.attribute
	if attribute.description != nil {
		description, err := attribute.description.Resolve(newContext(ctx, nil))
		if err != nil {
			return nil, err
		}
		schema["description"] = description
	}
	var options []SelectOption
	if attribute.options != nil {
		// A form-dependent set of choices can't describe all stored values.
		options, _ = attribute.options.Value()
	} else if field.columnType != nil {
		options = fieldOptions(field.columnType)
	}
	if values := openAPIOptionValues(options); len(values) > 0 {
		if field.columnType != nil && field.columnType.Kind() == reflect.Pointer {
			values = append(values, nil)
		}
		schema["enum"] = values
	}

	return schema, nil
}

func openAPIOptionValues(options []SelectOption) []any {
	var values []any
	for _, option := range options {
		if option.Options != nil {
			values = append(values, openAPIOptionValues(option.Options)...)
		} else {
			values = append(values, option.Key())
		}
	}

	return values
}

// describeAction adds the action's POST and, when it has receipts, its
// results GET to paths.
func (a resourceAPI) describeAction(ctx context.Context, prefix, name string, action registeredAction, paths map[string]any) error {
	slug := a.resource.resourceSlug()
	template := action.template
	// Accepted work and retryable actions report the readable values they stored.
	var stored any
	if action.receipts != nil {
		properties, err := a.resource.openAPIRecordProperties(ctx, a.API)
		if err != nil {
			return err
		}
		stored = map[string]any{"type": "object", "properties": properties, "additionalProperties": false}
	}
	var result any
	switch {
	case template.retryable:
		result = stored
	case template.api.resultSchema != nil:
		result = cloneValue(template.api.resultSchema)
	case template.api.resultUsing != nil:
		result = map[string]any{}
	}

	properties := map[string]any{"input": template.api.inputJSONSchema(template)}
	required := []string{"input"}
	if a.resource.hasReadIdentifier() {
		properties["readIdentifier"] = map[string]any{"type": "string"}
		if template.requiresReadIdentifier && template.approval == nil {
			required = append(required, "readIdentifier")
		}
	}
	if template.retryable {
		properties["requestId"] = openAPIRequestID()
		required = append(required, "requestId")
	}
	if template.approval != nil {
		properties["approvalId"] = map[string]any{"type": "string", "format": "uuid"}
		if template.approval.authorizeDirectRun.call == nil {
			required = append(required, "approvalId")
		}
	}
	path := actionPath(prefix+"/"+routePath(a.resource), name)
	parameters, err := openAPIParameters(ctx, path, slug, nil, nil, nil)
	if err != nil {
		return err
	}
	meta := map[string]any{"type": "object", "required": required, "additionalProperties": false, "properties": properties}
	if template.requiresReadIdentifier && template.approval != nil && template.approval.authorizeDirectRun.call != nil {
		meta["anyOf"] = []map[string]any{{"required": []string{"approvalId"}}, {"required": []string{"readIdentifier"}}}
	}
	request := map[string]any{
		"type": "object", "required": []string{"meta"}, "additionalProperties": false,
		"properties": map[string]any{"meta": meta},
	}
	paths[path] = map[string]any{"post": map[string]any{
		"operationId": a.panel.id + "." + slug + ".actions." + name,
		"parameters":  parameters,
		"requestBody": map[string]any{"required": true, "content": map[string]any{jsonAPIMediaType: map[string]any{"schema": request}}},
		"responses":   openAPIActionResponses(result, action.receipts != nil, http.StatusConflict, http.StatusUnprocessableEntity),
	}}

	if action.receipts == nil {
		return nil
	}
	path = actionResultsPath(prefix+"/"+routePath(a.resource), name)
	if parameters, err = openAPIParameters(ctx, path, slug, nil, nil, nil); err != nil {
		return err
	}
	parameters[len(parameters)-1]["schema"] = openAPIRequestID()
	paths[path] = map[string]any{"get": map[string]any{
		"operationId": a.panel.id + "." + slug + ".results." + name,
		"parameters":  parameters,
		"responses":   openAPIActionResponses(stored, false),
	}}

	return nil
}

// openAPIRequestID describes a request ID, which can't be `.` or `..`.
func openAPIRequestID() map[string]any {
	return map[string]any{"type": "string", "pattern": requestIDPattern.String(), "not": map[string]any{"enum": []string{".", ".."}}}
}

func openAPIType(field reflect.Type) map[string]any {
	if field == nil {
		return map[string]any{}
	}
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
		if builder, ok := filter.(*QueryBuilder); ok {
			constraints := map[string][]string{}
			for name, choices := range builder.available {
				constraints[name] = choices.names
			}
			parameters = append(parameters, map[string]any{
				"name": "filter[" + builder.Name() + "]", "in": "query", "x-constraints": constraints,
				"content": map[string]any{"application/json": map[string]any{"schema": map[string]any{"type": "object"}}},
			})

			continue
		}
		if _, ok := ternaryOf(filter); ok {
			query("filter["+filter.Name()+"]", map[string]any{"type": "boolean"})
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
		described := filter
		if restricted, ok := filter.(restrictedFilter); ok {
			described = restricted.override
		}
		multiple, err := fields.SelectFilterMultiple(ctx, described)
		if err != nil {
			return nil, err
		}
		parameter := func(schema map[string]any) {
			if multiple {
				query("filter["+filter.Name()+"][]", map[string]any{"type": "array", "items": schema})
			} else {
				query("filter["+filter.Name()+"]", schema)
			}
		}
		// Related records are checked when a caller chooses them, so they aren't listed.
		if relationshipFilterQuery(filter) != nil {
			parameter(map[string]any{"type": "string"})

			continue
		}
		filterContext := selection.filterContext(ctx, filter)
		comparison := filter
		var selected []string
		if restricted, ok := filter.(restrictedFilter); ok {
			filter = restricted.ListFilter
			filterContext = fields.ShareSelectFilterOptions(filterContext, filter, restricted.override)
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
				var input any = value
				if multiple {
					input = []any{value}
				}
				if _, err := comparison.ResolveValue(filterContext, input); err != nil {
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
		parameter(schema)
	}
	if selection.search.enabled {
		query("searchTerm", map[string]any{"type": "string", "maxLength": maxSearchTermLength})
	}
	for _, name := range slices.Sorted(maps.Keys(selection.search.individual)) {
		if isJSONAPIMember(name) {
			query("columnSearches["+name+"]", map[string]any{"type": "string", "maxLength": maxSearchTermLength})
		}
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
	groups := []string{""}
	for _, group := range selection.groups {
		if isAPIGrouping(group.id) {
			groups = append(groups, group.id, "-"+group.id)
		}
	}
	if len(groups) > 1 {
		schema := map[string]any{"type": "string", "enum": groups}
		if group := selection.grouping; group != nil && slices.Contains(groups, group.id) {
			name := group.id
			if selection.options.GroupingDirection == "desc" {
				name = "-" + name
			}
			schema["default"] = name
		}
		parameters = append(parameters, map[string]any{"name": "groupBy", "in": "query", "allowEmptyValue": true, "schema": schema})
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
	if selection.mode == PaginationModeCursor {
		query("page[cursor]", map[string]any{"type": "string", "minLength": 1})
	} else {
		query("page[number]", map[string]any{"type": "integer", "minimum": 1, "maximum": maximum, "default": 1})
	}
	if len(sizes) > 0 {
		schema := map[string]any{"type": "integer", "enum": sizes}
		if slices.Contains(sizes, selection.options.PerPage) {
			schema["default"] = selection.options.PerPage
		}
		query("page[size]", schema)
	}

	return parameters, nil
}

func openAPIResponses(slug string, properties map[string]any, selection *resolvedList, summaries map[string]any, hasReadIdentifier bool, pivot map[string]any) map[string]any {
	record := map[string]any{
		"type": "object", "required": []string{"type", "id", "attributes"},
		"properties": map[string]any{
			"type":       map[string]any{"type": "string", "const": slug},
			"id":         map[string]any{"type": "string"},
			"attributes": map[string]any{"type": "object", "properties": properties, "additionalProperties": false},
		},
	}
	meta := map[string]any{}
	if hasReadIdentifier {
		meta["readIdentifier"] = map[string]any{"type": "string"}
	}
	if len(pivot) > 0 {
		meta["pivot"] = map[string]any{"type": "object", "properties": pivot, "additionalProperties": false}
	}
	if selection != nil && len(selection.groups) > 0 {
		meta["group"] = map[string]any{
			"type": "object", "required": []string{"id", "key", "title"},
			"properties": map[string]any{
				"id":          map[string]any{"type": "string"},
				"key":         map[string]any{"type": []string{"string", "null"}},
				"title":       map[string]any{"type": "string"},
				"description": map[string]any{"type": "string"},
			},
		}
	}
	if len(meta) > 0 {
		record["properties"].(map[string]any)["meta"] = map[string]any{"type": "object", "properties": meta}
	}
	body := map[string]any{"data": record}
	required := []string{"data"}
	if selection != nil {
		required = append(required, "meta")
		body["data"] = map[string]any{"type": "array", "items": record}
		paginationProperties := map[string]any{"perPage": map[string]any{"type": "integer", "minimum": 1}}
		paginationRequired := []string{"perPage"}
		if selection.mode == PaginationModeCursor {
			for _, name := range []string{"previousCursor", "nextCursor"} {
				paginationProperties[name] = map[string]any{"type": []string{"string", "null"}}
				paginationRequired = append(paginationRequired, name)
			}
		} else {
			paginationProperties["page"] = map[string]any{"type": "integer", "minimum": 1}
			paginationRequired = append(paginationRequired, "page")
			if selection.mode == PaginationModeSimple {
				paginationProperties["hasMore"] = map[string]any{"type": "boolean"}
				paginationRequired = append(paginationRequired, "hasMore")
			} else {
				paginationProperties["total"] = map[string]any{"type": "integer", "minimum": 0}
				paginationRequired = append(paginationRequired, "total")
			}
		}
		if summaries != nil {
			paginationProperties["summaries"] = summaries
		}
		body["meta"] = map[string]any{
			"type": "object", "required": paginationRequired, "properties": paginationProperties,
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

// openAPIActionResponses describes an action's outcome, its result unless
// result is nil, and accepted background work when accepts is true.
// Rejections and 500s describe RejectedAction.
func openAPIActionResponses(result any, accepts bool, rejections ...int) map[string]any {
	meta := map[string]any{"outcome": map[string]any{"type": "string"}, "message": map[string]any{"type": "string"}}
	if result != nil {
		meta["result"] = result
	}
	response := func(description string, schema map[string]any) map[string]any {
		return map[string]any{
			"description": description,
			"content":     map[string]any{jsonAPIMediaType: map[string]any{"schema": schema}},
		}
	}
	responses := map[string]any{"200": response("Read meta.outcome before meta.result.", map[string]any{
		"type": "object", "required": []string{"meta"},
		"properties": map[string]any{"meta": map[string]any{"type": "object", "required": []string{"outcome"}, "properties": meta}},
	})}
	if accepts {
		responses["202"] = response("Check the request ID for the outcome of background work.", map[string]any{
			"type": "object", "required": []string{"meta"},
			"properties": map[string]any{"meta": map[string]any{
				"type": "object", "required": []string{"outcome", "requestId"},
				"properties": map[string]any{
					"outcome":   map[string]any{"type": "string", "const": "accepted"},
					"requestId": openAPIRequestID(),
				},
			}},
		})
	}
	for _, status := range []int{400, 401, 403, 404, 406, 415} {
		responses[strconv.Itoa(status)] = response(http.StatusText(status), map[string]any{"$ref": "#/components/schemas/Errors"})
	}
	for _, status := range append(rejections, http.StatusInternalServerError) {
		description := http.StatusText(status)
		if status == http.StatusUnprocessableEntity {
			// Laravel uses the RFC 9110 reason phrase.
			description = "Unprocessable Content"
		}
		responses[strconv.Itoa(status)] = response(description, map[string]any{"$ref": "#/components/schemas/RejectedAction"})
	}
	responses["default"] = response("Error", map[string]any{"$ref": "#/components/schemas/Errors"})

	return responses
}

// openAPIRejectedAction leaves meta optional: some 409s, such as a request ID
// reused for another request, reject the request before it has an outcome.
func openAPIRejectedAction() map[string]any {
	problem := map[string]any{
		"type": "object", "required": []string{"status"},
		"properties": map[string]any{
			"status": map[string]any{"type": "string"},
			"code":   map[string]any{"type": "string"},
			"title":  map[string]any{"type": "string"},
			"detail": map[string]any{"type": "string"},
			"source": map[string]any{"type": "object", "properties": map[string]any{"pointer": map[string]any{"type": "string"}}},
		},
	}

	return map[string]any{
		"type": "object", "required": []string{"errors"},
		"properties": map[string]any{
			"meta":   map[string]any{"type": "object", "required": []string{"outcome"}, "properties": map[string]any{"outcome": map[string]any{"type": "string"}}},
			"errors": map[string]any{"type": "array", "minItems": 1, "items": problem},
		},
	}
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
