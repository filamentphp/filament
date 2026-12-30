package filament_test

import (
	"context"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

func TestTableHeaderSettingsResolveForTheCurrentFormAndCanBeRemoved(t *testing.T) {
	filled := filament.State("name").IsFilled()
	table := tables.NewTable().Key("tasks").Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
		Heading(filament.When(filled, "Assigned tasks", "All tasks")).
		HeadingLevel(filament.When(filled, filament.HeadingLevelH3, filament.HeadingLevelH2)).
		Description(func(ctx *filament.Context) (filament.HTMLString, error) {
			return filament.HTMLString("<strong>" + ctx.String("name") + "</strong>"), nil
		}).
		HeaderActionsPosition(func(*filament.Context) (filament.HeaderActionsPosition, error) {
			return filament.HeaderActionsPositionBottom, nil
		}).ToolbarActions(actions.NewAction("refresh")).HeaderActions(actions.NewAction("create"))
	removed := func(*filament.Context) (string, error) { panic("removed setting evaluated") }
	other := tables.NewTable().Key("other").Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
		Heading(removed).WithoutHeading().Description(removed).WithoutDescription().
		HeaderActionsPosition(filament.HeaderActionsPositionBottom).WithoutHeaderActionsPosition().
		HeaderActions(actions.NewAction("removed")).HeaderActions()
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("name").Default("Ada"), table}), other)
	const task = "page.schema.0.schema.1."
	client.Get(editPage).AssertOK().
		AssertProp(task+"props.heading", "Assigned tasks").AssertProp(task+"props.headingLevel", "h3").
		AssertProp(task+"expressions.heading.if.0.filled.state", "name").AssertProp(task+"expressions.headingLevel.if.1.value", "h3").
		AssertProp(task+"props.description.html", "<strong>Ada</strong>").AssertProp(task+"props.headerActionsPosition", "bottom").
		AssertProp(task+"schema.0.props.slot", "emptyState").AssertProp(task+"schema.1.props.slot", "headerActions").
		AssertProp(task+"schema.2.props.slot", "toolbarActions").AssertPropCount("page.schema.1.schema", 1).
		AssertPropMissing("page.schema.1.props.heading").AssertPropMissing("page.schema.1.props.description").
		AssertPropMissing("page.schema.1.props.headingLevel").AssertPropMissing("page.schema.1.props.headerActionsPosition")
	request := call("form.tasks", "getRecords", nil, map[string]any{"name": "Lin"})
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.heading", "Assigned tasks").
		AssertJSONPath("result.headingLevel", "h3").AssertJSONPath("result.description.plain", "Lin")
}

func TestTableHeaderAndFooterReplaceWholeAreasAndResolveInTheTableScope(t *testing.T) {
	removed := func(*filament.Context) (string, error) { panic("replaced area evaluated") }
	table := func(key string) *tables.Table {
		return tables.NewTable().Key(key).Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
			Header(removed).Footer(removed)
	}
	tasks := table("tasks").StatePath("tasks").
		Header(func(ctx *filament.Context) (*filament.Schema, error) {
			return filament.NewSchema(
				tables.NewToolbar(tables.NewSearch().Grow(false), tables.NewSorting(), tables.NewGrouping()).AlignEnd(),
				tables.NewToolbar(tables.NewColumnManager(), tables.NewFilterIndicators(), tables.NewSelectionIndicator()).VerticallyAlignCenter(),
				schemas.NewText(ctx.String("team")),
			), nil
		}).
		Footer(func(ctx *filament.Context) (string, error) { return ctx.String("team"), nil }).
		ToolbarActions(actions.NewAction("refresh")).HeaderActions(actions.NewAction("create"))
	client := newPage(t,
		forms.NewForm("form").Schema(filament.NewSchema(forms.NewTextInput("team").Default("Oak"), tasks)),
		table("hidden").Header(filament.NewSchema()).Footer([]filament.Component{}),
		table("default").WithoutHeader().WithoutFooter(),
	)
	const slots = "page.schema.0.schema.1.schema."
	client.Get(editPage).AssertOK().
		AssertProp(slots+"0.props.slot", "emptyState").AssertProp(slots+"1.props.slot", "headerActions").
		AssertProp(slots+"2.props.slot", "toolbarActions").AssertProp(slots+"3.props.slot", "header").
		AssertProp(slots+"3.schema.0.type", "table-toolbar").AssertProp(slots+"3.schema.0.props.alignment", "end").
		AssertProp(slots+"3.schema.0.schema.0.type", "table-search").AssertProp(slots+"3.schema.0.schema.0.grow", false).
		AssertProp(slots+"3.schema.0.schema.1.type", "table-sorting").AssertProp(slots+"3.schema.0.schema.2.type", "table-grouping").
		AssertProp(slots+"3.schema.1.type", "table-toolbar").AssertProp(slots+"3.schema.1.props.verticalAlignment", "center").
		AssertProp(slots+"3.schema.1.schema.0.type", "table-column-manager").AssertProp(slots+"3.schema.1.schema.1.type", "table-filter-indicators").
		AssertProp(slots+"3.schema.1.schema.2.type", "table-selection-indicator").AssertProp(slots+"3.schema.2.props.content", "Oak").
		AssertProp(slots+"4.props.slot", "footer").AssertProp(slots+"4.schema.0.props.content", "Oak").
		AssertProp("page.schema.1.schema.1.props.slot", "header").AssertProp("page.schema.1.schema.2.props.slot", "footer").
		AssertPropCount("page.schema.2.schema", 1)
}

func TestTableHeaderAndFooterRejectFieldsBoundToTheSurroundingForm(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
		Header(filament.NewSchema(tables.NewToolbar(forms.NewTextInput("note"))))
	form := forms.NewForm("edit").Schema(filament.NewSchema(table))
	page := filament.NewPage("edit").Content(filament.NewSchema(form))
	if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), "cannot contain fields bound to the surrounding form") {
		t.Fatalf("got %v, want a startup error for a field in the header", err)
	}
	table.WithoutHeader().Footer(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{forms.NewTextInput("note")}, nil
	})
	newPage(t, form).Get(editPage).AssertInternalServerError()
}

func TestTableHeaderAndFooterDispatchNestedActionsWithTheOwningTableFilters(t *testing.T) {
	reviewed := false
	review := actions.NewAction("review").AccessTableFilters(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (map[string]any, error) {
			reviewed = true

			return ctx.TableFilters(), nil
		}))
	create := actions.NewAction("create").AccessTableFilters(true).
		Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (string, error) {
			assertJSONEqual(t, ctx.TableFilters(), map[string]any{"active": true})

			return data["name"], nil
		}))
	projects := tables.NewTable().Key("projects").Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
		HeaderActions(actions.NewAction("archive")).Header(filament.NewSchema(tables.NewHeaderActions()))
	table := tables.NewTable().Key("tasks").Columns(tables.NewTextColumn("name")).
		Filters([]filament.ListFilter{filters.NewFilter("active")}).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
		HeaderActions(actions.NewAction("unplaced")).
		Header(func(*filament.Context) ([]filament.Component, error) {
			if reviewed {
				return []filament.Component{actions.NewAction("publish")}, nil
			}

			return []filament.Component{projects, tables.NewToolbar(review).Key("row")}, nil
		}).
		Footer(filament.NewSchema(tables.NewToolbar(actions.NewActionGroup("tools").Actions([]filament.Component{create}))))
	client := newPage(t, table)
	page := filamenttest.Page(t, client, editPage).
		Table("tasks.header.projects").AssertActionExists(filamenttest.NewTestAction("archive").Table()).
		Table("tasks").FilterTable("active")
	page.AssertActionDoesNotExist(filamenttest.NewTestAction("unplaced").Table()).
		AssertActionDoesNotExist(filamenttest.NewTestAction("archive").Table())
	request := call("tasks.header.row.review", "action", nil, nil)
	request["table"] = map[string]any{"component": "other"}
	client.PostJSON(methodsURL, request).AssertNotFound()
	page.CallAction(filamenttest.NewTestAction("review").Table()).Response.AssertJSONPath("result.active", true)
	page.AssertActionDoesNotExist(filamenttest.NewTestAction("review").Table()).AssertActionExists(filamenttest.NewTestAction("publish").Table())
	page.CallAction(filamenttest.NewTestAction("create").Table(), map[string]any{"name": "Oak"}).
		AssertActionOutcome("success").Response.AssertJSONPath("result.result", "Oak")
}

func TestTableHeaderFilterAccessRejectsRowAndSelectionContextsWithoutLoadingRecords(t *testing.T) {
	inspect := actions.NewAction("inspect").AccessTableFilters(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (map[string]any, error) {
			return ctx.TableFilters(), nil
		}))
	table := tables.NewTable().Key("tasks").Columns(tables.NewTextColumn("name")).
		Filters([]filament.ListFilter{filters.NewFilter("active").Default(true)}).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			panic("reading filters loaded records")
		}).HeaderActions(inspect)
	client := newPage(t, table, inspect)
	request := call("tasks.headerActions.inspect", "action", nil, nil)
	client.PostJSON(methodsURL, request).AssertNotFound()
	for _, key := range []string{"key", "selection"} {
		request["table"] = map[string]any{"component": "tasks", key: nil}
		client.PostJSON(methodsURL, request).AssertNotFound()
	}
	request["table"] = map[string]any{"component": "tasks"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.active", true)
	request["component"] = "inspect"
	client.PostJSON(methodsURL, request).AssertNotFound()
}

func TestTableHeaderOnlyEnablesSelectionForResolvedBulkActions(t *testing.T) {
	archive := actions.NewAction("archive").RecordHandler(func(_ context.Context, record *project) (int64, error) {
		return record.ID, nil
	})
	refresh := actions.NewAction("refresh").AccessTableFilters(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (map[string]any, error) {
			return ctx.TableFilters(), nil
		}))
	projects := filament.NewResource[project]().Actions(archive).Table(tables.NewTable().Columns(tables.NewTextColumn("name")).
		ToolbarActions(refresh))
	bulk := actions.NewActionGroup("tools").Actions(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{actions.NewBulkAction(archive)}, nil
	})
	footer := filament.NewSchema(tables.NewToolbar(tables.NewSelectionIndicator(), bulk))
	page := filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable().Footer(footer), projects.GetTable().Key("other")))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak"}); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.selectable", true).
		AssertPropMissing("page.schema.1.props.records.0.selectable")
	filamenttest.Page(t, client, editPage).Table("projects").SelectTableRecords(1).
		CallAction(filamenttest.NewTestAction("refresh").Table()).AssertActionOutcome("success").
		CallAction(filamenttest.NewTestAction("archive").Table().Bulk()).AssertActionOutcome("success").
		Response.AssertJSONCount("result.bulkResults", 1)
}
