package filament

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"reflect"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/model"
)

// ListFilter defines a caller-selected condition on a [RecordList].
type ListFilter interface {
	// Name is the key callers pass in [ListOptions.Filters].
	Name() string
	// Column identifies the readable attribute for an equality comparison.
	Column() string
	// ResolveValue returns the value to compare or an error if it isn't permitted.
	ResolveValue(ctx context.Context, value any) (any, error)
	// Clone returns a copy of the same concrete type for lists to amend.
	Clone() ListFilter
}

// The override can reject a value, but the source comparison determines its
// native database value. Both comparisons receive the original input.
type restrictedFilter struct {
	ListFilter
	override ListFilter
}

func (f restrictedFilter) ResolveValue(ctx context.Context, value any) (any, error) {
	ctx = fields.ShareSelectFilterOptions(ctx, f.ListFilter, f.override)
	if _, err := f.override.ResolveValue(ctx, value); err != nil {
		return nil, err
	}

	return f.ListFilter.ResolveValue(ctx, value)
}

// filterAttributeCase returns the case a filter was built from, such as by
// filters.NewTextFilterFromAttribute, or nil.
func filterAttributeCase(filter ListFilter) HasAttribute {
	type attributed interface{ AttributeCase() HasAttribute }
	if restricted, ok := filter.(restrictedFilter); ok {
		if source, ok := restricted.ListFilter.(attributed); ok && source.AttributeCase() != nil {
			return source.AttributeCase()
		}
		filter = restricted.override
	}
	if source, ok := filter.(attributed); ok {
		return source.AttributeCase()
	}

	return nil
}

// relationshipFilterQuery returns how a relationship select filter matches
// records, or nil for other filters. An override checks the value, but its
// source's relationship matches records.
func relationshipFilterQuery(filter ListFilter) any {
	if restricted, ok := filter.(restrictedFilter); ok {
		if fields.RelationshipFilterQuery(restricted.override) == nil {
			return nil
		}
		filter = restricted.ListFilter
	}

	return fields.RelationshipFilterQuery(filter)
}

// ternaryOf returns the settings of a filters.TernaryFilter. A narrowed
// filter compares as its source does.
func ternaryOf(filter ListFilter) (fields.Ternary, bool) {
	if restricted, ok := filter.(restrictedFilter); ok {
		filter = restricted.ListFilter
	}

	return fields.TernaryFilter(filter)
}

type namedFilter interface {
	ListFilter
	condition() *Filter
}

// Filter applies a named condition when enabled, independently of the displayed columns.
type Filter struct {
	name             string
	label            func(context.Context) (string, error)
	defaultState     func(context.Context) (bool, error)
	component        func(string) Field
	modifyField      func(context.Context, Field) (Field, error)
	form             func(context.Context) ([]Component, error)
	baseQuery, query any
	indicator        *Indicator
	indicate         func(context.Context, map[string]any) ([]*Indicator, error)
}

// NewFilter starts an unchecked condition.
func NewFilter(name string) *Filter {
	return (&Filter{name: name}).Label(defaultLabel(name)).Default(false).Checkbox()
}

// Name is the key callers pass in ListOptions.Filters.
func (f *Filter) Name() string { return f.name }

// Column is empty because a named condition has no attribute comparison.
func (f *Filter) Column() string { return "" }

// Clone returns a copy for a list to customize.
func (f *Filter) Clone() ListFilter { return new(*f) }

// Label replaces the field and default indicator label.
func (f *Filter) Label[V string | func(context.Context) (string, error)](label V) *Filter {
	f.label = resourceSetting[string](label)
	return f
}

// Default enables the filter when a table first loads.
func (f *Filter) Default[V bool | func(context.Context) (bool, error)](state V) *Filter {
	f.defaultState = resourceSetting[bool](state)
	return f
}

// Checkbox uses a checkbox to enable the filter.
func (f *Filter) Checkbox() *Filter { return f.FormComponent(NewCheckbox) }

// Toggle uses a switch to enable the filter.
func (f *Filter) Toggle() *Filter { return f.FormComponent(NewToggle) }

// FormComponent supplies the boolean field for this filter.
func (f *Filter) FormComponent[T Field](makeField func(string) T) *Filter {
	f.component = func(name string) Field { return makeField(name) }
	return f
}

// ModifyFormFieldUsing configures the boolean field after its label is set.
// Returning nil keeps the unmodified field.
func (f *Filter) ModifyFormFieldUsing(modify func(context.Context, Field) (Field, error)) *Filter {
	f.modifyField = modify
	return f
}

// Form uses a direct-submit schema instead of the boolean field.
func (f *Filter) Form[V []Component | func(context.Context) ([]Component, error)](schema V) *Filter {
	f.form = resourceSetting[[]Component](schema)
	return f
}

// WithoutForm restores the boolean field.
func (f *Filter) WithoutForm() *Filter {
	f.form = nil
	return f
}

type filterQuery[T any] interface {
	func(context.Context, *model.Builder[T]) *model.Builder[T] | func(context.Context, *model.Builder[T], map[string]any) *model.Builder[T]
}

// Query adds a grouped condition using the validated filter data.
func (f *Filter) Query[T any, V filterQuery[T]](query V) *Filter {
	f.query = query
	return f
}

// ModifyQueryUsing replaces the Query callback.
func (f *Filter) ModifyQueryUsing[T any, V filterQuery[T]](query V) *Filter { return f.Query[T](query) }

// BaseQuery modifies the builder before the grouped conditions run.
func (f *Filter) BaseQuery[T any, V filterQuery[T]](query V) *Filter {
	f.baseQuery = query
	return f
}

// ModifyBaseQueryUsing replaces the BaseQuery callback.
func (f *Filter) ModifyBaseQueryUsing[T any, V filterQuery[T]](query V) *Filter {
	return f.BaseQuery[T](query)
}

// Indicator replaces the default indicator.
func (f *Filter) Indicator[V string | *Indicator | func(context.Context) (string, error)](indicator V) *Filter {
	switch value := any(indicator).(type) {
	case string:
		f.indicator = NewIndicator(value)
	case func(context.Context) (string, error):
		f.indicator = NewIndicator(value)
	case *Indicator:
		f.indicator = value
	}

	return f
}

// IndicateUsing derives indicators from the validated data.
func (f *Filter) IndicateUsing(indicate func(context.Context, map[string]any) ([]*Indicator, error)) *Filter {
	f.indicate = indicate
	return f
}

// ResolveValue validates a boolean or the fields of a custom form.
func (f *Filter) ResolveValue(ctx context.Context, value any) (any, error) {
	if f.form != nil {
		form, err := f.newForm(ctx)
		if err != nil {
			return nil, err
		}

		return f.validateForm(ctx, form, value, false, false, "")
	}
	switch value {
	case true, 1, float64(1), json.Number("1"), "1", "true":
		return true, nil
	case false, 0, float64(0), json.Number("0"), "0", "false":
		return false, nil
	}

	return nil, InvalidSelection("filters." + f.name)
}

func (f *Filter) condition() *Filter { return f }

func (f *Filter) newForm(ctx context.Context) (*formSettings, error) {
	components, err := f.form(ctx)
	if err != nil {
		return nil, err
	}

	return NewForm(f.name).SubmitAction(false).SubmitDirectly(true).Schema(components).formBase(), nil
}

// checkFilterModels rejects a named condition whose Query or BaseQuery
// callback uses another model than the list's, before any record is read.
func checkFilterModels[T any](filters []ListFilter) error {
	for _, filter := range filters {
		if query := relationshipFilterQuery(filter); query != nil {
			if _, ok := query.(func(context.Context, *model.Builder[T], any) (*model.Builder[T], error)); !ok {
				return fmt.Errorf("filament: the %q filter's relationship must belong to the list's %s model", filter.Name(), reflect.TypeFor[T]())
			}
		}
		if ternary, ok := ternaryOf(filter); ok {
			for _, callback := range []any{ternary.True, ternary.False, ternary.Blank, ternary.Base} {
				switch callback.(type) {
				case nil, func(context.Context, *model.Builder[T]) *model.Builder[T]:
				default:
					return fmt.Errorf("filament: the %q filter's query must use the list's %s model", filter.Name(), reflect.TypeFor[T]())
				}
			}
		}
		named, ok := filter.(namedFilter)
		if !ok {
			continue
		}
		condition := named.condition()
		for _, callback := range []any{condition.baseQuery, condition.query} {
			switch callback.(type) {
			case nil, func(context.Context, *model.Builder[T]) *model.Builder[T], func(context.Context, *model.Builder[T], map[string]any) *model.Builder[T]:
			default:
				return fmt.Errorf("filament: the %q filter's query must use the list's %s model", condition.name, reflect.TypeFor[T]())
			}
		}
		if builder, ok := filter.(*QueryBuilder); ok {
			for _, constraint := range builder.constraints {
				for _, operator := range constraint.operators {
					for _, callback := range []any{operator.baseQuery, operator.query} {
						switch callback.(type) {
						case nil, func(context.Context, *model.Builder[T]) *model.Builder[T], func(context.Context, *model.Builder[T], Rule) *model.Builder[T]:
						default:
							return fmt.Errorf("filament: the %q operator's query must use the list's %s model", operator.name, reflect.TypeFor[T]())
						}
					}
				}
			}
		}
	}

	return nil
}

type activeFilter struct {
	filter  *Filter
	data    map[string]any
	builder *QueryBuilder
	label   string
}

func (a activeFilter) apply[T any](ctx context.Context, query *model.Builder[T], callback any) (*model.Builder[T], error) {
	var scope func(*model.Builder[T]) *model.Builder[T]
	switch modify := callback.(type) {
	case nil:
		return query, nil
	case func(context.Context, *model.Builder[T]) *model.Builder[T]:
		scope = func(builder *model.Builder[T]) *model.Builder[T] { return modify(ctx, builder) }
	case func(context.Context, *model.Builder[T], map[string]any) *model.Builder[T]:
		scope = func(builder *model.Builder[T]) *model.Builder[T] {
			return modify(ctx, builder, cloneValue(a.data).(map[string]any))
		}
	default:
		return nil, errors.New("filament: filter query must use the list model")
	}

	return query.Scope(scope), nil
}
