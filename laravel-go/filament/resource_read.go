package filament

import (
	"cmp"
	"errors"
	"math"
	"reflect"
	"slices"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
)

// Read is a [RecordRead] or [ListRead] offered by a resource.
type Read interface{ resourceRead() }

type read struct {
	name string
	only []string
}

func newRead(name []string) read {
	if len(name) == 0 {
		return read{}
	}
	if len(name) != 1 || name[0] == "" {
		panic("filament: a named read takes one non-empty name")
	}

	return read{name: name[0]}
}

func (*read) resourceRead() {}

// RecordRead selects attributes for one record by key.
type RecordRead struct{ read }

// NewRecordRead returns the default record read or one with the given name.
func NewRecordRead(name ...string) *RecordRead {
	return &RecordRead{newRead(name)}
}

// Only narrows the resource's readable attributes to these columns.
func (r *RecordRead) Only(columns ...string) *RecordRead {
	r.only = append([]string{}, columns...)

	return r
}

// WithoutOnly restores the resource's selection of readable attributes.
func (r *RecordRead) WithoutOnly() *RecordRead {
	r.only = nil

	return r
}

// ListOptions requests a page of a list. Zero values use the unnamed read,
// its default order and page size, and page one.
type ListOptions struct {
	Read      string
	Filters   map[string]any
	Sort      string
	Direction string
	Page      int
	PerPage   int
}

// ListRead defines a paginated list within the resource's scope.
type ListRead struct {
	read
	conditions []readCondition
	filters    []string
	sorts      []string
	sort       string
	direction  db.Direction
	sizes      []int
}

type readCondition struct {
	column string
	value  any
}

// NewListRead returns the default list read or one with the given name.
func NewListRead(name ...string) *ListRead {
	return &ListRead{read: newRead(name), sizes: []int{5, 10, 25, 50}}
}

// Only narrows the resource's readable attributes to these columns.
func (r *ListRead) Only(columns ...string) *ListRead {
	r.only = append([]string{}, columns...)

	return r
}

// WithoutOnly restores the resource's selection of readable attributes.
func (r *ListRead) WithoutOnly() *ListRead {
	r.only = nil

	return r
}

// Where adds a fixed equality condition, independent of caller-supplied filters.
func (r *ListRead) Where[V cmp.Ordered | ~bool](column string, value V) *ListRead {
	r.conditions = append(r.conditions, readCondition{column, value})

	return r
}

// Filters sets the readable columns callers may filter by equality.
func (r *ListRead) Filters(columns ...string) *ListRead {
	r.filters = slices.Clone(columns)

	return r
}

// Sorts sets the readable columns callers may order the list by.
func (r *ListRead) Sorts(columns ...string) *ListRead {
	r.sorts = slices.Clone(columns)

	return r
}

// DefaultSort orders the list by a readable column, ascending, when no sort is requested.
func (r *ListRead) DefaultSort(column string) *ListRead {
	r.sort, r.direction = column, db.Asc

	return r
}

// DefaultSortDirection sets the direction of the default order to db.Asc or db.Desc.
func (r *ListRead) DefaultSortDirection(direction db.Direction) *ListRead {
	if direction != db.Asc && direction != db.Desc {
		panic("filament: invalid default sort direction")
	}
	r.direction = direction

	return r
}

// WithoutDefaultSort restores ascending primary key order when no sort is requested.
func (r *ListRead) WithoutDefaultSort() *ListRead {
	r.sort, r.direction = "", db.Asc

	return r
}

// Paginated replaces the permitted page sizes. The default size is 10 if
// permitted, or the first size otherwise.
func (r *ListRead) Paginated(sizes ...int) *ListRead {
	if len(sizes) == 0 || slices.Min(sizes) < 1 {
		panic("filament: a list needs one or more positive page sizes")
	}
	r.sizes = slices.Clone(sizes)

	return r
}

func (r *ListRead) page(options ListOptions) (pagination.Page, error) {
	page := pagination.Page{Number: cmp.Or(options.Page, 1), Size: cmp.Or(options.PerPage, 10)}
	if options.PerPage == 0 && !slices.Contains(r.sizes, 10) {
		page.Size = r.sizes[0]
	}
	// Reject requests that Laravel's paginator would silently clamp.
	if !slices.Contains(r.sizes, page.Size) || page.Number < 1 || page.Number > math.MaxUint32 || page.Number > math.MaxInt/page.Size {
		return pagination.Page{}, errors.New("filament: invalid page or page size")
	}

	return page, nil
}

func (r *ListRead) apply[T any](query *model.Builder[T], options ListOptions, fields map[string]db.Field, key string) (*model.Builder[T], error) {
	for _, condition := range r.conditions {
		query = query.WhereEq(condition.column, condition.value)
	}
	for column, value := range options.Filters {
		field, readable := fields[column]
		kind := reflect.ValueOf(value).Kind()
		scalar := integerOrString(kind) || kind == reflect.Bool || kind == reflect.Float32 || kind == reflect.Float64
		if !readable || !slices.Contains(r.filters, column) || !scalar {
			return nil, errors.New("filament: invalid filter")
		}
		query = query.WhereEq(field.Column, value)
	}

	sort := options.Sort
	requested := cmp.Or(options.Direction, "asc")
	direction, err := db.ParseDirection(requested)
	if err != nil || requested != direction.String() || sort != "" && !slices.Contains(r.sorts, sort) {
		return nil, errors.New("filament: invalid sort")
	}
	if sort == "" {
		sort, direction = r.sort, r.direction
	}
	query = query.Reorder()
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
