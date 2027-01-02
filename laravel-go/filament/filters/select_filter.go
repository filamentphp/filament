package filters

import (
	"context"
	"errors"
	"reflect"
	"slices"
	"sync"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/model"
)

// SelectFilter limits equality comparisons to enabled option keys, or
// matches records related to the chosen records of a relationship.
type SelectFilter struct {
	TextFilter
	choices         []forms.SelectOption
	options         map[string]optionKey
	load            *func(context.Context) ([]forms.SelectOption, error)
	multiple        func(context.Context) (bool, error)
	relationship    *filterRelationship
	searchable      func(context.Context) (bool, error)
	searchColumns   []string
	preload         func(context.Context) (bool, error)
	optionsLimit    func(context.Context) (int, error)
	caseInsensitive func(context.Context) (bool, error)
	selectable      func(context.Context) (bool, error)
	native          func(context.Context) (bool, error)
	hasEmptyOption  bool
	emptyLabel      func(context.Context) (string, error)
	modify          func(*forms.Select)
	authorize       func(*forms.Select)
	label           func(*forms.Select)
}

// filterRelationship configures the filter's select with the relationship of
// the filtered model, and matches records with the keys the select checked.
type filterRelationship struct {
	configure func(ctx context.Context, field *forms.Select) error
	query     any
}

type optionKey struct {
	value any
	order int
}

var _ filament.ListFilter = (*SelectFilter)(nil)

// NewSelectFilter returns a filter with no permitted values yet.
func NewSelectFilter(name string) *SelectFilter {
	return &SelectFilter{TextFilter: *NewTextFilter(name)}
}

// NewSelectFilterFromAttribute filters the case's attribute, keeps the case,
// and permits the options set by [filament.Attribute.Options] when they're a
// fixed list. Otherwise a model field can supply its own Options method.
// Options callbacks and expressions need a form, so they aren't copied.
func NewSelectFilterFromAttribute(attributeCase filament.HasAttribute) *SelectFilter {
	attribute := attributeCase.Attribute()
	filter := NewSelectFilter(attribute.Name())
	filter.fromAttribute(attributeCase)
	if options, ok := fields.AttributeOptions(attribute).([]forms.SelectOption); ok {
		filter.Options(options)
	} else {
		filter.Options(func(ctx context.Context) ([]forms.SelectOption, error) {
			if infer, ok := ctx.Value(fields.FilterOptions{}).(func(*filament.Attribute) []forms.SelectOption); ok {
				return infer(attribute), nil
			}

			return nil, nil
		})
	}

	return filter
}

// Label replaces the label of the filter's select.
func (f *SelectFilter) Label[V string | func(context.Context) (string, error)](label V) *SelectFilter {
	f.TextFilter.Label(label)

	return f
}

// Attribute changes which column this filter compares.
func (f *SelectFilter) Attribute(column string) *SelectFilter {
	f.attribute = column

	return f
}

// WithoutAttribute restores the attribute with the filter's name.
func (f *SelectFilter) WithoutAttribute() *SelectFilter {
	return f.Attribute(f.name)
}

// Default selects an option when a table first loads or is reset.
func (f *SelectFilter) Default[V filterDefault](state V) *SelectFilter {
	f.TextFilter.Default(state)

	return f
}

// WithoutDefault removes the table's initial selection.
func (f *SelectFilter) WithoutDefault() *SelectFilter {
	f.TextFilter.WithoutDefault()

	return f
}

// Options replaces the choices with value and label pairs, select options or
// a callback that runs when comparing, displaying or describing this filter.
func (f *SelectFilter) Options[V [][2]string | []forms.SelectOption | func(context.Context) ([]forms.SelectOption, error)](options V) *SelectFilter {
	switch value := any(options).(type) {
	case [][2]string:
		fixed := make([]forms.SelectOption, len(value))
		for index, pair := range value {
			fixed[index] = forms.NewSelectOption(pair[0], pair[1])
		}

		return f.Options(fixed)
	case []forms.SelectOption:
		fixed, err := optionKeys(value)
		if err != nil {
			panic(err)
		}
		f.choices = slices.Clone(value)
		for index := range f.choices {
			f.choices[index].Options = slices.Clone(f.choices[index].Options)
		}
		f.options, f.load = fixed, nil
	case func(context.Context) ([]forms.SelectOption, error):
		if value == nil {
			panic("filament: Options takes a callback, not nil")
		}
		f.choices, f.options, f.load = nil, nil, &value
	}

	return f
}

// Multiple lets the user choose several options, and matches records that
// match any of them. The filter's value is then a non-empty list.
func (f *SelectFilter) Multiple[V bool | func(context.Context) (bool, error)](multiple V) *SelectFilter {
	f.multiple = setting[bool](multiple)

	return f
}

// Relationship loads the options from the filtered model's belongs_to or
// belongs_to_many relationship, labelled by the related model's title column.
// Users may choose any record in the relationship query unless
// AuthorizeOptionUsing restricts them. The filter isn't tied to an attribute,
// and matches records related to any chosen record.
func (f *SelectFilter) Relationship[Parent, Related any, V string | func(context.Context) (string, error)](name string, title V) *SelectFilter {
	resolveTitle := setting[string](title)
	// Probe the relationship once for the columns its condition compares.
	relation, key := fields.FilterRelationship(forms.NewSelect(f.name).RelationshipWithoutTitle[Parent, Related](name), nil)
	f.relationship = &filterRelationship{
		configure: func(ctx context.Context, field *forms.Select) error {
			title, err := resolveTitle(ctx)
			if err != nil {
				return err
			}
			field.Relationship[Parent, Related](name, title)

			return nil
		},
		query: func(ctx context.Context, query *model.Builder[Parent], value any) (*model.Builder[Parent], error) {
			// Only related records the tenant can see count, so the empty option also matches
			// records related to another tenant's record.
			scope, err := (&filament.Context{Context: ctx}).TenantScope[Related]()
			if err != nil {
				return nil, err
			}
			values, ok := value.([]any)
			if !ok {
				values = []any{value}
			}
			var related []any
			empty := false
			for _, value := range values {
				if value == fields.EmptyRelationshipOption {
					empty = true
				} else {
					related = append(related, value)
				}
			}

			return query.WhereGroup(func(group *model.Builder[Parent]) *model.Builder[Parent] {
				if len(related) > 0 {
					// tenantquery:allow model.HasWhere: The related records are scoped to the tenant.
					group = group.HasWhere[Related](relation, func(records *model.Builder[Related]) *model.Builder[Related] {
						return scope(records).WhereIn(key, related)
					})
				}
				switch {
				case empty && len(related) > 0:
					// tenantquery:allow model.OrDoesntHaveWhere: The related records are scoped to the tenant.
					group = group.OrDoesntHaveWhere[Related](relation, scope)
				case empty:
					// tenantquery:allow model.DoesntHaveWhere: The related records are scoped to the tenant.
					group = group.DoesntHaveWhere[Related](relation, scope)
				}

				return group
			}), nil
		},
	}

	return f
}

// RelationshipWithoutTitle uses GetOptionLabelFromRecordUsing for labels and
// the related key for default ordering and searching.
func (f *SelectFilter) RelationshipWithoutTitle[Parent, Related any](name string) *SelectFilter {
	return f.Relationship[Parent, Related](name, "")
}

// RelationshipModifyQueryUsing filters or orders the related models the
// options come from. Only records this query returns can be chosen. The
// search text is nil outside a search.
func (f *SelectFilter) RelationshipModifyQueryUsing[T any](modify func(ctx *filament.Context, query *model.Builder[T], search *string) *model.Builder[T]) *SelectFilter {
	f.modify = func(field *forms.Select) { field.RelationshipModifyQueryUsing(modify) }

	return f
}

// AuthorizeOptionUsing checks each related record when listing options and
// again before filtering. Return an auth.Denial to omit the option. Other
// errors abort the request.
func (f *SelectFilter) AuthorizeOptionUsing[T any](authorize func(ctx *filament.Context, record *T) error) *SelectFilter {
	f.authorize = func(field *forms.Select) { field.AuthorizeOptionUsing(authorize) }

	return f
}

// GetOptionLabelFromRecordUsing labels each relationship option, and the
// filter indicator, from its related record.
func (f *SelectFilter) GetOptionLabelFromRecordUsing[T any, V string | filament.HTMLString](label func(ctx *filament.Context, record *T) (V, error)) *SelectFilter {
	f.label = func(field *forms.Select) { field.GetOptionLabelFromRecordUsing(label) }

	return f
}

// EmptyRelationshipOption adds an option, with the key "__empty", that
// matches records without a related record.
func (f *SelectFilter) EmptyRelationshipOption(hasEmptyOption bool) *SelectFilter {
	f.hasEmptyOption = hasEmptyOption

	return f
}

// EmptyRelationshipOptionLabel replaces the empty option's label, "None"
// until it's set.
func (f *SelectFilter) EmptyRelationshipOptionLabel[V string | func(context.Context) (string, error)](label V) *SelectFilter {
	f.emptyLabel = setting[string](label)

	return f
}

// Searchable lets the user search the options. A list of columns searches
// those columns of the related model. Until it's set, a filter is searchable
// when it's multiple.
func (f *SelectFilter) Searchable[V bool | []string | func(context.Context) (bool, error)](searchable V) *SelectFilter {
	f.searchColumns = nil
	if columns, ok := any(searchable).([]string); ok {
		f.searchColumns = slices.Clone(columns)
		f.searchable = setting[bool](true)
	} else {
		f.searchable = setting[bool](searchable)
	}

	return f
}

// Preload lists a searchable relationship filter's first options before the
// user searches.
func (f *SelectFilter) Preload[V bool | func(context.Context) (bool, error)](preload V) *SelectFilter {
	f.preload = setting[bool](preload)

	return f
}

// OptionsLimit sets how many options a searchable filter shows, or how many a
// relationship filter loads at a time, 50 until it's set.
func (f *SelectFilter) OptionsLimit[V int | func(context.Context) (int, error)](limit V) *SelectFilter {
	f.optionsLimit = setting[int](limit)

	return f
}

// ForceSearchCaseInsensitive controls whether relationship searches ignore
// case, which they do until it's set.
func (f *SelectFilter) ForceSearchCaseInsensitive[V bool | func(context.Context) (bool, error)](insensitive V) *SelectFilter {
	f.caseInsensitive = setting[bool](insensitive)

	return f
}

// SelectablePlaceholder sets whether the user can choose the placeholder to
// clear a single filter, which they can unless this is false.
func (f *SelectFilter) SelectablePlaceholder[V bool | func(context.Context) (bool, error)](selectable V) *SelectFilter {
	f.selectable = setting[bool](selectable)

	return f
}

// Native sets whether a single filter without search uses the browser's own
// select, as forms.Select.Native() does. It does unless this is false.
func (f *SelectFilter) Native[V bool | func(context.Context) (bool, error)](native V) *SelectFilter {
	f.native = setting[bool](native)

	return f
}

// Column returns the attribute to compare, or nothing for a relationship
// filter, which isn't tied to one.
func (f *SelectFilter) Column() string {
	if f.relationship != nil {
		return ""
	}

	return f.attribute
}

// ResolveValue returns the configured key, preserving its database type, or
// a list of them for a multiple filter.
func (f *SelectFilter) ResolveValue(ctx context.Context, value any) (any, error) {
	invalid := filament.InvalidSelection("filters." + f.name)
	multiple, err := f.isMultiple(ctx)
	if err != nil {
		return nil, err
	}
	items := []any{value}
	if multiple {
		list := reflect.ValueOf(value)
		if list.Kind() != reflect.Slice || list.Len() == 0 {
			return nil, invalid
		}
		items = make([]any, list.Len())
		for index := range items {
			items[index] = list.Index(index).Interface()
		}
	}
	// Compare codes like `10` and `010` as text.
	var values []string
	seen := map[string]bool{}
	for _, item := range items {
		key := reflect.ValueOf(item)
		if !keys.IsScalar(key.Kind()) {
			return nil, invalid
		}
		if text := keys.String(key); !seen[text] {
			seen[text] = true
			values = append(values, text)
		}
	}

	var resolved []any
	if f.relationship != nil {
		resolved, err = f.relationshipKeys(ctx, values, multiple)
		if errors.Is(err, filament.ErrInvalidOption) {
			return nil, invalid
		}
		if err != nil {
			return nil, err
		}
	} else {
		options, err := f.resolve(ctx)
		if err != nil {
			return nil, err
		}
		for _, text := range values {
			option, ok := options.options[text]
			if !ok {
				return nil, invalid
			}
			resolved = append(resolved, option.value)
		}
	}
	if !multiple {
		return resolved[0], nil
	}

	return resolved, nil
}

// ForTable uses the same choices for the comparison and its local select.
func (f *SelectFilter) ForTable(ctx context.Context) (context.Context, filament.Field, error) {
	if f.relationship != nil {
		field, err := f.relationshipField(ctx)

		return ctx, field, err
	}
	resolved, err := f.resolve(ctx)
	if err != nil {
		return ctx, nil, err
	}
	if f.load != nil {
		ctx = context.WithValue(ctx, selectOptionsKey{f}, resolved)
	}
	field, err := f.selectField(ctx)
	if err != nil {
		return ctx, nil, err
	}

	return ctx, field.Options(resolved.choices), nil
}

// Clone returns a copy for a list to customize.
func (f *SelectFilter) Clone() filament.ListFilter { return new(*f) }

func (f *SelectFilter) selectFilter() *SelectFilter { return f }

func (f *SelectFilter) isMultiple(ctx context.Context) (bool, error) {
	if f.multiple == nil {
		return false, nil
	}

	return f.multiple(ctx)
}

// selectField returns the filter's select without its options.
func (f *SelectFilter) selectField(ctx context.Context) (*forms.Select, error) {
	multiple, err := f.isMultiple(ctx)
	if err != nil {
		return nil, err
	}
	placeholder := "filament-tables::table.filters.select.placeholder"
	if multiple {
		placeholder = "filament-tables::table.filters.multi_select.placeholder"
	}
	field := forms.NewSelect(f.name).Placeholder(localization.Get(ctx, placeholder))
	label, err := f.fieldLabel(ctx)
	if err != nil {
		return nil, err
	}
	if label != "" {
		field.Label(label)
	}
	// A relationship would otherwise choose multiple from its kind.
	if multiple || f.relationship != nil {
		field.Multiple(multiple)
	}
	if f.selectable != nil {
		selectable, err := f.selectable(ctx)
		if err != nil {
			return nil, err
		}
		field.SelectablePlaceholder(selectable)
	}
	if f.native != nil {
		native, err := f.native(ctx)
		if err != nil {
			return nil, err
		}
		field.Native(native)
	}
	if f.searchColumns != nil {
		field.Searchable(f.searchColumns)
	} else if f.searchable != nil {
		searchable, err := f.searchable(ctx)
		if err != nil {
			return nil, err
		}
		field.Searchable(searchable)
	}
	if f.optionsLimit != nil {
		limit, err := f.optionsLimit(ctx)
		if err != nil {
			return nil, err
		}
		field.OptionsLimit(limit)
	}

	return field, nil
}

// relationshipField returns the select that lists and checks a relationship
// filter's options.
func (f *SelectFilter) relationshipField(ctx context.Context) (*forms.Select, error) {
	field, err := f.selectField(ctx)
	if err != nil {
		return nil, err
	}
	if err := f.relationship.configure(ctx, field); err != nil {
		return nil, err
	}
	for _, configure := range []func(*forms.Select){f.modify, f.authorize, f.label} {
		if configure != nil {
			configure(field)
		}
	}
	if f.preload != nil {
		preload, err := f.preload(ctx)
		if err != nil {
			return nil, err
		}
		field.Preload(preload)
	}
	if f.caseInsensitive != nil {
		insensitive, err := f.caseInsensitive(ctx)
		if err != nil {
			return nil, err
		}
		field.ForceSearchCaseInsensitive(insensitive)
	}
	var emptyLabel *string
	if f.hasEmptyOption {
		label := localization.Get(ctx, "filament-tables::table.filters.select.relationship.empty_option_label")
		if f.emptyLabel != nil {
			if label, err = f.emptyLabel(ctx); err != nil {
				return nil, err
			}
		}
		emptyLabel = &label
	}
	fields.FilterRelationship(field, emptyLabel)

	return field, nil
}

// relationshipKeys returns the native key of each value that the
// relationship's options authorize, or [filament.ErrInvalidOption].
func (f *SelectFilter) relationshipKeys(ctx context.Context, values []string, multiple bool) ([]any, error) {
	field, err := f.relationshipField(ctx)
	if err != nil {
		return nil, err
	}
	here, ok := ctx.(*filament.Context)
	if !ok {
		here = &filament.Context{Context: ctx}
	}
	var value any = values
	if !multiple {
		value = values[0]
	}

	return field.Association().AuthorizedKeys(here, value)
}

// setting returns a callback for a fixed value or a callback of type T.
func setting[T any](value any) func(context.Context) (T, error) {
	if resolve, ok := value.(func(context.Context) (T, error)); ok {
		if resolve == nil {
			panic("filament: a filter setting takes a callback, not nil")
		}

		return resolve
	}
	fixed := value.(T)

	return func(context.Context) (T, error) { return fixed, nil }
}

func init() {
	type selectable interface{ selectFilter() *SelectFilter }
	fields.RelationshipFilterQuery = func(filter any) any {
		if selected, ok := filter.(selectable); ok && selected.selectFilter().relationship != nil {
			return selected.selectFilter().relationship.query
		}

		return nil
	}
	fields.SelectFilterMultiple = func(ctx context.Context, filter any) (bool, error) {
		if selected, ok := filter.(selectable); ok {
			return selected.selectFilter().isMultiple(ctx)
		}

		return false, nil
	}
	fields.ShareSelectFilterOptions = func(ctx context.Context, source, override any) context.Context {
		original, hasSource := source.(selectable)
		selected, hasOverride := override.(selectable)
		if !hasSource || !hasOverride {
			return ctx
		}
		// A cloned filter retains its loader unless Options replaced it.
		base, filter := original.selectFilter(), selected.selectFilter()
		if base.load == nil || base.load != filter.load {
			return ctx
		}
		load := sync.OnceValues(func() (*SelectFilter, error) { return base.resolve(ctx) })

		return context.WithValue(context.WithValue(ctx, selectOptionsKey{base}, load), selectOptionsKey{filter}, load)
	}
	fields.SelectFilterValues = func(ctx context.Context, filter any) (context.Context, []string, error) {
		selectFilter, ok := filter.(selectable)
		if !ok {
			return ctx, nil, nil
		}
		original := selectFilter.selectFilter()
		resolved, err := original.resolve(ctx)
		if err != nil {
			return ctx, nil, err
		}
		if original.load != nil {
			ctx = context.WithValue(ctx, selectOptionsKey{original}, resolved)
		}
		values := make([]string, len(resolved.options))
		for value, key := range resolved.options {
			values[key.order] = value
		}

		return ctx, values, nil
	}
}

type selectOptionsKey struct{ filter *SelectFilter }

func (f *SelectFilter) resolve(ctx context.Context) (*SelectFilter, error) {
	if f.load == nil {
		return f, nil
	}
	switch resolved := ctx.Value(selectOptionsKey{f}).(type) {
	case *SelectFilter:
		return resolved, nil
	case func() (*SelectFilter, error):
		return resolved()
	}
	choices, err := (*f.load)(ctx)
	if err != nil {
		return nil, err
	}
	allowed, err := optionKeys(choices)
	if err != nil {
		return nil, err
	}

	return &SelectFilter{TextFilter: f.TextFilter, choices: choices, options: allowed}, nil
}

func optionKeys(options []forms.SelectOption) (map[string]optionKey, error) {
	allowed := make(map[string]optionKey, len(options))
	for _, option := range options {
		choices := option.Options
		if choices == nil {
			choices = []forms.SelectOption{option}
		}
		for _, choice := range choices {
			if choice.Options != nil {
				return nil, errors.New("filament: select option groups cannot contain groups")
			}
			if choice.Disabled {
				continue
			}
			key := choice.Key()
			if previous, exists := allowed[choice.Value]; !exists {
				allowed[choice.Value] = optionKey{key, len(allowed)}
			} else if previous.value != key {
				return nil, errors.New("filament: ambiguous select filter value")
			}
		}
	}

	return allowed, nil
}
