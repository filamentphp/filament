package filament_test

import (
	"context"
	"errors"
	"strings"
	"sync"
	"testing"
	"testing/fstest"
	"uuid"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

type choiceColumn struct {
	filament.ColumnBase[*choiceColumn]
}

var _ filament.Column = (*choiceColumn)(nil)

func (c *choiceColumn) Props(*filament.Context, any) (map[string]any, error) {
	return map[string]any{"items": []string{"Open", "Closed"}}, nil
}

func TestPageHelpersCheckExactTableKeysRelativeOrderAndFormattedCells(t *testing.T) {
	id := uuid.New()
	status := &choiceColumn{}
	status.ColumnBase = filament.NewColumnBase(status, "choice-column", "status")
	open := tables.NewTable().Key("open").Columns(
		tables.NewTextColumn("name").FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
			return strings.ToUpper(state.(string)), nil
		}),
		tables.NewTextColumn("tags").State([]string{"One", "Skip", "Two"}).FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
			if state == "Skip" {
				return "", nil
			}

			return state, nil
		}),
		status.State("Open"),
	).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{
			{Key: "01", Attributes: map[string]any{"name": "Launch"}},
			{Key: 0, Attributes: map[string]any{"name": "Launch"}},
			{Key: 10, Attributes: map[string]any{"name": "Review"}},
			{Key: id.String(), Attributes: map[string]any{"name": "Publish"}},
		}, nil
	})
	closed := tables.NewTable().Key("closed").Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
	client := newPage(t, open, closed)
	filamenttest.Page(t, client, editPage).AssertOK().
		Table("closed").AssertCountTableRecords(0).
		Table("open").
		AssertTableColumnExists("name", func(props map[string]any) bool { return props["label"] == "Name" }).
		AssertTableColumnVisible("tags").
		AssertTableColumnDoesNotExist("budget").
		AssertTableColumnStateSet("name", "REVIEW", 10).
		AssertTableColumnStateNotSet("name", "Review", 10).
		AssertTableColumnStateSet("tags", []string{"One", "Two"}, "01").
		AssertTableColumnStateSet("status", "Open", filament.Record{Key: id}).
		AssertCanSeeTableRecords(id).
		AssertCanSeeTableRecords(10, "01", filament.Record{Key: 0}).
		AssertCanSeeTableRecordsInOrder("01", 10).
		AssertCanNotSeeTableRecords(1)

	for _, test := range []struct {
		message string
		check   func(*filamenttest.TestPage)
	}{
		{"Table(key)", func(page *filamenttest.TestPage) { page.AssertCountTableRecords(0) }},
		{`record "1"`, func(page *filamenttest.TestPage) { page.Table("open").AssertCanSeeTableRecords(1) }},
		{`record "1"`, func(page *filamenttest.TestPage) {
			page.Table("open").AssertTableColumnStateNotSet("name", "Review", 1)
		}},
		{"LAUNCH", func(page *filamenttest.TestPage) {
			page.Table("open").AssertTableColumnStateSet("name", "Launch", "01")
		}},
		{"out of order", func(page *filamenttest.TestPage) { page.Table("open").AssertCanSeeTableRecordsInOrder(10, 0) }},
		{`record "01"`, func(page *filamenttest.TestPage) { page.Table("open").AssertCanNotSeeTableRecords("01") }},
		{"cannot sort", func(page *filamenttest.TestPage) { page.Table("open").SortTable("name") }},
	} {
		assertTableFailure(t, client, editPage, test.message, test.check)
	}
}

func TestPageHelpersMatchTypedResourceKeysWithoutReinterpretingLiterals(t *testing.T) {
	row := project{ID: 42, Name: "Elm"}
	type project struct {
		ID   apiProjectID
		Name string
	}
	projects := filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")})
	client := newClient(t, filament.NewPanel("admin").Resources(projects))
	if err := model.Create(client.Context(), &row); err != nil {
		t.Fatal(err)
	}
	id := apiProjectID(42)
	filamenttest.Page(t, client, "/admin/projects").AssertOK().
		AssertCanSeeTableRecords(id, "project-42", filament.Record{Key: id}).
		AssertCanSeeTableRecords([]project{{ID: id}}).
		AssertCanNotSeeTableRecords([]int{42, 43}).
		AssertCanNotSeeTableRecords("42").
		AssertTableColumnStateSet("name", "Elm", id)
}

func TestPageHelpersOnlyDropServerHiddenFiltersWhenApplyingTheDraft(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("sponsor_id").Sortable(true)).Paginated(1).Filters([]filament.ListFilter{
		filters.NewFilter("private").Default(true).ModifyFormFieldUsing(func(_ context.Context, field filament.Field) (filament.Field, error) {
			return field.(*forms.Checkbox).Hidden(true), nil
		}),
		filters.NewFilter("active").ModifyFormFieldUsing(func(_ context.Context, field filament.Field) (filament.Field, error) {
			return field.(*forms.Checkbox).Hidden(filament.State("private").IsTrue()), nil
		}),
		filters.NewFilter("featured").Default(true).ModifyFormFieldUsing(func(_ context.Context, field filament.Field) (filament.Field, error) {
			return field.(*forms.Checkbox).Hidden(filament.State("active").IsTrue()), nil
		}),
		filters.NewFilter("cost").Form([]filament.Component{
			forms.NewTextInput("from").Integer().Default("30"),
			forms.NewTextInput("internal").Hidden(true),
		}),
	})
	client := tenantTableClient(t, table, filament.NewListRecords("/"))
	page := filamenttest.Page(t, client, "/app/north/projects").AssertOK().
		AssertTableFilterHidden("private").AssertTableFilterVisible("active").
		SortTable("sponsor_id").NextTablePage()
	page.Response.AssertJSONPath("result.appliedFilters.private", true)
	page.FilterTable("active").AssertTableFilterHidden("featured").Response.
		AssertJSONMissingPath("result.appliedFilters.private").AssertJSONPath("result.appliedFilters.cost.from", 30)
	page.FilterTable("cost", map[string]any{"from": 0, "internal": "ignored"}).Response.
		AssertJSONPath("result.appliedFilters.featured", true).AssertJSONPath("result.appliedFilters.cost", map[string]any{"from": 0})
}

func TestPageHelpersRetainIncompleteFilterDefaultsWhenSorting(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true)).Filters([]filament.ListFilter{
		filters.NewFilter("active"),
		filters.NewFilter("cost").Form([]filament.Component{
			forms.NewTextInput("from").Required(true), forms.NewTextInput("until").Default("30"),
		}),
	}).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
	filamenttest.Page(t, newPage(t, table), editPage).SortTable("name").AssertOK().FilterTable("active").Response.AssertUnprocessable()
}

func TestPageHelpersDistinguishClearingAndResettingTableFiltersInsideAForm(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).Filters([]filament.ListFilter{
		filters.NewFilter("active").Default(true),
		filters.NewFilter("private").ModifyFormFieldUsing(func(_ context.Context, field filament.Field) (filament.Field, error) {
			return field.(*forms.Checkbox).Hidden(true), nil
		}),
		filters.NewFilter("cost").Form([]filament.Component{forms.NewTextInput("from").Integer(), forms.NewTextInput("until").Integer()}),
		filters.NewFilter("locked").Toggle().Indicator(filters.NewIndicator("Locked").Removable(false)),
	}).Records(func(ctx *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
		var rows []filament.Record
		cost, _ := options.Filters["cost"].(map[string]any)
		if cost["from"] == nil {
			rows = append(rows, filament.Record{Key: 1, Attributes: map[string]any{"name": ctx.String("title")}})
		}
		if options.Filters["active"] != true {
			rows = append(rows, filament.Record{Key: 2, Attributes: map[string]any{"name": "Review"}})
		}

		return rows, nil
	})
	var updates int
	title := forms.NewTextInput("title").AfterStateUpdated(func(*filament.Context) error {
		updates++

		return nil
	})
	client := newPage(t, forms.NewForm("edit").Schema([]filament.Component{title, table}))
	page := filamenttest.Page(t, client, editPage).FillForm(map[string]any{"title": "Draft"}).
		AssertTableFilterExists("active", func(props map[string]any) bool { return props["label"] == "Active" }).
		AssertTableFilterHidden("private").
		AssertCountTableRecords(1).
		FilterTable("cost", map[string]any{"from": 10, "until": 20}).AssertCountTableRecords(0).
		RemoveTableFilter("active").AssertCanSeeTableRecords(2).
		RemoveTableFilter("cost", "from").AssertCountTableRecords(2).
		AssertTableColumnStateSet("name", "Draft", 1)
	page.Response.AssertJSONPath("result.appliedFilters.cost.until", 20)
	page.FilterTable("active").AssertCountTableRecords(1).
		FilterTable("locked").RemoveTableFilters().AssertCountTableRecords(2).
		Response.AssertJSONPath("result.appliedFilters.locked", true)
	page.ResetTableFilters().AssertCountTableRecords(1).AssertSchemaStateSet(map[string]any{"title": "Draft"})
	if updates != 0 {
		t.Fatalf("got %d pending changes processed by table requests, want 0", updates)
	}
	page.RemoveTableFilters().SubmitForm().AssertHasNoFormErrors().AssertCountTableRecords(2)
	if updates != 1 {
		t.Fatalf("got %d pending changes processed after submission, want 1", updates)
	}

	assertTableFailure(t, client, editPage, "private", func(page *filamenttest.TestPage) { page.FilterTable("private") })
	assertTableFailure(t, client, editPage, "not found", func(page *filamenttest.TestPage) { page.AssertTableFilterHidden("absent") })
	assertTableFailure(t, client, editPage, "cannot be removed", func(page *filamenttest.TestPage) {
		page.FilterTable("locked").RemoveTableFilter("locked")
	})
	assertTableFailure(t, client, editPage, "HTTP 422", func(page *filamenttest.TestPage) {
		page.FilterTable("cost", map[string]any{"from": "invalid"}).Response.AssertUnprocessable()
		page.AssertCountTableRecords(1)
	})
}

func TestPageHelpersKeepTableSortingAndFilteringInTheActiveTenantAndTab(t *testing.T) {
	table := tables.NewTable().Columns(
		tables.NewTextColumn("sponsor_id").Sortable(true),
		tables.NewTextColumn("name").Searchable(true).SearchableIsIndividual(true),
	).Filters([]filament.ListFilter{
		filters.NewSelectFilter("sponsor_id").Options([][2]string{{"1", "North"}, {"2", "South"}, {"3", "West"}}),
	}).SortQuery("sponsor", func(_ context.Context, query *model.Builder[tenantProject], direction db.Direction) *model.Builder[tenantProject] {
		return query.OrderByDirection("sponsor_id", direction)
	})
	index := filament.NewListRecords("/").Tabs(
		filament.NewListTab("all"),
		filament.NewListTab("recent").ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return query.WhereGt("id", 12)
		}),
	)
	client := tenantTableClient(t, table, index)
	if _, err := db.Table("tenant_projects").WhereLt("id", 13).Update(client.Context(), db.Values{"name": "Launch 0"}); err != nil {
		t.Fatal(err)
	}
	page := filamenttest.Page(t, client, "/app/north/projects").AssertOK().
		AssertCanSeeTableRecords(tenantProject{ID: 11}, &tenantProject{ID: 13}).
		AssertCanNotSeeTableRecords(12).
		SearchTable("0").AssertCountTableRecords(1).AssertCanSeeTableRecords(11).
		SearchTableColumns(map[string]string{"name": "Review"}).AssertCountTableRecords(0).
		SearchTableColumns(nil).AssertCountTableRecords(1).
		FilterTable("sponsor_id", "3").AssertCountTableRecords(0).
		ResetTableFilters().AssertCanSeeTableRecords(11).AssertCountTableRecords(1).
		SearchTableColumns(map[string]string{"name": "Launch"}).SearchTable("").AssertCountTableRecords(1).
		SearchTableColumns(nil).AssertCountTableRecords(2).
		SearchTable("Launch").SearchTableColumns(map[string]string{"name": "Review"}).
		ResetTableFilters().AssertCountTableRecords(0).
		RemoveTableFilters().AssertCountTableRecords(2).
		SortTable("sponsor", db.Desc).AssertCanSeeTableRecordsInOrder(13, 11).
		AssertTableFilterExists("sponsor_id").AssertTableFilterVisible("sponsor_id").
		FilterTable("sponsor_id", &organization{ID: 2}).AssertCountTableRecords(1).AssertCanSeeTableRecords(11).
		ResetTableFilters().AssertCountTableRecords(2).AssertCanSeeTableRecordsInOrder(13, 11)
	page.ResetTableSort().AssertCanSeeTableRecordsInOrder(11, 13).
		SortTable("sponsor_id").AssertCanSeeTableRecordsInOrder(11, 13).
		SortTable("sponsor_id").AssertCanSeeTableRecordsInOrder(13, 11).
		SortTable("sponsor_id").Response.AssertJSONPath("result.sort", nil)
	filamenttest.Page(t, client, "/app/north/projects?tab=recent").SortTable("sponsor_id").AssertCountTableRecords(1).AssertCanSeeTableRecords(13)
	filamenttest.Page(t, client, "/app/south/projects").SortTable("sponsor_id").AssertCountTableRecords(1).AssertCanSeeTableRecords(12)
	filamenttest.Page(t, client, "/app/west/projects").Response.AssertNotFound()
	filamenttest.Page(t, client, "/app/north/catalogue").AssertCountTableRecords(3).AssertCanSeeTableRecords(11, 12, 13)
}

func TestPageHelpersMoveBetweenTablePagesInTheActiveTenant(t *testing.T) {
	for name, mode := range map[string]filament.PaginationMode{
		"numbered": filament.PaginationModeDefault,
		"simple":   filament.PaginationModeSimple,
		"cursor":   filament.PaginationModeCursor,
	} {
		t.Run(name, func(t *testing.T) {
			table := tables.NewTable().Columns(tables.NewTextColumn("sponsor_id").Sortable(true)).Paginated(1).PaginationMode(mode)
			client := tenantTableClient(t, table, filament.NewListRecords("/"))
			const path = "/app/north/projects"
			page := filamenttest.Page(t, client, path).AssertCanSeeTableRecords(11).AssertCanNotSeeTableRecords(12, 13)
			if mode == filament.PaginationModeDefault {
				page.AssertCountTableRecords(2).GoToTablePage(2).AssertCanSeeTableRecords(13).GoToTablePage(1)
				assertTableFailure(t, client, path, "out of range", func(page *filamenttest.TestPage) { page.GoToTablePage(3) })
			} else {
				assertTableFailure(t, client, path, "does not count", func(page *filamenttest.TestPage) { page.AssertCountTableRecords(1) })
				assertTableFailure(t, client, path, "NextTablePage", func(page *filamenttest.TestPage) { page.GoToTablePage(2) })
			}
			page.NextTablePage().AssertCanSeeTableRecords(13).AssertCanNotSeeTableRecords(11, 12).
				PreviousTablePage().AssertCanSeeTableRecords(11).
				NextTablePage().SortTable("sponsor_id", db.Desc).AssertCanSeeTableRecords(13).
				NextTablePage().AssertCanSeeTableRecords(11)
		})
	}
}

func TestPageHelpersTargetTheRenderedRecordThroughoutAnActionDialogAndRefreshTheTable(t *testing.T) {
	projects := map[string]map[string]any{"p.7": {"name": "Oak"}, "p2": {"name": "Ash"}}
	start := actions.NewAction("start").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		ctx.ReplaceAction("edit", map[string]any{"source": "start"})

		return nil, nil
	}))
	edit := actions.NewAction("edit").Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		FillForm(func(ctx *filament.Context) (map[string]any, error) {
			record, err := ctx.Subject[filament.Record]()
			if err != nil {
				return nil, err
			}

			return record.Attributes, nil
		}).Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]any) (any, error) {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return nil, err
		}
		projects[record.Key.(string)] = data

		return record.Key, nil
	}))
	archive := actions.NewAction("archive").RequiresConfirmation(true).
		Modal(func(modal *filament.Modal) { modal.CloseAfterSubmit(false) }).
		Hidden(func(ctx *filament.Context) (bool, error) {
			record, err := ctx.Subject[filament.Record]()

			return err == nil && record.Key == "p2", err
		}).Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return nil, err
		}
		delete(projects, record.Key.(string))

		return record.Key, nil
	}))
	table := tables.NewTable().Key("projects").Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			var rows []filament.Record
			for key, attributes := range projects {
				rows = append(rows, filament.Record{Key: key, Attributes: attributes})
			}

			return rows, nil
		}).RecordActions(start, edit, actions.NewActionGroup("more").Actions([]filament.Component{archive}))
	client := newPage(t, table)
	action := filamenttest.NewTestAction("edit").Table(filament.Record{Key: "p.7"})
	filamenttest.Page(t, client, editPage).
		AssertActionHidden(map[string]any{"name": "archive", "context": map[string]any{"recordKey": "p2"}}).
		CallAction(filamenttest.NewTestAction("start").Table("p.7")).
		AssertActionMounted(action.Arguments(map[string]any{"source": "start"})).
		AssertActionNotMounted(filamenttest.NewTestAction("edit").Table("p2")).AssertActionNotMounted("edit").
		AssertSchemaStateSet(map[string]any{"name": "Oak"}).
		FillForm(map[string]any{"name": "Pine"}).CallMountedAction().AssertActionOutcome("success").
		AssertTableColumnStateSet("name", "Pine", "p.7").
		CallAction(filamenttest.NewTestAction("archive").Table("p.7"), nil, map[string]any{"key": "p2"}).
		AssertActionNotMounted().AssertCanNotSeeTableRecords("p.7").AssertCanSeeTableRecords("p2").
		Response.AssertJSONPath("result", "p.7")
	assertTableFailure(t, client, editPage, "current table page", func(page *filamenttest.TestPage) {
		page.AssertActionExists(action)
	})
}

func TestPageHelpersRunGroupedHeaderAndToolbarActionsAndRefreshTheFilteredTable(t *testing.T) {
	var projects []filament.Record
	create := actions.NewAction("create").Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		AccessTableFilters(func(*filament.Context) (bool, error) { return true, nil }).
		Before(func(ctx *filament.Context) error {
			delete(ctx.TableFilters(), "active")

			return nil
		}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]any) (any, error) {
			assertJSONEqual(t, ctx.TableFilters(), map[string]any{"active": true})
			projects = []filament.Record{{Key: "p7", Attributes: data}}

			return nil, nil
		}))
	clear := actions.NewAction("clear").AccessTableFilters(true).AccessTableFilters(false).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			if ctx.TableFilters() != nil {
				t.Errorf("got filters %v after opting out", ctx.TableFilters())
			}
			projects = nil

			return "cleared", nil
		}))
	table := tables.NewTable().Key("projects").Columns(tables.NewTextColumn("name")).
		Filters([]filament.ListFilter{filters.NewFilter("active")}).
		Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
			if options.Filters["active"] != true {
				return nil, nil
			}

			return projects, nil
		}).
		ToolbarActions(actions.NewAction("removed")).ToolbarActions().PushToolbarActions(clear).
		HeaderActions(actions.NewAction("old")).HeaderActions(actions.NewAction("help")).
		PushHeaderActions(actions.NewActionGroup("tools").Actions([]filament.Component{create}))
	client := newPage(t, table)
	filamenttest.Page(t, client, editPage).FilterTable("active").
		AssertActionDoesNotExist(filamenttest.NewTestAction("removed").Table()).
		AssertActionDoesNotExist(filamenttest.NewTestAction("old").Table()).
		AssertActionExists(filamenttest.NewTestAction("help").Table()).
		CallAction(filamenttest.NewTestAction("create").Table(), map[string]any{"name": "Oak"}).
		AssertActionOutcome("success").AssertTableColumnStateSet("name", "Oak", "p7").
		CallAction(filamenttest.NewTestAction("clear").Table(), nil, map[string]any{"tableFilters": map[string]any{"active": false}}).
		AssertCountTableRecords(0).Response.AssertJSONPath("result", "cleared")
}

func TestPageHelpersCallGroupedBulkActionsOnRecordsSelectedAcrossPages(t *testing.T) {
	archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, record *project) (int64, error) {
		if err := auth.Allow(record.ID != 2 && record.ID != 4); err != nil {
			return 0, err
		}

		return record.ID, model.Update(ctx, record, db.Values{"status": "archived"})
	})
	review := actions.NewAction("review").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (int64, error) {
		record, err := ctx.Subject[project]()
		if err != nil {
			return 0, err
		}

		return record.ID, nil
	}))
	table := tables.NewTable().Columns(tables.NewTextColumn("status").Searchable(true).SearchableIsIndividual(true)).
		RecordActions(review).
		ToolbarActions(actions.NewActionGroup("bulk").Actions([]filament.Component{actions.NewBulkAction(archive)}))
	projects := filament.NewResource[project]().Table(table).Actions(archive).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("status")}).Paginated(2))
	page := filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable(), projects.GetTable().Key("other")))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 1})
	for index, status := range []string{"open", "open", "open", "open", "closed"} {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), Status: status}); err != nil {
			t.Fatal(err)
		}
	}

	action := filamenttest.NewTestAction("archive").Table().Bulk()
	testPage := filamenttest.Page(t, client, editPage).Table("projects").
		AssertActionExists(action).AssertActionHidden(action).AssertActionDoesNotExist("archive").
		FilterTable("status", "open").SearchTable("op").NextTablePage().SelectTableRecords(3).
		SearchTableColumns(map[string]string{"status": "en"}).AssertActionHidden(action).
		SelectTableRecords(1, 2).
		NextTablePage().SelectTableRecords([]int{4}).
		CallAction(filamenttest.NewTestAction("review").Table(&project{ID: 3})).AssertActionOutcome("success")
	testPage.Response.AssertJSONPath("result", 3)
	testPage.AssertActionVisible(action).CallAction(action).AssertActionOutcome("partialSuccess").
		AssertNotified("1 of 3 records completed. Review the results by record before continuing.").
		AssertActionHidden(action).AssertCountTableRecords(3).AssertCanSeeTableRecords(4)
	testPage.Response.AssertJSONCount("result.bulkResults", 3)
	testPage.PreviousTablePage().SelectTableRecords(3).CallAction(action).AssertActionOutcome("success")
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "status": "archived"}).
		AssertDatabaseHas("projects", db.Values{"id": 3, "status": "archived"}).
		AssertDatabaseHas("projects", db.Values{"id": 4, "status": "open"})
}

type bulkFeedbackTranslations struct{}

func (bulkFeedbackTranslations) Register(app *laravel.Registrar) error {
	app.Translations(fstest.MapFS{
		"fr.json": {Data: []byte(`{
			"filament-tables::table.bulk_actions.feedback.incomplete": "{0} Aucun|{1} Un échec|[2,*] :completed sur :count",
			"filament-tables::table.bulk_actions.feedback.unknown": "Inconnu :completed|:count"
		}`)},
		"ar-EG.json": {Data: []byte(`{
			"filament-tables::table.bulk_actions.feedback.incomplete": "لا سجلات|سجل واحد|اكتمل :Completed من :COUNT|سجلات|سجلًا|سجل"
		}`)},
	})

	return nil
}

func TestPageHelpersChooseBulkFeedbackUsingTheTranslationLocaleAndTotal(t *testing.T) {
	t.Setenv("APP_FALLBACK_LOCALE", "ar-EG")
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	archive := actions.NewAction("archive").RecordHandler(func(_ context.Context, record *project) (int64, error) {
		if record.ID == 3 {
			return 0, errors.New("lost the archive service response")
		}

		return record.ID, auth.Allow(record.ID != 2)
	})
	projects := filament.NewResource[project]().Actions(archive).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).ToolbarActions(actions.NewBulkAction(archive)))
	page := filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable()))
	panel := filament.NewPanel("admin").Middleware(locale).Resources(projects).Pages(page)
	client := newClient(t, panel, bulkFeedbackTranslations{}).ActingAs(&projectUser{ID: 1})
	for id := int64(1); id <= 3; id++ {
		if err := model.Create(client.Context(), &project{ID: id}); err != nil {
			t.Fatal(err)
		}
	}

	action := filamenttest.NewTestAction("archive").Table().Bulk()
	for _, test := range []struct {
		locale           string
		records          []int
		outcome, message string
	}{
		{"fr", []int{2}, "failure", "Un échec"},
		{"fr", []int{1, 2}, "partialSuccess", "1 sur 2"},
		{"fr", []int{3}, "unknown", "Inconnu :completed|:count"},
		{"de", []int{1, 2}, "partialSuccess", "اكتمل 1 من 2"},
	} {
		filamenttest.Page(t, client.WithHeader("X-Locale", test.locale), editPage).
			SelectTableRecords(test.records).CallAction(action).AssertActionOutcome(test.outcome).AssertNotified(test.message)
	}
}

func TestPageHelpersRequireAVisibleBulkActionTriggerToSelectTableRecords(t *testing.T) {
	rename := actions.NewAction("rename").Handler(renameProject)
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).ToolbarActions(
		actions.NewBulkAction(rename).Hidden(true),
		actions.NewActionGroup("hidden").Hidden(true).Actions([]filament.Component{actions.NewBulkAction(rename)}),
		actions.NewActionGroup("dialogs").Actions([]filament.Component{
			actions.NewBulkAction(rename).RequiresConfirmation(true).HiddenTrigger(true),
		}),
		actions.NewAction("visit").URL("/projects"),
	)
	projects := filament.NewResource[project]().Table(table).Actions(rename)
	page := filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 1})
	filamenttest.Page(t, client, editPage).
		AssertActionHidden(filamenttest.NewTestAction("projects.toolbarActions.rename").Table().Bulk()).
		AssertActionDoesNotExist(filamenttest.NewTestAction("visit").Table().Bulk())
	assertTableFailure(t, client, editPage, "no visible bulk action", func(page *filamenttest.TestPage) {
		page.SelectTableRecords(1)
	})
}

func TestPageHelpersSubmitABulkActionDialogAndRefreshTheSelectedTable(t *testing.T) {
	for name, keep := range map[string]bool{"retain selection": true, "clear selection": false} {
		t.Run(name, func(t *testing.T) {
			rename := actions.NewAction("rename").Handler(renameProject)
			bulk := actions.NewBulkAction(rename).Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
				Label(func(ctx *filament.Context) (string, error) { return "Rename " + ctx.String("/note"), nil }).
				Modal(func(modal *filament.Modal) { modal.CloseAfterSubmit(false) }).
				DeselectRecordsAfterCompletion(!keep)
			projects := filament.NewResource[project]().Actions(rename).
				Table(tables.NewTable().Columns(tables.NewTextColumn("name")).ToolbarActions(bulk))
			form := forms.NewForm("edit").Schema([]filament.Component{forms.NewTextInput("note"), projects.GetTable()})
			page := filament.NewPage("edit").Content(filament.NewSchema(form))
			client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 1, Editor: true})
			for id := int64(1); id <= 2; id++ {
				if err := model.Create(client.Context(), &project{ID: id, Name: "Draft"}); err != nil {
					t.Fatal(err)
				}
			}

			action := filamenttest.NewTestAction("rename").Table().Bulk()
			testPage := filamenttest.Page(t, client, editPage).FillForm(map[string]any{"note": "Draft"}).
				SelectTableRecords(2).SelectTableRecords([]int{}).AssertActionHidden(action).
				SelectTableRecords(&project{ID: 1}).
				CallAction(action).AssertHasActionErrors("name").AssertActionMounted(action).
				FillForm(map[string]any{"name": "Launch"}).CallMountedAction().AssertActionOutcome("success")
			if keep {
				testPage.AssertActionMounted(action).UnmountAction().AssertActionVisible(action)
			} else {
				testPage.AssertActionNotMounted().AssertActionHidden(action)
			}
			testPage.AssertSchemaStateSet(map[string]any{"note": "Draft"}).AssertActionHasLabel(action, "Rename Draft").
				AssertTableColumnStateSet("name", "Launch", 1).AssertTableColumnStateSet("name", "Draft", 2).
				SelectTableRecords().AssertActionHidden(action)
		})
	}
}

func tenantTableClient(t *testing.T, table *tables.Table, index *filament.Page) *laraveltest.Client {
	t.Helper()

	projects := filament.NewResource[tenantProject]().Slug("projects").Table(table).
		Pages(map[string]*filament.Page{"index": index})
	catalogue := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).
		Table(tables.NewTable().Columns(tables.NewTextColumn("sponsor_id"))).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects, catalogue)
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}

	return client
}

func assertTableFailure(t *testing.T, client *laraveltest.Client, path, message string, check func(*filamenttest.TestPage)) {
	t.Helper()

	failing := &stopping{TB: t}
	var group sync.WaitGroup
	group.Go(func() { check(filamenttest.Page(failing, client, path)) })
	group.Wait()
	if len(failing.failures) != 1 || !strings.Contains(failing.failures[0], message) {
		t.Fatalf("got failures %q, want one containing %q", failing.failures, message)
	}
}
