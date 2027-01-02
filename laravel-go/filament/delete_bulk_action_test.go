package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"slices"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/eventtest"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

type deleteBulkActionCases struct {
	Label, Heading, Submit, Color, Notification string
	Projects, Locked                            []int64
	Cases                                       []struct {
		Except, Select []int64
		Results        []filament.BulkActionResult
		Messages       map[string]string
		Remaining      []int64
	}
}

func deleteBulkExamples(t *testing.T) deleteBulkActionCases {
	t.Helper()
	data, err := os.ReadFile("../../conformance/delete-bulk-action.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases deleteBulkActionCases
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	return cases
}

// seedBulkProjects creates projects 1 to 6, with 2 and 5 locked.
func seedBulkProjects(t *testing.T, client *laraveltest.Client) {
	t.Helper()
	for id := int64(1); id <= 6; id++ {
		status := "open"
		if id == 2 || id == 5 {
			status = "locked"
		}
		if err := model.Create(client.Context(), &project{ID: id, Status: status}); err != nil {
			t.Fatal(err)
		}
	}
}

// selectProjects selects every project except the listed keys, or only selected when it's set.
func selectProjects(client *laraveltest.Client, component string, except, selected []int64) string {
	strings := func(ids []int64) []string {
		keys := make([]string, len(ids))
		for index, id := range ids {
			keys[index] = fmt.Sprint(id)
		}

		return keys
	}
	arguments := map[string]any{"selectAll": true}
	if selected != nil {
		arguments = map[string]any{"select": strings(selected)}
	}
	token := client.PostJSON(methodsURL, call(component, "getRecords", arguments, nil)).AssertOK().JSON[selectionResponse]().Result.RecordSelection.Token
	if len(except) > 0 {
		token = client.PostJSON(methodsURL, call(component, "getRecords", map[string]any{"selection": token, "deselect": strings(except)}, nil)).AssertOK().
			JSON[selectionResponse]().Result.RecordSelection.Token
	}

	return token
}

func bulkRequest(component, action, token string) map[string]any {
	request := call(component+".toolbarActions."+action, "action", nil, nil)
	request["table"] = map[string]any{"component": component, "selection": token}

	return request
}

func remainingProjects(t *testing.T, client *laraveltest.Client) []int64 {
	t.Helper()
	remaining, err := db.Table("projects").OrderBy("id").Pluck[int64](client.Context(), "id")
	if err != nil {
		t.Fatal(err)
	}

	return remaining
}

func findNode(node any, key string) map[string]any {
	switch value := node.(type) {
	case map[string]any:
		if value["key"] == key {
			return value
		}
		for _, child := range value {
			if found := findNode(child, key); found != nil {
				return found
			}
		}
	case []any:
		for _, child := range value {
			if found := findNode(child, key); found != nil {
				return found
			}
		}
	}

	return nil
}

func lockedProjects() *filament.Resource[project] {
	return filament.NewResource[project]().AuthorizeDeleteUsing(func(_ context.Context, record *project) error {
		return auth.Allow(record.Status != "locked")
	})
}

func TestDeleteBulkActionSharesTheBulkDeleteCases(t *testing.T) {
	example := deleteBulkExamples(t)
	for _, locale := range []string{"en", "ar"} {
		t.Run(locale, func(t *testing.T) {
			projects := lockedProjects()
			projects.Table(tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(actions.NewDeleteBulkAction()))
			locales := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
				return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
			})
			client := newClient(t, filament.NewPanel("admin").Middleware(locales).Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).
				ActingAs(&projectUser{ID: 1}).WithHeader("X-Locale", locale)
			events := eventtest.New(client, eventtest.Only(model.Deleted[project]{}))
			for _, test := range example.Cases {
				if _, err := db.Table("projects").Where("id", ">", 0).Delete(client.Context()); err != nil {
					t.Fatal(err)
				}
				seedBulkProjects(t, client)
				token := selectProjects(client, "projects", test.Except, test.Select)
				client.PostJSON(methodsURL, bulkRequest("projects", "delete", token)).AssertOK().
					AssertJSONPath("result.bulkResults", test.Results).AssertJSONPath("result.message", test.Messages[locale])
				if diff := gocmp.Diff(test.Remaining, remainingProjects(t, client)); diff != "" {
					t.Errorf("remaining (-want +got): %s", diff)
				}
			}
			events.AssertDispatchedTimes[model.Deleted[project]](3)
			if locale != "en" {
				return
			}
			action := findNode(client.Get(editPage).AssertOK().Prop[any]("page.schema"), "projects.toolbarActions.delete")
			props, _ := action["props"].(map[string]any)
			modal, _ := action["surfaces"].(map[string]any)["modal"].(map[string]any)["props"].(map[string]any)
			got := []any{props["label"], props["color"], props["successNotificationTitle"], props["requiresConfirmation"], modal["heading"], modal["submitActionLabel"], modal["icon"]}
			want := []any{example.Label, example.Color, example.Notification, true, example.Heading, example.Submit, string(filament.HeroiconOutlinedTrash)}
			if diff := gocmp.Diff(want, got); diff != "" {
				t.Errorf("presentation (-want +got): %s", diff)
			}
		})
	}
}

func TestDeleteBulkActionRunsTheRegisteredDeleteUnlessItWritesOnItsOwn(t *testing.T) {
	for _, test := range []struct {
		name, key string
		own       bool
	}{{"registered", "delete", false}, {"renamed", "deleteSelected", false}, {"own", "delete", true}} {
		t.Run(test.name, func(t *testing.T) {
			var calls []string
			bulk := actions.NewDeleteBulkAction().Key(test.key)
			if test.own {
				bulk.Using(func(ctx *filament.Context, record *project) error {
					calls = append(calls, fmt.Sprint("own:", record.ID))

					return model.Delete(ctx, record)
				})
			}
			projects := lockedProjects().Actions(actions.NewDeleteAction().Before(func(ctx *filament.Context) error {
				record, err := ctx.Subject[project]()
				calls = append(calls, fmt.Sprint("registered:", record.ID))

				return err
			}))
			projects.Table(tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(bulk))
			panel := filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))
			client := newClient(t, panel).ActingAs(&projectUser{ID: 1})
			seedBulkProjects(t, client)
			client.PostJSON(methodsURL, bulkRequest("projects", test.key, selectProjects(client, "projects", nil, []int64{1, 2, 3}))).AssertOK().
				AssertJSONPath("result.bulkResults", []filament.BulkActionResult{{Key: "1", Status: "completed"}, {Key: "2", Status: "rejected"}, {Key: "3", Status: "completed"}})
			want := []string{"registered:1", "registered:3"}
			if test.own {
				want = []string{"own:1", "own:3"}
			}
			if diff := gocmp.Diff(want, calls); diff != "" {
				t.Errorf("calls (-want +got): %s", diff)
			}
			if diff := gocmp.Diff([]int64{2, 4, 5, 6}, remainingProjects(t, client)); diff != "" {
				t.Errorf("remaining (-want +got): %s", diff)
			}
			facts, err := panel.Inspect().Facts(client.Context())
			if err != nil {
				t.Fatal(err)
			}
			// Every placement is grouped under the registered delete, whatever its key.
			var handler any
			if test.own {
				handler = map[string]any{"state": "unknown", "reason": "The bulk action runs its own write with Using(), Before(), After() or AuthorizeIndividualRecords(), without the registered action's hooks or approval."}
			}
			assertFacts(t, map[string]any{"resources.projects.actions.delete.ui.pages": []any{"edit"}, "resources.projects.actions.delete.ui.handler": handler}, facts)
		})
	}
	t.Run("mismatched", func(t *testing.T) {
		other := actions.NewAction("delete").RecordHandler(func(_ context.Context, record *project) (int64, error) { return record.ID, nil })
		projects := lockedProjects().Actions(other)
		projects.Table(tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(actions.NewDeleteBulkAction().Key("deleteSelected")))
		client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).
			ActingAs(&projectUser{ID: 1})
		seedBulkProjects(t, client)
		client.PostJSON(methodsURL, bulkRequest("projects", "deleteSelected", selectProjects(client, "projects", nil, []int64{1}))).AssertStatus(500)
		if diff := gocmp.Diff([]int64{1, 2, 3, 4, 5, 6}, remainingProjects(t, client)); diff != "" {
			t.Errorf("remaining (-want +got): %s", diff)
		}
	})
}

func TestDeleteBulkActionPassesCapturedReadIdentifiersToTheRegisteredDelete(t *testing.T) {
	projects := lockedProjects().
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) { return record.Name, nil }).
		Actions(actions.NewDeleteAction().RequiresReadIdentifier(true))
	projects.Table(tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(actions.NewDeleteBulkAction()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).
		ActingAs(&projectUser{ID: 1})
	seedBulkProjects(t, client)
	token := selectProjects(client, "projects", nil, []int64{1, 3})
	if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"name": "Changed"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, bulkRequest("projects", "delete", token)).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
		{Key: "1", Status: "rejected"}, {Key: "3", Status: "completed"},
	})
	if diff := gocmp.Diff([]int64{1, 2, 4, 5, 6}, remainingProjects(t, client)); diff != "" {
		t.Errorf("remaining (-want +got): %s", diff)
	}
}

func TestDeleteBulkActionStopsWhenARecordReportsPartialSuccess(t *testing.T) {
	for _, own := range []bool{false, true} {
		t.Run(fmt.Sprint("own=", own), func(t *testing.T) {
			var calls []int64
			using := func(ctx *filament.Context, record *project) error {
				calls = append(calls, record.ID)
				ctx.PartialSuccess("The external service only partly completed the delete.")

				return nil
			}
			bulk := actions.NewDeleteBulkAction()
			remove := actions.NewDeleteAction()
			if own {
				bulk.Using(using)
			} else {
				remove.Using(using)
			}
			projects := lockedProjects().Actions(remove)
			projects.Table(tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(bulk))
			client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).
				ActingAs(&projectUser{ID: 1})
			seedBulkProjects(t, client)
			client.PostJSON(methodsURL, bulkRequest("projects", "delete", selectProjects(client, "projects", nil, []int64{1, 3}))).AssertOK().
				AssertJSONPath("result.bulkResults", []filament.BulkActionResult{{Key: "1", Status: "unknown"}, {Key: "3", Status: "unattempted"}})
			if diff := gocmp.Diff([]int64{1}, calls); diff != "" {
				t.Errorf("calls (-want +got): %s", diff)
			}
			if diff := gocmp.Diff([]int64{1, 2, 3, 4, 5, 6}, remainingProjects(t, client)); diff != "" {
				t.Errorf("remaining (-want +got): %s", diff)
			}
		})
	}
}

func TestDeleteBulkActionMarksARecordWhoseDeleteFailsAsFailedInDebugMode(t *testing.T) {
	remove := actions.NewDeleteAction().Using(func(ctx *filament.Context, record *project) error {
		if record.ID == 1 {
			_, err := db.Exec(ctx, "delete from missing_projects")

			return err
		}

		return model.Delete(ctx, record)
	})
	projects := lockedProjects().Actions(remove)
	projects.Table(tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(actions.NewDeleteBulkAction()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).
		ActingAs(&projectUser{ID: 1})
	config.From(client.Context()).App.Debug = true
	seedBulkProjects(t, client)
	response := client.PostJSON(methodsURL, bulkRequest("projects", "delete", selectProjects(client, "projects", nil, []int64{1, 3}))).AssertOK().
		AssertJSONPath("result.bulkResults", []filament.BulkActionResult{{Key: "1", Status: "failed"}, {Key: "3", Status: "completed"}})
	if len(response.Reported) != 1 {
		t.Errorf("reported %v, want one database error", response.Reported)
	}
}

func queryTable(actions ...filament.ActionGroupItem) *filament.Table {
	return tables.NewTable().Query[project](model.Query[project]()).Columns(tables.NewTextColumn("status")).ToolbarActions(actions...)
}

func notLocked(_ *filament.Context, record *project) error {
	return auth.Allow(record.Status != "locked")
}

func TestDeleteBulkActionOnAQueryTableRequiresARecordCheckAndStopsOnlyWhenAnOutcomeIsUnknown(t *testing.T) {
	remove := func(ctx *filament.Context, record *project) error {
		switch record.ID {
		case 1:
			return filament.ErrActionFailed
		case 4:
			return errors.New("lost the response")
		}

		return model.Delete(ctx, record)
	}
	unchecked := actions.NewDeleteBulkAction().Using(remove)
	unchecked.Key("unchecked")
	table := queryTable(actions.NewDeleteBulkAction().AuthorizeIndividualRecords(notLocked).Using(remove), unchecked)
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	seedBulkProjects(t, client)
	client.PostJSON(methodsURL, bulkRequest("table", "unchecked", selectProjects(client, "table", nil, nil))).AssertStatus(500)
	client.PostJSON(methodsURL, bulkRequest("table", "delete", selectProjects(client, "table", nil, nil))).AssertOK().
		AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
			{Key: "1", Status: "failed"},
			{Key: "2", Status: "rejected"},
			{Key: "3", Status: "completed"},
			{Key: "4", Status: "unknown"},
			{Key: "5", Status: "unattempted"},
			{Key: "6", Status: "unattempted"},
		}).AssertJSONMissingPath("result.message")
	if diff := gocmp.Diff([]int64{1, 2, 4, 5, 6}, remainingProjects(t, client)); diff != "" {
		t.Errorf("remaining (-want +got): %s", diff)
	}
}

func TestDeleteBulkActionWithoutFetchingSelectedRecordsRequiresAReasonAndDeletesInChunks(t *testing.T) {
	func() {
		defer func() {
			if recover() == nil {
				t.Error("accepted a missing reason")
			}
		}()
		actions.NewDeleteBulkAction().WithoutFetchingSelectedRecords(" ")
	}()
	conflicting := actions.NewDeleteBulkAction().WithoutFetchingSelectedRecords("Projects have no observers.").AuthorizeIndividualRecords(notLocked)
	if err := conflicting.Validate(); err == nil {
		t.Error("accepted per-record checks with the single-query delete")
	}
	table := queryTable(actions.NewDeleteBulkAction().WithoutFetchingSelectedRecords("Projects have no observers.").ChunkSelectedRecords(2)).
		Query[project](model.Query[project]().Where("name", "!=", "Hidden"))
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	events := eventtest.New(client, eventtest.Only(model.Deleted[project]{}))
	seedBulkProjects(t, client)
	token := selectProjects(client, "table", []int64{3}, nil)
	if _, err := db.Table("projects").WhereEq("id", 5).Update(client.Context(), db.Values{"name": "Hidden"}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Table("projects").WhereEq("id", 6).Delete(client.Context()); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, bulkRequest("table", "delete", token)).AssertOK().
		AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
			{Key: "1", Status: "completed"},
			{Key: "2", Status: "completed"},
			{Key: "4", Status: "completed"},
			{Key: "5", Status: "rejected"},
			{Key: "6", Status: "rejected"},
		})
	if diff := gocmp.Diff([]int64{3, 5}, remainingProjects(t, client)); diff != "" {
		t.Errorf("remaining (-want +got): %s", diff)
	}
	events.AssertNotDispatched[model.Deleted[project]]()
}

func TestDeleteBulkActionWithoutFetchingSelectedRecordsIsReportedInInspection(t *testing.T) {
	projects := filament.NewResource[project]().Actions(actions.NewDeleteAction())
	projects.Table(tables.NewTable().Columns(tables.NewTextColumn("status")).
		ToolbarActions(actions.NewDeleteBulkAction().WithoutFetchingSelectedRecords("Projects have no observers.")))
	panel := filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))
	facts, err := panel.Inspect().Facts(newClient(t, panel).Context())
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{"resources.projects.actions.delete.ui.handler": map[string]any{
		"state":  "unknown",
		"reason": "WithoutFetchingSelectedRecords() writes the selection with one query, without per-record checks or model events: Projects have no observers.",
	}}, facts)
}

func TestBulkActionsAuthorizeEachRecordAndRunTheCallbackForEachChunk(t *testing.T) {
	var deleted, archived [][]int64
	ids := func(records []project) []int64 {
		var keys []int64
		for _, record := range records {
			keys = append(keys, record.ID)
		}

		return keys
	}
	remove := actions.NewDeleteBulkAction().ChunkSelectedRecords(2).Action(func(ctx *filament.Context, records []project, _ struct{}) error {
		deleted = append(deleted, ids(records))

		return nil
	})
	mode := "failed"
	archive := actions.NewBulkAction("archive").
		AuthorizeIndividualRecords(func(ctx *filament.Context, record *project) error {
			if mode == "failed" && record.ID == 6 {
				return errors.New("the policy service is unavailable")
			}

			return notLocked(ctx, record)
		}).
		ChunkSelectedRecords(2).
		Action(func(ctx *filament.Context, records []project, _ struct{}) error {
			archived = append(archived, ids(records))
			switch {
			case mode == "failed" && slices.Contains(ids(records), 3):
				return filament.ErrActionFailed
			case mode == "unknown" && slices.Contains(ids(records), 1):
				return errors.New("lost the archive service response")
			}

			return nil
		})
	projects := lockedProjects()
	projects.Table(tables.NewTable().Columns(tables.NewTextColumn("status")).ToolbarActions(remove, archive))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).
		ActingAs(&projectUser{ID: 1})
	seedBulkProjects(t, client)
	client.PostJSON(methodsURL, bulkRequest("projects", "delete", selectProjects(client, "projects", nil, nil))).AssertOK().
		AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
			{Key: "1", Status: "completed"},
			{Key: "2", Status: "rejected"},
			{Key: "3", Status: "completed"},
			{Key: "4", Status: "completed"},
			{Key: "5", Status: "rejected"},
			{Key: "6", Status: "completed"},
		})
	// A failed chunk doesn't stop the run. A later chunk whose check fails keeps the earlier results.
	client.PostJSON(methodsURL, bulkRequest("projects", "archive", selectProjects(client, "projects", nil, nil))).AssertOK().
		AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
			{Key: "1", Status: "completed"},
			{Key: "2", Status: "rejected"},
			{Key: "3", Status: "failed"},
			{Key: "4", Status: "failed"},
			{Key: "5", Status: "unattempted"},
			{Key: "6", Status: "unattempted"},
		}).AssertJSONMissingPath("result.message")
	// An unknown outcome stops the run.
	mode = "unknown"
	client.PostJSON(methodsURL, bulkRequest("projects", "archive", selectProjects(client, "projects", nil, nil))).AssertOK().
		AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
			{Key: "1", Status: "unknown"},
			{Key: "2", Status: "rejected"},
			{Key: "3", Status: "unattempted"},
			{Key: "4", Status: "unattempted"},
			{Key: "5", Status: "unattempted"},
			{Key: "6", Status: "unattempted"},
		})
	if diff := gocmp.Diff([][]int64{{1}, {3, 4}, {6}}, deleted); diff != "" {
		t.Errorf("deleted chunks (-want +got): %s", diff)
	}
	if diff := gocmp.Diff([][]int64{{1}, {3, 4}, {1}}, archived); diff != "" {
		t.Errorf("archived chunks (-want +got): %s", diff)
	}
}

func TestDeleteBulkActionCustomizesTheFailureTitleWithTheCounts(t *testing.T) {
	table := queryTable(actions.NewDeleteBulkAction().
		AuthorizeIndividualRecords(func(_ *filament.Context, record *project) error { return auth.Allow(record.ID != 1) }).
		FailureNotificationTitle(func(_ *filament.Context, successCount, totalCount int) (string, error) {
			return fmt.Sprintf("%d of %d projects deleted.", successCount, totalCount), nil
		}))
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	seedBulkProjects(t, client)
	client.PostJSON(methodsURL, bulkRequest("table", "delete", selectProjects(client, "table", nil, nil))).AssertOK().
		AssertJSONPath("result.message", "5 of 6 projects deleted. You don't have permission to delete 1.")
	if diff := gocmp.Diff([]int64{1}, remainingProjects(t, client)); diff != "" {
		t.Errorf("remaining (-want +got): %s", diff)
	}
}
