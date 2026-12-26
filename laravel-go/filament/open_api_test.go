package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"maps"
	"math"
	"net/http"
	"os"
	"slices"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"github.com/santhosh-tekuri/jsonschema/v6"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
)

func TestOpenAPIOnlyDescribesChoicesAcceptedByBothFilters(t *testing.T) {
	loads := 0
	stage := filters.NewSelectFilter("stage").Attribute("status").Options(func(context.Context) ([]forms.SelectOption, error) {
		loads++

		return []forms.SelectOption{forms.NewSelectOption("open", "Open"), forms.NewSelectOption("closed", "Closed")}, nil
	})
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{stage})).
		API(filament.NewAPI().DefaultList(filament.NewRecordList().Filters([]filament.ListFilter{&projectStageFilter{stage}})))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", "/api/staff/projects", "get"))
	assertJSONEqual(t, openAPIObject(parameters, "filter[stage]")["enum"], []string{"open"})
	if loads != 1 {
		t.Fatalf("got %d option loads, want one", loads)
	}
}

func TestOpenAPIDescribesOnlyTheCallersRoutesAndSelections(t *testing.T) {
	var cases []struct {
		Panel, Caller string
		Status        int
		Paths         map[string]struct {
			Fields       []string
			Search       bool
			Description  map[string]string
			Enum         map[string][]string
			Filters      map[string][]string
			QueryBuilder map[string][]string
			Sort         []string
			DefaultSort  string
			Sizes        []int
			DefaultSize  int
		}
	}
	data, err := os.ReadFile("../../conformance/openapi.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	client := projectAPIClient(t)
	for _, test := range cases {
		t.Log(test.Panel, test.Caller)
		prefix := "/api/" + test.Panel + "/"
		response := client(test.Caller).WithHeader("Accept", "application/json").Get(prefix+"openapi.json").
			AssertStatus(test.Status).AssertHeader("Content-Type", "application/json").
			AssertHeader("Cache-Control", "private, no-store").AssertHeaderMissing("Location")
		if test.Status != http.StatusOK {
			response.AssertJSONPath("errors.0.status", strconv.Itoa(test.Status))

			continue
		}
		document := response.AssertJSONPath("openapi", "3.1.0").AssertJSONPath("info.title", test.Panel+" API").JSON[map[string]any]()
		paths := openAPIObject(document, "paths")
		assertKeys(t, paths, slices.Collect(maps.Keys(test.Paths))...)
		for path, expected := range test.Paths {
			t.Log(path)
			slug, suffix, _ := strings.Cut(strings.TrimPrefix(path, prefix), "/")
			operation := openAPIObject(paths, path, "get")
			parameters := parameterSchemas(t, operation)
			record := openAPIObject(responseSchema(operation, "200"), "properties", "data")
			fields := "fields[" + slug + "]"
			assertJSONEqual(t, openAPIObject(parameters, fields, "items")["enum"], expected.Fields)
			if expected.Sizes == nil {
				assertKeys(t, parameters, "key", fields)
				assertJSONEqual(t, operation["operationId"], test.Panel+"."+slug+".show")
			} else {
				name := "index"
				if suffix != "" {
					name = strings.ReplaceAll(suffix, "/", ".")
				}
				assertJSONEqual(t, operation["operationId"], test.Panel+"."+slug+"."+name)
				record = openAPIObject(record, "items")
				names := []string{fields, "page[number]", "page[size]"}
				if expected.Search {
					names = append(names, "searchTerm")
					assertJSONEqual(t, parameters["searchTerm"], map[string]any{"type": "string", "maxLength": 1000})
				}
				for filter, choices := range expected.Filters {
					parameter := "filter[" + filter + "]"
					names = append(names, parameter)
					assertJSONEqual(t, openAPIObject(parameters, parameter)["enum"], choices)
				}
				if expected.QueryBuilder != nil {
					names = append(names, "filter[queryBuilder]")
					assertJSONEqual(t, queryBuilderConstraints(t, operation, "queryBuilder"), expected.QueryBuilder)
				}
				if expected.Sort != nil {
					names = append(names, "sort")
					sort := openAPIObject(parameters, "sort")
					assertJSONEqual(t, sort["enum"], expected.Sort)
					defaultSort, _ := sort["default"].(string)
					assertJSONEqual(t, defaultSort, expected.DefaultSort)
				}
				assertKeys(t, parameters, names...)
				assertJSONEqual(t, parameters["page[size]"], map[string]any{"type": "integer", "enum": expected.Sizes, "default": expected.DefaultSize})
			}
			assertJSONEqual(t, openAPIObject(record, "properties", "type")["const"], slug)
			properties := openAPIObject(record, "properties", "attributes", "properties")
			assertKeys(t, properties, expected.Fields...)
			for name, description := range expected.Description {
				assertJSONEqual(t, openAPIObject(properties, name)["description"], description)
			}
			for name, values := range expected.Enum {
				assertJSONEqual(t, openAPIObject(properties, name)["enum"], values)
			}
			if test.Panel == "office" {
				assertJSONEqual(t, properties["status"], map[string]any{"type": "string"})
			}
		}
	}
}

func openAPIObject(object map[string]any, path ...string) map[string]any {
	for _, name := range path {
		object = object[name].(map[string]any)
	}

	return object
}

func responseSchema(operation map[string]any, status string) map[string]any {
	return openAPIObject(operation, "responses", status, "content", apiMediaType, "schema")
}

func queryBuilderConstraints(t *testing.T, operation map[string]any, name string) map[string]any {
	t.Helper()
	for _, item := range operation["parameters"].([]any) {
		parameter := item.(map[string]any)
		if parameter["name"] == "filter["+name+"]" {
			assertJSONEqual(t, openAPIObject(parameter, "content", "application/json", "schema")["type"], "object")

			return openAPIObject(parameter, "x-constraints")
		}
	}
	t.Fatalf("missing query builder parameter filter[%s]", name)

	return nil
}

func parameterSchemas(t *testing.T, operation map[string]any) map[string]any {
	t.Helper()
	parameters := map[string]any{}
	for _, item := range operation["parameters"].([]any) {
		parameter := item.(map[string]any)
		name := parameter["name"].(string)
		if strings.HasPrefix(name, "fields[") {
			assertJSONEqual(t, parameter["explode"], false)
			assertJSONEqual(t, parameter["allowEmptyValue"], true)
		}
		parameters[name] = parameter["schema"]
	}

	return parameters
}

func TestOpenAPIResponseSchemasMatchFullAndSparseReadsAndErrors(t *testing.T) {
	client := projectAPIClient(t)("manager")
	if err := model.Create(client.Context(), &project{ID: 3, OrganizationID: 7, Active: true, Name: "Elm", Status: "open"}); err != nil {
		t.Fatal(err)
	}
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	compile := func(schema map[string]any) *jsonschema.Schema {
		t.Helper()
		compiler := jsonschema.NewCompiler()
		if err := compiler.AddResource("response.json", schema); err != nil {
			t.Fatal(err)
		}
		compiled, err := compiler.Compile("response.json")
		if err != nil {
			t.Fatal(err)
		}

		return compiled
	}
	problems := compile(openAPIObject(document, "components", "schemas", "Errors"))
	for _, path := range []string{"/api/staff/projects/{key}", "/api/staff/projects", "/api/staff/projects/lists/active"} {
		operation := openAPIObject(document, "paths", path, "get")
		schema := compile(responseSchema(operation, "200"))
		url := strings.ReplaceAll(path, "{key}", "3")
		for _, query := range []string{"", "?fields[projects]="} {
			body := client.Get(url + query).AssertOK().JSON[map[string]any]()
			if err := schema.Validate(body); err != nil {
				t.Fatal(err)
			}
			record := body["data"]
			if rows, ok := record.([]any); ok {
				record = rows[0]
			}
			openAPIObject(record.(map[string]any), "attributes")["status"] = "unknown"
			if schema.Validate(body) == nil {
				t.Fatalf("schema for %s accepted an unknown status", path)
			}
		}
		assertJSONEqual(t, responseSchema(operation, "400")["$ref"], "#/components/schemas/Errors")
		if err := problems.Validate(client.Get(url + "?sort=budget").AssertStatus(400).JSON[map[string]any]()); err != nil {
			t.Fatal(err)
		}
	}
}

func TestOpenAPIIsIndependentOfEnablingReadsAndCanBeTurnedOff(t *testing.T) {
	if err := startupError(filament.NewPanel("bad.id").OpenAPI(true)); err == nil || !strings.Contains(err.Error(), "API") {
		t.Fatalf("got %v, want an invalid API panel ID error", err)
	}
	client := newClient(t,
		filament.NewPanel("staff").Resources(filament.NewResource[project]().Attributes(apiProjectAttributes).API(true)),
		filament.NewPanel("office").OpenAPI(true).OpenAPI(false),
		filament.NewPanel("directory").OpenAPI(true).Resources(filament.NewResource[project]()).
			ModifyOpenAPIUsing(func(context.Context, map[string]any) (map[string]any, error) {
				return nil, errors.New("unexpected document modification")
			}).WithoutModifyOpenAPIUsing(),
	).ActingAs(&panelUser{ID: 1})
	client.Get("/api/staff/openapi.json").AssertNotFound()
	client.Get("/api/office/openapi.json").AssertNotFound()
	client.Get("/api/directory/openapi.json").AssertOK().AssertJSONPath("paths", map[string]any{})
	client.Get("/api/directory/projects").AssertNotFound()
}

func TestOpenAPIRejectsInvalidSettingsAtConfigurationTime(t *testing.T) {
	for name, configure := range map[string]func(){
		"nil callback": func() { filament.NewPanel("staff").ModifyOpenAPIUsing(nil) },
		"nil schema":   func() { filament.NewAPI().AttributeSchema("status", nil) },
		"invalid JSON": func() { filament.NewAPI().AttributeSchema("status", map[string]any{"type": func() {}}) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Fatal("expected a configuration error")
				}
			}()
			configure()
		})
	}
}

func TestOpenAPIResolvesListSettingsAndIsolatesTheModifierForEachCaller(t *testing.T) {
	statuses := []string{"open", "closed"}
	api := filament.NewAPI().Record(false).Lists("names").
		AttributeSchema("status", map[string]any{"type": "string", "enum": statuses}).
		AttributeSchema("active", map[string]any{"type": "integer"}).WithoutAttributeSchema("active").
		AttributeSchema("organization_id", map[string]any{"type": "integer"}).
		AttributeSchema("missing", map[string]any{"type": "string"})
	statuses[0] = "changed"
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name").Sortable(func(ctx context.Context) (bool, error) { return auth.ID(ctx) == "1", nil }),
		filament.NewAttribute("status"), filament.NewAttribute("active"), filament.NewAttribute("organization_id"),
	}).Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Paginated(20)).
		List(filament.NewRecordList().DefaultSort("name").DefaultSortDirection(db.Desc).Filters([]filament.ListFilter{
			filters.NewSelectFilter("enabled").Attribute("active").Options(func(ctx context.Context) ([]forms.SelectOption, error) {
				if auth.ID(ctx) != "1" {
					return nil, nil
				}

				return []forms.SelectOption{
					forms.NewSelectOptionGroup("Active", forms.NewSelectOption(0, "No"), forms.NewSelectOption(1, "Yes")),
					forms.NewSelectOption(0, "No"),
					{Value: "2", Disabled: true},
				}, nil
			}),
		}).PaginationPageOptions(func(ctx context.Context) ([]int, error) {
			if auth.ID(ctx) == "1" {
				return []int{5, 10, 5}, nil
			}

			return []int{2}, nil
		})).Lists(map[string]*filament.RecordList{"names": filament.NewRecordList().Only("name")}).API(api)
	const path = "/api/staff/projects"
	panel := filament.NewPanel("staff").OpenAPI(true).Resources(projects).
		ModifyOpenAPIUsing(func(ctx context.Context, document map[string]any) (map[string]any, error) {
			if auth.ID(ctx) == "1" {
				openAPIObject(document, "info")["version"] = "2.0.0"
				schema := responseSchema(openAPIObject(document, "paths", path, "get"), "200")
				status := openAPIObject(schema, "properties", "data", "items", "properties", "attributes", "properties", "status")
				status["enum"].([]any)[0] = "private"
			}

			return document, nil
		})
	api.WithoutAttributeSchema("status")
	client := newClient(t, panel)
	for _, test := range []struct {
		id              int64
		version, status string
		sizes           []int
	}{
		{1, "2.0.0", "private", []int{5, 10}},
		{2, "1.0.0", "open", []int{2}},
	} {
		document := client.ActingAs(&panelUser{ID: test.id}).Get("/api/staff/openapi.json").AssertOK().
			AssertJSONPath("info.version", test.version).JSON[map[string]any]()
		paths := openAPIObject(document, "paths")
		assertKeys(t, paths, path, path+"/lists/names")
		operation := openAPIObject(paths, path, "get")
		parameters := parameterSchemas(t, operation)
		assertJSONEqual(t, openAPIObject(parameters, "page[size]")["enum"], test.sizes)
		if test.id == 1 {
			assertJSONEqual(t, openAPIObject(parameters, "filter[enabled]")["enum"], []string{"0", "1"})
			assertJSONEqual(t, openAPIObject(parameters, "sort")["default"], "-name")
		} else {
			assertKeys(t, parameters, "fields[projects]", "page[number]", "page[size]")
		}
		properties := openAPIObject(responseSchema(operation, "200"), "properties", "data", "items", "properties", "attributes", "properties")
		assertKeys(t, properties, "name", "status", "active")
		assertJSONEqual(t, properties["active"], map[string]any{"type": "boolean"})
		assertJSONEqual(t, openAPIObject(properties, "status")["enum"], []string{test.status, "closed"})
		named := openAPIObject(paths, path+"/lists/names", "get")
		assertKeys(t, openAPIObject(responseSchema(named, "200"), "properties", "data", "items", "properties", "attributes", "properties"), "name")
		if parameterSchemas(t, named)["filter[enabled]"] != nil {
			t.Fatal("the named list exposed a filter on an excluded field")
		}
	}
}

func TestOpenAPIUsesNullableFieldChoicesAndFixedOptionKeysUnlessTheSchemaIsOverridden(t *testing.T) {
	type order struct {
		ID       int64
		Status   *attributeStatus
		Total    int64
		Priority attributePriority
		Country  string
	}
	orders := filament.NewResource[order]().Attributes([]filament.ResourceAttribute{
		filament.NewAttributeFromAttribute(orderState).Description(func(ctx *filament.Context) (string, error) {
			return ctx.PanelID() + " status", nil
		}),
		filament.NewAttributeFromAttribute(orderTotal).Options([]filament.SelectOption{
			forms.NewSelectOptionGroup("Offers", forms.NewSelectOption(100, "One"), forms.NewSelectOption(200, "Two")),
		}),
		filament.NewAttribute("priority").Options(func(*filament.Context) ([]filament.SelectOption, error) { panic("options ran") }),
		filament.NewAttributeFromAttribute(orderCountry).Description(func(*filament.Context) (string, error) { panic("description ran") }),
	}).API(filament.NewAPI().AttributeSchema("country", map[string]any{"const": "GB"}).
		AttributeSchema("status", map[string]any{}).WithoutAttributeSchema("status"))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(orders)).ActingAs(&panelUser{ID: 1})
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	operation := openAPIObject(document, "paths", "/api/staff/orders/{key}", "get")
	properties := openAPIObject(responseSchema(operation, "200"), "properties", "data", "properties", "attributes", "properties")
	assertJSONEqual(t, properties, map[string]any{
		"status":   map[string]any{"type": []string{"string", "null"}, "enum": []any{"pending", "paid", nil}, "description": "staff status"},
		"total":    map[string]any{"type": "integer", "enum": []int{100, 200}, "description": "Amount in cents"},
		"priority": map[string]any{"type": "integer"},
		"country":  map[string]any{"const": "GB"},
	})
}

func TestOpenAPIOnlyAdvertisesPageSizesAcceptedByTheHTTPParser(t *testing.T) {
	const tooLarge = math.MaxUint32 + 1
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{}).
		List(filament.NewRecordList().Paginated(tooLarge, math.MaxUint32, 5)).
		Lists(map[string]*filament.RecordList{"large": filament.NewRecordList().Paginated(tooLarge)}).
		API(filament.NewAPI().Lists("large"))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", "/api/staff/projects", "get"))
	assertJSONEqual(t, parameters["page[size]"], map[string]any{"type": "integer", "enum": []int{math.MaxUint32, 5}})
	assertJSONEqual(t, openAPIObject(parameters, "page[number]")["maximum"], math.MaxUint32)
	named := parameterSchemas(t, openAPIObject(document, "paths", "/api/staff/projects/lists/large", "get"))
	assertKeys(t, named, "page[number]")
	assertJSONEqual(t, openAPIObject(named, "page[number]")["maximum"], math.MaxInt32)
	client.Get("/api/staff/projects?page[size]=" + strconv.Itoa(tooLarge)).AssertStatus(http.StatusBadRequest)
}

type encodedInteger int

func (encodedInteger) MarshalJSON() ([]byte, error) { return []byte(`"custom"`), nil }

func TestOpenAPIUsesTheRegisteredPrefixAndDescribesOnlyKnownTypesWithoutRunningQueries(t *testing.T) {
	type item struct {
		ID      int64
		Name    *string
		Count   uint
		Custom  encodedInteger
		Data    any
		Type    string
		Private string `db:"_private"`
		Order   int    `db:"-id"`
	}
	items := filament.NewResource[item]().API(true).
		ModifyQueryUsing(func(context.Context, *model.Builder[item]) *model.Builder[item] {
			panic("unexpected record query")
		}).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name"), filament.NewAttribute("count"), filament.NewAttribute("custom"),
			filament.NewAttribute("data"), filament.NewAttribute("id").Sortable(true), filament.NewAttribute("type"),
			filament.NewAttribute("_private").Sortable(true), filament.NewAttribute("-id"),
		}).
		List(filament.NewRecordList().DefaultSort("-id").Filters([]filament.ListFilter{
			filters.NewTextFilter("type"), filters.NewTextFilter("_private"), filters.NewTextFilter("count"),
		}))
	keys := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).API(filament.NewAPI().Only())
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{filament.NewPanel("staff").OpenAPI(true).Resources(items, keys)},
		Routes:   laravel.Routes{APIPrefix: "/v1/{organization:slug}"},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""})).ActingAs(&panelUser{ID: 1})
	document := client.Get("/v1/acme/staff/openapi.json").AssertOK().JSON[map[string]any]()
	paths := openAPIObject(document, "paths")
	const prefix = "/v1/{organization}/staff/"
	operation := openAPIObject(paths, prefix+"items/{key}", "get")
	assertKeys(t, parameterSchemas(t, operation), "organization", "key", "fields[items]")
	properties := openAPIObject(responseSchema(operation, "200"), "properties", "data", "properties", "attributes", "properties")
	assertJSONEqual(t, properties, map[string]any{
		"name": map[string]any{"type": []string{"string", "null"}}, "count": map[string]any{"type": "integer"},
		"custom": map[string]any{}, "data": map[string]any{},
	})
	parameters := parameterSchemas(t, openAPIObject(paths, prefix+"items", "get"))
	assertKeys(t, parameters, "organization", "fields[items]", "sort", "filter[type]", "filter[count]", "page[number]", "page[size]")
	assertJSONEqual(t, parameters["filter[count]"], map[string]any{"type": "string"})
	assertJSONEqual(t, parameters["sort"], map[string]any{"type": "string", "enum": []string{"id", "-id"}})
	lookup := openAPIObject(paths, prefix+"projects/{key}", "get")
	assertKeys(t, parameterSchemas(t, lookup), "organization", "key")
	assertJSONEqual(t, openAPIObject(responseSchema(lookup, "200"), "properties", "data", "properties", "attributes")["properties"], map[string]any{})
}
