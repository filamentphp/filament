package filament_test

import (
	"context"
	"encoding/json"
	"os"
	"strconv"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
)

type recordDialogsCase struct {
	Path     string
	PerPage  int
	Projects []struct {
		ID       int64
		Name     string
		Archived bool
	}
	Linked      struct{ Key, Name, Heading string }
	Unavailable []string
	OpenFromURL []string
	Search      struct{ Query, URL, WithoutViewURL string }
}

func TestManageRecordsOpensARowDialogForARecordOnAnotherPageOfTheScopedList(t *testing.T) {
	example := readRecordDialogs(t)
	projects, lookup := newRecordDialogsResource(t)
	projects.Table(recordDialogsTable(example, lookup("view"), lookup("edit"))).
		Pages(map[string]*filament.Page{"index": filament.NewManageRecords("/").HeaderActions(lookup("create"))})
	client := newRecordDialogsClient(t, example, projects)
	linked := example.Linked

	page := client.Get(example.Path).AssertOK().AssertPropMissing("page.breadcrumbs").
		AssertProp("page.schema.0.type", "table").AssertProp("page.schema.0.key", "projects").
		AssertProp("page.schema.0.props.records.0.key", "1").AssertProp("page.headerActions.0.props.actionName", "create")
	opened, keys := map[string]any{}, map[string]string{}
	collectRecordActions(page.Prop[[]any]("page.headerActions"), opened, keys)

	response := client.PostJSON(example.Path, call("projects", "getRecord", map[string]any{"page": 1, "key": linked.Key, "linked": true}, nil)).
		AssertOK().AssertJSONPath("result.record.key", linked.Key).JSON[map[string]any]()
	record := response["result"].(map[string]any)["record"].(map[string]any)
	collectRecordActions(record["recordActions"], opened, keys)
	// Without the link, a request still finds only the current page's records.
	client.PostJSON(example.Path, call("projects", "getRecord", map[string]any{"key": linked.Key}, nil)).
		AssertOK().AssertJSONPath("result.record", nil)
	for _, name := range example.OpenFromURL {
		if opened[name] != true {
			t.Errorf("got openFromUrl %v for %q, want true", opened[name], name)
		}
	}

	open := call(keys["edit"], "prepareSurface", map[string]any{"surface": "modal"}, nil)
	open["table"] = map[string]any{"component": "projects", "key": linked.Key, "linked": true}
	client.PostJSON(example.Path, open).AssertOK().AssertJSONPath("result.heading", linked.Heading).
		AssertJSONPath("result.schema.0.props.state.name", linked.Name)
	open["table"] = map[string]any{"component": "projects", "key": linked.Key}
	client.PostJSON(example.Path, open).AssertNotFound()

	for _, key := range example.Unavailable {
		client.PostJSON(example.Path, call("projects", "getRecord", map[string]any{"key": key, "linked": true}, nil)).
			AssertOK().AssertJSONPath("result.record", nil)
		open["table"] = map[string]any{"component": "projects", "key": key, "linked": true}
		client.PostJSON(example.Path, open).AssertNotFound()
	}
	client.PostJSON(example.Path, call("projects", "getRecord", map[string]any{"key": 3, "linked": true}, nil)).AssertNotFound()
}

func TestManageRecordsOpensARowDialogForADataSourceRecordOnAnotherPage(t *testing.T) {
	example := readRecordDialogs(t)
	var rows []filament.Record
	for _, project := range example.Projects {
		if !project.Archived {
			rows = append(rows, filament.Record{Key: strconv.FormatInt(project.ID, 10), Attributes: map[string]any{"name": project.Name}})
		}
	}
	projects := filament.NewResourceFromSource(filament.NewDataSource().Name("projects").
		List(filament.NewRecordList().Paginated(example.PerPage)).
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) { return rows, nil }).
		UpdateUsing(func(_ *filament.Context, current *filament.Record, _ map[string]any) (filament.Record, error) {
			return *current, nil
		})).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).RecordTitleAttribute("name").
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		Actions(actions.NewEditAction())
	edit, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	projects.Table(tables.NewTable().Columns(tables.NewTextColumn("name")).RecordActions(edit)).
		Pages(map[string]*filament.Page{"index": filament.NewManageRecords("/")})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})

	client.Get(example.Path).AssertOK().AssertProp("page.schema.0.props.records.0.key", "1")
	getRecord := func(arguments map[string]any) map[string]any {
		return client.PostJSON(example.Path, call("projects", "getRecord", arguments, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
	}
	if record, _ := getRecord(map[string]any{"key": example.Linked.Key, "linked": true})["record"].(map[string]any); record["key"] != example.Linked.Key {
		t.Errorf("got record %v, want key %q", record, example.Linked.Key)
	}
	for _, arguments := range []map[string]any{
		{"key": example.Linked.Key},
		{"key": example.Unavailable[0], "linked": true},
		{"key": example.Unavailable[1], "linked": true},
	} {
		if record := getRecord(arguments)["record"]; record != nil {
			t.Errorf("got record %v for %v, want none", record, arguments)
		}
	}
}

func TestGlobalSearchLinksAResultToTheRecordDialogWhenTheResourceHasNoRecordPages(t *testing.T) {
	example := readRecordDialogs(t)
	projects, lookup := newRecordDialogsResource(t)
	projects.GloballySearchable(true).GloballySearchableAttributes("name").
		Table(recordDialogsTable(example, lookup("view"), lookup("edit"))).
		Pages(map[string]*filament.Page{"index": filament.NewManageRecords("/")})
	client := newRecordDialogsClient(t, example, projects)
	urls := func() []string {
		t.Helper()
		response := client.PostJSON(example.Path, searchRequest(example.Search.Query)).AssertOK().JSON[searchResponse]()
		var urls []string
		for _, group := range response.Groups {
			for _, result := range group.Results {
				urls = append(urls, result.URL)
			}
		}

		return urls
	}

	if diff := gocmp.Diff([]string{example.Search.URL}, urls()); diff != "" {
		t.Errorf("search URLs (-want +got):\n%s", diff)
	}
	projects.Table(recordDialogsTable(example, lookup("edit")))
	if diff := gocmp.Diff([]string{example.Search.WithoutViewURL}, urls()); diff != "" {
		t.Errorf("search URLs without a view action (-want +got):\n%s", diff)
	}
	projects.Table(recordDialogsTable(example, lookup("edit").OpenFromURL(false)))
	if got := urls(); len(got) != 0 {
		t.Errorf("got %v, want no results when the edit action doesn't open from the URL", got)
	}
	projects.Table(recordDialogsTable(example, lookup("edit"))).AuthorizeEditUsing(func(context.Context, *project) error { return auth.Allow(false) })
	if got := urls(); len(got) != 0 {
		t.Errorf("got %v, want no results once editing is denied", got)
	}
}

func TestResourceListPagesOpenTheViewThenEditDialogWhenARowIsClicked(t *testing.T) {
	example := readRecordDialogs(t)
	for _, test := range []struct {
		name  string
		table func(lookup func(string) *filament.Action) *filament.Table
		// standalone is the record action outside the list page, which never defaults.
		action, standalone string
	}{
		{"view and edit", func(lookup func(string) *filament.Action) *filament.Table {
			return recordDialogsTable(example, lookup("view"), lookup("edit"))
		}, "projects.recordActions-31.view", ""},
		{"hidden view", func(lookup func(string) *filament.Action) *filament.Table {
			return recordDialogsTable(example, lookup("view").Hidden(true), lookup("edit"))
		}, "projects.recordActions-31.edit", ""},
		{"edit only", func(lookup func(string) *filament.Action) *filament.Table {
			return recordDialogsTable(example, lookup("edit"))
		}, "projects.recordActions-31.edit", ""},
		{"explicit record action", func(lookup func(string) *filament.Action) *filament.Table {
			return recordDialogsTable(example, lookup("view"), lookup("edit")).RecordAction("edit")
		}, "projects.recordActions-31.edit", "projects.recordActions-31.edit"},
		{"without a record action", func(lookup func(string) *filament.Action) *filament.Table {
			return recordDialogsTable(example, lookup("view"), lookup("edit")).WithoutRecordAction()
		}, "", ""},
		{"empty record action", func(lookup func(string) *filament.Action) *filament.Table {
			return recordDialogsTable(example, lookup("view"), lookup("edit")).RecordAction("")
		}, "", ""},
	} {
		t.Run(test.name, func(t *testing.T) {
			projects, lookup := newRecordDialogsResource(t)
			projects.Table(test.table(lookup)).Pages(map[string]*filament.Page{"index": filament.NewManageRecords("/")})
			standalone := filament.NewPage("standalone").Content(filament.NewSchema(projects.GetTable()))
			client := newClient(t, filament.NewPanel("app").Resources(projects).Pages(standalone)).ActingAs(&projectUser{ID: 7})
			createRecordDialogsProjects(t, client, example)

			for path, action := range map[string]string{example.Path: test.action, "/app/standalone": test.standalone} {
				page := client.Get(path).AssertOK().AssertProp("page.schema.0.props.records.0.key", "1")
				if action == "" {
					page.AssertPropMissing("page.schema.0.props.records.0.recordAction")
				} else {
					page.AssertProp("page.schema.0.props.records.0.recordAction", action)
				}
			}
		})
	}
}

func TestResourceListPagesKeepTheViewPageLinkInsteadOfADefaultRowDialog(t *testing.T) {
	example := readRecordDialogs(t)
	for name, configure := range map[string]func(*filament.Table) *filament.Table{
		"default":               func(table *filament.Table) *filament.Table { return table },
		"without record action": (*filament.Table).WithoutRecordAction,
	} {
		t.Run(name, func(t *testing.T) {
			projects, lookup := newRecordDialogsResource(t)
			projects.Table(configure(recordDialogsTable(example, lookup("view"), lookup("edit")))).
				Pages(map[string]*filament.Page{"index": filament.NewManageRecords("/"), "view": filament.NewViewRecord("/{record}")})
			client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
			createRecordDialogsProjects(t, client, example)

			client.Get(example.Path).AssertOK().AssertProp("page.schema.0.props.records.0.hasRecordUrl", true).
				AssertPropMissing("page.schema.0.props.records.0.recordAction")
		})
	}
}

func readRecordDialogs(t *testing.T) recordDialogsCase {
	t.Helper()
	data, err := os.ReadFile("../../conformance/record-dialogs.json")
	if err != nil {
		t.Fatal(err)
	}
	var example recordDialogsCase
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}

	return example
}

// newRecordDialogsResource registers the create, edit and view actions on a
// resource whose query excludes archived projects.
func newRecordDialogsResource(t *testing.T) (*filament.Resource[project], func(string) *filament.Action) {
	t.Helper()
	projects := filament.NewResource[project]().RecordTitleAttribute("name").
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("active", true)
		}).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Actions(actions.NewCreateAction(), actions.NewEditAction(), actions.NewViewAction())
	lookup := func(name string) *filament.Action {
		t.Helper()
		action, err := actions.Lookup(projects, name)
		if err != nil {
			t.Fatal(err)
		}

		return action
	}

	return projects, lookup
}

func recordDialogsTable(example recordDialogsCase, rowActions ...filament.ActionGroupItem) *filament.Table {
	return tables.NewTable().Columns(tables.NewTextColumn("name")).DefaultSort("name").Paginated(example.PerPage).
		RecordActions(rowActions...)
}

func newRecordDialogsClient(t *testing.T, example recordDialogsCase, projects *filament.Resource[project]) *laraveltest.Client {
	t.Helper()
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
	createRecordDialogsProjects(t, client, example)

	return client
}

func createRecordDialogsProjects(t *testing.T, client *laraveltest.Client, example recordDialogsCase) {
	t.Helper()
	for _, row := range example.Projects {
		if err := model.Create(client.Context(), &project{ID: row.ID, Name: row.Name, Active: !row.Archived}); err != nil {
			t.Fatal(err)
		}
	}
}

// collectRecordActions records each action's openFromUrl flag and component key by name, including in groups.
func collectRecordActions(nodes any, opened map[string]any, keys map[string]string) {
	list, _ := nodes.([]any)
	for _, item := range list {
		node, _ := item.(map[string]any)
		if props, ok := node["props"].(map[string]any); ok {
			if name, ok := props["actionName"].(string); ok {
				opened[name], keys[name] = props["openFromUrl"], node["key"].(string)
			}
		}
		collectRecordActions(node["schema"], opened, keys)
	}
}
