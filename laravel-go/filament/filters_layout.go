package filament

import (
	"cmp"
	"errors"
	"fmt"
)

// FiltersLayout determines where a table displays its filter controls.
type FiltersLayout string

// FiltersLayoutDropdown is the default. Collapsible panels start closed.
const (
	FiltersLayoutDropdown                 FiltersLayout = "dropdown"
	FiltersLayoutModal                    FiltersLayout = "modal"
	FiltersLayoutAboveContent             FiltersLayout = "above_content"
	FiltersLayoutAboveContentCollapsible  FiltersLayout = "above_content_collapsible"
	FiltersLayoutBelowContent             FiltersLayout = "below_content"
	FiltersLayoutBeforeContent            FiltersLayout = "before_content"
	FiltersLayoutBeforeContentCollapsible FiltersLayout = "before_content_collapsible"
	FiltersLayoutAfterContent             FiltersLayout = "after_content"
	FiltersLayoutAfterContentCollapsible  FiltersLayout = "after_content_collapsible"
	FiltersLayoutHidden                   FiltersLayout = "hidden"
)

// FiltersLayout sets the placement of the filter controls independently of Filters.
func (t *Table) FiltersLayout[V FiltersLayout | func(*Context) (FiltersLayout, error)](layout V) *Table {
	t.filtersLayout = NewProp[FiltersLayout](layout)

	return t
}

// WithoutFiltersLayout restores the dropdown.
func (t *Table) WithoutFiltersLayout() *Table { return t.FiltersLayout(FiltersLayoutDropdown) }

// FiltersFormColumns replaces the filter grid. An integer applies from lg up.
func (t *Table) FiltersFormColumns[V int | Columns | func(*Context) (int, error) | func(*Context) (Columns, error)](columns V) *Table {
	switch value := any(columns).(type) {
	case int:
		t.filtersFormColumns = fixed(filterColumns(value))
	case Columns:
		t.filtersFormColumns = fixed(filterColumns(value))
	case func(*Context) (int, error):
		t.filtersFormColumns = filterColumnsCallback(value)
	case func(*Context) (Columns, error):
		t.filtersFormColumns = filterColumnsCallback(value)
	}

	return t
}

// WithoutFiltersFormColumns restores the current layout's default grid.
func (t *Table) WithoutFiltersFormColumns() *Table {
	t.filtersFormColumns = Prop[Columns]{}

	return t
}

// FiltersTriggerAction customizes the control that opens the filters and its modal.
func (t *Table) FiltersTriggerAction[V tableTriggerCustomizer](configure V) *Table {
	if configure == nil {
		panic("filament: use WithoutFiltersTriggerAction to remove the callback")
	}
	t.filtersTriggerAction = tableTriggerCallback(configure)

	return t
}

// WithoutFiltersTriggerAction restores the default filter button.
func (t *Table) WithoutFiltersTriggerAction() *Table {
	t.filtersTriggerAction = nil

	return t
}

// DeferFilters waits for Apply filters instead of reloading after every edit.
func (t *Table) DeferFilters[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.deferredFilters = NewProp[bool](condition)

	return t
}

// HiddenFilterIndicators hides the active filters without removing their conditions.
func (t *Table) HiddenFilterIndicators[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.hiddenFilterIndicators = NewProp[bool](condition)

	return t
}

// A nil grid inherits the layout's defaults. An empty grid explicitly requests one column.
func filterColumns[V int | Columns](value V) Columns {
	if responsive, ok := any(value).(Columns); ok && len(responsive) == 0 {
		if responsive == nil {
			return nil
		}

		return Columns{"lg": 1}
	}

	if columns := NewColumns(value); columns != nil {
		return columns
	}

	return Columns{"lg": 1}
}

func filterColumnsCallback[V int | Columns](resolve func(*Context) (V, error)) Prop[Columns] {
	if resolve == nil {
		panic("filament: FiltersFormColumns takes a callback, not nil")
	}

	return NewProp[Columns](func(ctx *Context) (columns Columns, err error) {
		value, err := resolve(ctx)
		if err != nil {
			return nil, err
		}
		// Report invalid callback results as errors instead of panicking during a request.
		defer func() {
			if caught := recover(); caught != nil {
				err = fmt.Errorf("%v", caught)
			}
		}()

		return filterColumns(value), nil
	})
}

func (t *Table) renderFilterSettings(ctx *Context, selection *resolvedList, props map[string]any) error {
	layout, err := t.filtersLayout.Resolve(ctx)
	if err != nil {
		return err
	}
	columns, err := t.filtersFormColumns.Resolve(ctx)
	if err != nil {
		return err
	}
	switch layout {
	case "", FiltersLayoutDropdown, FiltersLayoutModal, FiltersLayoutHidden,
		FiltersLayoutAboveContent, FiltersLayoutAboveContentCollapsible, FiltersLayoutBelowContent,
		FiltersLayoutBeforeContent, FiltersLayoutBeforeContentCollapsible, FiltersLayoutAfterContent, FiltersLayoutAfterContentCollapsible:
	default:
		return errors.New("filament: invalid filters layout")
	}
	if layout != "" && layout != FiltersLayoutDropdown {
		props["filtersLayout"] = layout
	}
	if len(columns) > 0 {
		props["filtersFormColumns"] = columns
	}
	if t.filtersTriggerAction != nil && (len(selection.controls) > 0 || len(selection.filterForms) > 0) {
		trigger, err := t.renderFiltersTrigger(ctx, nil)
		if err != nil {
			return err
		}
		props["filtersTriggerAction"] = trigger
	}
	deferred, err := t.deferredFilters.Resolve(ctx)
	if err != nil {
		return err
	}
	if !deferred {
		props["deferredFilters"] = false
	}
	hidden, err := t.hiddenFilterIndicators.Resolve(ctx)
	if err != nil {
		return err
	}
	if hidden {
		props["hiddenFilterIndicators"] = true
	}
	counts := map[string]int{}
	for _, active := range selection.active {
		start := len(selection.indicators)
		if err := selection.addIndicators(ctx, active); err != nil {
			return err
		}
		if count := len(selection.indicators) - start; hidden || count == 0 {
			counts[active.filter.name] = count
		}
	}
	if len(counts) > 0 {
		props["filterIndicatorCounts"] = counts
	}
	if !hidden && len(selection.indicators) > 0 {
		props["filterIndicators"] = selection.indicators
	}

	return nil
}

func (t *Table) renderFiltersTrigger(ctx *Context, modify func(*Context, *Action) (*Action, error)) (map[string]any, error) {
	action := NewAction("openFilters").Label(translated("filament-tables::table.actions.filter.label")).
		IconButton().Icon("tables::actions.filter").Color(ColorGray)
	for _, configure := range []func(*Context, *Action) (*Action, error){t.filtersTriggerAction, modify} {
		if configure == nil {
			continue
		}
		modified, err := configure(ctx.Clone(), action)
		if err != nil {
			return nil, err
		}
		action = cmp.Or(modified, action)
	}

	// The table owns the operation and filter form. Only use the action's presentation.
	return action.triggerWithModal(ctx)
}

func (a *Action) triggerWithModal(ctx *Context) (map[string]any, error) {
	props, err := a.triggerPresentation(ctx)
	if err != nil {
		return nil, err
	}
	props["label"] = a.label
	props["disabled"] = a.disabled
	attributes, err := resolveAttributesWithID(ctx, a.extraAttributes, a.id)
	if err != nil {
		return nil, err
	}
	if len(attributes) > 0 {
		props["extraAttributes"] = attributes
	}
	trigger, err := PrepareProps(ctx, props)
	if err != nil {
		return nil, err
	}
	if a.surfaces["modal"] != nil {
		modal := a.modalWithHeading(a.label)
		settings, expressions, err := modal.presentation(ctx)
		if err != nil {
			return nil, err
		}
		trigger["modal"] = map[string]any{"props": settings, "expressions": expressions}
	}

	return trigger, nil
}
