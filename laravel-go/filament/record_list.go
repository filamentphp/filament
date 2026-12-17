package filament

import (
	"cmp"
	"context"
	"errors"
	"math"
	"reflect"
	"slices"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
)

// ListOptions requests a page of a list. Zero values use the default list,
// its default order and page size, and page one.
type ListOptions struct {
	List      string
	Filters   map[string]any
	Sort      string
	Direction string
	Page      int
	PerPage   int
}

// RecordList defines a paginated list within the resource's scope.
type RecordList struct {
	conditions  []listCondition
	modifiers   []any
	only        []string
	filters     func(context.Context) ([]ListFilter, error)
	amend       func(context.Context, []ListFilter) ([]ListFilter, error)
	sorts       []string
	sort        func(context.Context) (string, error)
	direction   func(context.Context) (db.Direction, error)
	sizes       func(context.Context) ([]int, error)
	defaultSize func(context.Context) (int, error)
}

type listCondition struct {
	column string
	value  any
}

// NewRecordList starts a list that inherits the resource's defaults.
func NewRecordList() *RecordList { return &RecordList{} }

// Only narrows the readable attributes to these columns, or none for keys only.
func (r *RecordList) Only(columns ...string) *RecordList {
	r.only = append([]string{}, columns...)

	return r
}

// WithoutOnly restores the inherited selection of readable attributes.
func (r *RecordList) WithoutOnly() *RecordList {
	r.only = nil

	return r
}

// Where adds an equality condition independent of caller-supplied filters.
// Pass a scalar or a callback that returns one for each call to Paginate.
func (r *RecordList) Where[V cmp.Ordered | ~bool |
	func(context.Context) (bool, error) | func(context.Context) (string, error) |
	func(context.Context) (int, error) | func(context.Context) (int8, error) |
	func(context.Context) (int16, error) | func(context.Context) (int32, error) | func(context.Context) (int64, error) |
	func(context.Context) (uint, error) | func(context.Context) (uint8, error) |
	func(context.Context) (uint16, error) | func(context.Context) (uint32, error) | func(context.Context) (uint64, error) |
	func(context.Context) (float32, error) | func(context.Context) (float64, error)](column string, value V) *RecordList {
	if callback := reflect.ValueOf(value); callback.Kind() == reflect.Func && callback.IsNil() {
		panic("filament: Where takes a callback, not nil")
	}
	r.conditions = append(r.conditions, listCondition{column, value})

	return r
}

// ModifyQueryUsing adds a restriction to this list using the resource's model.
func (r *RecordList) ModifyQueryUsing[T any](modify func(ctx context.Context, query *model.Builder[T]) *model.Builder[T]) *RecordList {
	if modify == nil {
		panic("filament: ModifyQueryUsing takes a callback, not nil")
	}
	r.modifiers = append(r.modifiers, modify)

	return r
}

// Filters replaces the permitted filters. A callback receives copies of the
// inherited filters and returns the filters for this caller.
func (r *RecordList) Filters[V []ListFilter | func(ctx context.Context, filters []ListFilter) ([]ListFilter, error)](filters V) *RecordList {
	switch value := any(filters).(type) {
	case []ListFilter:
		fixed := slices.Clone(value)
		r.filters = func(context.Context) ([]ListFilter, error) { return fixed, nil }
		r.amend = nil
	case func(context.Context, []ListFilter) ([]ListFilter, error):
		if value == nil {
			panic("filament: Filters takes a callback, not nil")
		}
		r.filters, r.amend = nil, value
	}

	return r
}

// Sorts limits caller-selected sorts to these sortable attributes.
func (r *RecordList) Sorts(columns ...string) *RecordList {
	r.sorts = append([]string{}, columns...)

	return r
}

// WithoutSorts restores the inherited choice of sortable attributes.
func (r *RecordList) WithoutSorts() *RecordList {
	r.sorts = nil

	return r
}

// DefaultSort orders the list by a readable column, ascending, when no sort is requested.
func (r *RecordList) DefaultSort[V string | func(context.Context) (string, error)](column V) *RecordList {
	r.sort, r.direction = resourceSetting[string](column), nil

	return r
}

// DefaultSortDirection sets the direction of the default order to db.Asc or db.Desc.
func (r *RecordList) DefaultSortDirection[V db.Direction | func(context.Context) (db.Direction, error)](direction V) *RecordList {
	if fixed, ok := any(direction).(db.Direction); ok && fixed != db.Asc && fixed != db.Desc {
		panic("filament: invalid default sort direction")
	}
	r.direction = resourceSetting[db.Direction](direction)

	return r
}

// WithoutDefaultSort restores ascending primary key order when no sort is requested.
func (r *RecordList) WithoutDefaultSort() *RecordList {
	return r.DefaultSort("")
}

// Paginated replaces the permitted page sizes with a fixed set.
func (r *RecordList) Paginated(sizes ...int) *RecordList {
	return r.PaginationPageOptions(sizes)
}

// PaginationPageOptions sets the permitted page sizes, fixed or resolved per caller.
func (r *RecordList) PaginationPageOptions[V []int | func(context.Context) ([]int, error)](sizes V) *RecordList {
	if fixed, ok := any(sizes).([]int); ok {
		if err := validatePageSizes(fixed); err != nil {
			panic(err)
		}
		r.sizes = resourceSetting[[]int](slices.Clone(fixed))
	} else {
		r.sizes = resourceSetting[[]int](sizes)
	}

	return r
}

// WithoutPaginationPageOptions restores the inherited page sizes.
func (r *RecordList) WithoutPaginationPageOptions() *RecordList {
	r.sizes = nil

	return r
}

// DefaultPaginationPageOption selects one of the permitted sizes when PerPage is omitted.
func (r *RecordList) DefaultPaginationPageOption[V int | func(context.Context) (int, error)](size V) *RecordList {
	r.defaultSize = resourceSetting[int](size)

	return r
}

// WithoutDefaultPaginationPageOption restores the inherited default, otherwise
// 10 when permitted or the first size.
func (r *RecordList) WithoutDefaultPaginationPageOption() *RecordList {
	r.defaultSize = nil

	return r
}

func (r RecordList) withDefaults(defaults *RecordList) *RecordList {
	r.conditions = slices.Concat(defaults.conditions, r.conditions)
	r.modifiers = slices.Concat(defaults.modifiers, r.modifiers)
	if r.only == nil {
		r.only = defaults.only
	}
	if r.sorts == nil {
		r.sorts = defaults.sorts
	}
	if r.sort == nil && r.direction == nil {
		r.sort, r.direction = defaults.sort, defaults.direction
	}
	if r.sizes == nil {
		r.sizes = defaults.sizes
	}
	if r.defaultSize == nil {
		r.defaultSize = defaults.defaultSize
	}
	if r.filters == nil {
		if r.amend == nil {
			r.filters, r.amend = defaults.filters, defaults.amend
		} else {
			r.filters = defaults.resolvedFilters
		}
	}

	return &r
}

func (r *RecordList) resolvedFilters(ctx context.Context) ([]ListFilter, error) {
	var filters []ListFilter
	var err error
	if r.filters != nil {
		filters, err = r.filters(ctx)
		if err != nil {
			return nil, err
		}
	}
	if r.amend != nil {
		copies := make([]ListFilter, len(filters))
		for index, filter := range filters {
			copies[index] = filter.Clone()
		}
		filters, err = r.amend(ctx, copies)
		if err != nil {
			return nil, err
		}
	}
	seen := map[string]bool{}
	for _, filter := range filters {
		if nilResourceDefinition(filter) || filter.Name() == "" || seen[filter.Name()] {
			return nil, errors.New("filament: list filters need unique, non-empty names")
		}
		seen[filter.Name()] = true
	}

	return filters, nil
}

func validatePageSizes(sizes []int) error {
	if len(sizes) == 0 || slices.Min(sizes) < 1 {
		return errors.New("filament: a list needs one or more positive page sizes")
	}

	return nil
}

func (r *RecordList) page(ctx context.Context, options ListOptions) (pagination.Page, error) {
	sizes := []int{5, 10, 25, 50}
	var err error
	if r.sizes != nil {
		sizes, err = r.sizes(ctx)
		if err != nil {
			return pagination.Page{}, err
		}
		if err := validatePageSizes(sizes); err != nil {
			return pagination.Page{}, err
		}
	}

	defaultSize := 10
	if r.defaultSize != nil {
		defaultSize, err = r.defaultSize(ctx)
		if err != nil {
			return pagination.Page{}, err
		}
		if !slices.Contains(sizes, defaultSize) {
			return pagination.Page{}, errors.New("filament: the default page size must be one of the permitted page sizes")
		}
	} else if !slices.Contains(sizes, defaultSize) {
		defaultSize = sizes[0]
	}
	page := pagination.Page{Number: cmp.Or(options.Page, 1), Size: cmp.Or(options.PerPage, defaultSize)}
	// Reject requests that Laravel's paginator would silently clamp.
	if !slices.Contains(sizes, page.Size) || page.Number < 1 || page.Number > math.MaxUint32 || page.Number > math.MaxInt/page.Size {
		return pagination.Page{}, errors.New("filament: invalid page or page size")
	}

	return page, nil
}

func (r *RecordList) apply[T any](ctx context.Context, query *model.Builder[T], options ListOptions, fields map[string]resourceField, key string) (*model.Builder[T], error) {
	for _, modifier := range r.modifiers {
		modify, ok := modifier.(func(context.Context, *model.Builder[T]) *model.Builder[T])
		if !ok {
			return nil, errors.New("filament: list query must use the resource model")
		}
		query = restrictQuery(ctx, query, key, nil, modify)
	}
	for _, condition := range r.conditions {
		value := condition.value
		if callback := reflect.ValueOf(value); callback.Kind() == reflect.Func {
			results := callback.Call([]reflect.Value{reflect.ValueOf(ctx)})
			if err, _ := results[1].Interface().(error); err != nil {
				return nil, err
			}
			value = results[0].Interface()
		}
		query = query.WhereEq(condition.column, value)
	}
	filters, err := r.resolvedFilters(ctx)
	if err != nil {
		return nil, err
	}
	available := map[string]ListFilter{}
	for _, filter := range filters {
		available[filter.Name()] = filter
	}
	for name, value := range options.Filters {
		filter := available[name]
		if filter == nil {
			return nil, errors.New("filament: invalid filter")
		}
		column := filter.Column()
		if _, ok := fields[column]; !ok {
			return nil, errors.New("filament: invalid filter")
		}
		value, err := filter.ResolveValue(ctx, value)
		if err != nil {
			return nil, err
		}
		query = query.WhereEq(column, value)
	}

	sort := options.Sort
	requested := cmp.Or(options.Direction, "asc")
	direction, err := db.ParseDirection(requested)
	if err != nil {
		return nil, err
	}
	if requested != direction.String() {
		return nil, errors.New("filament: invalid sort direction")
	}
	if sort == "" {
		direction = db.Asc
		if r.direction != nil {
			direction, err = r.direction(ctx)
			if err != nil {
				return nil, err
			}
			if direction != db.Asc && direction != db.Desc {
				return nil, errors.New("filament: invalid default sort direction")
			}
		}
		if r.sort != nil {
			sort, err = r.sort(ctx)
			if err != nil {
				return nil, err
			}
		}
	} else {
		sortable := fields[sort].sortable
		if sortable == nil || r.sorts != nil && !slices.Contains(r.sorts, sort) {
			return nil, errors.New("filament: invalid sort")
		}
		allowed, err := sortable(ctx)
		if err != nil {
			return nil, err
		}
		if !allowed {
			return nil, errors.New("filament: invalid sort")
		}
	}
	if sort != "" {
		field, readable := fields[sort]
		if !readable {
			return nil, errors.New("filament: invalid sort")
		}
		query = query.OrderByDirection(field.Column, direction)
	}
	if sort != key {
		query = query.OrderByDirection(key, direction)
	}

	return query, nil
}
