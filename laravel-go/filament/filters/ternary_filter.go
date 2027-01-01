package filters

import (
	"context"
	"encoding/json"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/model"
)

// TernaryFilter lets users choose between true, false and all records.
type TernaryFilter struct {
	TextFilter
	placeholder, trueLabel, falseLabel func(context.Context) (string, error)
	nullable                           bool
	trueQuery, falseQuery, blankQuery  any
	baseQuery                          any
}

var _ filament.ListFilter = (*TernaryFilter)(nil)

// NewTernaryFilter compares the boolean attribute with the same name by default.
func NewTernaryFilter(name string) *TernaryFilter {
	return &TernaryFilter{TextFilter: *NewTextFilter(name)}
}

// NewTernaryFilterFromAttribute filters the case's attribute, keeps the case
// and takes its fixed label.
func NewTernaryFilterFromAttribute(attributeCase filament.HasAttribute) *TernaryFilter {
	filter := NewTernaryFilter(attributeCase.Attribute().Name())
	filter.fromAttribute(attributeCase)

	return filter
}

// Label replaces the label of the filter's select.
func (f *TernaryFilter) Label[V string | func(context.Context) (string, error)](label V) *TernaryFilter {
	f.TextFilter.Label(label)

	return f
}

// Placeholder replaces the label of the option that shows all records.
func (f *TernaryFilter) Placeholder[V string | func(context.Context) (string, error)](placeholder V) *TernaryFilter {
	f.placeholder = textSetting(placeholder)

	return f
}

// TrueLabel replaces the label of the true option.
func (f *TernaryFilter) TrueLabel[V string | func(context.Context) (string, error)](label V) *TernaryFilter {
	f.trueLabel = textSetting(label)

	return f
}

// FalseLabel replaces the label of the false option.
func (f *TernaryFilter) FalseLabel[V string | func(context.Context) (string, error)](label V) *TernaryFilter {
	f.falseLabel = textSetting(label)

	return f
}

// Attribute changes which column this filter compares.
func (f *TernaryFilter) Attribute(column string) *TernaryFilter {
	f.attribute = column

	return f
}

// WithoutAttribute restores the attribute with the filter's name.
func (f *TernaryFilter) WithoutAttribute() *TernaryFilter {
	return f.Attribute(f.name)
}

// Nullable matches filled values for true and null values for false, instead
// of stored booleans. It replaces custom queries.
func (f *TernaryFilter) Nullable() *TernaryFilter {
	f.nullable = true
	f.trueQuery, f.falseQuery, f.blankQuery = nil, nil, nil

	return f
}

// Boolean matches stored true and false values, so null values match
// neither choice. It replaces custom queries.
func (f *TernaryFilter) Boolean() *TernaryFilter {
	f.nullable = false
	f.trueQuery, f.falseQuery, f.blankQuery = nil, nil, nil

	return f
}

// Queries replaces the attribute's condition with a query for each choice,
// making this a named filter that doesn't depend on a readable attribute.
func (f *TernaryFilter) Queries[T any](trueQuery, falseQuery func(context.Context, *model.Builder[T]) *model.Builder[T]) *TernaryFilter {
	if trueQuery == nil || falseQuery == nil {
		panic("filament: Queries takes callbacks, not nil")
	}
	f.trueQuery, f.falseQuery = trueQuery, falseQuery

	return f
}

// BlankQuery runs when no choice is selected, together with [TernaryFilter.Queries].
func (f *TernaryFilter) BlankQuery[T any](query func(context.Context, *model.Builder[T]) *model.Builder[T]) *TernaryFilter {
	if query == nil {
		panic("filament: BlankQuery takes a callback, not nil")
	}
	f.blankQuery = query

	return f
}

// BaseQuery modifies the builder before the grouped filter conditions, such as
// to join a table that the custom queries filter on. It runs with the filter's
// condition: when a choice is selected, or when no choice is selected and
// there is a [TernaryFilter.BlankQuery].
func (f *TernaryFilter) BaseQuery[T any](query func(context.Context, *model.Builder[T]) *model.Builder[T]) *TernaryFilter {
	if query == nil {
		panic("filament: BaseQuery takes a callback, not nil")
	}
	f.baseQuery = query

	return f
}

// Default selects true or false when a table first loads or is reset. A
// callback returning a nil *bool leaves the filter unselected.
func (f *TernaryFilter) Default[V bool | func(context.Context) (bool, error) | func(context.Context) (*bool, error)](state V) *TernaryFilter {
	var resolve func(context.Context) (*bool, error)
	switch value := any(state).(type) {
	case bool:
		resolve = func(context.Context) (*bool, error) { return &value, nil }
	case func(context.Context) (bool, error):
		if value == nil {
			panic("filament: Default takes a callback, not nil")
		}
		resolve = func(ctx context.Context) (*bool, error) {
			choice, err := value(ctx)

			return &choice, err
		}
	case func(context.Context) (*bool, error):
		if value == nil {
			panic("filament: Default takes a callback, not nil")
		}
		resolve = value
	}
	// The select holds the same text as its options.
	f.defaultState = func(ctx context.Context) (string, error) {
		value, err := resolve(ctx)
		switch {
		case err != nil || value == nil:
			return "", err
		case *value:
			return "1", nil
		default:
			return "0", nil
		}
	}

	return f
}

// WithoutDefault removes the table's initial choice.
func (f *TernaryFilter) WithoutDefault() *TernaryFilter {
	f.TextFilter.WithoutDefault()

	return f
}

// ResolveValue accepts true and false, 1 and 0, and their text.
func (f *TernaryFilter) ResolveValue(_ context.Context, value any) (any, error) {
	switch value {
	case true, 1, float64(1), json.Number("1"), "1", "true":
		return true, nil
	case false, 0, float64(0), json.Number("0"), "0", "false":
		return false, nil
	}

	return nil, filament.InvalidSelection("filters." + f.name)
}

// ForTable uses a select of true and false, whose placeholder shows all records.
func (f *TernaryFilter) ForTable(ctx context.Context) (context.Context, filament.Field, error) {
	label, err := f.fieldLabel(ctx)
	if err != nil {
		return ctx, nil, err
	}
	placeholder := localization.Get(ctx, "filament-tables::table.filters.select.placeholder")
	if f.placeholder != nil {
		if placeholder, err = f.placeholder(ctx); err != nil {
			return ctx, nil, err
		}
	}
	field := forms.NewSelect(f.name).Placeholder(placeholder).Boolean()
	if label != "" {
		field.Label(label)
	}
	if f.trueLabel != nil {
		trueLabel, err := f.trueLabel(ctx)
		if err != nil {
			return ctx, nil, err
		}
		field.BooleanTrueLabel(trueLabel)
	}
	if f.falseLabel != nil {
		falseLabel, err := f.falseLabel(ctx)
		if err != nil {
			return ctx, nil, err
		}
		field.BooleanFalseLabel(falseLabel)
	}

	return ctx, field, nil
}

// Clone returns a copy for a list to customize.
func (f *TernaryFilter) Clone() filament.ListFilter { return new(*f) }

func init() {
	fields.TernaryFilter = func(filter any) (fields.Ternary, bool) {
		ternary, ok := filter.(*TernaryFilter)
		if !ok {
			return fields.Ternary{}, false
		}

		return fields.Ternary{Nullable: ternary.nullable, True: ternary.trueQuery, False: ternary.falseQuery, Blank: ternary.blankQuery, Base: ternary.baseQuery}, true
	}
}
