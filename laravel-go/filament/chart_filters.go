package filament

import (
	"cmp"
	"context"
	"slices"
	"strings"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

// chartFilterValues are a chart's applied filters for one request: the
// choice and validated form values that callbacks read, then the form input
// and invalid defaults for the browser.
type chartFilterValues struct {
	filter  string
	filters map[string]any
	input   map[string]any
	drafts  map[string]any
	form    *filtersForm
}

type chartFiltersKey struct{}

// Filters adds a choice list beside the heading that filters the data, such
// as [][2]string{{"week", "Last week"}, {"month", "Last month"}}. Callbacks
// read the chosen value with [Context.ChartFilter].
func (c *Chart) Filters[V []SelectOption | [][2]string | func(ctx *Context) ([]SelectOption, error)](options V) *Chart {
	c.filterOptions = new(NewSelectOptionsProp(options))

	return c
}

// WithoutFilters removes the choice list.
func (c *Chart) WithoutFilters() *Chart {
	c.filterOptions = nil

	return c
}

// Filter sets the choice applied until the user picks another. A value that
// isn't one of the [Chart.Filters] options chooses none.
func (c *Chart) Filter[V string | func(ctx *Context) (string, error)](filter V) *Chart {
	c.defaultFilter = NewProp[string](filter)

	return c
}

// WithoutFilter removes the default choice, keeping the [Chart.Filters] options.
func (c *Chart) WithoutFilter() *Chart {
	c.defaultFilter = Prop[string]{}

	return c
}

// FiltersForm adds filter fields in a dropdown beside the heading. Callbacks
// read their validated values with [Context.ChartFilters].
func (c *Chart) FiltersForm[V []Component | func(ctx *Context) ([]Component, error)](components V) *Chart {
	c.filtersSchema = new(NewProp[[]Component](components))

	return c
}

// WithoutFiltersForm removes the filter fields.
func (c *Chart) WithoutFiltersForm() *Chart {
	c.filtersSchema = nil

	return c
}

// DeferFilters waits for the user to apply the filters form instead of
// applying every edit.
func (c *Chart) DeferFilters[V bool | func(ctx *Context) (bool, error)](condition V) *Chart {
	c.deferredFilters = NewProp[bool](condition)

	return c
}

// FiltersTriggerAction customizes the button that opens the filters form.
func (c *Chart) FiltersTriggerAction[V tableTriggerCustomizer](configure V) *Chart {
	if configure == nil {
		panic("filament: use WithoutFiltersTriggerAction to remove the callback")
	}
	c.filtersTriggerAction = tableTriggerCallback(configure)

	return c
}

// WithoutFiltersTriggerAction restores the default filter button.
func (c *Chart) WithoutFiltersTriggerAction() *Chart {
	c.filtersTriggerAction = nil

	return c
}

// Methods validates filters the user chooses before the browser applies them.
func (c *Chart) Methods() map[string]Method {
	if !c.hasFilters() {
		return nil
	}

	return map[string]Method{"applyFilters": NewMethod(c.applyFilters)}
}

// ChartFilter returns the chart's chosen [Chart.Filters] value in its data,
// options, empty and assistive content callbacks, or "" when none is chosen
// or elsewhere.
func (c *Context) ChartFilter() string {
	values, _ := c.Value(chartFiltersKey{}).(*chartFilterValues)
	if values == nil {
		return ""
	}

	return values.filter
}

// ChartFilters returns a copy of the validated values of the chart's
// [Chart.FiltersForm] in its data, options, empty and assistive content
// callbacks, or nil elsewhere.
func (c *Context) ChartFilters() map[string]any {
	values, _ := c.Value(chartFiltersKey{}).(*chartFilterValues)
	if values == nil {
		return nil
	}
	filters, _ := cloneValue(values.filters).(map[string]any)

	return filters
}

func (c *Chart) hasFilters() bool { return c.filterOptions != nil || c.filtersSchema != nil }

func (c *Chart) needsKey() bool { return c.hasFilters() || c.ComponentBase.needsKey() }

type chartFilterArguments struct {
	Filter  *string `json:"filter,omitzero"`
	Filters any     `json:"filters,omitzero"`
	Reset   bool    `json:"reset,omitzero"`
}

func (c *Chart) applyFilters(ctx *Context, arguments chartFilterArguments) (map[string]any, error) {
	if arguments.Filter != nil {
		if err := c.validateFilter(ctx, *arguments.Filter); err != nil {
			return nil, err
		}
	}
	form, err := c.filtersForm(ctx)
	if err != nil {
		return nil, err
	}

	if form != nil && arguments.Reset {
		input, _, drafts, err := form.resolveInitialInput(ctx, nil, nil)
		if err != nil {
			return nil, err
		}
		result := map[string]any{"filters": input}
		if len(drafts) > 0 {
			result["drafts"] = drafts
		}

		return result, nil
	}

	filters := map[string]any{}
	if arguments.Filters != nil {
		var ok bool
		if filters, ok = namedFilters(arguments.Filters); !ok {
			return nil, errInvalidFilters(ctx)
		}
	}
	if form != nil && arguments.Filters != nil {
		if _, err := form.validateApplied(ctx, filters); err != nil {
			return nil, err
		}
	}

	return map[string]any{"filters": filters}, nil
}

func (c *Chart) filtersForm(ctx *Context) (*filtersForm, error) {
	if c.filtersSchema == nil {
		return nil, nil
	}
	components, err := c.filtersSchema.Resolve(ctx)
	if err != nil || components == nil {
		return nil, err
	}

	return newFiltersForm("filters", NewSchema(components...)), nil
}

func (c *Chart) filterChoices(ctx *Context) ([]SelectOption, error) {
	if c.filterOptions == nil {
		return nil, nil
	}
	options, err := c.filterOptions.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return resolveSelectOptions(ctx, options), nil
}

func (c *Chart) validateFilter(ctx *Context, filter string) error {
	if filter == "" {
		return nil
	}
	options, err := c.filterChoices(ctx)
	if err != nil {
		return err
	}
	values := make([]string, len(options))
	for index, option := range options {
		values[index] = option.Value
	}
	target := struct {
		Filter string `json:"filter"`
	}{filter}
	invalid, err := validation.Validate(ctx, &target, rule.Field(&target.Filter, rule.In(values...)))
	if err != nil {
		return err
	}
	if len(invalid) > 0 {
		return &web.InputError{Fields: invalid}
	}

	return nil
}

// resolveFilters returns the applied filters of the chart with this
// absolute key, read from the page state "chartFilters.<key>" and recorded
// on the component being rendered unless track is false.
func (c *Chart) resolveFilters(ctx *Context, key string, track bool) (*chartFilterValues, error) {
	if key == "" || !c.hasFilters() {
		return &chartFilterValues{}, nil
	}
	sent, err := ctx.readPageState("chartFilters."+key, track)
	if err != nil {
		return nil, err
	}
	state := pageStateOf(ctx)
	if state != nil && state.charts[key] != nil {
		return state.charts[key], nil
	}

	resolved := &chartFilterValues{}
	applied, _ := sent.(map[string]any)
	if c.filterOptions != nil {
		if chosen, ok := applied["filter"]; ok {
			switch chosen := chosen.(type) {
			case string:
				resolved.filter = chosen
			case nil:
			default:
				return nil, errInvalidFilters(ctx)
			}
			if err := c.validateFilter(ctx, resolved.filter); err != nil {
				return nil, err
			}
		} else {
			filter, err := c.defaultFilter.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			options, err := c.filterChoices(ctx)
			if err != nil {
				return nil, err
			}
			if slices.ContainsFunc(options, func(option SelectOption) bool { return option.Value == filter }) {
				resolved.filter = filter
			}
		}
	}

	if resolved.form, err = c.filtersForm(ctx); err != nil {
		return nil, err
	}
	if resolved.form != nil {
		switch input := applied["filters"].(type) {
		case map[string]any, []any:
			if resolved.filters, err = resolved.form.validateApplied(ctx, input); err != nil {
				return nil, err
			}
			resolved.input, _ = namedFilters(input)
		default:
			if resolved.input, resolved.filters, resolved.drafts, err = resolved.form.resolveInitialInput(ctx, nil, nil); err != nil {
				return nil, err
			}
		}
	}

	if state != nil {
		if state.charts == nil {
			state.charts = map[string]*chartFilterValues{}
		}
		state.charts[key] = resolved
	}

	return resolved, nil
}

type chartFiltersFormProps struct {
	filtersFormProps

	TriggerAction map[string]any `json:"triggerAction"`
}

func (c *Chart) addFilterProps(ctx *Context, props map[string]any) error {
	if !c.hasFilters() {
		return nil
	}

	// The frame shows the applied filters, but only the plot refreshes when they change.
	resolved, err := c.resolveFilters(ctx, ctx.where.key, false)
	if err != nil {
		return err
	}
	if c.filterOptions != nil {
		options, err := c.filterChoices(ctx)
		if err != nil {
			return err
		}
		choices := make([]map[string]any, len(options))
		for index, option := range options {
			choices[index] = map[string]any{"value": option.Value, "label": option.Label}
		}
		var value any
		if resolved.filter != "" {
			value = resolved.filter
		}
		props["filter"] = map[string]any{"options": choices, "value": value}
	}

	form := resolved.form
	if form == nil {
		return nil
	}
	action := NewAction("openFilters").Label(translated("filament-widgets::chart.actions.filter.label")).
		IconButton().Icon("widgets::chart-widget.filter").Color(ColorGray)
	if configure := c.filtersTriggerAction; configure != nil {
		modified, err := configure(ctx.Clone(), action)
		if err != nil {
			return err
		}
		action = cmp.Or(modified, action)
	}
	trigger, err := action.triggerWithModal(ctx)
	if err != nil {
		return err
	}
	formProps, err := form.props(ctx, resolved.input, resolved.drafts)
	if err != nil {
		return err
	}
	if formProps.Deferred, err = c.deferredFilters.Resolve(ctx); err != nil {
		return err
	}
	props["filtersForm"] = chartFiltersFormProps{filtersFormProps: formProps, TriggerAction: trigger}

	return nil
}

// withChartFilters gives the plot's callbacks the chart's applied filters.
func (p *chartPlot) withChartFilters(ctx *Context) (*Context, error) {
	key, plot := strings.CutSuffix(ctx.where.key, ".plot")
	if !plot || !p.chart.hasFilters() {
		return ctx, nil
	}
	resolved, err := p.chart.resolveFilters(ctx, key, true)
	if err != nil {
		return nil, err
	}
	filtered := *ctx
	filtered.Context = context.WithValue(ctx.Context, chartFiltersKey{}, resolved)

	return &filtered, nil
}
