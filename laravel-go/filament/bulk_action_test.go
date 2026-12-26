package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/schemas"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

func TestBulkActionsFreezePermittedKeysAndCommitOnlySuccessfulWrites(t *testing.T) {
	var cases struct {
		Open, Closed, Include, Except, Committed []int64
		PageSize                                 int
		Included, Mixed                          []filament.BulkActionResult
	}
	fixture, err := os.ReadFile("../../conformance/bulk-actions.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(fixture, &cases); err != nil {
		t.Fatal(err)
	}
	var missing []int64
	for id := int64(100); id <= 400; id++ {
		missing = append(missing, id)
	}
	for _, test := range []struct {
		name      string
		keys      []int64
		want      []filament.BulkActionResult
		committed []int64
	}{
		{"explicit", append(missing, cases.Include...), cases.Included, []int64{1, 8}},
		{"empty", []int64{}, []filament.BulkActionResult{}, []int64{}},
		{"all except", nil, cases.Mixed, cases.Committed},
		{"joined errors", []int64{1, 4, 6, 8}, []filament.BulkActionResult{
			{Key: "1", Status: "rejected"}, {Key: "4", Status: "rejected"}, {Key: "6", Status: "unknown"}, {Key: "8", Status: "unattempted"},
		}, []int64{}},
		{"stop on failure", []int64{4, 5, 6}, []filament.BulkActionResult{
			{Key: "4", Status: "rejected"}, {Key: "5", Status: "failed"}, {Key: "6", Status: "unattempted"},
		}, []int64{}},
		{"stop on uncertainty", []int64{7, 8}, []filament.BulkActionResult{
			{Key: "7", Status: "unknown"}, {Key: "8", Status: "unattempted"},
		}, []int64{}},
		{"failure after commit", []int64{6, 8}, []filament.BulkActionResult{
			{Key: "6", Status: "unknown"}, {Key: "8", Status: "unattempted"},
		}, []int64{6}},
	} {
		t.Run(test.name, func(t *testing.T) {
			ctx := newClient(t).ActingAs(&projectUser{ID: 1}).Context()
			for status, ids := range map[string][]int64{"open": cases.Open, "closed": cases.Closed} {
				for _, id := range ids {
					if err := model.Create(ctx, &project{ID: id, Status: status}); err != nil {
						t.Fatal(err)
					}
				}
			}
			type archiveInput struct{ Status string }
			archive := actions.NewAction("archive").Handler(func(ctx context.Context, record *project, input archiveInput) (int64, error) {
				if !db.InTransaction(ctx) {
					t.Error("missing record transaction")
				}
				if err := auth.Allow(record.ID != 4); err != nil {
					return 0, err
				}
				record.Status = input.Status
				if err := model.Save(ctx, record); err != nil {
					return 0, err
				}
				if test.name == "joined errors" {
					if record.ID == 6 {
						return 0, errors.Join(web.Errorf(403, "Denied"), errors.New("rollback failed"))
					}

					return 0, errors.Join(web.Errorf(403, "Denied"), web.Errorf(422, "Invalid"))
				}
				switch record.ID {
				case 5:
					return 0, filament.ErrActionFailed
				case 6:
					if test.name == "failure after commit" {
						return 0, db.AfterCommit(ctx, func(context.Context) error { return filament.ErrActionFailed })
					}
				case 7:
					return 0, errors.New("lost the archive service response")
				}

				return record.ID, nil
			})
			projects := filament.NewResource[project]().Actions(archive).
				Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")}).
				List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("status")}).Paginated(cases.PageSize)).
				AuthorizeRecordUsing(func(_ context.Context, record *project) error {
					if record.ID == 2 {
						t.Error("checked an excluded record")
					}

					return nil
				})
			options := filament.ListOptions{Filters: map[string]any{"status": "open"}}
			var selection *filament.RecordSelection[project]
			var decisions []filament.BulkActionOption
			var err error
			if test.keys == nil {
				selection, err = projects.SelectAllRecords(ctx, options, filament.Except(cases.Except))
				decisions = append(decisions, filament.ContinueUsing(func(result filament.BulkActionResult) bool { return result.Status != "unknown" }))
			} else {
				selection, err = projects.SelectRecords(ctx, test.keys, options)
			}
			if err != nil {
				t.Fatal(err)
			}
			options.Filters["status"] = "closed"
			for id, status := range map[int]string{3: "closed", 9: "open"} {
				if _, err := db.Table("projects").WhereEq("id", id).Update(ctx, db.Values{"status": status}); err != nil {
					t.Fatal(err)
				}
			}
			results, err := archive.RunBulk(ctx, projects, selection, archiveInput{Status: "archived"}, decisions...)
			if err != nil {
				t.Fatal(err)
			}
			if diff := gocmp.Diff(test.want, results); diff != "" {
				t.Errorf("results (-want +got): %s", diff)
			}
			committed, err := db.Table("projects").WhereEq("status", "archived").OrderBy("id").Pluck[int64](ctx, "id")
			if err != nil {
				t.Fatal(err)
			}
			if diff := gocmp.Diff(test.committed, committed); diff != "" {
				t.Errorf("writes (-want +got): %s", diff)
			}
		})
	}
}

func TestBulkActionsContinueAfterWebRejectionsButNotAfterAnUncertainCommit(t *testing.T) {
	client := newClient(t).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	for id := int64(1); id <= 7; id++ {
		if err := model.Create(ctx, &project{ID: id, Status: "open"}); err != nil {
			t.Fatal(err)
		}
	}
	archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, record *project) (int64, error) {
		if err := model.Update(ctx, record, db.Values{"status": "archived"}); err != nil {
			return 0, err
		}
		if record.ID <= 4 {
			return 0, web.Errorf([]int{401, 403, 404, 422}[record.ID-1], "Rejected")
		}
		if record.ID == 6 {
			return 0, db.AfterCommit(ctx, func(context.Context) error { return web.Errorf(403, "Denied after commit") })
		}

		return record.ID, nil
	})
	projects := filament.NewResource[project]().Actions(archive)
	selection, err := projects.SelectAllRecords(ctx)
	if err != nil {
		t.Fatal(err)
	}
	results, err := archive.RunBulk(ctx, projects, selection)
	if err != nil {
		t.Fatal(err)
	}
	want := []filament.BulkActionResult{
		{Key: "1", Status: "rejected"},
		{Key: "2", Status: "rejected"},
		{Key: "3", Status: "rejected"},
		{Key: "4", Status: "rejected"},
		{Key: "5", Status: "completed"},
		{Key: "6", Status: "unknown"},
		{Key: "7", Status: "unattempted"},
	}
	if diff := gocmp.Diff(want, results); diff != "" {
		t.Errorf("results (-want +got): %s", diff)
	}
	committed, err := db.Table("projects").WhereEq("status", "archived").OrderBy("id").Pluck[int64](ctx, "id")
	if err != nil {
		t.Fatal(err)
	}
	if diff := gocmp.Diff([]int64{5, 6}, committed); diff != "" {
		t.Errorf("writes (-want +got): %s", diff)
	}
}

func TestBulkActionsRecheckFreshnessPermissionAndListScopeWithoutAddingNewMatches(t *testing.T) {
	ctx := newClient(t).ActingAs(&projectUser{ID: 1}).Context()
	for _, id := range []int64{1, 2, 3, 4, 5, 6, 10} {
		if err := model.Create(ctx, &project{ID: id, Active: true}); err != nil {
			t.Fatal(err)
		}
	}
	var called []int64
	archive := actions.NewAction("archive").RequiresReadIdentifier(true).RecordHandler(func(ctx context.Context, record *project) (int64, error) {
		called = append(called, record.ID)
		if record.ID == 10 {
			_, err := db.Table("projects").WhereEq("id", 5).Update(ctx, db.Values{"active": false})
			return record.ID, err
		}

		return record.ID, nil
	})
	denied := int64(4)
	projects := filament.NewResource[project]().Actions(archive).
		ReadIdentifierUsing(func(_ context.Context, record *project) (int64, error) { return record.Budget, nil }).
		AuthorizeRecordUsing(func(_ context.Context, record *project) error { return auth.Allow(record.ID != denied) }).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)})
	selection, err := projects.SelectAllRecords(ctx, filament.ListOptions{List: "active"})
	if err != nil {
		t.Fatal(err)
	}
	denied = 3
	if _, err := db.Table("projects").WhereEq("id", 1).Update(ctx, db.Values{"budget": 2}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Table("projects").WhereEq("id", 2).Delete(ctx); err != nil {
		t.Fatal(err)
	}
	results, err := archive.RunBulk(ctx, projects, selection)
	if err != nil {
		t.Fatal(err)
	}
	want := []filament.BulkActionResult{
		{Key: "1", Status: "rejected"},
		{Key: "10", Status: "completed"},
		{Key: "2", Status: "rejected"},
		{Key: "3", Status: "rejected"},
		{Key: "5", Status: "rejected"},
		{Key: "6", Status: "completed"},
	}
	if diff := gocmp.Diff(want, results); diff != "" {
		t.Errorf("results (-want +got): %s", diff)
	}
	if diff := gocmp.Diff([]int64{10, 6}, called); diff != "" {
		t.Errorf("handler calls (-want +got): %s", diff)
	}
}

func TestBulkActionsRejectAFilterRemappedToAnotherAttributeWithTheSameValue(t *testing.T) {
	ctx := newClient(t).ActingAs(&projectUser{ID: 1}).Context()
	if err := model.Create(ctx, &project{ID: 1, Status: "open", Name: "open"}); err != nil {
		t.Fatal(err)
	}
	column := "status"
	archive := actions.NewAction("archive").RecordHandler(func(context.Context, *project) (int, error) {
		t.Error("handler ran after a filter remap")
		return 0, nil
	})
	projects := filament.NewResource[project]().Actions(archive).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("status"), filament.NewAttribute("name")}).
		List(filament.NewRecordList().Filters(func(context.Context, []filament.ListFilter) ([]filament.ListFilter, error) {
			return []filament.ListFilter{filters.NewTextFilter("match").Attribute(column)}, nil
		}))
	selection, err := projects.SelectAllRecords(ctx, filament.ListOptions{Filters: map[string]any{"match": "open"}})
	if err != nil {
		t.Fatal(err)
	}
	column = "name"
	if _, err := archive.RunBulk(ctx, projects, selection); !errors.Is(err, filament.InvalidSelection("filters")) {
		t.Fatalf("got %v, want invalid filters", err)
	}
}

func TestBulkActionsRejectChangedScopeRegistrationAndOuterTransactionsBeforeWriting(t *testing.T) {
	guest := newClient(t).Context()
	ctx := auth.WithUser(guest, &projectUser{ID: 1})
	if err := model.Create(ctx, &project{ID: 1, Status: "open"}); err != nil {
		t.Fatal(err)
	}
	archive := actions.NewAction("archive").RecordHandler(func(context.Context, *project) (int, error) {
		t.Error("handler ran outside its selection")
		return 0, nil
	})
	projects := filament.NewResource[project]().Actions(archive).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("status")}))
	if _, err := projects.SelectRecords(guest, []int{1}); !errors.Is(err, auth.ErrUnauthenticated) {
		t.Fatalf("got %v, want unauthenticated", err)
	}
	selection, err := projects.SelectRecords(ctx, []int{1}, filament.ListOptions{Filters: map[string]any{"status": "open"}})
	if err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct {
		ctx      context.Context
		resource *filament.Resource[project]
		options  []filament.BulkActionOption
	}{
		{auth.WithUser(ctx, &projectUser{ID: 2}), projects, nil},
		{ctx, filament.NewResource[project]().Actions(archive), nil},
		{ctx, projects, []filament.BulkActionOption{filament.ListOptions{}}},
		{ctx, projects, []filament.BulkActionOption{filament.ListOptions{List: "other"}}},
	} {
		if _, err := archive.RunBulk(test.ctx, test.resource, selection, test.options...); err == nil {
			t.Error("accepted changed owner or list")
		}
	}
	if err := db.Transaction(ctx, func(ctx context.Context) error {
		if _, err := archive.RunBulk(ctx, projects, selection); err == nil {
			t.Error("accepted outer transaction")
		}

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	projects.Actions(actions.NewAction("archive").Handler(renameProject))
	if _, err := archive.RunBulk(ctx, projects, selection); err == nil {
		t.Error("accepted replaced handler")
	}
}

func TestBulkActionsBindEvenSharedSelectionsToTheVerifiedPanelAndTenant(t *testing.T) {
	archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, record *tenantProject) (int64, error) {
		return record.ID, model.Update(ctx, record, db.Values{"name": "archived"})
	})
	inspect := actions.NewAction("inspect").RecordHandler(func(_ context.Context, record *tenantProject) (int64, error) {
		return record.ID, nil
	})
	projects := filament.NewResource[tenantProject]().Actions(archive)
	shared := filament.NewResource[tenantProject]().Slug("shared").ScopeToTenant(false).Actions(inspect)
	var first *filament.RecordSelection[tenantProject]
	panel := func(name string) *filament.Panel {
		return filament.NewPanel(name).CanAccessPanel[tenantMember](true).Tenant[organization]().Resources(projects, shared).
			Pages(filament.NewPage("projects").Content([]filament.Component{schemas.NewText(func(ctx *filament.Context) (string, error) {
				selection, err := projects.SelectAllRecords(ctx)
				if err != nil {
					return "", err
				}
				results, err := archive.RunBulk(ctx, projects, selection)
				if err != nil {
					return "", err
				}
				if first != nil {
					if _, err := inspect.RunBulk(ctx, shared, first); !errors.Is(err, filament.InvalidSelection("scope")) {
						t.Errorf("got %v, want rejected shared selection", err)
					}
				} else {
					first, err = shared.SelectAllRecords(ctx)
					if err != nil {
						return "", err
					}
					all, err := inspect.RunBulk(ctx, shared, first)
					if err != nil || len(all) != 3 {
						t.Errorf("got %v, %v, want three shared records", all, err)
					}
				}

				return fmt.Sprint(results), nil
			})}))
	}
	client := newClient(t, panel("app"), panel("staff")).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	client.Get("/app/1/projects").AssertOK().AssertProp("page.schema.0.props.content", "[{11 completed} {13 completed}]")
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 11, "organization_id": 1, "name": "archived"})
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 12, "organization_id": 2, "name": ""})
	client.Get("/app/2/projects").AssertOK().AssertProp("page.schema.0.props.content", "[{12 completed}]")
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 12, "organization_id": 2, "name": "archived"})
	client.Get("/staff/1/projects").AssertOK().AssertProp("page.schema.0.props.content", "[{11 completed} {13 completed}]")
}
