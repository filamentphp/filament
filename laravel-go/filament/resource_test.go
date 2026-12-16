package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"math"
	"os"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

type project struct {
	ID             int64
	OrganizationID int64 `json:"-"`
	Active         bool
	Name           string
	Status         string
	Budget         int64
}

type projectBrief struct {
	ID        string `db:"code"`
	Published bool
	Summary   *string
}

func newProjectClient(t *testing.T, panels ...*filament.Panel) *laraveltest.Client {
	t.Helper()

	client := newClient(t, panels...)
	// Temporary tables don't commit the test transaction on MySQL and MariaDB.
	if err := schema.Create(client.Context(), "projects", func(columns *schema.Blueprint) {
		columns.Temporary()
		columns.ID()
		columns.Integer("organization_id")
		columns.Boolean("active")
		columns.String("name")
		columns.String("status")
		columns.Integer("budget")
	}); err != nil {
		t.Fatal(err)
	}

	return client
}

type projectAccess struct {
	Tenant  int64
	Manager bool
}

type projectAccessKey struct{}

func TestResourceReadsUseThePanelAndCallerForEachRequest(t *testing.T) {
	var cases struct {
		Projects []db.Values
		Records  []struct {
			projectAccess
			Panel      string
			Key        int64
			Read       string
			Attributes map[string]any
		}
		Lists []struct {
			projectAccess
			filament.ListOptions
			Panel      string
			Keys       []int64
			Total      int
			Attributes []string
		}
		InvalidLists []filament.ListOptions
	}
	data, err := os.ReadFile("../../conformance/reads.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	forTenant := func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
		// The list's order must win over an order from the resource query.
		return query.WhereEq("organization_id", ctx.Value(projectAccessKey{}).(projectAccess).Tenant).OrderByDesc("id")
	}
	staff := filament.NewResource[project]().
		ModifyQueryUsing(forTenant).
		AuthorizeRecordUsing(func(ctx context.Context, record *project) (bool, error) {
			return ctx.Value(projectAccessKey{}).(projectAccess).Manager || record.Status != "closed", nil
		}).
		Attributes(func(ctx context.Context) ([]string, error) {
			if ctx.Value(projectAccessKey{}).(projectAccess).Manager {
				return []string{"name", "status", "budget"}, nil
			}

			return []string{"name", "status"}, nil
		}).
		Reads(
			filament.NewRecordRead(),
			filament.NewRecordRead("summary").Only("name"),
			filament.NewListRead().Filters("budget").Sorts("budget"),
			filament.NewListRead("active").Where("active", true).Only("name", "status").
				Filters("status").Sorts("name").DefaultSort("name").Paginated(2, 5),
		)
	customer := filament.NewResource[project]().
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return forTenant(ctx, query).WhereEq("status", "open")
		}).Attributes([]string{"name"})
	panels := map[string]*filament.Panel{
		"staff":    filament.NewPanel("staff").Pages().Resources(staff),
		"customer": filament.NewPanel("customer").Pages().Resources(customer),
	}
	client := newProjectClient(t, panels["staff"], panels["customer"])
	client.Get("/staff/projects").AssertNotFound()
	if err := db.Table("projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	projects := map[int64]db.Values{}
	for _, row := range cases.Projects {
		projects[int64(row["id"].(float64))] = row
	}

	for _, test := range cases.Records {
		resource, err := panels[test.Panel].Resource("projects")
		if err != nil {
			t.Fatal(err)
		}
		ctx := context.WithValue(client.Context(), projectAccessKey{}, test.projectAccess)
		record, err := resource.Find(ctx, test.Key, test.Read)
		if err != nil {
			t.Fatal(err)
		}
		var want *filament.Record
		if test.Attributes != nil {
			want = &filament.Record{Key: test.Key, Attributes: test.Attributes}
		}
		assertJSONEqual(t, record, want)
	}
	for _, test := range cases.Lists {
		resource, err := panels[test.Panel].Resource("projects")
		if err != nil {
			t.Fatal(err)
		}
		ctx := context.WithValue(client.Context(), projectAccessKey{}, test.projectAccess)
		page, err := resource.Paginate(ctx, test.ListOptions)
		if err != nil {
			t.Fatal(err)
		}
		if page.Total() != test.Total {
			t.Fatalf("got %d records, want %d", page.Total(), test.Total)
		}
		want := make([]filament.Record, 0, len(test.Keys))
		for _, key := range test.Keys {
			attributes := map[string]any{}
			for _, column := range test.Attributes {
				attributes[column] = projects[key][column]
			}
			want = append(want, filament.Record{Key: key, Attributes: attributes})
		}
		assertJSONEqual(t, page.Items(), want)
	}
	ctx := context.WithValue(client.Context(), projectAccessKey{}, projectAccess{Tenant: 7})
	for _, test := range cases.InvalidLists {
		if _, err := staff.Paginate(ctx, test); err == nil {
			t.Fatalf("accepted invalid list options %+v", test)
		}
	}
}

func TestResourceReadsUseTheModelKeyForLookupAndOrderingAndCheckThePolicyIndependently(t *testing.T) {
	briefs := filament.NewResource[projectBrief]().
		Attributes([]string{"published", "summary"}).
		AuthorizeRecordUsing(func(ctx context.Context, record *projectBrief) (bool, error) {
			return auth.Allows(ctx, &projectAccess{}, func(context.Context, *projectAccess) error {
				return auth.Allow(record.Published)
			})
		}).Reads(filament.NewRecordRead(), filament.NewListRead().Filters("published"))
	panel := filament.NewPanel("staff").Resources(briefs)
	ctx := newClient(t, panel).Context()
	if err := schema.Create(ctx, "project_briefs", func(columns *schema.Blueprint) {
		columns.Temporary()
		columns.String("code").Primary()
		columns.Boolean("published")
		columns.String("summary").Nullable()
	}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("project_briefs").Insert(ctx,
		db.Values{"code": "002", "published": false, "summary": "Draft"},
		db.Values{"code": "001", "published": false, "summary": nil},
		db.Values{"code": "003", "published": true, "summary": "Done"},
	); err != nil {
		t.Fatal(err)
	}
	reader, err := panel.Resource("project-briefs")
	if err != nil {
		t.Fatal(err)
	}
	page, err := reader.Paginate(ctx, filament.ListOptions{Filters: map[string]any{"published": false}})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{
		{Key: "001", Attributes: map[string]any{"published": false, "summary": nil}},
		{Key: "002", Attributes: map[string]any{"published": false, "summary": "Draft"}},
	})
	if record, err := reader.Find(ctx, "002"); record != nil || err != nil {
		t.Fatalf("got %+v, %v, want no record", record, err)
	}
	if record, err := reader.Find(ctx, "003"); record == nil || record.Key != "003" || err != nil {
		t.Fatalf("got %+v, %v, want record 003", record, err)
	}
}

func TestResourceReadsNarrowButNeverExtendTheResourceScopeOrAttributes(t *testing.T) {
	ctx := newProjectClient(t).Context()
	for _, row := range []project{{ID: 1, Active: true, Name: "Oak"}, {ID: 2, Active: true}, {ID: 3}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
		return query.WhereEq("id", 1).OrWhereEq("id", 3)
	})
	record, err := projects.Find(ctx, "1")
	if err != nil || record == nil || record.Key != int64(1) || len(record.Attributes) != 0 {
		t.Fatalf("got %+v, %v, want just key 1", record, err)
	}
	if record, err := projects.Find(ctx, 2); record != nil || err != nil {
		t.Fatalf("got %+v, %v, want no record", record, err)
	}
	page, err := projects.Paginate(ctx)
	if err != nil || page.PerPage() != 10 || page.Total() != 2 {
		t.Fatalf("got %+v, %v, want two scoped records and a page size of 10", page, err)
	}

	projects.Attributes([]string{"name", "organization_id", "active"}).Reads(
		filament.NewRecordRead("summary").Only("name", "budget", "organization_id"),
		filament.NewListRead("summary").Where("active", true).Only("name", "budget", "organization_id").Filters("active").Sorts("organization_id"),
		filament.NewListRead("by-state").Filters("active"),
		filament.NewListRead("keys").Only().DefaultSortDirection(db.Desc),
	)
	record, err = projects.Find(ctx, 1, "summary")
	if err != nil {
		t.Fatal(err)
	}
	want := filament.Record{Key: int64(1), Attributes: map[string]any{"name": "Oak"}}
	assertJSONEqual(t, record, want)
	page, err = projects.Paginate(ctx, filament.ListOptions{Read: "summary"})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{want})
	page, err = projects.Paginate(ctx, filament.ListOptions{Read: "keys"})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{
		{Key: int64(3), Attributes: map[string]any{}},
		{Key: int64(1), Attributes: map[string]any{}},
	})
	page, err = projects.Paginate(ctx, filament.ListOptions{Read: "by-state", Filters: map[string]any{"active": false}})
	if err != nil || page.Total() != 1 || page.Items()[0].Key != int64(3) {
		t.Fatalf("got %+v, %v, want inactive record 3", page, err)
	}
	if _, err := projects.Find(ctx, 1); err == nil {
		t.Fatal("the replaced default record read was still available")
	}
	for _, test := range []filament.ListOptions{
		{},
		{Read: "summary", Filters: map[string]any{"active": true}},
		{Read: "summary", Sort: "organization_id"},
		{Read: "by-state", Filters: map[string]any{"active": nil}},
		{Read: "by-state", Filters: map[string]any{"active": []bool{false}}},
		{Read: "by-state", Page: math.MaxInt},
	} {
		if _, err := projects.Paginate(ctx, test); err == nil {
			t.Fatalf("accepted invalid list options %+v", test)
		}
	}
}

func TestResourceReadsCanRestoreTheResourceAttributesAndAscendingKeyOrder(t *testing.T) {
	ctx := newProjectClient(t).Context()
	for _, row := range []project{{ID: 1, Name: "Oak"}, {ID: 2, Name: "Elm"}, {ID: 3, Name: "Fir"}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().Attributes([]string{"name"}).Reads(
		filament.NewRecordRead().Only().WithoutOnly(),
		filament.NewListRead().Only("status").WithoutOnly().DefaultSort("name").DefaultSortDirection(db.Desc).WithoutDefaultSort(),
	)
	record, err := projects.Find(ctx, 1)
	if err != nil {
		t.Fatal(err)
	}
	page, err := projects.Paginate(ctx)
	if err != nil {
		t.Fatal(err)
	}
	want := []filament.Record{
		{Key: int64(1), Attributes: map[string]any{"name": "Oak"}},
		{Key: int64(2), Attributes: map[string]any{"name": "Elm"}},
		{Key: int64(3), Attributes: map[string]any{"name": "Fir"}},
	}
	assertJSONEqual(t, record, want[0])
	assertJSONEqual(t, page.Items(), want)
}

func TestResourcePaginationRejectsAPageSizeAppliedToEachGroup(t *testing.T) {
	ctx := newProjectClient(t).Context()
	for _, row := range []project{{ID: 1, OrganizationID: 7}, {ID: 2, OrganizationID: 9}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.Limit(1).LimitPer("organization_id")
		}).
		Reads(filament.NewListRead().Paginated(1))
	if page, err := projects.Paginate(ctx); err == nil {
		t.Fatalf("expected a single page limit, got %v", page.Items())
	}
}

func TestResourceReadsPropagateErrorsAndReplaceEarlierSettings(t *testing.T) {
	ctx := newProjectClient(t).Context()
	if err := model.Create(ctx, &project{ID: 1}); err != nil {
		t.Fatal(err)
	}
	failure := errors.New("access unavailable")
	projects := filament.NewResource[project]().Slug("work").Attributes([]string{"name"}).
		Attributes(func(context.Context) ([]string, error) { return nil, failure })
	panel := filament.NewPanel("staff").Resources(filament.NewResource[project]()).Resources(projects)
	if _, err := panel.Resource("projects"); err == nil {
		t.Fatal("the old resource was still available")
	}
	reader, err := panel.Resource("work")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := reader.Paginate(ctx); !errors.Is(err, failure) {
		t.Fatalf("got %v, want the attributes error", err)
	}
	projects.Attributes([]string{}).AuthorizeRecordUsing(func(context.Context, *project) (bool, error) { return false, failure })
	if _, err := reader.Find(ctx, 1); !errors.Is(err, failure) {
		t.Fatalf("got %v, want the authorization error", err)
	}
	if _, err := reader.Paginate(ctx); err != nil {
		t.Fatal(err)
	}
}

func TestResourceDeclarationsRejectAmbiguousNamesAndInvalidSizes(t *testing.T) {
	for _, test := range []func(){
		func() {
			filament.NewPanel("staff").Resources(filament.NewResource[project](), filament.NewResource[project]())
		},
		func() {
			filament.NewResource[project]().Reads(filament.NewRecordRead("summary"), filament.NewRecordRead("summary"))
		},
		func() { filament.NewResource[project]().Reads(filament.NewListRead(), filament.NewListRead()) },
		func() { filament.NewListRead("") },
		func() { filament.NewListRead().Paginated() },
		func() { filament.NewListRead().Paginated(10, 0) },
	} {
		func() {
			defer func() {
				if recover() == nil {
					t.Error("accepted an invalid resource declaration")
				}
			}()
			test()
		}()
	}
}

type measuredProject struct {
	ID             int64 `db:"project_id"`
	OrganizationID int64
	Active         bool
	Name           measuredName
	Status         string
}

// Count a scan of one required column per model, before projection.
type measuredName string

var loadedNames int

func (n *measuredName) Scan(value any) error {
	loadedNames++
	*n = measuredName(value.(string))

	return nil
}

func TestResourcePaginationCountsMatchesAndLoadsOnlyTheRequestedPage(t *testing.T) {
	var queries []string
	connection, err := db.Open(db.Config{URL: "sqlite::memory:", Listener: func(_ context.Context, query db.ExecutedQuery) {
		queries = append(queries, query.SQL)
	}}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if err := connection.Close(); err != nil {
			t.Error(err)
		}
	})
	ctx := connection.Context(t.Context())
	if _, err := db.Exec(ctx, `create table measured_projects (project_id integer primary key, organization_id integer, active boolean, name text, status text)`); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Exec(ctx, `with recursive numbers(n) as (values(1) union all select n + 1 from numbers where n < 10000)
		insert into measured_projects select n, n % 2, n % 3 != 0, 'Same', 'open' from numbers`); err != nil {
		t.Fatal(err)
	}
	projects := filament.NewResource[measuredProject]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[measuredProject]) *model.Builder[measuredProject] {
			return query.WhereEq("organization_id", 1)
		}).Attributes([]string{"name", "status"}).
		Reads(filament.NewListRead("active").Where("active", true).Filters("status").Sorts("name"))

	queries, loadedNames = nil, 0
	page, err := projects.Paginate(ctx, filament.ListOptions{
		Read: "active", Filters: map[string]any{"status": "open"}, Sort: "name", Direction: "desc", Page: 40, PerPage: 25,
	})
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("%d queries, %d loaded, %d matching: %v", len(queries), loadedNames, page.Total(), queries)
	if len(queries) != 2 || loadedNames != 25 || page.Total() != 3333 {
		t.Fatal("want two queries, 25 models loaded and 3333 matching records")
	}
	var want, got []int64
	for key := int64(10000); key > 0; key-- {
		if key%2 == 1 && key%3 != 0 {
			want = append(want, key)
		}
	}
	for _, record := range page.Items() {
		got = append(got, record.Key.(int64))
	}
	if diff := gocmp.Diff(want[975:1000], got); diff != "" {
		t.Fatalf("page 40 keys (-want +got): %s", diff)
	}
}
