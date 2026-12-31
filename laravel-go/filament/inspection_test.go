package filament_test

import (
	"context"
	"encoding/json"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/realtime"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/ai"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/middleware"
	"go.laravel.com/model"
	"go.laravel.com/rate"
	"go.laravel.com/web"
)

type inspectionFixture struct {
	Panel    string         `json:"panel"`
	Facts    map[string]any `json:"facts"`
	Resolved struct {
		Caller struct {
			ID      int64 `json:"id"`
			Manager bool  `json:"manager"`
		} `json:"caller"`
		State map[string]any `json:"state"`
		Facts map[string]any `json:"facts"`
	} `json:"resolved"`
	Changes struct {
		RateLimit int      `json:"rateLimit"`
		RenameAPI bool     `json:"renameApi"`
		Paths     []string `json:"paths"`
	} `json:"changes"`
}

func inspectionExample(t *testing.T) inspectionFixture {
	t.Helper()

	data, err := os.ReadFile("../../conformance/inspection.json")
	if err != nil {
		t.Fatal(err)
	}
	var fixture inspectionFixture
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}

	return fixture
}

func renameInspectedProject(ctx context.Context, record *project, input renameInput) (*project, error) {
	record.Name = input.Name

	return record, model.Save(ctx, record)
}

// inspectedProjectAttribute's view decision reads the user, so it fails if
// inspection runs it without a caller.
type inspectedProjectAttribute string

const inspectedProjectName inspectedProjectAttribute = "name"

func (a inspectedProjectAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).AuthorizeView(func(ctx *filament.Context) error {
		return auth.Allow(auth.User[projectAccess](ctx).Manager)
	})
}

// staffPanel is the panel conformance/inspection.json describes.
func staffPanel(rateLimit int, renameAPI bool) *filament.Panel {
	isManager := func(ctx context.Context) bool { return auth.User[projectAccess](ctx).Manager }
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{
			filament.NewAttributeFromAttribute(inspectedProjectName).Sortable(true),
			filament.NewAttribute("budget").Readable(func(ctx context.Context) (bool, error) { return isManager(ctx), nil }),
		}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Only("name")}).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/").Tabs(
			filament.NewListTab("all"),
			filament.NewListTab("active").List("active").Badge(),
		)}).
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) { return record.Name, nil }).
		AuthorizeDeleteUsing(func(context.Context, *project) error { return nil }).
		API(func(api *filament.API) { api.Lists("active") }).
		DataSource(true)
	projects.Actions(
		actions.NewAction("rename").
			AuthorizeUsing(func(ctx *filament.Context) error { return auth.Allow(isManager(ctx)) }).
			Disabled(func(ctx *filament.Context) (bool, error) { return !isManager(ctx), nil }).
			Schema([]filament.Component{
				forms.NewTextInput("name").
					Required(true),
				forms.NewSelect("owner").
					Options([][2]string{{"ana", "Ana"}, {"ben", "Ben"}}).
					Required(func(ctx *filament.Context) (bool, error) { return ctx.String("name") == "x", nil }),
			}).
			RequiresReadIdentifier(true).
			RequiresApproval(actions.NewApproval().SharedAcrossPanels([]string{"staff", "app", "staff"})).
			RateLimit(rate.PerMinute(rateLimit)).
			API(renameAPI).
			Handler(renameInspectedProject),
		actions.NewAction("archive").
			Retryable(true).
			RequiresApproval(actions.NewApproval().AuthorizeDirectRunUsing(func(context.Context, *project, filament.ApprovalTarget) error {
				panic("inspection must not run the direct-run check")
			})).
			API(true).
			RecordHandler(func(ctx context.Context, record *project) (bool, error) { return true, model.Delete(ctx, record) }).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil }),
		actions.NewDeleteAction(),
	)
	rename, err := actions.Lookup(projects, "rename")
	if err != nil {
		panic(err)
	}
	remove, err := actions.Lookup(projects, "delete")
	if err != nil {
		panic(err)
	}

	return filament.NewPanel("staff").
		Agent(agents.NewAgent(ai.Agent("staff-assistant")).ResourceTools(agents.NewResourceTools().Resource("projects", "read", "list"))).
		Resources(projects).
		Pages(filament.NewPage("overview").Content([]filament.Component{rename, remove, projects.GetTable()})).
		OpenAPI(true)
}

// newStaffApp returns a client for an app with panel, which counts the
// queries that read or write projects.
func newStaffApp(t *testing.T, panel *filament.Panel, queries *int) *laraveltest.Client {
	t.Helper()

	return newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "projects") {
			*queries++
		}
	},
		history.New().Observe(history.NewTracking[project]().Fields("name").WithoutValues("budget")),
		realtime.New().Observe[project](),
		panel,
	)
}

// factAt returns the fact at a dotted path, or nil when it's absent.
func factAt(facts map[string]any, path string) any {
	var value any = facts
	for key := range strings.SplitSeq(path, ".") {
		group, ok := value.(map[string]any)
		if !ok {
			return nil
		}
		value = group[key]
	}

	return value
}

// matchesFact reports whether a fact matches the fixture's expectation, in
// which "$any" matches any value except nil.
func matchesFact(want, got any) bool {
	if want == "$any" {
		return got != nil
	}
	wantGroup, wantsGroup := want.(map[string]any)
	gotGroup, isGroup := got.(map[string]any)
	if wantsGroup && isGroup {
		if len(wantGroup) != len(gotGroup) {
			return false
		}
		for key, value := range wantGroup {
			if _, ok := gotGroup[key]; !ok || !matchesFact(value, gotGroup[key]) {
				return false
			}
		}

		return true
	}
	wantList, wantsList := want.([]any)
	gotList, isList := got.([]any)
	if wantsList && isList {
		if len(wantList) != len(gotList) {
			return false
		}
		for index, value := range wantList {
			if !matchesFact(value, gotList[index]) {
				return false
			}
		}

		return true
	}

	return gocmp.Diff(want, got) == ""
}

func assertFacts(t *testing.T, want map[string]any, facts filament.InspectionFacts) {
	t.Helper()

	for _, path := range slices.Sorted(maps.Keys(want)) {
		if got := factAt(facts, path); !matchesFact(want[path], got) {
			encoded, _ := json.Marshal(got)
			expected, _ := json.Marshal(want[path])
			t.Errorf("%s: got %s, want %s", path, encoded, expected)
		}
	}
}

func TestInspectionOmitsAPIWhenNoRoutesAreExposed(t *testing.T) {
	panel := filament.NewPanel("staff").Resources(
		filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).API(true),
		filament.NewResource[project]().Slug("private").Attributes(apiProjectAttributes).API(filament.NewAPI().Record(false).DefaultList(false)),
	)
	facts, err := panel.Inspect().Facts(newClient(t, panel).Context())
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{"interfaces.api": nil}, facts)
}

func TestInspectionResolvesPageAccessBeforeListingReadActionAndUnknownPlacements(t *testing.T) {
	checks := 0
	manager := func(ctx *filament.Context) error {
		checks++
		return auth.Allow(auth.User[projectAccess](ctx).Manager)
	}
	projects := filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").AuthorizeAccess(manager)})
	projects.Actions(actions.NewAction("rename").Handler(renameInspectedProject))
	rename, err := actions.Lookup(projects, "rename")
	if err != nil {
		t.Fatal(err)
	}
	panel := filament.NewPanel("staff").Resources(projects).Pages(
		filament.NewPage("reports").RegisterNavigation(false).Content(filament.NewSchema(projects.GetTable())),
		filament.NewPage("private").AuthorizeAccess(manager).NavigationBadge(func(*filament.Context) (int, error) {
			t.Error("inspection resolved a badge")
			return 0, nil
		}).Content(filament.NewSchema(rename, projects.GetTable())),
		filament.NewPage("unknown").AuthorizeAccess(auth.DenyAsNotFound()).Content(filament.NewSchema(
			schemas.NewSection("Details").Schema(func(*filament.Context) ([]filament.Component, error) { return nil, nil }),
		)),
	)
	ctx := newClient(t, panel).Context()
	facts, err := panel.Inspect().Facts(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if checks != 0 {
		t.Fatalf("got %d access checks during static inspection, want none", checks)
	}
	assertFacts(t, map[string]any{
		"interfaces.ui.pageAccess.reports.state":       "none",
		"interfaces.ui.pageAccess.private.state":       "dynamic",
		"interfaces.ui.pageAccess.unknown":             map[string]any{"state": "fixed", "value": false},
		"resources.projects.reads.list.ui.pages.state": "unknown",
		"resources.projects.reads.record.ui.pages":     []any{"projects/{record}"},
	}, facts)
	facts, err = panel.Inspect().As(&projectAccess{Tenant: 2}).Facts(ctx)
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{
		"interfaces.ui.pageAccess.private.resolved": false,
		"resources.projects.reads.list.ui.pages":    []any{"reports"},
		"resources.projects.reads.record.ui":        nil,
		"resources.projects.actions.rename.ui":      nil,
	}, facts)
	facts, err = panel.Inspect().As(&projectAccess{Tenant: 1, Manager: true}).Facts(ctx)
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{
		"interfaces.ui.pageAccess.private.resolved":  true,
		"resources.projects.reads.list.ui.pages":     []any{"reports", "private"},
		"resources.projects.reads.record.ui.pages":   []any{"projects/{record}"},
		"resources.projects.actions.rename.ui.pages": []any{"private"},
	}, facts)
}

func TestInspectionShowsWhichInterfacesExposeEachReadAndActionWithoutReadingOrWritingRecords(t *testing.T) {
	fixture := inspectionExample(t)
	panel := staffPanel(5, true)
	var queries int
	client := newStaffApp(t, panel, &queries)
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Elm", Budget: 10}); err != nil {
		t.Fatal(err)
	}

	queries = 0
	facts, err := panel.Inspect().Facts(client.Context())
	if err != nil {
		t.Fatal(err)
	}

	assertFacts(t, fixture.Facts, facts)
	assertFacts(t, map[string]any{
		"resources.projects.actions.archive.handler": map[string]any{"state": "unknown", "reason": "The handler callback runs its own checks and writes."},
	}, facts)
	if facts["panel"] != fixture.Panel {
		t.Errorf("got the panel %v, want %s", facts["panel"], fixture.Panel)
	}
	if queries != 0 {
		t.Errorf("got %d project queries, want none", queries)
	}
	client.AssertDatabaseCount("projects", 1)
}

func TestInspectionResolvesDynamicSettingsForACallerAndFormState(t *testing.T) {
	fixture := inspectionExample(t)
	panel := staffPanel(5, true)
	var queries int
	ctx := newStaffApp(t, panel, &queries).Context()
	caller := &projectAccess{Tenant: fixture.Resolved.Caller.ID, Manager: fixture.Resolved.Caller.Manager}

	queries = 0
	facts, err := panel.Inspect().As(caller).State(fixture.Resolved.State).Facts(ctx)
	if err != nil {
		t.Fatal(err)
	}

	assertFacts(t, fixture.Resolved.Facts, facts)
	if queries != 0 {
		t.Errorf("got %d project queries, want none", queries)
	}
}

func TestInspectionListsAChangeInExposureAndAChangeToARestriction(t *testing.T) {
	fixture := inspectionExample(t)
	var queries int
	before := staffPanel(5, true)
	beforeFacts, err := before.Inspect().Facts(newStaffApp(t, before, &queries).Context())
	if err != nil {
		t.Fatal(err)
	}
	after := staffPanel(fixture.Changes.RateLimit, fixture.Changes.RenameAPI)
	afterFacts, err := after.Inspect().Facts(newStaffApp(t, after, &queries).Context())
	if err != nil {
		t.Fatal(err)
	}

	changes := beforeFacts.Compare(afterFacts)

	paths := make([]string, len(changes))
	for index, change := range changes {
		paths[index] = change.Path
	}
	if diff := gocmp.Diff(slices.Sorted(slices.Values(fixture.Changes.Paths)), paths); diff != "" {
		t.Fatalf("changed paths (-want +got):\n%s", diff)
	}
	for _, change := range changes {
		switch change.Path {
		case "resources.projects.actions.rename.ui.rateLimit":
			limit := func(attempts int) map[string]any {
				return map[string]any{"state": "fixed", "value": map[string]any{"attempts": float64(attempts), "seconds": 60.0}}
			}
			want := filament.InspectionChange{Path: change.Path, Before: limit(5), After: limit(fixture.Changes.RateLimit)}
			if diff := gocmp.Diff(want, change); diff != "" {
				t.Errorf("rate limit change (-want +got):\n%s", diff)
			}
		case "resources.projects.actions.rename.api":
			if change.After != nil {
				t.Errorf("got %v after removing the API, want nil", change.After)
			}
		}
	}
}

func TestInspectionReportsBulkPlacementsOnTheirOwningResourceAndFlagsDifferentSafeguards(t *testing.T) {
	archive := actions.NewAction("archive").Hidden(true).RateLimit(rate.PerMinute(1)).
		RecordHandler(func(_ context.Context, record *project) (int64, error) { return record.ID, nil })
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		ToolbarActions(actions.NewActionGroup("bulk").Actions([]filament.Component{
			actions.NewBulkAction(archive).RequiresConfirmation(true),
		}))
	projects := filament.NewResource[project]().Table(table).Actions(archive)
	catalogue := filament.NewResource[project]().Slug("catalogue").Table(table).Actions(archive)
	single, err := actions.Lookup(catalogue, "archive")
	if err != nil {
		t.Fatal(err)
	}
	panel := filament.NewPanel("staff").Resources(projects, catalogue).Pages(
		filament.NewPage("overview").Content(filament.NewSchema(projects.GetTable())),
		filament.NewPage("browse").Content(filament.NewSchema(catalogue.GetTable(), single)),
	)
	facts, err := panel.Inspect().Facts(newClient(t, panel).Context())
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{
		"resources.projects.actions.archive.ui.pages":               []any{"overview"},
		"resources.projects.actions.archive.ui.hidden.state":        "none",
		"resources.projects.actions.archive.ui.rateLimit.state":     "none",
		"resources.projects.actions.archive.ui.confirmation.value":  "dialog",
		"resources.catalogue.actions.archive.ui.pages":              []any{"browse"},
		"resources.catalogue.actions.archive.ui.hidden.state":       "unknown",
		"resources.catalogue.actions.archive.ui.rateLimit.state":    "unknown",
		"resources.catalogue.actions.archive.ui.confirmation.state": "unknown",
	}, facts)
}

func TestInspectionReportsACallbackSchemaAsUnknownPlacement(t *testing.T) {
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.Where("budget", ">", 0)
		})
	projects.Actions(actions.NewAction("rename").Handler(renameInspectedProject))
	rename, err := actions.Lookup(projects, "rename")
	if err != nil {
		t.Fatal(err)
	}
	panel := filament.NewPanel("staff").Resources(projects).Pages(
		filament.NewPage("overview").Content([]filament.Component{
			schemas.NewSection("Details").Schema(func(*filament.Context) ([]filament.Component, error) { return nil, nil }),
		}),
		filament.NewPage("archive").Content([]filament.Component{rename}),
	)
	var queries int
	facts, err := panel.Inspect().Facts(newStaffApp(t, panel, &queries).Context())
	if err != nil {
		t.Fatal(err)
	}

	assertFacts(t, map[string]any{
		"resources.projects.access.query":            map[string]any{"state": "dynamic", "source": "ModifyQueryUsing() callback"},
		"resources.projects.actions.rename.ui.pages": map[string]any{"state": "unknown", "reason": "Placed on [archive]. Page [overview] builds part of its content in a callback."},
		"resources.projects.reads.record.ui.pages":   map[string]any{"state": "unknown", "reason": "Page [overview] builds part of its content in a callback."},
	}, facts)
}

func TestInspectionFindsFieldsInLayoutsEmbeddedPlacementsAndCombinedReadability(t *testing.T) {
	isManager := func(ctx context.Context) (bool, error) { return auth.User[projectAccess](ctx).Manager, nil }
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name"),
			filament.NewAttributeGroup("finance").
				Readable(isManager).
				Attributes(filament.NewAttribute("budget").Readable(isManager)),
		}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Embeddable(func(*filament.Context) (bool, error) { return true, nil })).
		API(true)
	projects.Actions(actions.NewAction("rename").
		Schema([]filament.Component{
			schemas.NewSection("Details").Schema([]filament.Component{
				forms.NewTextInput("name").
					Required(func(*filament.Context) (bool, error) { return true, nil }),
			}),
			schemas.NewSection("More").Schema(func(*filament.Context) ([]filament.Component, error) { return nil, nil }),
		}).
		Handler(renameInspectedProject))
	briefs := filament.NewResource[projectBrief]().
		Slug("briefs").
		Table(tables.NewTable().Columns(tables.NewTextColumn("summary")).Embeddable(false))
	rename, err := actions.Lookup(projects, "rename")
	if err != nil {
		t.Fatal(err)
	}
	panel := filament.NewPanel("staff").
		Resources(projects, briefs).
		Pages().
		EmbeddableSchemas(filament.NewSchema(rename).Name("widget"))
	var queries int
	ctx := newStaffApp(t, panel, &queries).Context()

	facts, err := panel.Inspect().Facts(ctx)
	if err != nil {
		t.Fatal(err)
	}
	resolved, err := panel.Inspect().As(&projectAccess{Tenant: 1, Manager: true}).Facts(ctx)
	if err != nil {
		t.Fatal(err)
	}

	combined := "Readable() callback and Readable() callback"
	// The widget places rename, whose form has a section built in a callback.
	unplaced := map[string]any{"state": "unknown", "reason": "Page [_schemas/widget] builds part of its content in a callback."}
	assertFacts(t, map[string]any{
		"resources.projects.actions.rename.ui.pages":                []any{"_schemas/widget"},
		"resources.projects.actions.rename.ui.fields.name.required": map[string]any{"state": "dynamic", "source": "Required() callback"},
		"resources.projects.actions.rename.ui.fields.*":             map[string]any{"state": "unknown", "reason": "A layout in the form builds its fields in a callback."},
		"resources.projects.reads.list.ui":                          map[string]any{"pages": unplaced, "embedded": map[string]any{"route": "GET /staff/_schemas/resources/projects", "when": map[string]any{"state": "dynamic", "source": "Embeddable() callback"}}},
		"resources.projects.reads.record.api.attributes.budget":     map[string]any{"readable": map[string]any{"state": "dynamic", "source": combined}},
		"resources.projects.reads.record.api.attributes.name":       map[string]any{"readable": map[string]any{"state": "none"}},
		"resources.briefs.reads.list.ui":                            map[string]any{"pages": unplaced},
	}, facts)
	assertFacts(t, map[string]any{
		"resources.projects.reads.record.api.attributes.budget.readable": map[string]any{"state": "dynamic", "source": combined, "resolved": true},
	}, resolved)
}

func TestInspectingAnUnregisteredPanelFails(t *testing.T) {
	var queries int
	ctx := newStaffApp(t, staffPanel(5, true), &queries).Context()

	if _, err := staffPanel(5, true).Inspect().Facts(ctx); err == nil {
		t.Fatal("got no error inspecting a panel that the app doesn't register, want one")
	}
}

func TestInspectCommandSavesAnInspectionAsJSONAndComparesIt(t *testing.T) {
	var queries int
	client := newStaffApp(t, staffPanel(5, true), &queries)
	saved := client.Command("filament:inspect staff --json").AssertSuccessful().Stdout
	path := filepath.Join(t.TempDir(), "before.json")
	if err := os.WriteFile(path, []byte(saved), 0o600); err != nil {
		t.Fatal(err)
	}

	client.Command("filament:inspect staff --compare=" + path).AssertSuccessful().AssertErrorOutputContains("Nothing changed.")
	client.Command("filament:inspect staff").AssertSuccessful().
		AssertOutputContains("resources.projects.actions.rename.api.readIdentifier  required")
	client.Command("filament:inspect missing").AssertFailed().
		AssertErrorOutputContains("There is no panel with that ID.")
	client.Command("filament:inspect staff --user=1").AssertFailed().
		AssertErrorOutputContains("This panel can't look up users by ID.")
}

func TestInspectCommandResolvesSettingsForTheUserWithAnID(t *testing.T) {
	var queries int
	panel := filament.NewPanel("members").CanAccessPanel[panelUser](func(user *panelUser) bool { return user.Membership == "staff" })
	client := newStaffApp(t, panel, &queries)
	user := &panelUser{Name: "Ana", Email: "ana@example.com", Membership: "staff", Password: "secret"}
	if err := model.Create(client.Context(), user); err != nil {
		t.Fatal(err)
	}

	client.Command("filament:inspect members --user=" + strconv.FormatInt(user.ID, 10)).AssertSuccessful().
		AssertOutputContains("interfaces.ui.access  dynamic: CanAccessPanel() callback, resolves to true")
	client.Command("filament:inspect members --user=999").AssertFailed().
		AssertErrorOutputContains("There is no user with the ID [999].")
	for _, state := range []string{"[1]", "null", "{"} {
		client.CommandArgs([]string{"filament:inspect", "members", "--user=" + strconv.FormatInt(user.ID, 10), "--state=" + state}).AssertFailed().
			AssertErrorOutputContains("The form state must be a JSON object.")
	}
}

func TestInspectionListsACustomMiddlewareGroupBeforeThePanelMiddleware(t *testing.T) {
	panel := filament.NewPanel("staff").
		MiddlewareGroup(web.Stack{middleware.TrimStrings{}}).
		Middleware(middleware.ConvertEmptyStrings{})
	var queries int
	facts, err := panel.Inspect().Facts(newStaffApp(t, panel, &queries).Context())
	if err != nil {
		t.Fatal(err)
	}

	assertFacts(t, map[string]any{
		"interfaces.ui.middleware": map[string]any{
			"state":  "unknown",
			"reason": "Filament can't tell what [go.laravel.com/middleware.TrimStrings, go.laravel.com/middleware.ConvertEmptyStrings] checks.",
		},
	}, facts)
}

func TestInspectionReportsAPIListCallbacksWithoutRunningThem(t *testing.T) {
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		List(filament.NewRecordList().DefaultSort(func(context.Context) (string, error) { panic("DefaultSort ran") })).
		Lists(map[string]*filament.RecordList{
			"active": filament.NewRecordList().
				DefaultSortDirection(func(context.Context) (db.Direction, error) { panic("DefaultSortDirection ran") }),
		}).
		API(func(api *filament.API) {
			api.Lists("active").
				DefaultList(func(context.Context, *filament.RecordList) (*filament.RecordList, error) { panic("DefaultList ran") }).
				ModifyListUsing("active", func(*filament.RecordList) *filament.RecordList { panic("ModifyListUsing ran") })
		})
	panel := filament.NewPanel("staff").Resources(projects)
	var queries int
	ctx := newStaffApp(t, panel, &queries).Context()

	for _, inspection := range []*filament.Inspection{panel.Inspect(), panel.Inspect().As(&projectAccess{Tenant: 1})} {
		facts, err := inspection.Facts(ctx)
		if err != nil {
			t.Fatal(err)
		}

		assertFacts(t, map[string]any{
			"resources.projects.reads.list.api.attributes":         map[string]any{"name": map[string]any{"readable": map[string]any{"state": "none"}}},
			"resources.projects.reads.list.api.modifyList":         map[string]any{"state": "dynamic", "source": "DefaultList() callback"},
			"resources.projects.reads.lists.active.api.attributes": map[string]any{"name": map[string]any{"readable": map[string]any{"state": "none"}}},
			"resources.projects.reads.lists.active.api.modifyList": map[string]any{"state": "dynamic", "source": "ModifyListUsing() callback"},
		}, facts)
	}

	narrowed := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status")}).
		List(filament.NewRecordList().DefaultSort(func(context.Context) (string, error) { panic("DefaultSort ran") })).
		API(func(api *filament.API) { api.DefaultList(filament.NewRecordList().Only("name")) })
	fixedPanel := filament.NewPanel("staff").Resources(narrowed)
	facts, err := fixedPanel.Inspect().Facts(newStaffApp(t, fixedPanel, &queries).Context())
	if err != nil {
		t.Fatal(err)
	}

	assertFacts(t, map[string]any{
		"resources.projects.reads.list.api.attributes":   map[string]any{"name": map[string]any{"readable": map[string]any{"state": "none"}}},
		"resources.projects.reads.list.api.modifyList":   nil,
		"resources.projects.reads.record.api.attributes": map[string]any{"name": map[string]any{"readable": map[string]any{"state": "none"}}, "status": map[string]any{"readable": map[string]any{"state": "none"}}},
	}, facts)

	guarded := filament.NewResource[project]().
		Attributes([]filament.HasAttribute{guardedProjectName}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("budget"))).
		API(true)
	related := filament.NewResource[project]().
		Slug("related-projects").
		Relationships(func(context.Context) ([]filament.Relationship, error) { panic("Relationships ran") }).
		Attributes([]filament.HasAttribute{guardedProjectName}).
		DataSource(func(source *filament.DataSource) { source.Only("name", "organization.name") })
	guardedPanel := filament.NewPanel("staff").Resources(guarded, related)
	facts, err = guardedPanel.Inspect().Facts(newStaffApp(t, guardedPanel, &queries).Context())
	if err != nil {
		t.Fatal(err)
	}

	assertFacts(t, map[string]any{
		"resources.projects.reads.list.api.attributes":          map[string]any{"name": map[string]any{"readable": map[string]any{"state": "none"}}},
		"resources.projects.reads.record.api.attributes":        map[string]any{"name": map[string]any{"readable": map[string]any{"state": "none"}}},
		"resources.related-projects.reads.list.data.attributes": map[string]any{"state": "unknown", "reason": "Relationships() lists the relationships in a callback."},
	}, facts)
}

// guardedProjectAttribute is a project attribute whose view authorization
// panics, so it fails a test that runs it.
type guardedProjectAttribute string

const guardedProjectName guardedProjectAttribute = "name"

func (a guardedProjectAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).AuthorizeView(func(*filament.Context) error { panic("AuthorizeView ran") })
}

func TestInspectionReportsRoutesWithoutTheHostOfADomainBoundPanel(t *testing.T) {
	panel := filament.NewPanel("hosted").
		CanAccessPanel[tenantMember](true).
		Tenant[organization]().
		TenantDomain("{tenant:slug}.example.com").
		Resources(filament.NewResource[project]().ScopeToTenant(false).Attributes([]filament.HasAttribute{}).API(true))
	var queries int
	facts, err := panel.Inspect().Facts(newStaffApp(t, panel, &queries).Context())
	if err != nil {
		t.Fatal(err)
	}

	assertFacts(t, map[string]any{
		"interfaces.api.path":                       "/api/hosted",
		"resources.projects.reads.record.api.route": "GET /api/hosted/projects/{key}",
	}, facts)
}

func TestInspectCommandRejectsStateWithoutAUserAndAMissingSavedInspection(t *testing.T) {
	var queries int
	client := newStaffApp(t, staffPanel(5, true), &queries)
	missing := filepath.Join(t.TempDir(), "before.json")

	client.CommandArgs([]string{"filament:inspect", "staff", `--state={"name":"x"}`}).AssertFailed().
		AssertErrorOutputContains("Pass --user with --state.")
	client.CommandArgs([]string{"filament:inspect", "staff", "--compare=" + missing}).AssertFailed().
		AssertErrorOutputContains("There is no inspection at [" + missing + "].")
}

func TestInspectionListsWhereAgentsOfferResourceToolsWithoutRunningCallbacks(t *testing.T) {
	projects := filament.NewResource[project]().Attributes(apiProjectAttributes).
		Actions(actions.NewCreateAction(), actions.NewEditAction(), actions.NewDeleteAction()).
		Agent(agents.NewAgent(ai.Agent("project-assistant")).ResourceTools(agents.NewResourceTools().Resource("projects", "create", "update")))
	// A source that looks records up but has no lists still lists its read tool.
	countries := filament.NewResourceFromSource(filament.NewDataSource().Name("countries").Attributes(dataCountryAttributes).DefaultList(false).
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) {
			t.Error("inspection read the source's records")

			return nil, nil
		})).
		Agent(agents.NewAgent(ai.Agent("country-assistant")).ResourceTools(agents.NewResourceTools().Resource("countries", "read")))
	panel := filament.NewPanel("staff").Resources(projects, countries).
		Agent(agents.NewAgent(ai.Agent("staff-assistant")).ResourceTools(func(*filament.Context) (*agents.ResourceTools, error) {
			t.Error("inspection ran the ResourceTools() callback")

			return nil, nil
		}))
	facts, err := panel.Inspect().Facts(newClient(t, panel).Context())
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{
		"interfaces.agent.resourceTools.panel.state":        "unknown",
		"resources.projects.actions.create.agent.tool":      "projects_create",
		"resources.projects.actions.create.agent.agents":    []any{"resources.projects"},
		"resources.projects.actions.edit.agent.tool":        "projects_update",
		"resources.projects.actions.edit.agent.input.state": "dynamic",
		"resources.projects.actions.delete.agent":           nil,
		"resources.projects.reads.record.agent":             nil,
		"resources.countries.reads.record.agent.tool":       "countries_read",
		"resources.countries.reads.record.agent.agents":     []any{"resources.countries"},
		"resources.countries.reads.list":                    nil,
	}, facts)
	if got := factAt(facts, "interfaces.agent.resourceTools").(map[string]any)["resources.projects"]; !matchesFact(map[string]any{"state": "fixed", "value": map[string]any{"projects": []any{"create", "update"}}}, got) {
		t.Errorf("got %v, want the resource agent's fixed tools", got)
	}
}
