package filament

import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

func chartEmptyHeading(ctx *Context) string {
	return localization.Get(ctx, "filament-widgets::chart.empty.heading")
}

type chartPlot struct {
	ComponentBase[*chartPlot]
	chart *Chart
}

func (p *chartPlot) Node() Node { return Node{Type: "chart-plot"} }

func (p *chartPlot) Render(ctx *Context) (Node, error) {
	chart := p.chart
	ctx, err := p.withChartFilters(chart.childContext(ctx))
	if err != nil {
		return Node{}, err
	}
	chartType, err := chart.chartType.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	switch chartType {
	case "line", "bar", "pie", "doughnut", "scatter", "bubble", "radar", "polarArea":
	default:
		return Node{}, fmt.Errorf("filament: unsupported chart type %q", chartType)
	}

	data, err := chart.data.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	if data == nil {
		data = map[string]any{}
	}
	empty := len(data) == 0
	if chart.empty != nil {
		empty, err = chart.empty(ctx, data)
		if err != nil {
			return Node{}, err
		}
	}
	if empty {
		return Node{Type: "chart-plot", Props: map[string]any{"emptyStateHeading": chartEmptyHeading(ctx)}}, nil
	}

	content, err := chart.assistive.resolve(ctx, data)
	if err != nil {
		return Node{}, err
	}
	placeholder, err := chart.lazyLoadingPlaceholder.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	options, err := chart.options.resolve(ctx, data)
	if err != nil {
		return Node{}, err
	}
	color, err := ColorProp(ctx, chart.color, "chart")
	if err != nil {
		return Node{}, err
	}
	props := map[string]any{
		"chartType":             chartType,
		"data":                  data,
		"color":                 color,
		"maxHeight":             MapProp(chart.maxHeight, wire.TextOrNull),
		"options":               nil,
		"chartAssistiveContent": content,
	}
	if options != nil {
		props["options"] = options
	}
	if placeholder != nil {
		props["placeholder"] = string(*placeholder)
	}

	return Node{Type: "chart-plot", Props: props}, nil
}

func (p *chartPlot) componentBase() *componentSettings {
	settings := p.ComponentBase.componentBase()
	chart := p.chart
	if !chart.hasLazyLoadingConfiguration() && !chart.hasPollingConfiguration() {
		// The plot refreshes on its own when the filters or page state it reads change.
		if chart.GetKey() == "" || !chart.data.hasCallback() && !chart.hasFilters() {
			return settings
		}
		target := *settings
		target.key = "plot"

		return &target
	}

	target := *settings
	target.key = "plot"
	target.lazyLoaded = chartChildProp(chart, chart.lazyLoaded)
	target.lazyLoadingPlaceholder = chartChildProp(chart, chart.lazyLoadingPlaceholder)
	target.pollingInterval = chartChildProp(chart, chart.pollingInterval)

	return &target
}

func chartChildProp[T any](chart *Chart, setting Prop[T]) Prop[T] {
	if using := setting.using; using != nil && chart.statePath != "" {
		setting.using = func(ctx *Context) (T, error) { return using(chart.childContext(ctx)) }
	}

	return setting
}

type chartSetting[T any] func(ctx *Context, data map[string]any) (T, error)

func (s chartSetting[T]) resolve(ctx *Context, data map[string]any) (T, error) {
	if s == nil {
		var zero T

		return zero, nil
	}

	return s(ctx, data)
}

func newChartSetting[T any](value any) chartSetting[T] {
	if using, ok := value.(func(*Context, map[string]any) (T, error)); ok {
		if using == nil {
			panic("filament: a chart setting takes a callback, not nil")
		}

		return func(ctx *Context, data map[string]any) (T, error) {
			return using(ctx.Clone(), cloneValue(data).(map[string]any))
		}
	}
	prop := chartProp[T](value)

	return func(ctx *Context, _ map[string]any) (T, error) { return prop.Resolve(ctx) }
}

func chartProp[T any](value any) Prop[T] {
	if object, ok := value.(map[string]any); ok {
		value = cloneValue(object)
	}

	return NewProp[T](value)
}

func chartSummary[T string | HTMLString](value any) chartSetting[any] {
	setting := newChartSetting[T](value)

	return func(ctx *Context, data map[string]any) (any, error) { return setting(ctx, data) }
}
