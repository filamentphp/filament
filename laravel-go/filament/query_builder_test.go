package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/url"
	"os"
	"slices"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func TestQueryBuilderInfersReadableStringsWithoutOptionsAndDistinguishesBlankFromZero(t *testing.T) {
	articles := filament.NewResource[persistedArticle]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("subtitle"), filament.NewAttribute("id"), filament.NewAttribute("owner").Readable(false),
		filament.NewAttribute("title").Options([][2]string{{"guide", "Guide"}}),
	}).List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewQueryBuilder()})).API(true)
	client := newClient(t, filament.NewPanel("admin").Resources(articles)).ActingAs(&projectUser{ID: 1})
	for index, subtitle := range []any{nil, "", "0", "Save 20%!_", "Save 20abc", "İstanbul"} {
		if err := db.Table("persisted_articles").Insert(client.Context(), db.Values{
			"id": index + 1, "subtitle": subtitle, "title": "guide", "owner": "admin",
		}); err != nil {
			t.Fatal(err)
		}
	}
	for _, test := range []struct {
		operator, text string
		keys           []int64
	}{
		{"isFilled.inverse", "", []int64{1, 2}},
		{"isFilled", "", []int64{3, 4, 5, 6}},
		{"equals", "0", []int64{3}},
		{"contains", " %!_ ", []int64{4}},
		{"startsWith", "İs", []int64{6}},
	} {
		rule := map[string]any{"constraint": "subtitle", "operator": test.operator}
		if test.text != "" {
			rule["settings"] = map[string]any{"text": test.text}
		}
		page, err := articles.Paginate(client.Context(), filament.ListOptions{Filters: map[string]any{
			"queryBuilder": map[string]any{"boolean": "and", "rules": []any{rule}},
		}})
		if err != nil {
			t.Fatal(err)
		}
		var keys []int64
		for _, record := range page.Items() {
			keys = append(keys, record.Key.(int64))
		}
		if !slices.Equal(keys, test.keys) {
			t.Errorf("%s: got %v, want %v", test.operator, keys, test.keys)
		}
	}
	for _, name := range []string{"id", "owner", "title"} {
		raw := fmt.Sprintf(`{"boolean":"and","rules":[{"constraint":%q,"operator":"isFilled"}]}`, name)
		client.Get("/api/admin/persisted-articles?filter[queryBuilder]=" + url.QueryEscape(raw)).AssertStatus(400)
	}
	_, err := articles.Paginate(client.Context(), filament.ListOptions{Filters: map[string]any{
		"queryBuilder": map[string]any{"boolean": "and", "rules": []any{map[string]any{
			"constraint": "subtitle", "operator": "contains", "settings": map[string]any{"text": strings.Repeat("%", 25000)},
		}}},
	}})
	if !errors.Is(err, filament.InvalidSelection("filters.queryBuilder")) {
		t.Fatalf("oversize pattern: got %v, want invalid selection", err)
	}
}

type queryBuilderAttribute string

func (a queryBuilderAttribute) Attribute() *filament.Attribute {
	attribute := filament.NewAttribute(string(a))
	switch a {
	case "name":
		return attribute.Label("Project name")
	case "status":
		return attribute.Options([][2]string{{"open", "Open"}})
	default:
		return attribute.AuthorizeView(func(ctx *filament.Context) error {
			record, err := ctx.Subject[project]()
			if err != nil {
				return err
			}

			return auth.Allow(record != nil)
		})
	}
}

func TestQueryBuilderChecksBothTheFinalListAndTheAttachedCaseBeforeOfferingOrApplyingAliases(t *testing.T) {
	var resolutions int
	builder := filters.NewQueryBuilder().Constraints(
		filters.NewTextConstraint("title").Attribute(func(context.Context) (string, error) {
			resolutions++
			return "name", nil
		}).Operators(filters.NewEqualsOperator(), filters.NewContainsOperator().Hidden(true).Visible(true)),
		filters.NewTextConstraint("state").Attribute("status"),
		filters.NewTextConstraintFromAttribute(queryBuilderAttribute("restricted")).Attribute("name"),
		filters.NewTextConstraint("cost").Attribute("budget"),
	)
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("status"), filament.NewAttribute("budget"),
	}).List(filament.NewRecordList().Only("name", "status").Filters([]filament.ListFilter{
		builder, filters.NewFilter("active"), filters.NewQueryBuilder().Key("rules"),
	})).API(filament.NewAPI().Only("name").DefaultList(filament.NewRecordList().Filters([]filament.ListFilter{
		filters.NewQueryBuilder(), filters.NewQueryBuilder().Key("active"), filters.NewFilter("rules"),
	})))
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(projects)).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Status: "open"}); err != nil {
		t.Fatal(err)
	}
	const path = "/api/admin/projects"
	document := client.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()
	operation := openAPIObject(document, "paths", path, "get")
	for _, item := range operation["parameters"].([]any) {
		if name := item.(map[string]any)["name"]; name == "filter[active]" || name == "filter[rules]" {
			t.Fatalf("unexpected parameter for a different filter kind: %s", name)
		}
	}
	assertJSONEqual(t, queryBuilderConstraints(t, operation, "queryBuilder"), map[string][]string{"title": {"equals"}})
	const valid = `{"boolean":"and","rules":[{"constraint":"title","operator":"equals","settings":{"text":" Oak "}}]}`
	resolutions = 0
	client.Get(path+"?filter[queryBuilder]="+url.QueryEscape(valid)).AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "1")
	if resolutions != 1 {
		t.Fatalf("got %d target resolutions, want 1", resolutions)
	}
	for _, raw := range []string{
		valid + valid, strings.Replace(valid, "title", "state", 1), strings.Replace(valid, "title", "restricted", 1),
		strings.Replace(valid, "equals", "contains.inverse", 1), strings.Replace(valid, " Oak ", " ", 1),
	} {
		client.Get(path + "?filter[queryBuilder]=" + url.QueryEscape(raw)).AssertStatus(400)
	}
	client.Get(path + "?filter[active]=1").AssertStatus(400)
	client.Get(path + "?filter[rules]=" + url.QueryEscape(strings.Replace(valid, "title", "name", 1))).AssertStatus(400)
	for _, name := range []string{"cost", "restricted"} {
		_, err := projects.Paginate(client.Context(), filament.ListOptions{Filters: map[string]any{
			"queryBuilder": map[string]any{"boolean": "and", "rules": []any{map[string]any{
				"constraint": name, "operator": "equals", "settings": map[string]any{"text": "Oak"},
			}}},
		}})
		if !errors.Is(err, filament.InvalidSelection("filters.queryBuilder")) {
			t.Fatalf("%s: got %v, want an invalid selection", name, err)
		}
	}
}

func TestQueryBuilderChecksTheCallersListAndTheConstraintsOwnCase(t *testing.T) {
	var cases struct {
		Orders       []db.Values
		QueryBuilder []struct {
			Role  string
			Table []string
			API   map[string][]string
			Reads []struct {
				Constraint, Text, ID string
				Status               int
			}
		}
	}
	data, err := os.ReadFile("../../conformance/attribute-access.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	orders := filament.NewResource[accessOrder]().Slug("orders").Attributes([]filament.HasAttribute{
		accessOrderNote, accessOrderTotal, accessOrderStatus,
	}).Table(tables.NewTable().Columns(
		tables.NewTextColumnFromAttribute(accessOrderTotal),
		tables.NewTextColumnFromAttribute(accessOrderStatus),
		tables.NewTextColumn("note"),
	)).List(filament.NewRecordList().Filters([]filament.ListFilter{
		filters.NewQueryBuilder(),
		filters.NewQueryBuilder().Key("custom").Constraints(
			filters.NewTextConstraint("message").Attribute("note"),
			filters.NewTextConstraint("amount").Attribute("total"),
			filters.NewTextConstraintFromAttribute(accessOrderTotal).Attribute("note"),
			filters.NewTextConstraint("state").Attribute("status"),
		),
	})).API(filament.NewAPI().Only("note", "total"))
	page := filament.NewPage("orders").Content(filament.NewSchema(orders.GetTable()))
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[accessCaller](true).OpenAPI(true).Resources(orders).Pages(page))
	if err := db.Table("access_orders").Insert(client.Context(), cases.Orders...); err != nil {
		t.Fatal(err)
	}

	for _, caller := range cases.QueryBuilder {
		t.Log(caller.Role)
		reader := client.ActingAs(&accessCaller{ID: 1, Role: caller.Role})
		const inferred = "page.schema.0.props.filters.0.props.constraints"
		const custom = "page.schema.0.props.filters.1.props.constraints"
		// The integer total also infers a number constraint for callers who may view it.
		names := []string{"note"}
		if slices.Contains(caller.Table, "total") {
			names = append(names, "total")
		}
		response := reader.WithHeader("X-Inertia", "true").Get("/admin/orders").AssertOK().
			AssertPropCount(inferred, len(names)).AssertPropCount(custom, len(caller.Table))
		for index, name := range names {
			response.AssertProp(fmt.Sprintf("%s.%d.name", inferred, index), name)
		}
		for index, name := range caller.Table {
			response.AssertProp(fmt.Sprintf("%s.%d.name", custom, index), name)
		}
		document := reader.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()
		operation := openAPIObject(document, "paths", "/api/admin/orders", "get")
		assertJSONEqual(t, queryBuilderConstraints(t, operation, "custom"), caller.API)

		for _, read := range caller.Reads {
			group := fmt.Sprintf(`{"boolean":"and","rules":[{"constraint":%q,"operator":"equals","settings":{"text":%q}}]}`, read.Constraint, read.Text)
			result := reader.WithHeader("Accept", apiMediaType).Get("/api/admin/orders?fields[orders]=&filter[custom]=" + url.QueryEscape(group)).AssertStatus(read.Status)
			if read.ID != "" {
				result.AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", read.ID).AssertJSONPath("data.0.attributes", map[string]any{})
			} else {
				result.AssertJSONPath("errors.0.source.parameter", "filter[custom]")
			}
		}
	}
}

func TestQueryBuilderExcludesResourceOptionsEvenWithAPlainColumn(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), queryBuilderAttribute("status").Attribute(),
	}).Table(tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder()}))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable()))))
	const constraints = "page.schema.0.props.filters.0.props.constraints"
	client.Get(editPage).AssertOK().AssertPropCount(constraints, 1).AssertProp(constraints+".0.name", "name")
}

func TestQueryBuilderUsesColumnCasesForInferenceAndOmitsAnEmptyPicker(t *testing.T) {
	const props = "page.schema.0.props.filters.0.props"
	client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).Columns(
		tables.NewTextColumnFromAttribute(queryBuilderAttribute("name")),
		tables.NewTextColumnFromAttribute(queryBuilderAttribute("status")),
		tables.NewTextColumnFromAttribute(queryBuilderAttribute("budget")),
	).Filters([]filament.ListFilter{
		filters.NewQueryBuilder(), filters.NewQueryBuilder().Key("empty").Constraints(),
		filters.NewQueryBuilder().Key("denied").Constraints(filters.NewTextConstraint("cost").Attribute("budget")),
	}))
	client.Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.filters", 1).
		AssertProp(props+".maxRules", 50).AssertProp(props+".maxNestingDepth", 5).
		AssertPropCount(props+".constraints", 1).AssertProp(props+".constraints.0.label", "Project name").
		AssertProp(props+".constraints.0.icon", "query-builder::constraints.text").AssertPropCount(props+".constraints.0.operators", 5)
}

func TestQueryBuilderValidatesEachOperatorFormAndPassesOnlyResolvedRulesToCustomRecords(t *testing.T) {
	var received map[string]any
	matches := filters.NewOperator("matches").Hidden(true).Hidden(false).Visible(false).Visible(true).
		Label(func(_ context.Context, rule filters.Rule) (string, error) {
			if rule.IsInverse {
				return "Does not match", nil
			}

			return "Matches", nil
		}).Form([]filament.Component{forms.NewTextInput("value").Integer().Required(true).Default("25")}).
		Summary(func(_ context.Context, rule filters.Rule) (string, error) {
			value := rule.Settings["value"].(int64)
			rule.Settings["value"] = 999

			return fmt.Sprintf("%s: %d", rule.Attribute, value), nil
		}).Query[project](func(context.Context, *model.Builder[project]) *model.Builder[project] {
		panic("a custom source has no model query")
	})
	query := filters.NewQueryBuilder().Key("search").Label("Search projects").MaxRules(func(context.Context) (int, error) { return 2, nil }).
		Constraints(filters.NewConstraint("cost").Group("Details").Attribute("budget").Icon(filament.HeroiconDocumentText).
			Operators(filters.NewContainsOperator()).PushOperators(matches).UnshiftOperators(matches),
			filters.NewTextConstraint("name").Nullable(true).Nullable(false).AttributeLabel("Title"))
	client := newPage(t, tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("budget")).
		Filters([]filament.ListFilter{query}).Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
		received = options.Filters

		return nil, nil
	}))
	const props = "page.schema.0.props.filters.0.props"
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.filters.0.type", "rule-builder").
		AssertProp(props+".label", "Search projects").AssertProp(props+".maxRules", 2).
		AssertProp(props+".constraints.0.name", "name").AssertPropCount(props+".constraints.0.operators", 4).
		AssertProp(props+".constraints.1.group", "Details").AssertPropCount(props+".constraints.1.operators", 2).
		AssertProp(props+".constraints.1.operators.0.inverseLabel", "Does not match").
		AssertProp(props+".constraints.1.operators.0.schema.0.type", "text-input").AssertProp(props+".constraints.1.operators.0.defaults.value", 25)
	settings := map[string]any{"value": "bad"}
	rule := map[string]any{"constraint": "cost", "operator": "matches.inverse", "settings": settings}
	group := map[string]any{"boolean": "or", "rules": []any{map[string]any{
		"constraint": "name", "operator": "equals", "settings": map[string]any{"text": " Oak "},
	}, map[string]any{"boolean": "and", "rules": []any{rule}}}}
	request := call("table", "getRecords", map[string]any{"filters": map[string]any{"search": group}}, nil)
	client.PostJSON(methodsURL, request).AssertInvalid("arguments.filters.search.rules.1.rules.0.settings.value")
	settings["value"] = "30"
	settings["unknown"] = true
	client.PostJSON(methodsURL, request).AssertStatus(422)
	delete(settings, "unknown")
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.filterIndicators.0.label", "Title equals Oak or (budget: 30)").
		AssertJSONMissingPath("result.appliedFilters.search.rules.1.rules.0.attribute").AssertJSONPath("result.appliedFilters.search.rules.1.rules.0.settings.value", "30")
	assertJSONEqual(t, received["search"], map[string]any{"boolean": "or", "rules": []any{
		map[string]any{"constraint": "name", "attribute": "name", "operator": "equals", "settings": map[string]any{"text": "Oak"}},
		map[string]any{"boolean": "and", "rules": []any{map[string]any{"constraint": "cost", "attribute": "budget", "operator": "matches.inverse", "settings": map[string]any{"value": 30}}}},
	}})
}

func TestQueryBuilderGivesCustomOperatorsTheTenantScopeAndKeepsAlternativesInsideEachBranch(t *testing.T) {
	var observed []int64
	matches := filters.NewOperator("matches").Form([]filament.Component{forms.NewTextInput("value").Trim(true).Required(true)}).
		Query[tenantProject](func(context.Context, *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		panic("BaseQuery replaces Query")
	}).BaseQuery[tenantProject](func(ctx context.Context, query *model.Builder[tenantProject], rule filters.Rule) *model.Builder[tenantProject] {
		var err error
		observed, err = query.OrderBy("id").Pluck[int64](ctx, "id")
		if err != nil {
			t.Fatal(err)
		}
		if rule.Column != "tenant_projects.name" || rule.Settings["value"] != "Oak" || !rule.IsInverse {
			t.Fatalf("unexpected rule: %+v", rule)
		}

		return query.Where(rule.Column, "!=", rule.Settings["value"]).OrWhereEq("id", 12)
	})
	resource := func(slug string) *filament.Resource[tenantProject] {
		return filament.NewResource[tenantProject]().Slug(slug).Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
			List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
				filters.NewConstraint("title").Attribute("name").Operators(matches), filters.NewTextConstraint("name"),
			)})).API(true)
	}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(resource("projects"), resource("catalogue").ScopeToTenant(false))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	for index, name := range []string{"Oak", "Ash", "Elm"} {
		cases.Projects[index]["name"] = name
	}
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	raw := `{"boolean":"or","rules":[{"constraint":"title","operator":"matches.inverse","settings":{"value":" Oak "}},{"constraint":"name","operator":"equals","settings":{"text":"Ash"}}]}`
	for _, test := range []struct {
		path   string
		source []int64
		first  string
		total  int
	}{
		{"north/projects", []int64{11, 13}, "13", 1}, {"south/projects", []int64{12}, "12", 1}, {"north/catalogue", []int64{11, 12, 13}, "12", 2},
	} {
		client.Get("/api/app/"+test.path+"?filter[queryBuilder]="+url.QueryEscape(raw)).AssertOK().AssertJSONPath("meta.total", test.total).AssertJSONPath("data.0.id", test.first)
		if !slices.Equal(observed, test.source) {
			t.Fatalf("%s: got %v, want %v", test.path, observed, test.source)
		}
	}
}
