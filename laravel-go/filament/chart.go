package filament

import (
	"errors"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Chart displays Chart.js data in a page or form. LazyLoaded and Poll target
// only the plot, leaving the heading and empty-state actions mounted.
type Chart struct {
	ComponentBase[*Chart]

	plotSchema  *Schema
	chartType   Prop[string]
	heading     any // Prop[string] or Prop[HTMLString]
	description any
	collapsible Prop[bool]
	color       Prop[Color]
	maxHeight   Prop[string]
	data        Prop[map[string]any]
	options     chartSetting[map[string]any]
	assistive   chartSetting[any]
	empty       chartSetting[bool]

	filterOptions        *Prop[[]SelectOption]
	defaultFilter        Prop[string]
	filtersSchema        *Prop[[]Component]
	deferredFilters      Prop[bool]
	filtersTriggerAction func(*Context, *Action) (*Action, error)
}

// serverText is plain text or HTML, fixed or read by a callback.
type serverText interface {
	string | HTMLString | func(ctx *Context) (string, error) | func(ctx *Context) (HTMLString, error)
}

// NewChart returns a chart of the given type, such as "line" or "bar".
func NewChart[V string | func(ctx *Context) (string, error)](chartType V) *Chart {
	chart := &Chart{chartType: NewProp[string](chartType), color: fixed(ColorPrimary)}
	chart.ComponentBase = NewLeafComponentBase(chart, "a chart", "emptyState")
	chart.fieldRestriction = errors.New("filament: a chart's empty state cannot contain fields bound to the surrounding form")
	plot := &chartPlot{chart: chart}
	plot.ComponentBase = NewLeafComponentBase(plot, "a chart plot")
	chart.plotSchema = NewSchema(plot)

	return chart
}

// Heading sets the chart heading.
func (c *Chart) Heading[V serverText](heading V) *Chart {
	c.heading = chartTextProp(heading)

	return c
}

// WithoutHeading removes the heading and any key inferred from it.
func (c *Chart) WithoutHeading() *Chart {
	c.heading = nil

	return c
}

// Description sets the text below the heading.
func (c *Chart) Description[V serverText](description V) *Chart {
	c.description = chartTextProp(description)

	return c
}

// WithoutDescription removes the text below the heading.
func (c *Chart) WithoutDescription() *Chart {
	c.description = nil

	return c
}

// Collapsible allows the user to hide and reveal the plot.
func (c *Chart) Collapsible[V bool | func(ctx *Context) (bool, error)](condition V) *Chart {
	c.collapsible = NewProp[bool](condition)

	return c
}

// Color sets the default dataset color, initially ColorPrimary.
func (c *Chart) Color[V Color | func(ctx *Context) (Color, error)](color V) *Chart {
	c.color = NewProp[Color](color)

	return c
}

// MaxHeight limits the plot's height.
func (c *Chart) MaxHeight[V string | func(ctx *Context) (string, error)](height V) *Chart {
	c.maxHeight = NewProp[string](height)

	return c
}

// WithoutMaxHeight removes the plot's height limit.
func (c *Chart) WithoutMaxHeight() *Chart {
	c.maxHeight = Prop[string]{}

	return c
}

// Data supplies the Chart.js data object once per plot render. Authorize
// each read, including lazy loads and refreshes, independently of form state.
func (c *Chart) Data[V map[string]any | func(ctx *Context) (map[string]any, error)](data V) *Chart {
	c.data = chartProp[map[string]any](data)

	return c
}

// Options sets JSON Chart.js options. A callback may also read the plot's data.
func (c *Chart) Options[V map[string]any | func(ctx *Context) (map[string]any, error) | func(ctx *Context, data map[string]any) (map[string]any, error)](options V) *Chart {
	c.options = newChartSetting[map[string]any](options)

	return c
}

// WithoutOptions restores the default plot options.
func (c *Chart) WithoutOptions() *Chart {
	c.options = nil

	return c
}

// ChartAssistiveContent replaces the list of values for screen readers with
// plain text or HTML. A callback may also read the plot's data.
func (c *Chart) ChartAssistiveContent[V serverText | func(ctx *Context, data map[string]any) (string, error) | func(ctx *Context, data map[string]any) (HTMLString, error)](content V) *Chart {
	switch any(content).(type) {
	case HTMLString, func(*Context) (HTMLString, error), func(*Context, map[string]any) (HTMLString, error):
		c.assistive = chartSummary[HTMLString](content)
	default:
		c.assistive = chartSummary[string](content)
	}

	return c
}

// WithoutChartAssistiveContent restores the list of values for screen readers.
func (c *Chart) WithoutChartAssistiveContent() *Chart {
	c.assistive = nil

	return c
}

// Empty decides whether to show the empty state instead of the plot.
func (c *Chart) Empty[V bool | func(ctx *Context) (bool, error) | func(ctx *Context, data map[string]any) (bool, error)](condition V) *Chart {
	c.empty = newChartSetting[bool](condition)

	return c
}

// WithoutEmptyCondition shows the empty state only when Data returns an empty map.
func (c *Chart) WithoutEmptyCondition() *Chart {
	c.empty = nil

	return c
}

// EmptyState takes a [Component] or a func(*Context, *EmptyState) (Component, error)
// that customizes the default empty state or returns a replacement.
func (c *Chart) EmptyState(state any) *Chart {
	switch value := state.(type) {
	case Component:
		if nilResourceDefinition(value) {
			panic("filament: EmptyState takes a component, not nil")
		}

		return c.Slot("emptyState", []Component{value})
	case func(*Context, *EmptyState) (Component, error):
		if value == nil {
			panic("filament: EmptyState takes a callback, not nil")
		}

		return c.Slot("emptyState", func(ctx *Context) ([]Component, error) {
			state := NewEmptyState(chartEmptyHeading(ctx)).Icon("schemas::chart.empty-state").IconColor(ColorGray).Contained(false)
			component, err := value(c.childContext(ctx), state)
			if err != nil {
				return nil, err
			}
			if nilResourceDefinition(component) {
				component = state
			}

			return []Component{component}, nil
		})
	default:
		panic("filament: EmptyState takes a Component or a func(*Context, *EmptyState) (Component, error)")
	}
}

// WithoutEmptyState restores the default empty state.
func (c *Chart) WithoutEmptyState() *Chart {
	c.withoutSlot("emptyState")

	return c
}

// GetKey infers a key from a fixed plain heading and state path when the
// chart needs one or its data is a callback, which can read page state.
func (c *Chart) GetKey() string {
	if c.key != "" || !c.needsKey() && !c.data.hasCallback() {
		return c.key
	}
	heading, _ := c.heading.(Prop[string])

	return c.headingKey(heading, "chart")
}

// Validate checks that the chart can address its plot and slots.
func (c *Chart) Validate() error {
	if c.needsKey() && strings.TrimSpace(c.GetKey()) == "" {
		return errors.Join(errors.New("a chart needs Key() or a fixed heading"), c.ComponentBase.Validate())
	}

	return c.ComponentBase.Validate()
}

// Node returns the chart's type.
func (c *Chart) Node() Node { return Node{Type: "chart"} }

// Render returns the frame independently of the plot's loading state.
func (c *Chart) Render(ctx *Context) (Node, error) {
	props := map[string]any{
		"heading": c.heading, "description": c.description, "collapsible": c.collapsible,
	}
	if err := c.addFilterProps(ctx, props); err != nil {
		return Node{}, err
	}

	return Node{Type: "chart", Props: props}, nil
}

func (c *Chart) componentBase() *componentSettings {
	// Keep empty-state actions outside the read-only refresh target.
	settings := *c.ComponentBase.componentBase()
	settings.key = c.GetKey()
	settings.schema = fixed(c.plotSchema)
	settings.lazyLoaded = Prop[bool]{}
	settings.pollingInterval = Prop[*time.Duration]{}

	return &settings
}

// The plot and empty-state slot are children, but their settings belong to the chart.
func (c *Chart) childContext(ctx *Context) *Context {
	if c.statePath != "" {
		ctx.where.container, _ = relativeScope(ctx.where.container, nil, "../")
	}

	return ctx
}

func chartTextProp[V serverText](value V) any {
	prop := TextContentProp(value)
	if text, ok := prop.(Prop[string]); ok {
		return MapProp(text, wire.TextOrNull)
	}

	return prop
}
