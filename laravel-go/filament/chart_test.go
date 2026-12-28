package filament_test

import (
	"fmt"
	"html"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestChartReadsOneSnapshotInTheChartsScopeAndIsolatesEachCallback(t *testing.T) {
	visible, reads, summaries := true, 0, 0
	chart := schemas.NewChart(func(ctx *filament.Context) (string, error) { return ctx.String("kind"), nil }).
		Heading("Sales").StatePath("report").Visible(func(*filament.Context) (bool, error) { return visible, nil }).
		LazyLoaded(func(ctx *filament.Context) (bool, error) { return ctx.String("kind") == "line", nil }).
		LazyLoadingPlaceholder(func(ctx *filament.Context) (filament.HTMLString, error) {
			return filament.HTMLString("<span>" + html.EscapeString(ctx.String("kind")) + "</span>"), nil
		}).
		Poll(func(ctx *filament.Context) (*time.Duration, error) {
			if ctx.String("kind") == "line" {
				return new(time.Minute), nil
			}

			return nil, nil
		}).
		Data(func(*filament.Context) (map[string]any, error) {
			reads++

			return map[string]any{"datasets": []map[string]any{{"data": []int{reads}}}}, nil
		}).
		Empty(func(ctx *filament.Context, data map[string]any) (bool, error) {
			ctx.Set("kind", "bar")
			values := data["datasets"].([]map[string]any)[0]["data"].([]int)
			empty := values[0] > 1
			values[0] = 100

			return empty, nil
		}).
		EmptyState(func(ctx *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
			state.Description("Try another " + ctx.String("kind") + " chart.")

			return nil, nil
		}).
		ChartAssistiveContent(func(_ *filament.Context, data map[string]any) (filament.HTMLString, error) {
			summaries++
			values := data["datasets"].([]map[string]any)[0]["data"].([]int)
			text := fmt.Sprintf("Sold <strong>%d</strong>", values[0])
			values[0] = 200

			return filament.HTMLString(text), nil
		}).
		Options(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			values := data["datasets"].([]map[string]any)[0]["data"].([]int)

			return map[string]any{"scales": map[string]any{"y": map[string]int{"max": values[0] * 2}}}, nil
		})
	client := newPage(t, forms.NewForm("editor").Schema(filament.NewSchema(forms.NewTextInput("kind").Default("line"), chart)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.description", "Try another line chart.").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.icon", "schemas::chart.empty-state").
		AssertProp("page.schema.0.schema.1.schema.1.lazyLoaded.placeholder", "<span>line</span>")
	if reads != 0 {
		t.Fatalf("got %d reads before loading, want 0", reads)
	}

	const target = "editor.sales::report::chart.plot"
	draft := map[string]any{"kind": "line"}
	client.PostJSON(editPage, call("editor.sales::report::chart", "filament:refresh", nil, draft)).AssertNotFound()
	client.PostJSON(editPage, call(target, "filament:load", nil, draft)).AssertOK().
		AssertJSONPath("result.pollingInterval", 60000).
		AssertJSONPath("result.props.data.datasets.0.data.0", 1).
		AssertJSONPath("result.props.options.scales.y.max", 2).
		AssertJSONPath("result.props.placeholder", "<span>line</span>").
		AssertJSONPath("result.props.chartAssistiveContent.plain", "Sold 1")
	refresh := call(target, "filament:refresh", nil, draft)
	client.PostJSON(editPage, refresh).AssertOK().
		AssertJSONPath("result.props.emptyStateHeading", "No data to display").
		AssertJSONMissingPath("result.props.chartAssistiveContent")
	visible = false
	client.PostJSON(editPage, refresh).AssertNotFound()
	if reads != 2 || summaries != 1 {
		t.Fatalf("got %d reads and %d summaries, want 2 and 1", reads, summaries)
	}
}

func TestChartSettersReplaceCallbacksAndRestoreDefaults(t *testing.T) {
	unused := func(*filament.Context) (string, error) { panic("replaced setting evaluated") }
	unusedData := func(*filament.Context) (map[string]any, error) { panic("replaced setting evaluated") }
	values := []int{0}
	chart := schemas.NewChart("radar").Heading(unused).Heading(filament.HTMLString("<em>Visits</em>")).
		Description(unused).WithoutDescription().MaxHeight(unused).WithoutMaxHeight().Collapsible(true).Collapsible(false).
		LazyLoaded(true).LazyLoaded(false).Poll(time.Minute).WithoutPolling().
		LazyLoadingPlaceholder(filament.HTMLString("Loading")).WithoutLazyLoadingPlaceholder().
		Data(unusedData).Data(map[string]any{"datasets": []map[string]any{{"data": values}}}).
		Empty(true).WithoutEmptyCondition().EmptyState(schemas.NewText("Unused")).WithoutEmptyState().
		Options(unusedData).WithoutOptions().ChartAssistiveContent(unused).WithoutChartAssistiveContent()
	values[0] = 10
	newPage(t, chart,
		schemas.NewChart("bubble").Heading(unused).WithoutHeading().Empty(false).Options(map[string]any{}),
		schemas.NewChart("pie").Heading("").Description("").MaxHeight("").Empty(false).Options(func(*filament.Context) (map[string]any, error) { return nil, nil }),
	).Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.key").AssertPropMissing("page.schema.0.schema.0.key").
		AssertProp("page.schema.0.props.heading.plain", "Visits").AssertProp("page.schema.0.props.description", nil).
		AssertProp("page.schema.0.props.collapsible", false).AssertPropMissing("page.schema.0.schema.0.pollingInterval").
		AssertProp("page.schema.0.schema.0.props.data.datasets.0.data.0", 0).
		AssertPropMissing("page.schema.0.schema.0.props.placeholder").AssertProp("page.schema.0.schema.0.props.maxHeight", nil).
		AssertProp("page.schema.0.schema.0.props.options", nil).AssertProp("page.schema.0.schema.0.props.chartAssistiveContent", nil).
		AssertProp("page.schema.1.props.heading", nil).AssertProp("page.schema.1.schema.0.props.data", map[string]any{}).
		AssertProp("page.schema.1.schema.0.props.options", map[string]any{}).
		AssertProp("page.schema.2.props.heading", nil).AssertProp("page.schema.2.props.description", nil).
		AssertProp("page.schema.2.schema.0.props.maxHeight", nil).AssertProp("page.schema.2.schema.0.props.options", nil)
}

func TestChartValidatesKeysAndReadOnlyTargetsBeforeCallingSettings(t *testing.T) {
	heading := func(*filament.Context) (string, error) { panic("evaluated a dynamic heading") }
	for _, test := range []struct {
		component filament.Component
		problem   string
	}{
		{schemas.NewChart("bar").Heading(heading).LazyLoaded(true), "Key() or a fixed heading"},
		{schemas.NewChart("pie").Heading(filament.HTMLString("Orders")).Poll(time.Minute), "Key() or a fixed heading"},
		{schemas.NewChart("line").Heading("Orders").Poll(time.Microsecond), "whole milliseconds"},
		{forms.NewForm("editor").SubmitDirectly(true).Schema(filament.NewSchema(schemas.NewChart("line").Key("visits").Poll(time.Minute))), "polling requires"},
		{forms.NewForm("editor").Schema(filament.NewSchema(schemas.NewChart("line").Heading("Visits").EmptyState(forms.NewTextInput("note")))), "empty state cannot contain fields"},
	} {
		page := filament.NewPage("edit").Content(filament.NewSchema(test.component))
		if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), test.problem) {
			t.Errorf("got %v, want a startup error containing %q", err, test.problem)
		}
	}
	newPage(t, schemas.NewChart("unknown").Data(func(*filament.Context) (map[string]any, error) {
		panic("read data for an invalid chart")
	})).Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "unsupported chart type")
	})
}
