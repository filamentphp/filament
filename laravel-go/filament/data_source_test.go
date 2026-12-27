package filament_test

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"net/http"
	"os"
	"slices"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
)

type dataOrganization struct {
	ID   int64
	Name string
}

func (dataOrganization) TableName() string { return "data_organizations" }

type dataProject struct {
	ID             int64
	OrganizationID int64 `json:"-"`
	Active         bool
	Name           string
	Status         string
	Budget         int64
	Organization   *dataOrganization `model:"belongs_to"`
}

func (dataProject) TableName() string { return "projects" }

type dataProjectAttribute string

const (
	dataProjectName   dataProjectAttribute = "name"
	dataProjectStatus dataProjectAttribute = "status"
	dataProjectBudget dataProjectAttribute = "budget"
)

var dataProjectAttributes = []filament.HasAttribute{dataProjectName, dataProjectStatus, dataProjectBudget}

// isAuditor reports whether the caller is auditor 2, who may never view a
// budget, nor the name of a closed project, nor the region of a country in
// Asia. Guests may view everything.
func isAuditor(ctx context.Context) bool { return auth.ID(ctx) == "2" }

func (a dataProjectAttribute) Attribute() *filament.Attribute {
	switch a {
	case dataProjectStatus:
		return filament.NewAttribute(string(a))
	case dataProjectBudget:
		return filament.NewAttribute(string(a)).Sortable(true).AuthorizeView(func(ctx *filament.Context) error {
			return auth.Allow(!isAuditor(ctx))
		})
	}

	return filament.NewAttribute(string(a)).Sortable(true).AuthorizeView(func(ctx *filament.Context) error {
		// No record means before a read.
		project, err := ctx.Subject[dataProject]()
		if err != nil || project == nil {
			return err
		}

		return auth.Allow(!isAuditor(ctx) || project.Status != "closed")
	})
}

type dataCountryAttribute string

var dataCountryAttributes = []filament.HasAttribute{dataCountryAttribute("name"), dataCountryAttribute("region"), dataCountryAttribute("population")}

func (a dataCountryAttribute) Attribute() *filament.Attribute {
	switch a {
	case "name":
		return filament.NewAttribute(string(a)).Sortable(true)
	case "population":
		// Auditor 2 may never view a population.
		return filament.NewAttribute(string(a)).AuthorizeView(func(ctx *filament.Context) error {
			return auth.Allow(!isAuditor(ctx))
		})
	}

	return filament.NewAttribute(string(a)).AuthorizeView(func(ctx *filament.Context) error {
		// Each row reaches the check as its record.
		country, err := ctx.Subject[map[string]any]()
		if err != nil || country == nil {
			return err
		}

		return auth.Allow(!isAuditor(ctx) || (*country)["region"] != "asia")
	})
}

// webRoutes registers application web routes alongside the panels under test.
type webRoutes func(route *routing.Router)

func (w webRoutes) Register(app *laravel.Registrar) error {
	app.Web(func(route *routing.Router, _ *config.Config) { w(route) })

	return nil
}

type dataFixture struct {
	Organizations []db.Values
	Countries     map[string]struct{ Name, Region string }
	Cases         []struct {
		Path      string
		Caller    string
		JSON      json.RawMessage
		Status    int
		Response  json.RawMessage
		Parameter string
	}
}

func readDataFixture(t *testing.T) (dataFixture, []db.Values) {
	t.Helper()
	var fixture dataFixture
	var reads struct{ Projects []db.Values }
	for path, target := range map[string]any{"data-requests.json": &fixture, "reads.json": &reads} {
		data, err := os.ReadFile("../../conformance/" + path)
		if err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(data, target); err != nil {
			t.Fatal(err)
		}
	}

	return fixture, reads.Projects
}

func organizationSeven(_ context.Context, query *model.Builder[dataProject]) *model.Builder[dataProject] {
	return query.WhereEq("organization_id", 7)
}

func dataSourceClient(t *testing.T, listener db.Listener) (*laraveltest.Client, dataFixture) {
	t.Helper()
	fixture, projects := readDataFixture(t)

	statuses := filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}})
	cost := filters.NewFilter("cost").
		Form([]filament.Component{forms.NewTextInput("from").Integer(), forms.NewTextInput("until").Integer()}).
		Query[dataProject](func(_ context.Context, query *model.Builder[dataProject], data map[string]any) *model.Builder[dataProject] {
		if data["from"] != nil {
			query = query.Where("budget", ">=", data["from"])
		}
		if data["until"] != nil {
			query = query.Where("budget", "<=", data["until"])
		}

		return query
	})
	active := func(_ context.Context, query *model.Builder[dataProject]) *model.Builder[dataProject] {
		return query.WhereEq("active", true)
	}
	resource := filament.NewResource[dataProject]().Slug("projects").
		ModifyQueryUsing(organizationSeven).
		AuthorizeResourceUsing(func(ctx context.Context) error {
			return auth.Allow(auth.User[apiCaller](ctx).ID != 3)
		}).
		Relationships(filament.NewRelationship[dataOrganization]("organization")).
		Attributes(dataProjectAttributes).
		RecordTitleAttribute("name").
		List(filament.NewRecordList().Filters([]filament.ListFilter{statuses, cost}).DefaultSort("name").Paginated(2, 5)).
		Lists(map[string]*filament.RecordList{
			"simple": filament.NewRecordList().PaginationMode(filament.PaginationModeSimple),
			"cursor": filament.NewRecordList().PaginationMode(filament.PaginationModeCursor),
			"active": filament.NewRecordList().ModifyQueryUsing(active),
			"assignable": filament.NewRecordList().ModifyQueryUsing(func(ctx context.Context, query *model.Builder[dataProject]) *model.Builder[dataProject] {
				return active(ctx, query).WhereEq("status", "open")
			}),
			"closed": filament.NewRecordList().Where("status", "closed"),
		}).
		DataSource(func(source *filament.DataSource) *filament.DataSource {
			return source.Lists("active", "assignable", "simple", "cursor").Only("name", "status", "budget", "organization.name")
		})
	panel := filament.NewPanel("admin").Pages().Resources(
		resource,
		filament.NewResource[dataProject]().Slug("archive").ModifyQueryUsing(organizationSeven).DataSource(filament.NewDataSource()),
		filament.NewResource[dataProject]().Slug("directory").
			ModifyQueryUsing(organizationSeven).
			Relationships(filament.NewRelationship[dataOrganization]("organization")).
			Attributes([]filament.ResourceAttribute{
				filament.NewAttributeFromAttribute(dataProjectName),
				filament.NewAttributeFromAttribute(dataProjectStatus),
				filament.NewAttributeFromAttribute(dataProjectBudget).Readable(false),
				filament.NewAttribute("organization.name").Readable(false),
			}).
			RecordTitleAttribute("name").
			List(filament.NewRecordList().SortQuery("budget", func(_ context.Context, query *model.Builder[dataProject], direction db.Direction) *model.Builder[dataProject] {
				return query.OrderByDirection("budget", direction)
			}).Paginated(2, 5)).
			Lists(map[string]*filament.RecordList{"statuses": filament.NewRecordList().Only("status")}).
			DataSource(func(source *filament.DataSource) {
				source.Lists("statuses").Only("name", "status", "budget", "organization.name")
			}),
		filament.NewResource[dataProject]().Slug("catalog"),
	)

	countries := filament.NewDataSource().
		Name("countries").
		Attributes(dataCountryAttributes).
		RecordTitleAttribute("name").
		List(filament.NewRecordList().
			Filters([]filament.ListFilter{filters.NewSelectFilter("region").Options([][2]string{{"europe", "Europe"}, {"asia", "Asia"}, {"americas", "Americas"}})}).
			Sort("region_then_name").
			DefaultSort("name").
			Paginated(2, 5)).
		Records(countryRecords(fixture))

	client := newAppWithQueryListener(t, false, listener, panel, webRoutes(countries.Register))
	ctx := client.Context()
	if _, err := db.Exec(ctx, "create temporary table data_organizations (id integer primary key, name text)"); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("data_organizations").Insert(ctx, fixture.Organizations...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("projects").Insert(ctx, projects...); err != nil {
		t.Fatal(err)
	}

	return client, fixture
}

func countryRecords(fixture dataFixture) func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) {
	return func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
		var rows []filament.Record
		for key, country := range fixture.Countries {
			region, filtered := options.Filters["region"]
			if filtered && region != country.Region ||
				options.Search != nil && !strings.Contains(strings.ToLower(country.Name), strings.ToLower(*options.Search)) ||
				options.Keys != nil && !slices.Contains(options.Keys, key) {
				continue
			}
			rows = append(rows, filament.Record{Key: key, Attributes: map[string]any{"name": country.Name, "region": country.Region}})
		}
		slices.SortFunc(rows, func(left, right filament.Record) int {
			order := cmp.Compare(left.Attributes["name"].(string), right.Attributes["name"].(string))
			if options.Sort == "region_then_name" {
				order = cmp.Or(cmp.Compare(left.Attributes["region"].(string), right.Attributes["region"].(string)), order)
			}
			if options.Direction == "desc" {
				return -order
			}

			return order
		})

		return rows, nil
	}
}

func TestDataSourcesAnswerTheSharedDataRequests(t *testing.T) {
	client, fixture := dataSourceClient(t, nil)

	for _, test := range fixture.Cases {
		caller := cmp.Or(test.Caller, "member")
		request := client
		if caller != "guest" {
			id := int64(1)
			switch caller {
			case "auditor":
				id = 2
			case "blocked":
				id = 3
			}
			request = client.ActingAs(&apiCaller{ID: id})
		}
		response := request.PostBody(test.Path, "application/json", test.JSON)
		t.Log(caller, test.Path, string(test.JSON))
		response.AssertStatus(test.Status)
		if test.Response != nil {
			var want bytes.Buffer
			if err := json.Compact(&want, test.Response); err != nil {
				t.Fatal(err)
			}
			if response.Body != want.String() {
				t.Errorf("got %s, want %s", response.Body, want.String())
			}
			response.AssertHeader("Cache-Control", "private, no-store")
		} else if test.Parameter != "" {
			response.AssertExactJSON(map[string]any{"message": "Invalid data request.", "parameter": test.Parameter})
		}
	}
}

func TestDataSourcesReadThroughTheRegisteredResourceQuery(t *testing.T) {
	var queries []string
	client, _ := dataSourceClient(t, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "projects") {
			queries = append(queries, query.SQL)
		}
	})
	queries = nil

	client.ActingAs(&apiCaller{ID: 1}).PostJSON("/admin/_data/projects", map[string]any{"attributes": []string{"name"}}).AssertOK()

	if !slices.ContainsFunc(queries, func(query string) bool { return strings.Contains(query, "organization_id") }) {
		t.Errorf("got queries %q, want one restricted to the organization", queries)
	}
}

func TestDataSourcesRejectARequestThatIsNotAJSONObject(t *testing.T) {
	client, _ := dataSourceClient(t, nil)
	user := client.ActingAs(&apiCaller{ID: 1})
	invalid := map[string]any{"message": "Invalid data request.", "parameter": "body"}

	user.PostBody("/admin/_data/projects", "application/json", []byte(`["name"]`)).
		AssertStatus(http.StatusUnprocessableEntity).AssertExactJSON(invalid)
	user.PostBody("/admin/_data/projects", "text/plain", []byte(`{}`)).
		AssertStatus(http.StatusUnprocessableEntity).AssertExactJSON(invalid)
	// A guest is turned away before the body is read.
	client.PostBody("/admin/_data/projects", "application/json", []byte(`["name"]`)).AssertStatus(http.StatusUnauthorized)
}

func TestDataSourcesNeedAnAllowedRelationshipBeforeNamingItsValues(t *testing.T) {
	panel := filament.NewPanel("admin").Pages().Resources(filament.NewResource[dataProject]().Slug("projects").
		DataSource(func(source *filament.DataSource) { source.Only("organization.name") }))
	response := newClient(t, panel).ActingAs(&apiCaller{ID: 1}).PostJSON("/admin/_data/projects", map[string]any{}).
		AssertStatus(http.StatusInternalServerError)

	if response.Cause == nil || !strings.Contains(response.Cause.Error(), "needs a relationship listed in Relationships") {
		t.Errorf("got cause %v, want a missing relationship", response.Cause)
	}
}

func TestDataSourcesStaySeparateFromTheResourceAPI(t *testing.T) {
	panel := filament.NewPanel("admin").Pages().Resources(filament.NewResource[dataProject]().Slug("projects").Attributes(dataProjectAttributes).API(true))

	newClient(t, panel).ActingAs(&apiCaller{ID: 1}).PostJSON("/admin/_data/projects", map[string]any{}).AssertNotFound()
}

func TestDataSourcesUseOnlyDeclaredCasesButKeepTableListDefaultsSeparateFromTheAPI(t *testing.T) {
	projects := filament.NewResource[dataProject]().Slug("projects").
		Attributes([]filament.ResourceAttribute{
			filament.NewAttributeFromAttribute(dataProjectName), filament.NewAttribute("budget"),
		}).
		Table(tables.NewTable().Columns(tables.NewTextColumnFromAttribute(dataProjectStatus)).Paginated(1)).
		RecordTitleAttribute("budget").DataSource(true).API(true)
	client := newClient(t, filament.NewPanel("admin").Pages().Resources(projects)).ActingAs(&apiCaller{ID: 1})
	if err := model.Create(client.Context(), &dataProject{ID: 1, Name: "Oak", Budget: 50, Status: "open"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/_data/projects"
	client.PostJSON(path, map[string]any{}).AssertOK().AssertJSONPath("perPage", 1).
		AssertJSONPath("records.0.attributes", map[string]any{"name": "Oak"})
	client.PostJSON(path, map[string]any{"key": "1", "attributes": []string{"budget"}}).AssertStatus(http.StatusUnprocessableEntity)
	client.PostJSON(path, map[string]any{"optionLabels": []string{"1"}}).AssertOK().
		AssertExactJSON(map[string]any{"optionLabels": map[string]any{"1": "1"}})
	client.Get("/api/admin/projects").AssertOK().AssertJSONPath("meta.perPage", 10).
		AssertJSONPath("data.0.attributes", map[string]any{"name": "Oak", "budget": 50})
	projects.WithoutAttributes()
	client.PostJSON(path, map[string]any{}).AssertOK().AssertJSONPath("records.0.attributes", map[string]any{})
}

func TestStandaloneDataSourcesOfferOnlyTheValuesTheirListSelects(t *testing.T) {
	fixture, _ := readDataFixture(t)
	regions := filament.NewDataSource().
		Name("regions").
		Attributes(dataCountryAttributes).
		RecordTitleAttribute("name").
		List(filament.NewRecordList().Only("region").Paginated(2, 5)).
		Records(countryRecords(fixture))
	user := newClient(t, webRoutes(regions.Register)).ActingAs(&apiCaller{ID: 1})
	const path = "/_data/regions"

	user.PostJSON(path, map[string]any{"perPage": 2}).AssertOK().AssertExactJSON(map[string]any{
		"records": []any{
			map[string]any{"key": "ca", "attributes": map[string]any{"region": "americas"}},
			map[string]any{"key": "fr", "attributes": map[string]any{"region": "europe"}},
		},
		"page": 1, "perPage": 2, "total": 4,
	})
	user.PostJSON(path, map[string]any{"attributes": []string{"name"}}).
		AssertStatus(http.StatusUnprocessableEntity).AssertExactJSON(map[string]any{"message": "Invalid data request.", "parameter": "attributes"})
	user.PostJSON(path, map[string]any{"options": map[string]any{"page": 1}}).AssertOK().
		AssertJSONPath("options.0", map[string]any{"value": "ca", "label": "ca"})
	user.PostJSON(path, map[string]any{"options": map[string]any{"search": "Fr", "page": 1}}).AssertOK().
		AssertExactJSON(map[string]any{"options": []any{}, "hasMore": false})
	user.PostJSON(path, map[string]any{"optionLabels": []string{"it"}}).AssertOK().
		AssertExactJSON(map[string]any{"optionLabels": map[string]any{"it": "it"}})
	user.PostJSON(path, map[string]any{"key": "jp"}).AssertOK().
		AssertExactJSON(map[string]any{"record": map[string]any{"key": "jp", "attributes": map[string]any{"name": "Japan", "region": "asia"}}})
}

func TestStandaloneDataSourcesOfferOnlyTheTitleTheirDefaultListOverrideSelects(t *testing.T) {
	fixture, _ := readDataFixture(t)
	countries := countryRecords(fixture)
	loads := 0
	regions := filament.NewDataSource().
		Name("regions").
		Attributes(dataCountryAttributes).
		RecordTitleAttribute("name").
		List(filament.NewRecordList().Paginated(2, 5)).
		DefaultList(func(_ context.Context, list *filament.RecordList) (*filament.RecordList, error) {
			return list.Only("region"), nil
		}).
		Records(func(ctx *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			loads++

			return countries(ctx, options)
		})
	user := newClient(t, webRoutes(regions.Register)).ActingAs(&apiCaller{ID: 1})
	const path = "/_data/regions"

	user.PostJSON(path, map[string]any{"attributes": []string{"name"}}).
		AssertStatus(http.StatusUnprocessableEntity).AssertExactJSON(map[string]any{"message": "Invalid data request.", "parameter": "attributes"})
	user.PostJSON(path, map[string]any{"options": map[string]any{"page": 1}}).AssertOK().
		AssertJSONPath("options.0", map[string]any{"value": "ca", "label": "ca"})
	user.PostJSON(path, map[string]any{"optionLabels": []string{"it"}}).AssertOK().
		AssertExactJSON(map[string]any{"optionLabels": map[string]any{"it": "it"}})

	loads = 0
	user.PostJSON(path, map[string]any{"options": map[string]any{"search": "Fr", "page": 1}}).AssertOK().
		AssertExactJSON(map[string]any{"options": []any{}, "hasMore": false})
	if loads != 0 {
		t.Errorf("loaded records %d times for a search on a title the list leaves out", loads)
	}
}

func TestStandaloneDataSourcesLabelOptionsByKeyWhenTheCallerMayNeverViewTheTitle(t *testing.T) {
	fixture, _ := readDataFixture(t)
	populations := filament.NewDataSource().
		Name("populations").
		Attributes(dataCountryAttributes).
		RecordTitleAttribute("population").
		List(filament.NewRecordList()).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			var rows []filament.Record
			for key, country := range fixture.Countries {
				population := country.Name + " people"
				if options.Search == nil || strings.Contains(population, *options.Search) {
					rows = append(rows, filament.Record{Key: key, Attributes: map[string]any{"name": country.Name, "region": country.Region, "population": population}})
				}
			}

			return rows, nil
		})
	client := newClient(t, webRoutes(populations.Register))
	const path = "/_data/populations"

	client.ActingAs(&apiCaller{ID: 1}).PostJSON(path, map[string]any{"optionLabels": []string{"fr"}}).AssertOK().
		AssertExactJSON(map[string]any{"optionLabels": map[string]any{"fr": "France people"}})

	auditor := client.ActingAs(&apiCaller{ID: 2})
	auditor.PostJSON(path, map[string]any{"optionLabels": []string{"fr"}}).AssertOK().
		AssertExactJSON(map[string]any{"optionLabels": map[string]any{"fr": "fr"}})
	auditor.PostJSON(path, map[string]any{"options": map[string]any{"search": "people", "page": 1}}).AssertOK().
		AssertExactJSON(map[string]any{"options": []any{}, "hasMore": false})
}

func TestStandaloneDataSourcesRejectSettingsForOtherLists(t *testing.T) {
	records := func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) { return nil, nil }
	for name, source := range map[string]*filament.DataSource{
		"disabled": filament.NewDataSource().Name("countries").Records(records).Enabled(false),
		"lists":    filament.NewDataSource().Name("countries").Records(records).Lists("active"),
		"modifier": filament.NewDataSource().Name("countries").Records(records).ModifyListUsing("active", func(*filament.RecordList) {}),
		"unnamed":  filament.NewDataSource().Records(records),
	} {
		func() {
			defer func() {
				if recover() == nil {
					t.Errorf("registered a %s standalone data source", name)
				}
			}()
			source.Register(nil)
		}()
	}
}

func TestResourceDataSourcesRejectStandaloneSettings(t *testing.T) {
	for name, source := range map[string]*filament.DataSource{
		"name":       filament.NewDataSource().Name("projects"),
		"attributes": filament.NewDataSource().Attributes(dataProjectAttributes),
		"empty":      filament.NewDataSource().Attributes([]filament.HasAttribute{}),
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Error("accepted standalone settings on a resource data source")
				}
			}()
			filament.NewResource[dataProject]().DataSource(source)
		})
	}
}

func TestResourceDataSourcesNeedARecordTitleOnTheirOwnModel(t *testing.T) {
	panel := filament.NewPanel("admin").Pages().Resources(filament.NewResource[dataProject]().
		Relationships(filament.NewRelationship[dataOrganization]("organization")).
		RecordTitleAttribute("organization.name").
		DataSource(true))

	if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "record title attribute") {
		t.Fatalf("got %v, want a record title configuration error", err)
	}
}
