package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"os"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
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

// MySQL can't reopen a temporary table in a scope's key subquery or a
// related group's second order expression.
var resourceMigration = db.Migration{Name: "2026_12_16_000000_create_projects", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "data_organizations", func(columns *schema.Blueprint) {
		columns.ID()
		columns.String("name")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "projects", func(columns *schema.Blueprint) {
		columns.ID()
		columns.Integer("organization_id")
		columns.Boolean("active")
		columns.String("name")
		columns.String("status")
		columns.BigInteger("budget")
	})
}}

type projectAccess struct {
	Tenant  int64
	Manager bool
	Blocked bool
}

func (p projectAccess) AuthIdentifier() string {
	return strconv.FormatInt(p.Tenant, 10)
}

func (projectAccess) AuthPassword() string {
	return ""
}

func (projectAccess) AuthRememberToken() string {
	return ""
}

type projectAccessKey struct{}

func TestResourceRegistrationKeepsTheSameInstanceAndSlugAcrossPanels(t *testing.T) {
	projects := filament.NewResource[project]().Slug("work")
	staff := filament.NewPanel("staff").Resources(projects)
	for _, change := range []func(){func() { projects.Slug("other") }, func() { projects.WithoutSlug() }} {
		func() {
			defer func() {
				if recover() == nil {
					t.Error("changed a registered resource slug")
				}
			}()
			change()
		}()
	}
	for _, panel := range []*filament.Panel{staff, filament.NewPanel("customer").Resources(projects)} {
		if reader, err := panel.Resource("work"); err != nil || reader != projects {
			t.Fatalf("got %p, %v, want registered resource %p", reader, err, projects)
		}
	}
}

func TestResourceAuthorizationPrecedesEitherQueryAndPreservesDenialsAndFailures(t *testing.T) {
	ctx := newClient(t).Context()
	record := &project{ID: 1, Status: "closed"}
	if err := model.Create(ctx, record); err != nil {
		t.Fatal(err)
	}
	denial := fmt.Errorf("staff: %w", auth.DenyAsNotFound())
	viewAny := func(_ context.Context, user *projectAccess) error {
		if user.Blocked {
			return denial
		}

		return nil
	}
	queries := 0
	projects := filament.NewResource[project]().
		AuthorizeResourceUsing(func(ctx context.Context) error { return auth.Authorize(ctx, viewAny) }).
		AuthorizeRecordUsing(func(_ context.Context, record *project) error {
			return auth.Allow(record.Status != "closed")
		}).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			queries++

			return query
		})
	blocked := auth.WithUser(ctx, &projectAccess{Blocked: true})
	if allowed, err := projects.CanViewAny(blocked); allowed || err != nil {
		t.Fatalf("got %v, %v, want a denial without a failure", allowed, err)
	}
	if err := projects.AuthorizeViewAny(blocked); !errors.Is(err, denial) {
		t.Fatalf("got %v, want the original denial", err)
	}
	if found, err := projects.Find(blocked, 1); err != nil || found != nil {
		t.Fatalf("got %+v, %v, want no record", found, err)
	}
	for _, options := range []filament.ListOptions{{}, {List: "unknown"}} {
		_, err := projects.Paginate(blocked, options)
		if reason, ok := errors.AsType[*auth.Denial](err); !ok || reason.Status != 404 || !errors.Is(err, denial) {
			t.Fatalf("got %v, want the original 404 denial", err)
		}
	}
	if allowed, err := projects.CanView(blocked, &project{Status: "open"}); !allowed || err != nil {
		t.Fatalf("got %v, %v, want an independent record check", allowed, err)
	}
	if reason, ok := errors.AsType[*auth.Denial](projects.AuthorizeView(blocked, record)); !ok || reason.Status != 403 {
		t.Fatal("expected the record's own 403 denial")
	}
	if queries != 0 {
		t.Fatalf("got %d query callbacks, want none", queries)
	}

	member := auth.WithUser(ctx, &projectAccess{})
	if found, err := projects.Find(member, 1); found != nil || err != nil {
		t.Fatalf("got %+v, %v, want no record", found, err)
	}
	if page, err := projects.Paginate(member); err != nil || recordTotal(t, page) != 1 || queries != 2 {
		t.Fatalf("got %+v, %v, %d query callbacks, want one project and two callbacks", page, err, queries)
	}

	failure := errors.New("policy unavailable")
	projects.AuthorizeResourceUsing(func(context.Context) error { return failure })
	if allowed, err := projects.CanViewAny(member); allowed || !errors.Is(err, failure) {
		t.Fatalf("got %v, %v, want the policy failure", allowed, err)
	}
	if _, err := projects.Find(member, 1); !errors.Is(err, failure) {
		t.Fatalf("got %v, want the policy failure", err)
	}
	if _, err := projects.Paginate(member); !errors.Is(err, failure) {
		t.Fatalf("got %v, want the policy failure", err)
	}
}

type resourceReader struct {
	ID             int64
	OrganizationID int64
}

func (r resourceReader) AuthIdentifier() string {
	return strconv.FormatInt(r.ID, 10)
}

func (resourceReader) AuthPassword() string {
	return ""
}

func (resourceReader) AuthRememberToken() string {
	return ""
}

func TestResourceReadsUseTheAuthenticatedUserInRequestsAndOutsidePages(t *testing.T) {
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", auth.User[resourceReader](ctx).OrganizationID)
		}).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")})
	panel := filament.NewPanel("staff").Middleware(auth.Authenticate{}).Resources(projects).
		CanAccessPanel[resourceReader](func(user *resourceReader) bool { return user.ID != 12 })
	reader, err := panel.Resource("projects")
	if err != nil {
		t.Fatal(err)
	}
	panel.Pages(filament.NewPage("overview").Content([]filament.Component{
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			record, err := reader.Find(ctx, 1)
			if err != nil || record == nil {
				return "Unavailable", err
			}

			return record.Attributes["name"].(string), nil
		}),
	}))
	client := newClient(t, panel)
	for _, row := range []project{{ID: 1, OrganizationID: 7, Name: "Oak"}, {ID: 2, OrganizationID: 9, Name: "Elm"}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}

	member := &resourceReader{ID: 10, OrganizationID: 7}
	other := &resourceReader{ID: 11, OrganizationID: 9}
	client.ActingAs(&resourceReader{ID: 12, OrganizationID: 7}).Get("/staff/overview").AssertForbidden()
	client.ActingAs(member).Get("/staff/overview").AssertOK().AssertProp("page.schema.0.props.content", "Oak")
	client.ActingAs(other).Get("/staff/overview").AssertOK().AssertProp("page.schema.0.props.content", "Unavailable")

	ctx := auth.WithUser(client.Context(), other)
	page, err := reader.Paginate(ctx)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{{Key: 2, Attributes: map[string]any{"name": "Elm"}}})
}

func TestResourceReadsUseThePanelAndCallerForEachRequest(t *testing.T) {
	var cases struct {
		Projects []db.Values
		Records  []struct {
			projectAccess
			Panel      string
			Key        int64
			Only       []string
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
		AuthorizeResourceUsing(func(ctx context.Context) error {
			return auth.Allow(!ctx.Value(projectAccessKey{}).(projectAccess).Blocked)
		}).
		AuthorizeRecordUsing(func(ctx context.Context, record *project) error {
			return auth.Allow(ctx.Value(projectAccessKey{}).(projectAccess).Manager || record.Status != "closed")
		}).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name").Sortable(true),
			filament.NewAttribute("status"),
			filament.NewAttributeGroup("financials").
				Readable(func(ctx context.Context) (bool, error) {
					return ctx.Value(projectAccessKey{}).(projectAccess).Manager, nil
				}).Attributes(filament.NewAttribute("budget").Sortable(true)),
		}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{
			filters.NewTextFilter("budget"),
			filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
		})).
		Lists(map[string]*filament.RecordList{
			"summary": filament.NewRecordList().Paginated(10, 2).DefaultPaginationPageOption(2),
			"active":  filament.NewRecordList().Where("active", true).Only("name", "status").DefaultSort("name").Paginated(2, 5),
			"open": filament.NewRecordList().Where("status", "open").
				Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
					return append(inherited, filters.NewTextFilter("cost").Attribute("budget")), nil
				}),
		})
	customer := filament.NewResource[project]().
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return forTenant(ctx, query).WhereEq("status", "open")
		}).Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")})
	panels := map[string]*filament.Panel{
		"staff":    filament.NewPanel("staff").Pages().Resources(staff),
		"customer": filament.NewPanel("customer").Pages().Resources(customer),
	}
	client := newClient(t, panels["staff"], panels["customer"])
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
		record, err := resource.Find(ctx, test.Key, test.Only...)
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
		if recordTotal(t, page) != test.Total {
			t.Fatalf("got %d records, want %d", recordTotal(t, page), test.Total)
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
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("published"), filament.NewAttribute("summary")}).
		AuthorizeRecordUsing(func(_ context.Context, record *projectBrief) error {
			return auth.Allow(record.Published)
		}).List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("published")}))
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
		db.Values{"code": "4", "published": true, "summary": "Approved"},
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
	if record, err := reader.Find(ctx, 3); record != nil || err != nil {
		t.Fatalf("got %+v, %v for 3, want no record", record, err)
	}
	if record, err := reader.Find(ctx, projectID(4)); record == nil || record.Key != "4" || err != nil {
		t.Fatalf("got %+v, %v, want record 4", record, err)
	}
}

func TestResourceReadsNarrowButNeverExtendTheResourceScopeOrAttributes(t *testing.T) {
	ctx := newClient(t).Context()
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
	if err != nil || page.PerPage() != 10 || recordTotal(t, page) != 2 {
		t.Fatalf("got %+v, %v, want two scoped records and a page size of 10", page, err)
	}

	projects.Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("organization_id").Sortable(true), filament.NewAttribute("active"),
	}).WithoutList().Lists(map[string]*filament.RecordList{
		"summary": filament.NewRecordList().Where("active", true).Only("name", "budget", "organization_id").
			Filters([]filament.ListFilter{filters.NewTextFilter("active")}).Sorts("organization_id"),
		"by-state": filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("active")}),
		"keys":     filament.NewRecordList().Only().DefaultSortDirection(db.Desc),
	})
	record, err = projects.Find(ctx, 1, "name", "budget", "organization_id")
	if err != nil {
		t.Fatal(err)
	}
	want := filament.Record{Key: int64(1), Attributes: map[string]any{"name": "Oak"}}
	assertJSONEqual(t, record, want)
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "summary"})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{want})
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "keys"})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{
		{Key: int64(3), Attributes: map[string]any{}},
		{Key: int64(1), Attributes: map[string]any{}},
	})
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "by-state", Filters: map[string]any{"active": false}})
	if err != nil || recordTotal(t, page) != 1 || page.Items()[0].Key != int64(3) {
		t.Fatalf("got %+v, %v, want inactive record 3", page, err)
	}
	if record, err := projects.Find(ctx, 1, []string{}...); err != nil || record == nil || len(record.Attributes) != 0 {
		t.Fatalf("got %+v, %v, want only the key", record, err)
	}
	for _, test := range []filament.ListOptions{
		{},
		{List: "summary", Filters: map[string]any{"active": true}},
		{List: "summary", Sort: "organization_id"},
		{List: "by-state", Filters: map[string]any{"active": nil}},
		{List: "by-state", Filters: map[string]any{"active": []bool{false}}},
		{List: "by-state", Page: math.MaxInt},
	} {
		if _, err := projects.Paginate(ctx, test); err == nil {
			t.Fatalf("accepted invalid list options %+v", test)
		}
	}
}

func TestResourceReadsCanRestoreTheResourceAttributesAndAscendingKeyOrder(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{{ID: 1, Name: "Oak"}, {ID: 2, Name: "Elm"}, {ID: 3, Name: "Fir"}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		List(filament.NewRecordList().Only("status").WithoutOnly().DefaultSort("name").DefaultSortDirection(db.Desc).WithoutDefaultSort())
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

func TestResourceListsInheritRestrictionsAndAmendOnlyTheirOwnFilters(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{
		{ID: 1, Name: "Oak", OrganizationID: 7, Active: true, Status: "open"},
		{ID: 2, Name: "Ash", OrganizationID: 9, Active: true, Status: "open"},
		{ID: 3, Name: "Elm", OrganizationID: 7, Status: "open"},
		{ID: 4, Name: "Fir", OrganizationID: 7, Active: true, Status: "closed"},
		{ID: 5, Name: "Ash", OrganizationID: 7, Active: true, Status: "open"},
	} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", 7)
		}).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Sortable(true), filament.NewAttribute("status")}).
		Lists(map[string]*filament.RecordList{
			"featured": filament.NewRecordList().
				ModifyQueryUsing(func(context.Context, *model.Builder[project]) *model.Builder[project] {
					return model.Query[project]().WhereIn("id", []int{3, 4}).OrWhereEq("name", "Ash")
				}).
				Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
					inherited[0].(*filters.SelectFilter).Attribute("name").Options([][2]string{{"Ash", "Ash"}})

					return inherited, nil
				}),
			"plain":  filament.NewRecordList().WithoutDefaultSort().Filters([]filament.ListFilter{}).Sorts(),
			"custom": filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("name")}),
		}).
		List(filament.NewRecordList().Where("active", true).DefaultSort("name").Paginated(2).
			Filters([]filament.ListFilter{filters.NewSelectFilter("match").Attribute("status").Options([][2]string{{"closed", "Closed"}})}))

	if record, err := projects.Find(ctx, 2); err != nil || record != nil {
		t.Fatalf("got %+v, %v, want no record outside the first restriction", record, err)
	}
	for _, test := range []struct {
		options filament.ListOptions
		keys    []int64
		total   int
	}{
		{filament.ListOptions{List: "featured"}, []int64{5, 4}, 2},
		{filament.ListOptions{List: "featured", Filters: map[string]any{"match": "Ash"}}, []int64{5}, 1},
		{filament.ListOptions{Filters: map[string]any{"match": "closed"}}, []int64{4}, 1},
		{filament.ListOptions{List: "plain"}, []int64{1, 4}, 3},
		{filament.ListOptions{List: "custom", Filters: map[string]any{"name": "Fir"}}, []int64{4}, 1},
	} {
		page, err := projects.Paginate(ctx, test.options)
		if err != nil || recordTotal(t, page) != test.total || page.PerPage() != 2 {
			t.Fatalf("%+v: got %+v, %v, want %d total and two per page", test.options, page, err, test.total)
		}
		var keys []int64
		for _, record := range page.Items() {
			keys = append(keys, record.Key.(int64))
		}
		if diff := gocmp.Diff(test.keys, keys); diff != "" {
			t.Fatalf("%+v keys (-want +got): %s", test.options, diff)
		}
	}
	for _, test := range []filament.ListOptions{
		{List: "plain", Sort: "name"},
		{List: "plain", Filters: map[string]any{"match": "closed"}},
		{List: "custom", Filters: map[string]any{"match": "closed"}},
	} {
		if _, err := projects.Paginate(ctx, test); err == nil {
			t.Fatalf("accepted replaced option %+v", test)
		}
	}
}

func TestResourceListsResolveEachRestrictionForTheCurrentCallerAndResetFilterMappings(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{
		{ID: 1, OrganizationID: 7, Active: true, Status: "open", Name: "Oak"},
		{ID: 2, OrganizationID: 9, Active: true, Status: "open", Name: "Oak"},
		{ID: 3, OrganizationID: 7, Status: "open", Name: "Oak"},
		{ID: 4, OrganizationID: 7, Active: true, Status: "closed", Name: "Oak"},
	} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	failure := errors.New("membership unavailable")
	calls := 0
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("status"), filament.NewAttribute("name")}).
		List(filament.NewRecordList().Where("active", true).
			Where("organization_id", func(ctx context.Context) (int64, error) {
				calls++
				access, ok := ctx.Value(projectAccessKey{}).(projectAccess)
				if !ok {
					return 0, failure
				}

				return access.Tenant, nil
			}).
			Filters([]filament.ListFilter{
				filters.NewTextFilter("name").Attribute("status").WithoutAttribute(),
				filters.NewSelectFilter("status").Attribute("name").WithoutAttribute().Options([][2]string{{"open", "Open"}}),
			})).
		Lists(map[string]*filament.RecordList{
			"by-role": filament.NewRecordList().Where("status", func(ctx context.Context) (string, error) {
				if ctx.Value(projectAccessKey{}).(projectAccess).Manager {
					return "closed", nil
				}

				return "open", nil
			}),
		})
	if _, err := projects.Paginate(ctx, filament.ListOptions{List: "by-role"}); !errors.Is(err, failure) {
		t.Fatalf("got %v, want the membership error", err)
	}
	for _, test := range []struct {
		access projectAccess
		key    int64
	}{
		{projectAccess{Tenant: 7}, 1},
		{projectAccess{Tenant: 9}, 2},
		{projectAccess{Tenant: 7, Manager: true}, 4},
	} {
		filters := map[string]any{"name": "Oak"}
		if !test.access.Manager {
			filters["status"] = "open"
		}
		page, err := projects.Paginate(context.WithValue(ctx, projectAccessKey{}, test.access), filament.ListOptions{List: "by-role", Filters: filters})
		if err != nil || recordTotal(t, page) != 1 || page.Items()[0].Key != test.key {
			t.Fatalf("got %+v, %v, want only key %d", page, err, test.key)
		}
	}
	if calls != 4 {
		t.Fatalf("got %d restriction calls, want one per pagination", calls)
	}
}

type projectID int64

func (projectID) String() string { return "Oak" }

func TestResourceListsResolveInheritedSettingsOnceForTheCurrentCaller(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{{ID: 1, Name: "Oak", Budget: 10}, {ID: 2, Name: "Ash", Budget: 20}, {ID: 3, Name: "Elm", Budget: 30}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	sizeCalls := 0
	optionCalls := 0
	defaults := filament.NewRecordList().Paginated(50).
		PaginationPageOptions(func(ctx context.Context) ([]int, error) {
			sizeCalls++
			if auth.User[projectAccess](ctx).Manager {
				return []int{10, 2}, nil
			}

			return []int{1, 3}, nil
		}).
		DefaultPaginationPageOption(func(ctx context.Context) (int, error) {
			if auth.User[projectAccess](ctx).Manager {
				return 2, nil
			}

			return 3, nil
		}).
		DefaultSort(func(ctx context.Context) (string, error) {
			if auth.User[projectAccess](ctx).Manager {
				return "budget", nil
			}

			return "name", nil
		}).
		DefaultSortDirection(func(ctx context.Context) (db.Direction, error) {
			if auth.User[projectAccess](ctx).Manager {
				return db.Desc, nil
			}

			return db.Asc, nil
		}).
		Filters([]filament.ListFilter{
			filters.NewSelectFilter("id").Options(func(ctx context.Context) ([]forms.SelectOption, error) {
				optionCalls++
				options := []forms.SelectOption{forms.NewSelectOption(projectID(2), "Ash")}
				if auth.User[projectAccess](ctx).Manager {
					options = append(options, forms.NewSelectOption(projectID(1), "Oak"))
				}

				return options, nil
			}),
		})
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("budget"), filament.NewAttribute("id")}).
		List(defaults).
		Lists(map[string]*filament.RecordList{
			"summary": filament.NewRecordList().Paginated(1).WithoutPaginationPageOptions().DefaultPaginationPageOption(1).WithoutDefaultPaginationPageOption(),
			"fixed":   filament.NewRecordList().DefaultPaginationPageOption(1).PaginationPageOptions([]int{1}),
			"invalid": filament.NewRecordList().Paginated(5),
			"alphabetical": filament.NewRecordList().DefaultSort("budget").
				DefaultSortDirection(func(context.Context) (db.Direction, error) {
					return db.Desc, errors.New("replaced direction")
				}).DefaultSort("name"),
		})
	manager := auth.WithUser(ctx, &projectAccess{Manager: true})
	member := auth.WithUser(ctx, &projectAccess{})
	for _, test := range []struct {
		ctx  context.Context
		keys []int64
	}{
		{manager, []int64{3, 2}},
		{member, []int64{2, 3, 1}},
	} {
		page, err := projects.Paginate(test.ctx, filament.ListOptions{List: "summary"})
		if err != nil {
			t.Fatal(err)
		}
		var keys []int64
		for _, record := range page.Items() {
			keys = append(keys, record.Key.(int64))
		}
		if diff := gocmp.Diff(test.keys, keys); diff != "" {
			t.Fatalf("summary keys (-want +got): %s", diff)
		}
	}
	if page, err := projects.Paginate(manager, filament.ListOptions{List: "fixed"}); err != nil || page.PerPage() != 1 {
		t.Fatalf("got %+v, %v, want a fixed page size of 1", page, err)
	}
	if sizeCalls != 2 {
		t.Fatalf("got %d page size calls, want 2", sizeCalls)
	}
	if page, err := projects.Paginate(manager, filament.ListOptions{List: "alphabetical"}); err != nil || page.Items()[0].Key != int64(2) {
		t.Fatalf("got %+v, %v, want ascending name order", page, err)
	}
	if _, err := projects.Paginate(manager, filament.ListOptions{List: "invalid", PerPage: 5}); err == nil {
		t.Fatal("accepted an inherited default outside the named list's page sizes")
	}
	filtered := filament.ListOptions{List: "summary", Filters: map[string]any{"id": "1"}}
	if page, err := projects.Paginate(manager, filtered); err != nil || recordTotal(t, page) != 1 {
		t.Fatalf("got %+v, %v, want one project", page, err)
	}
	if _, err := projects.Paginate(member, filtered); err == nil {
		t.Fatal("accepted a filter option restricted to managers")
	}
	if optionCalls != 2 {
		t.Fatalf("got %d option calls, want one per filtered request", optionCalls)
	}
	defaults.WithoutPaginationPageOptions().WithoutDefaultPaginationPageOption().WithoutDefaultSort()
	if page, err := projects.Paginate(member); err != nil || page.PerPage() != 10 || page.Items()[0].Key != int64(1) {
		t.Fatalf("got %+v, %v, want a page size of 10 and ascending key order", page, err)
	}
}

func TestResourceListsRejectInvalidSettingsAndPropagateCallbackFailures(t *testing.T) {
	ctx := newClient(t).Context()
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Sortable(true)})
	for _, list := range []*filament.RecordList{
		filament.NewRecordList().PaginationPageOptions(func(context.Context) ([]int, error) { return nil, nil }),
		filament.NewRecordList().PaginationPageOptions(func(context.Context) ([]int, error) { return []int{10, -1}, nil }),
		filament.NewRecordList().DefaultPaginationPageOption(0),
		filament.NewRecordList().DefaultSort(func(context.Context) (string, error) { return "budget", nil }),
		filament.NewRecordList().DefaultSortDirection(func(context.Context) (db.Direction, error) { return db.Direction(9), nil }),
	} {
		if _, err := projects.List(list).Paginate(ctx); err == nil {
			t.Fatalf("accepted invalid settings %+v", list)
		}
	}
	failure := errors.New("settings unavailable")
	for _, list := range []*filament.RecordList{
		filament.NewRecordList().PaginationPageOptions(func(context.Context) ([]int, error) { return nil, failure }),
		filament.NewRecordList().DefaultPaginationPageOption(func(context.Context) (int, error) { return 0, failure }),
		filament.NewRecordList().DefaultSort(func(context.Context) (string, error) { return "", failure }),
		filament.NewRecordList().DefaultSortDirection(func(context.Context) (db.Direction, error) { return db.Asc, failure }),
	} {
		if _, err := projects.List(list).Paginate(ctx); !errors.Is(err, failure) {
			t.Fatalf("got %v, want the settings failure", err)
		}
	}
	projects.List(filament.NewRecordList().DefaultSort(func(context.Context) (string, error) { return "", failure }))
	if _, err := projects.Paginate(ctx, filament.ListOptions{Sort: "name"}); err != nil {
		t.Fatal(err)
	}
}

func TestResourceSelectFiltersOnlyLoadTheCurrentOptionsWhenAllowed(t *testing.T) {
	ctx := newClient(t).Context()
	failure := errors.New("options unavailable")
	load := func(context.Context) ([]forms.SelectOption, error) { return nil, failure }
	filter := filters.NewSelectFilter("name").Options([][2]string{{"Oak", "Oak"}}).Options(load)
	projects := filament.NewResource[project]().List(filament.NewRecordList().Filters([]filament.ListFilter{filter}))
	request := filament.ListOptions{Filters: map[string]any{"name": "Oak"}}
	if _, err := projects.Paginate(ctx, request); err == nil || errors.Is(err, failure) {
		t.Fatalf("got %v, want rejection before loading options for an unreadable attribute", err)
	}
	projects.Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")})
	if _, err := projects.Paginate(ctx); err != nil {
		t.Fatal(err)
	}
	if _, err := projects.Paginate(ctx, request); !errors.Is(err, failure) {
		t.Fatalf("got %v, want the options failure", err)
	}
	filter.Options([][2]string{{"Ash", "Ash"}})
	if _, err := projects.Paginate(ctx, request); err == nil || errors.Is(err, failure) {
		t.Fatalf("got %v, want rejection of the replaced option", err)
	}
	if _, err := projects.Paginate(ctx, filament.ListOptions{Filters: map[string]any{"name": "Ash"}}); err != nil {
		t.Fatal(err)
	}
}

func TestResourceSelectFiltersMatchTheUnderlyingKeyRatherThanItsLabel(t *testing.T) {
	ctx := newClient(t).Context()
	if err := model.Create(ctx, &project{ID: 1, Name: "Oak"}); err != nil {
		t.Fatal(err)
	}
	options := []forms.SelectOption{forms.NewSelectOptionGroup("Projects",
		forms.NewSelectOption(projectID(1), filament.HTMLString("<b>Oak</b>")),
		forms.SelectOption{Value: "2", Label: "Ash", Disabled: true},
	)}
	if message := submitSelect(t, forms.NewSelect("status").Options(options), "1"); message != "" {
		t.Fatal(message)
	}
	filter := filters.NewSelectFilter("id").Options(options)
	options[0].Options[0] = forms.NewSelectOption(3, "Elm")
	if key, err := filter.ResolveValue(ctx, "1"); err != nil || key != projectID(1) {
		t.Fatalf("got %#v, %v, want the original project ID", key, err)
	}
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("id")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filter}))
	for _, key := range []any{1, "1", projectID(1)} {
		page, err := projects.Paginate(ctx, filament.ListOptions{Filters: map[string]any{"id": key}})
		if err != nil || recordTotal(t, page) != 1 {
			t.Fatalf("got %+v, %v for key %#v, want one project", page, err, key)
		}
	}
	for _, key := range []any{"Oak", "Projects", projectID(2), 3} {
		if _, err := projects.Paginate(ctx, filament.ListOptions{Filters: map[string]any{"id": key}}); err == nil {
			t.Fatalf("accepted an unlisted option %#v", key)
		}
	}
}

func TestResourceSelectFiltersCompareNumericCodesAsText(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{{ID: 1, Status: "10"}, {ID: 2, Status: "010"}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{
			filters.NewSelectFilter("status").Options([][2]string{{"10", "Open"}}),
		}))
	for _, key := range []any{10, "10"} {
		page, err := projects.Paginate(ctx, filament.ListOptions{Filters: map[string]any{"status": key}})
		if err != nil || recordTotal(t, page) != 1 || page.Items()[0].Key != int64(1) {
			t.Fatalf("got %+v, %v for key %#v, want only project 1", page, err, key)
		}
	}
}

func TestResourceScopesKeepJoinedAlternativesUnderLookupAndListConditions(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{{ID: 1, Name: "Oak", Active: true}, {ID: 2, Name: "Ash"}, {ID: 3, Name: "Elm"}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	if err := schema.Create(ctx, "memberships", func(columns *schema.Blueprint) {
		columns.Temporary()
		columns.Integer("project_id")
		columns.String("name")
	}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("memberships").Insert(ctx, db.Values{"project_id": 1, "name": "Staff"}, db.Values{"project_id": 1, "name": "Editor"}, db.Values{"project_id": 3, "name": "Staff"}); err != nil {
		t.Fatal(err)
	}
	calls := 0
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			calls++

			return query.Join("memberships", "memberships.project_id", "=", "projects.id").
				WhereRaw("projects.id = ? OR projects.id = ?", 3, 1).
				Distinct().OrderBy("memberships.name")
		}).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		List(filament.NewRecordList().Where("active", true).Paginated(1))
	if record, err := projects.Find(ctx, 2); err != nil || record != nil {
		t.Fatalf("got %+v, %v, want no record", record, err)
	}
	page, err := projects.Paginate(ctx)
	if err != nil || recordTotal(t, page) != 1 || calls != 2 {
		t.Fatalf("got %+v, %v, %d calls, want one project and two scope calls", page, err, calls)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{{Key: 1, Attributes: map[string]any{"name": "Oak"}}})
}

func TestResourceAttributesCheckTheGroupAndEachMemberForEveryCaller(t *testing.T) {
	ctx := newClient(t).Context()
	if err := model.Create(ctx, &project{ID: 1, Name: "Elm"}); err != nil {
		t.Fatal(err)
	}
	manager := func(ctx context.Context) (bool, error) {
		return ctx.Value(projectAccessKey{}).(projectAccess).Manager, nil
	}
	group := filament.NewAttributeGroup("details").Attributes(
		filament.NewAttribute("name").Sortable(manager),
		filament.NewAttribute("budget").Readable(true).Readable(false),
	)
	projects := filament.NewResource[project]().Attributes(func(context.Context) ([]filament.ResourceAttribute, error) {
		return []filament.ResourceAttribute{group}, nil
	})
	options := filament.ListOptions{Sort: "name"}
	page, err := projects.Paginate(context.WithValue(ctx, projectAccessKey{}, projectAccess{Manager: true}), options)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{{Key: 1, Attributes: map[string]any{"name": "Elm"}}})
	if _, err := projects.Paginate(context.WithValue(ctx, projectAccessKey{}, projectAccess{}), options); err == nil {
		t.Fatal("accepted a sort restricted to managers")
	}
	projects.Attributes([]filament.ResourceAttribute{group.Readable(false), filament.NewAttribute("budget")})
	if _, err := projects.Find(ctx, 1); err == nil {
		t.Fatal("accepted a duplicate attribute in an unreadable group")
	}
	projects.Attributes([]filament.ResourceAttribute{}).List(filament.NewRecordList().Filters([]filament.ListFilter{
		filters.NewTextFilter("same"), filters.NewSelectFilter("same"),
	}))
	if _, err := projects.Paginate(ctx); err == nil {
		t.Fatal("accepted duplicate filters")
	}
}

func TestResourcePaginationAppliesThePageSizeAcrossAllGroups(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{{ID: 1, OrganizationID: 7}, {ID: 2, OrganizationID: 9}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.Limit(1).LimitPer("organization_id")
		}).
		List(filament.NewRecordList().Paginated(1))
	if page, err := projects.Paginate(ctx); err != nil || recordTotal(t, page) != 2 || len(page.Items()) != 1 {
		t.Fatalf("got %+v, %v, want one result from two groups", page, err)
	}
}

func TestResourceReadsPropagateErrorsAndReplaceEarlierSettings(t *testing.T) {
	ctx := newClient(t).Context()
	if err := model.Create(ctx, &project{ID: 1}); err != nil {
		t.Fatal(err)
	}
	failure := errors.New("access unavailable")
	projects := filament.NewResource[project]().Slug("work").Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Attributes(func(context.Context) ([]filament.ResourceAttribute, error) { return nil, failure })
	panel := filament.NewPanel("staff").Resources(filament.NewResource[project]().Slug("work").WithoutSlug()).Resources(projects)
	if _, err := panel.Resource("projects"); err != nil {
		t.Fatal(err)
	}
	reader, err := panel.Resource("work")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := reader.Paginate(ctx); !errors.Is(err, failure) {
		t.Fatalf("got %v, want the attributes error", err)
	}
	projects.Attributes([]filament.ResourceAttribute{}).AuthorizeRecordUsing(func(context.Context, *project) error { return failure })
	if _, err := reader.Find(ctx, 1); !errors.Is(err, failure) {
		t.Fatalf("got %v, want the authorization error", err)
	}
	projects.AuthorizeRecordUsing(func(context.Context, *project) error { return nil })
	if record, err := reader.Find(ctx, 1); err != nil || record == nil {
		t.Fatalf("got %+v, %v, want the new authorization check only", record, err)
	}
	if _, err := reader.Paginate(ctx); err != nil {
		t.Fatal(err)
	}
	_, err = reader.Paginate(ctx, filament.ListOptions{Direction: "random"})
	if direction, ok := errors.AsType[*db.DirectionError](err); !ok || direction.Input != "random" {
		t.Fatalf("got %v, want the direction error from Laravel", err)
	}
}

type briefCode string

func (code *briefCode) UnmarshalText(text []byte) error {
	*code = briefCode(strings.ToUpper(string(text)))

	return nil
}

func TestResourceScopesPreserveNativeKeyParsing(t *testing.T) {
	type brief struct{ ID briefCode }
	connection, err := db.Open(db.Config{URL: "sqlite::memory:"}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = connection.Close() })
	ctx := connection.Context(t.Context())
	if _, err := db.Exec(ctx, `create table briefs (id text primary key)`); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, &brief{ID: "PLAN"}); err != nil {
		t.Fatal(err)
	}
	briefs := filament.NewResource[brief]()
	if record, err := briefs.Find(ctx, "plan"); err != nil || record == nil || record.Key != briefCode("PLAN") {
		t.Fatalf("got %+v, %v, want PLAN", record, err)
	}
	briefs.ModifyQueryUsing(func(_ context.Context, query *model.Builder[brief]) *model.Builder[brief] {
		return query.WhereEq("id", "PLAN")
	})
	if record, err := briefs.Find(ctx, "plan"); err != nil || record == nil || record.Key != briefCode("PLAN") {
		t.Fatalf("got %+v, %v, want scoped PLAN", record, err)
	}
}

func TestResourceReadsRejectNilDeclarationsFromCallbacks(t *testing.T) {
	ctx := newClient(t).Context()
	projects := filament.NewResource[project]().Attributes(func(context.Context) ([]filament.ResourceAttribute, error) {
		return []filament.ResourceAttribute{(*filament.AttributeGroup)(nil)}, nil
	})
	if _, err := projects.Paginate(ctx); err == nil {
		t.Fatal("accepted a nil attribute group")
	}
	projects.Attributes([]filament.ResourceAttribute{}).List(filament.NewRecordList().Filters(func(context.Context, []filament.ListFilter) ([]filament.ListFilter, error) {
		return []filament.ListFilter{(*filters.SelectFilter)(nil)}, nil
	}))
	if _, err := projects.Paginate(ctx); err == nil {
		t.Fatal("accepted a nil filter")
	}
}

func TestResourceDeclarationsRejectAmbiguousNamesAndInvalidSizes(t *testing.T) {
	for _, test := range []func(){
		func() {
			filament.NewPanel("staff").Resources(filament.NewResource[project](), filament.NewResource[project]())
		},
		func() {
			filament.NewPanel("staff").Resources(filament.NewResource[project]()).Resources(filament.NewResource[project]())
		},
		func() {
			filament.NewResource[project]().Lists(map[string]*filament.RecordList{"": filament.NewRecordList()})
		},
		func() { filament.NewRecordList().Paginated() },
		func() { filament.NewRecordList().Paginated(10, 0) },
		func() { filament.NewRecordList().DefaultSortDirection(db.Direction(9)) },
		func() {
			filters.NewSelectFilter("id").Options([]forms.SelectOption{forms.NewSelectOption(1, "Oak"), forms.NewSelectOption("1", "Ash")})
		},
		func() {
			filters.NewSelectFilter("id").Options([]forms.SelectOption{forms.NewSelectOptionGroup("Outer", forms.NewSelectOptionGroup("Inner"))})
		},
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
		}).Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Sortable(true), filament.NewAttribute("status")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("status")})).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)})

	queries, loadedNames = nil, 0
	for _, test := range []filament.ListOptions{
		{Sort: "status"},
		{Filters: map[string]any{"name": "Same"}},
		{PerPage: 100},
	} {
		if _, err := projects.Paginate(ctx, test); err == nil || len(queries) != 0 {
			t.Fatalf("%+v: got %v, %v, want rejection before querying", test, err, queries)
		}
	}
	page, err := projects.Paginate(ctx, filament.ListOptions{
		List: "active", Filters: map[string]any{"status": "open"}, Sort: "name", Direction: "desc", Page: 40, PerPage: 25,
	})
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("%d queries, %d loaded, %d matching: %v", len(queries), loadedNames, recordTotal(t, page), queries)
	if len(queries) != 2 || loadedNames != 25 || recordTotal(t, page) != 3333 {
		t.Fatal("want two queries, 25 models loaded and 3333 matching records")
	}
	columns, _, _ := strings.Cut(queries[1], " from ")
	if strings.Contains(columns, "organization_id") || strings.Contains(columns, "active") || !strings.Contains(columns, "status") {
		t.Fatalf("got %s, want only project_id, name and status", columns)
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
