package filament_test

import (
	"errors"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestGridDefaultsYieldToExplicitColumnsAndResetsApplyInOrder(t *testing.T) {
	columns := filament.Columns{"@3xs": 1, "@7xl": 5, "!@2xl": 4}
	wide := filament.State("mode").Is("wide")
	client := newPage(t,
		schemas.NewGrid().Columns(columns),
		schemas.NewGrid().Schema(filament.NewSchema().Columns(columns)),
		schemas.NewGrid().Columns(2).Columns(columns),
		schemas.NewGrid().Columns(filament.WithoutBreakpoint("lg")).ColumnStart(2).ColumnStart(filament.WithoutBreakpoint("lg")),
		schemas.NewGrid().Columns(filament.Columns{"md": 2, "lg": 3}).Columns(filament.When(wide, 4, 1)).Columns(2).
			ColumnOrder(filament.When(wide, -1, 0)).ColumnOrder(filament.WithoutBreakpoint("lg")).
			ColumnSpan(2).ColumnSpan(filament.WithoutBreakpoint("lg")).ColumnSpanFull(),
		schemas.NewGrid().ColumnSpan(filament.ColumnSpan{Full: true}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schemaLayout.columns", columns).
		AssertProp("page.schema.1.schemaLayout.columns", columns).
		AssertProp("page.schema.2.schemaLayout.columns", filament.Columns{"lg": 2, "@3xs": 1, "@7xl": 5, "!@2xl": 4}).
		AssertPropMissing("page.schema.3.schemaLayout").AssertPropMissing("page.schema.3.columnStart").
		AssertProp("page.schema.4.schemaLayout.columns.0", filament.Columns{"md": 2}).
		AssertProp("page.schema.4.schemaLayout.columns.1.if.1.value", filament.Columns{"lg": 4}).
		AssertProp("page.schema.4.schemaLayout.columns.2", filament.Columns{"lg": 2}).
		AssertProp("page.schema.4.columnOrder.1.value", map[string]any{"lg": nil}).
		AssertProp("page.schema.4.columnSpan", map[string]string{"default": "full"}).
		AssertProp("page.schema.5.columnSpan", map[string]any{"default": 1, "lg": "full"})
}

func TestGridNullableBreakpointsClearEarlierValuesAndSkipReplacedCallbacks(t *testing.T) {
	wide := filament.State("mode").Is("wide")
	start := filament.When(wide, filament.NullableColumns{"md": new(2)}, filament.NullableColumns{"md": nil})
	unused := func(*filament.Context) (*int, error) { panic("replaced callback") }
	client := newPage(t, forms.NewForm("form").Columns(filament.ColumnCallbacks{"md": unused}).Columns(filament.Columns{"md": 3}).
		Schema([]filament.Component{
			forms.NewTextInput("mode").Default("wide").Live(true),
			forms.NewTextInput("name").ColumnStart(start).
				ColumnOrder(filament.Columns{"sm": 4}).ColumnOrder(filament.ColumnCallbacks{
				"sm": func(*filament.Context) (*int, error) { return nil, nil },
				"md": unused,
				"lg": func(*filament.Context) (*int, error) { return new(0), nil },
			}).ColumnOrder(filament.Columns{"md": -2}).
				ColumnSpan(filament.When(wide, filament.NullableColumnSpans{"xl": {Full: true}}, filament.NullableColumnSpans{"xl": nil})).
				ColumnSpan(filament.ColumnSpanCallbacks{"xl": func(*filament.Context) (*filament.ColumnSpan, error) { return nil, nil }}),
			schemas.NewGrid().Columns(3).Columns(func(*filament.Context) (filament.NullableColumns, error) {
				return filament.NullableColumns{"lg": nil, "@md": new(2)}, nil
			}).ColumnStart(2).ColumnStart(func(*filament.Context) (*int, error) { return nil, nil }),
		}))
	const field = "page.schema.0.schema.1."
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schemaLayout.columns.md", 3).
		AssertProp(field+"columnStart.0.if.1.value", filament.Columns{"md": 2}).
		AssertProp(field+"columnStart.0.if.2.value", map[string]any{"md": nil}).
		AssertProp(field+"columnOrder", filament.Columns{"md": -2, "lg": 0}).
		AssertProp(field+"columnSpan.0.if.1.value.xl", "full").
		AssertProp(field+"columnSpan.0.if.2.value", map[string]any{"xl": nil}).
		AssertProp(field+"columnSpan.1.value", map[string]any{"xl": nil}).
		AssertProp("page.schema.0.schema.2.schemaLayout.columns", filament.Columns{"@md": 2}).
		AssertPropMissing("page.schema.0.schema.2.columnStart")
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "narrow"})).AssertOK().AssertJSONMissingPath("schemaLayout")
}

func TestGridSpacingOverridesCanBeRemovedToInheritEachChildSchema(t *testing.T) {
	unused := func(*filament.Context) (bool, error) { panic("removed callback") }
	client := newPage(t, forms.NewForm("form").Gap(unused).WithoutGap().Dense(false).WithoutDense().Schema(filament.NewSchema(
		schemas.NewGroup(filament.NewSchema().Gap(false)).Gap(true).WithoutGap().Dense(unused).WithoutDense(),
		forms.NewRepeater("items").DefaultItems(1).Gap(false).WithoutGap().Dense(false).WithoutDense().
			Schema(filament.NewSchema(forms.NewTextInput("name")).Dense(true)),
	).Dense(true)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schemaLayout.gap", "compact").
		AssertProp("page.schema.0.schema.0.schemaLayout.gap", "none").
		AssertProp("page.schema.0.schema.1.schema.0.schemaLayout.gap", "compact")
}

func TestGridCallbacksReadSettledStateOnlyWhenRenderedAndCannotChangeOtherSettings(t *testing.T) {
	unused := func(*filament.Context) (int, error) { panic("unused grid setting") }
	unusedFlag := func(*filament.Context) (bool, error) { panic("unused flag") }
	wide := func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "wide", nil }
	calls := 0
	form := forms.NewForm("edit").GridContainer(true).ColumnStart(2).
		ColumnOrder(func(ctx *filament.Context) (int, error) {
			if ctx.String("address.mode") != "wide" {
				return 0, errors.New("form state not filled")
			}

			return -1, nil
		}).Columns(func(ctx *filament.Context) (int, error) { return len(ctx.String("address.mode")), nil }).
		Schema([]filament.Component{
			schemas.NewGrid().Hidden(true).Columns(unused).ColumnSpan(unused).ColumnStart(unused).ColumnOrder(unused).GridContainer(unusedFlag),
			schemas.NewGroup([]filament.Component{
				newCard().Columns(func(ctx *filament.Context) (filament.Columns, error) {
					calls++
					ctx.Set("mode", "changed")

					return filament.Columns{"md": 2}, nil
				}).Columns(func(ctx *filament.Context) (int, error) { return len(ctx.String("mode")), nil }).
					Gap(unusedFlag).Gap(func(*filament.Context) (*bool, error) { return nil, nil }).Dense(wide).
					GridContainer(unusedFlag).GridContainer(false).
					Schema(filament.NewSchema().Columns(unused).Gap(wide).Dense(unusedFlag)),
				newRating("score").ColumnSpan(func(*filament.Context) (filament.ColumnSpans, error) {
					return filament.ColumnSpans{"@xs": {Full: true}}, nil
				}).ColumnStart(3).ColumnOrder(-1).GridContainer(wide),
				actions.NewAction("preview").ColumnOrder(0).ColumnStart(2),
				forms.NewTextInput("mode").Default("wide"),
			}).StatePath("address"),
		})
	client := newPage(t, form)
	if calls != 0 {
		t.Fatalf("got %d startup calls, want 0", calls)
	}
	const group = "page.schema.0.schema.1.schema."
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schemaLayout.columns.lg", 4).
		AssertProp("page.schema.0.columnOrder.lg", -1).AssertProp("page.schema.0.columnStart.lg", 2).
		AssertProp("page.schema.0.gridContainer", true).
		AssertProp("page.schema.0.schema.0.hidden", true).
		AssertPropMissing(group+"0.gridContainer").
		AssertProp(group+"0.schemaLayout", map[string]any{"columns": filament.Columns{"md": 2, "lg": 4}, "gap": "compact"}).
		AssertProp(group+"1.columnSpan.@xs", "full").AssertProp(group+"1.gridContainer", true).
		AssertProp(group+"1.columnStart.lg", 3).AssertProp(group+"1.columnOrder.lg", -1).
		AssertProp(group+"2.columnOrder.lg", 0).AssertProp(group+"2.columnStart.lg", 2)
	if calls != 1 {
		t.Fatalf("got %d render calls, want 1", calls)
	}
}

func TestGridFormLayoutFollowsOnlyFullRendersAndUsesReloadedStateAfterSubmission(t *testing.T) {
	calls, placements := 0, 0
	client := newPage(t, forms.NewForm("form").GridContainer(func(ctx *filament.Context) (bool, error) {
		placements++

		return ctx.String("spacing") == "none", nil
	}).Schema(filament.NewSchema(
		forms.NewTextInput("spacing").Default("none").Live(true),
		forms.NewTextInput("name").Live(true).PartiallyRenderAfterStateUpdated(true),
	).Gap(func(ctx *filament.Context) (bool, error) {
		calls++

		return ctx.String("spacing") != "none", nil
	})).SubmitUsing(func(*filament.Context, map[string]any) error { return nil }))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schemaLayout.gap", "none").AssertProp("page.schema.0.gridContainer", true)
	state := map[string]any{"spacing": "normal", "name": "Ada"}
	client.PostJSON(methodsURL, update("name", state)).AssertOK().AssertJSONMissingPath("schemaLayout").AssertJSONMissingPath("gridPlacement").AssertJSONMissingPath("schema")
	response := client.PostJSON(methodsURL, update("spacing", state)).AssertOK().AssertJSONCount("schema", 2)
	for _, key := range []string{"schemaLayout", "gridPlacement"} {
		if value, sent := response.JSON[map[string]any]()[key]; !sent || value != nil {
			t.Fatalf("got %s %v (sent %t), want explicit null", key, value, sent)
		}
	}
	submit(client, state).AssertOK().AssertJSONPath("submitted.state.spacing", "none").
		AssertJSONMissingPath("submitted.gridPlacement").AssertJSONPath("gridPlacement.gridContainer", true).
		AssertJSONMissingPath("submitted.schemaLayout").AssertJSONPath("schemaLayout.gap", "none")
	if calls != 3 || placements != 3 {
		t.Fatalf("got %d layout and %d placement calls, want one each per full render (3)", calls, placements)
	}
}

func TestGridStaticAndBrowserOnlyFormLayoutsAreNotSentAgain(t *testing.T) {
	client := newPage(t, forms.NewForm("form").ColumnStart(2).Columns(filament.When(filament.State("mode").Is("wide"), 3, 1)).Dense(true).
		Schema(filament.NewSchema(forms.NewTextInput("mode").Live(true)).Columns(func(*filament.Context) (int, error) {
			panic("overridden callback")
		})))
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "wide"})).AssertOK().
		AssertJSONCount("schema", 1).AssertJSONMissingPath("schemaLayout").AssertJSONMissingPath("gridPlacement")
}

func TestGridFormLayoutUsesTheRefreshedEditState(t *testing.T) {
	project := manualProject{ID: "one", Summary: "Initial"}
	client := newPage(t, manualEditor(&project).Dense(func(ctx *filament.Context) (bool, error) {
		return ctx.String("summary") == "Published", nil
	}).ColumnOrder(-1).ColumnStart(2).ColumnSpan(func(ctx *filament.Context) (filament.ColumnSpan, error) {
		if ctx.String("summary") == "Published" {
			return filament.ColumnSpan{Full: true}, nil
		}

		return filament.ColumnSpan{Count: 1}, nil
	}).SubmitUsing(func(*filament.Context, manualProject) error { return nil }))
	page := client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schemaLayout")
	project.Summary = "Published"
	request := call("form", "filament:refreshForm", nil, page.Prop[map[string]any]("page.schema.0.props.state"))
	request["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("state.summary", "Published").AssertJSONPath("schemaLayout.gap", "compact").
		AssertJSONPath("gridPlacement.columnSpan.lg", "full").AssertJSONPath("gridPlacement.columnStart.lg", 2).AssertJSONPath("gridPlacement.columnOrder.lg", -1)
}

func TestGridModalFooterReferencesOnlyCopyStaticPlacement(t *testing.T) {
	calls := 0
	reset := actions.NewAction("reset").ParentForm("editor").ColumnStart(2).
		ColumnOrder(func(ctx *filament.Context) (int, error) {
			calls++
			if ctx.String("title") != "Draft" {
				return 0, errors.New("missing form state")
			}

			return -1, nil
		})
	modal := schemas.NewModal().Schema([]filament.Component{
		forms.NewForm("editor").Schema([]filament.Component{forms.NewTextInput("title").Default("Draft")}),
	}).FooterActions([]filament.Component{reset, actions.NewAction("preview").ParentForm("editor").ColumnSpanFull()})
	client := newPage(t, actions.NewAction("edit").Modal(modal))
	arguments := map[string]any{"surface": "modal", "key": "modal"}
	client.PostJSON(methodsURL, call("edit", "prepareSurface", arguments, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.1.schema.0.columnOrder.lg", -1).
		AssertJSONPath("result.schema.1.schema.0.props.action", "editor.modalFooter.reset").
		AssertJSONMissingPath("result.schema.1.schema.0.columnOrder").AssertJSONMissingPath("result.schema.1.schema.0.columnStart").
		AssertJSONPath("result.schema.1.schema.1.columnSpan.default", "full")
	if calls != 1 {
		t.Fatalf("got %d footer placement calls, want 1", calls)
	}
}

func TestGridEntryCallbacksReuseTheRenderedStateAndCollection(t *testing.T) {
	calls := 0
	client := newPage(t,
		infolists.NewTextEntry("name").State(func(*filament.Context) (any, error) {
			calls++
			return "Ada", nil
		}).ColumnSpan(func(ctx *filament.Context) (int, error) { return len(ctx.EntryState().(string)), nil }).
			GridContainer(func(ctx *filament.Context) (bool, error) { return ctx.EntryState() == "Ada", nil }),
		infolists.NewRepeatableEntry("people").State([]map[string]any{{"name": "Ada"}, {"name": "Grace"}}).
			ColumnOrder(func(ctx *filament.Context) (int, error) { return len(ctx.EntryState().([]map[string]any)), nil }).
			Columns(func(ctx *filament.Context) (int, error) {
				return len(ctx.EntryState().([]map[string]any)) + ctx.ItemIndex(), nil
			}).
			Schema([]filament.Component{infolists.NewTextEntry("name")}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.columnSpan", filament.Columns{"default": 1, "lg": 3}).
		AssertProp("page.schema.0.gridContainer", true).
		AssertProp("page.schema.1.columnOrder.lg", 2).
		AssertProp("page.schema.1.schema.1.schemaLayout.columns.lg", 3)
	if calls != 1 {
		t.Fatalf("got %d entry state calls, want 1", calls)
	}
}

func TestGridExpressionsAreScopedToEachItemAndCallbacksAreNeverTemplated(t *testing.T) {
	mode := filament.State("mode")
	client := newPage(t, forms.NewForm("edit").Schema([]filament.Component{
		forms.NewRepeater("fixed").DefaultItems(0).Schema([]filament.Component{schemas.NewGroup([]filament.Component{
			schemas.NewGrid().Schema([]filament.Component{forms.NewTextInput("mode")}).
				ColumnOrder(filament.When(mode.Is("wide"), -1, 0)).ColumnOrder(filament.Columns{"md": 2}).
				ColumnStart(filament.Switch(mode, filament.Columns{"lg": 1}, filament.Case("wide", filament.Columns{"@sm": 2}))).
				ColumnSpan(filament.When(mode.Is("wide"), 2, 1)),
		})}),
		forms.NewRepeater("dynamic").DefaultItems(1).Dense(func(ctx *filament.Context) (bool, error) { return ctx.ItemIndex() == 0, nil }).
			Schema(filament.NewSchema(forms.NewTextInput("mode").Default("wide")).
				Columns(func(ctx *filament.Context) (int, error) { return len(ctx.String("mode")), nil })),
		forms.NewRepeater("placement").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("city").ColumnOrder(func(*filament.Context) (int, error) { panic("template callback") }),
		}),
	}))
	const local = "page.schema.0.props.localItems."
	const grid = local + "schema.0.schema.0.schema.0.schema.0."
	client.Get(editPage).AssertOK().
		AssertProp(local+"fields.fixed.mode", "create").AssertProp(local+"fields.dynamic.mode", "server").AssertProp(local+"fields.placement.mode", "server").
		AssertProp("page.schema.0.schema.1.schema.0.schemaLayout", map[string]any{"columns": filament.Columns{"lg": 4}, "gap": "compact"}).
		AssertProp(grid+"columnOrder.0.if.0.eq.0.state", "fixed.__fi__.mode").
		AssertProp(grid+"columnOrder.0.if.1.value.lg", -1).AssertProp(grid+"columnOrder.1.md", 2).
		AssertProp(grid+"columnStart.0.switch.state", "fixed.__fi__.mode").
		AssertProp(grid+"columnStart.0.cases.0.1.value.@sm", 2).AssertProp(grid+"columnStart.0.otherwise.value.lg", 1).
		AssertProp(grid+"columnSpan.0.if.1.value", filament.Columns{"default": 1, "lg": 2})
}

func TestGridRejectsInvalidCallbackResultsWhenRendered(t *testing.T) {
	client := newPage(t, schemas.NewGrid().ColumnStart(func(*filament.Context) (int, error) { return 0, nil }))
	client.Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "columnStart")
	})
}

func TestGridRootAndHeaderLayoutsKeepExplicitHeadingLevels(t *testing.T) {
	page := filament.NewPage("edit").Header(filament.NewSchema(schemas.NewText("Header")).RootHeadingLevel(-1)).
		Content(filament.NewSchema(
			schemas.NewSection("Account"), schemas.NewCallout("Update"), schemas.NewEmptyState("Invoices"),
			schemas.NewSection("Account").HeadingLevel(schemas.HeadingLevelH2),
			schemas.NewCallout("Update").HeadingLevel(schemas.HeadingLevelH2),
			schemas.NewEmptyState("Invoices").HeadingLevel(schemas.HeadingLevelH2),
		).RootHeadingLevel(7).Columns(func(*filament.Context) (int, error) { return 3, nil }))
	client := newClient(t, filament.NewPanel("admin").Pages(page))
	client.Get(editPage).AssertOK().
		AssertProp("page.headerLayout.rootHeadingLevel", 1).
		AssertProp("page.schemaLayout.rootHeadingLevel", 7).AssertProp("page.schemaLayout.columns.lg", 3).
		AssertPropMissing("page.schema.0.props.headingLevel").AssertPropMissing("page.schema.1.props.headingLevel").AssertPropMissing("page.schema.2.props.headingLevel").
		AssertProp("page.schema.3.props.headingLevel", "h2").AssertProp("page.schema.4.props.headingLevel", "h2").AssertProp("page.schema.5.props.headingLevel", "h2")
}
