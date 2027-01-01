package filament

import (
	"cmp"
	"context"
	"fmt"

	"go.laravel.com/auth"
)

type pageFilters struct {
	schema        *Schema
	deferred      Prop[bool]
	persist       *Prop[bool]
	layout        FiltersLayout
	columns       Columns
	triggerAction func(*Context, *Action) (*Action, error)
}

// FiltersForm sets the fields of a form whose applied values filter the
// page's content, above the content by default. Read the values with
// [Context.PageFilters].
func (p *Page) FiltersForm[V fixedSchemaContent](components V) *Page {
	p.filters.schema = fixedSchema(components)

	return p
}

// DeferFilters waits for the user to apply the filters instead of applying
// every edit. Filters in a modal are always deferred.
func (p *Page) DeferFilters[V bool | func(*Context) (bool, error)](condition V) *Page {
	p.filters.deferred = NewProp[bool](condition)

	return p
}

// PersistFiltersInSession sets whether the page remembers each user's
// applied filters in their session, which it does by default.
func (p *Page) PersistFiltersInSession[V bool | func(*Context) (bool, error)](condition V) *Page {
	p.filters.persist = new(NewProp[bool](condition))

	return p
}

// FiltersLayout opens the filters from a header button in a dropdown or a
// modal instead of showing them above the content. It panics for any other
// layout.
func (p *Page) FiltersLayout(layout FiltersLayout) *Page {
	switch layout {
	case "", FiltersLayoutAboveContent, FiltersLayoutDropdown, FiltersLayoutModal:
	default:
		panic("filament: page filters display above the content, in a dropdown or in a modal")
	}
	p.filters.layout = layout

	return p
}

// FiltersFormColumns replaces the filter grid, including in dropdowns and
// modals. An integer applies from lg up.
func (p *Page) FiltersFormColumns[V int | Columns](columns V) *Page {
	p.filters.columns = filterColumns(columns)

	return p
}

// WithoutFiltersFormColumns restores the default grid: above the content, 2
// columns from md, 3 from xl and 4 from 2xl; in dropdowns and modals, 1 column.
func (p *Page) WithoutFiltersFormColumns() *Page {
	p.filters.columns = nil

	return p
}

// FiltersTriggerAction customizes the button that opens the filters in a
// dropdown or modal, and its modal.
func (p *Page) FiltersTriggerAction[V tableTriggerCustomizer](configure V) *Page {
	if configure == nil {
		panic("filament: use WithoutFiltersTriggerAction to remove the callback")
	}
	p.filters.triggerAction = tableTriggerCallback(configure)

	return p
}

// WithoutFiltersTriggerAction restores the default filter button.
func (p *Page) WithoutFiltersTriggerAction() *Page {
	p.filters.triggerAction = nil

	return p
}

// PageFilters returns the applied values of the page's filters form,
// validated on the server, or an empty map on a page without one. A
// component that reads them refreshes when they change, so it needs a Key()
// and must be read-only.
func (c *Context) PageFilters() (map[string]any, error) {
	for memo := memoOf(c); memo != nil; memo = memoOf(memo.owner) {
		if memo.page != nil {
			return memo.page.appliedFilters(c)
		}
		if memo.owner == nil {
			break
		}
	}

	return map[string]any{}, nil
}

type pageFiltersProps struct {
	filtersFormProps

	Layout        FiltersLayout  `json:"layout,omitempty"`
	Columns       Columns        `json:"columns"`
	TriggerAction map[string]any `json:"triggerAction,omitempty"`
}

func (p *Page) filtersForm() *filtersForm {
	if len(p.filters.schema.children()) == 0 {
		return nil
	}

	return newFiltersForm("pageFilters", p.filters.schema)
}

func (p *Page) appliedFilters(ctx *Context) (map[string]any, error) {
	form := p.filtersForm()
	if form == nil {
		return map[string]any{}, nil
	}
	input, err := ctx.readPageState("pageFilters", true)
	if err != nil {
		return nil, err
	}
	state := pageStateOf(ctx)
	if state != nil && state.filters != nil {
		filters, _ := cloneValue(state.filters).(map[string]any)

		return filters, nil
	}

	var values map[string]any
	switch input := input.(type) {
	case map[string]any, []any:
		values, err = form.validateApplied(ctx, input)
	default:
		_, values, _, err = p.resolveInitialFilters(ctx, form)
	}
	if err != nil {
		return nil, err
	}
	if state != nil {
		state.filters = values
	}
	filters, _ := cloneValue(values).(map[string]any)

	return filters, nil
}

func (p *Page) resolveInitialFilters(ctx *Context, form *filtersForm) (input, values, drafts map[string]any, err error) {
	key, err := p.filtersSessionKey(ctx)
	if err != nil {
		return nil, nil, nil, err
	}
	if key == "" {
		return form.resolveInitialInput(ctx, nil, nil)
	}
	session := ctx.Request().Session()
	stored, _ := session.Value[map[string]any](key)

	return form.resolveInitialInput(ctx, stored, func() { session.Forget(key) })
}

func (p *Page) filtersSessionKey(ctx *Context) (string, error) {
	request := ctx.Request()
	if request == nil || !request.HasSession() {
		return "", nil
	}
	if persist := p.filters.persist; persist != nil {
		if enabled, err := persist.Resolve(ctx); err != nil || !enabled {
			return "", err
		}
	}
	panel, tenant, err := recordScope(ctx)
	if err != nil {
		return "", err
	}
	var guard string
	if memo := memoOf(ctx); memo.panel != nil {
		guard = fmt.Sprintf("%T", memo.panel.auth)
	}

	return "filament.pages." + fingerprint([]any{panel, tenant, guard, auth.ID(ctx), p.slug}) + ".filters", nil
}

func (p *Page) filtersProps(ctx *Context) (*pageFiltersProps, error) {
	form := p.filtersForm()
	if form == nil {
		return nil, nil
	}
	input, values, drafts, err := p.resolveInitialFilters(ctx, form)
	if err != nil {
		return nil, err
	}
	if state := pageStateOf(ctx); state != nil {
		state.filters = values
	}

	formProps, err := form.props(ctx, input, drafts)
	if err != nil {
		return nil, err
	}
	if formProps.Deferred, err = p.filters.deferred.Resolve(ctx); err != nil {
		return nil, err
	}
	props := &pageFiltersProps{filtersFormProps: formProps, Columns: p.filters.columns}
	if props.Columns == nil {
		props.Columns = Columns{"md": 2, "xl": 3, "2xl": 4}
		if p.filters.layout == FiltersLayoutDropdown || p.filters.layout == FiltersLayoutModal {
			props.Columns = Columns{"lg": 1}
		}
	}
	if layout := p.filters.layout; layout != "" && layout != FiltersLayoutAboveContent {
		props.Layout = layout
		if props.TriggerAction, err = p.filtersTrigger(ctx); err != nil {
			return nil, err
		}
	}

	return props, nil
}

func (p *Page) filtersTrigger(ctx *Context) (map[string]any, error) {
	action := NewAction("openFilters").Label(translated("filament-panels::pages/dashboard.actions.filter.label")).
		Icon("panels::pages.dashboard.actions.filter").Color(ColorGray)
	if p.filters.layout == FiltersLayoutModal {
		action.Modal(func(modal *Modal) {
			modal.Heading(translated("filament-panels::pages/dashboard.actions.filter.modal.heading")).
				SlideOver(true).Width(WidthMedium).
				CancelActionLabel(translated("filament-actions::modal.actions.cancel.label"))
		})
	}
	if configure := p.filters.triggerAction; configure != nil {
		modified, err := configure(ctx.Clone(), action)
		if err != nil {
			return nil, err
		}
		action = cmp.Or(modified, action)
	}

	// The page owns the filters form. Only use the action's presentation.
	return action.triggerWithModal(ctx)
}

// callFilters applies the filters a user chose, or their defaults, and
// returns what the browser sends from now on.
func (p *Page) callFilters(ctx context.Context, request *methodRequest) (response methodResponse, ok bool, err error) {
	form := p.filtersForm()
	if p.embedded || p.simple || form == nil {
		return response, false, nil
	}
	here := p.recordContext(ctx)

	var input, drafts map[string]any
	switch request.Method {
	case "reset":
		input, _, drafts, err = form.resolveInitialInput(here, nil, nil)
	case "apply":
		raw, sent := request.Arguments["filters"]
		if input, ok = namedFilters(raw); !sent || !ok {
			return response, true, errInvalidFilters(here)
		}
		_, err = form.validate(here, input)
	default:
		return response, true, errInvalidFilters(here)
	}
	if err != nil {
		return response, true, err
	}

	key, err := p.filtersSessionKey(here)
	if err != nil {
		return response, true, err
	}
	if key != "" {
		here.Request().Session().Put(key, input)
	}
	result := map[string]any{"filters": input}
	if len(drafts) > 0 {
		result["drafts"] = drafts
	}
	response.Result = result

	return response, true, nil
}
