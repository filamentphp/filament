package filament

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
)

// errSourceSummaries rejects summaries, which a data source's records have no channel for.
var errSourceSummaries = errors.New("filament: a data source does not support summaries")

// Resolve each declaration once for this caller. Check each consumer against
// its immediate parent, so a named list or API cannot restore a removed choice.
func (s *DataSource) narrowList(ctx context.Context, lists []*RecordList, providerLists int, selected map[string]bool, attributes map[string]resourceField) (*RecordList, error) {
	resolved := NewRecordList()
	sizes := []int{5, 10, 25, 50}
	mode := PaginationModeDefault
	var groups []*Group
	var fallback, fixed *Group
	var filters []ListFilter
	options := map[string]context.Context{}
	var named []string
	for _, sort := range lists[0].sortQueries {
		named = append(named, sort.name)
	}
	// Validate the provider's declarations against its own cases, not the
	// subset selected by the resource or readable by this caller.
	declared, fields := selected, attributes
	if s.attributes != nil {
		declared = make(map[string]bool, len(s.attributes))
		fields = make(map[string]resourceField, len(s.attributes))
		for _, definition := range s.attributes {
			declared[definition.Name()] = true
			fields[definition.Name()] = resourceField{attribute: definition.(*Attribute)}
		}
	}
	names := slices.Collect(maps.Keys(declared))
	sorts := slices.Clone(named)
	for _, name := range names {
		if attribute := fields[name].attribute; attribute == nil || attribute.sortable != nil {
			sorts = append(sorts, name)
		}
	}
	var providerSorts, consumerSorts []string
	for index, list := range lists {
		if index == providerLists {
			// A named order that matches an omitted case is still bound to it.
			omitted := func(name string) bool { return declared[name] && !selected[name] }
			named = slices.DeleteFunc(named, omitted)
			resolved.sortQueries = slices.DeleteFunc(resolved.sortQueries, func(sort listSort) bool { return omitted(sort.name) })
			providerSorts = sorts
			names = slices.DeleteFunc(slices.Clone(names), omitted)
			sorts = slices.DeleteFunc(slices.Clone(sorts), omitted)
			declared, fields = selected, attributes
			// Keep omitted columns out of the inherited choices supplied to
			// consumer callbacks as well as the final request controls.
			filters = slices.DeleteFunc(slices.Clone(filters), func(filter ListFilter) bool {
				_, condition := filter.(namedFilter)
				return !condition && !selected[filter.Column()]
			})
			groups = slices.DeleteFunc(groups, func(group *Group) bool { return !selected[group.GetColumn()] })
			if fallback != nil && !selected[fallback.GetColumn()] {
				fallback, fixed = nil, nil
			}
		}
		if list == nil {
			continue
		}
		if index >= providerLists && (list.sort != nil || list.direction != nil) {
			providerSorts = nil
		}
		if len(list.modifiers)+len(list.conditions) > 0 || list.searchUsing != nil {
			return nil, errors.New("filament: data sources apply their own filtering, search and sorting")
		}
		if len(list.summarizers) > 0 {
			return nil, errSourceSummaries
		}
		for _, sort := range list.sortQueries {
			if sort.query != nil || !slices.Contains(named, sort.name) {
				return nil, errors.New("filament: define named sorts on the data source without a model query")
			}
		}
		if list.sizes != nil {
			requested, err := list.sizes(ctx)
			if err != nil {
				return nil, err
			}
			if err := validatePageSizes(requested); err != nil {
				return nil, err
			}
			if index > 0 && !sourceSubset(requested, sizes) {
				return nil, errors.New("filament: use only page sizes supported by the data source list")
			}
			sizes = requested
		}
		if list.paginationMode != nil {
			requested, err := list.paginationMode(ctx)
			if err != nil {
				return nil, err
			}
			if index > 0 && requested != mode {
				return nil, errors.New("filament: use the pagination mode supported by the data source")
			}
			mode = requested
		}
		if list.only != nil {
			if !sourceSubset(list.only, names) {
				return nil, errors.New("filament: unsupported data source attribute")
			}
			names = list.only
		}
		if !sourceSubset(list.sorts, sorts) || !sourceSubset(list.searchable, names) || !sourceSubset(list.individual, names) {
			return nil, errors.New("filament: unsupported data source sort or search attribute")
		}
		if list.sorts != nil {
			for _, name := range list.sorts {
				if declared[name] && !slices.Contains(names, name) {
					return nil, fmt.Errorf("filament: data source sort %q is excluded by Only", name)
				}
			}
			if index >= providerLists {
				consumerSorts = append(consumerSorts, list.sorts...)
			}
			sorts = list.sorts
		}
		if index > 0 {
			if !sourceSubset(list.individual, resolved.individual) || resolved.searchable != nil && !sourceSubset(list.searchable, resolved.searchable) {
				return nil, errors.New("filament: use only searches supported by the data source list")
			}
			if resolved.searchable == nil {
				for _, name := range list.searchable {
					if attribute := fields[name].attribute; attribute != nil {
						allowed, err := attribute.IsSearchable(ctx)
						if err != nil {
							return nil, err
						}
						if !allowed {
							return nil, fmt.Errorf("filament: the data source does not support searching %q", name)
						}
					}
				}
			}
		}
		var err error
		if list.filters != nil || list.amend != nil {
			filters, err = list.sourceFilters(ctx, filters, declared, options, index > 0)
			if err != nil {
				return nil, err
			}
		}
		if list.groups != nil {
			requested, err := list.resolvedGroups(ctx, groups)
			if err != nil {
				return nil, err
			}
			for position, group := range requested {
				if group.order != nil {
					return nil, errors.New("filament: group queries require a model")
				}
				if index > 0 {
					parent := slices.IndexFunc(groups, func(original *Group) bool { return original.id == group.id })
					if parent < 0 || group.column != "" && group.column != groups[parent].GetColumn() {
						return nil, fmt.Errorf("filament: unsupported data source group %q", group.id)
					}
					requested[position] = groups[parent]
				} else if !declared[group.GetColumn()] {
					return nil, fmt.Errorf("filament: unknown data source grouping attribute %q", group.GetColumn())
				}
			}
			groups = requested
		}
		if list.defaultGroup != nil {
			fallback, err = list.defaultGroup(ctx)
			if err != nil {
				return nil, err
			}
		}
		if fallback != nil {
			selectable := slices.ContainsFunc(groups, func(group *Group) bool { return group.id == fallback.id })
			if index == 0 && !selectable && declared[fallback.GetColumn()] {
				fixed = fallback
			}
			if fallback.order != nil || !selectable && (fixed == nil || fallback.id != fixed.id) {
				return nil, errors.New("filament: unsupported default data source group")
			}
			if !selectable {
				fallback = fixed
			}
		}
		resolved = list.withDefaults(resolved)
	}
	if mode == PaginationModeCursor && (len(groups)+len(named) != 0 || fallback != nil) {
		return nil, errors.New("filament: cursor pagination does not support groups or named sorts")
	}
	column, direction, err := resolved.defaultOrder(ctx)
	if err != nil {
		return nil, err
	}
	if !selected[column] && slices.Contains(providerSorts, column) && !slices.Contains(named, column) {
		column = ""
	}
	if column != "" && (!slices.Contains(sorts, column) || declared[column] && !slices.Contains(names, column)) {
		return nil, errors.New("filament: unsupported default data source sort")
	}
	// A consumer's explicit Sorts must respect the resource's restrictions,
	// even when the request doesn't specify an order.
	for index, name := range append(consumerSorts, column) {
		field := attributes[name]
		if field.attribute == nil || slices.Contains(named, name) {
			continue
		}
		allowed, err := field.attribute.IsSortable(ctx)
		if err != nil {
			return nil, err
		}
		if !allowed && (index < len(consumerSorts) || providerSorts == nil) {
			return nil, fmt.Errorf("filament: the data source does not support sorting by %q", name)
		}
		copy := *field.attribute
		copy.Sortable(allowed)
		field.attribute = &copy
		attributes[name] = field
		if !allowed {
			column = ""
		}
	}
	resolved.inheritedFilters = nil
	resolved.filterOptions = options
	resolved.defaultGroup = resourceSetting[*Group](fallback)

	return resolved.Filters(filters).Groups(groups).DefaultSort(column).DefaultSortDirection(direction).Paginated(sizes...).PaginationMode(mode), nil
}

func sourceSubset[T comparable](requested, allowed []T) bool {
	return !slices.ContainsFunc(requested, func(value T) bool { return !slices.Contains(allowed, value) })
}

func (r RecordList) sourceFilters(ctx context.Context, inherited []ListFilter, declared map[string]bool, options map[string]context.Context, restrict bool) ([]ListFilter, error) {
	if r.amend != nil {
		r.inheritedFilters = NewRecordList().Filters(inherited)
	}
	filters, err := r.resolvedFilters(ctx)
	if err != nil {
		return nil, err
	}
	for _, filter := range filters {
		if _, builder := filter.(*QueryBuilder); builder {
			return nil, errors.New("filament: query builder filters require a model")
		}
		if relationshipFilterQuery(filter) != nil {
			return nil, fmt.Errorf("filament: the %q filter's relationship requires a model query", filter.Name())
		}
		ternary, isTernary := ternaryOf(filter)
		if named, ok := filter.(namedFilter); ok {
			if named.condition().query != nil || named.condition().baseQuery != nil {
				return nil, fmt.Errorf("filament: filter %q requires a model query", filter.Name())
			}
		} else if isTernary && ternary.NeedsModelQuery() {
			return nil, fmt.Errorf("filament: filter %q requires a model query", filter.Name())
		} else if !declared[filter.Column()] {
			return nil, fmt.Errorf("filament: unknown data source filter attribute %q", filter.Column())
		}
		if !restrict {
			continue
		}
		index := slices.IndexFunc(inherited, func(original ListFilter) bool { return original.Name() == filter.Name() })
		if index < 0 || inherited[index].Column() != filter.Column() || !reflect.DeepEqual(filterAttributeCase(inherited[index]), filterAttributeCase(filter)) || reflect.TypeOf(inherited[index]) != reflect.TypeOf(filter) {
			return nil, fmt.Errorf("filament: unsupported data source filter %q", filter.Name())
		}
		// The records callback reads a ternary value as filled or as a stored boolean.
		if source, _ := ternaryOf(inherited[index]); isTernary && source.Nullable != ternary.Nullable {
			return nil, fmt.Errorf("filament: unsupported data source filter %q", filter.Name())
		}
		// Use the same choices to validate the declaration, describe controls and check input.
		here := options[filter.Name()]
		if here == nil {
			here = ctx
		}
		here = fields.ShareSelectFilterOptions(here, inherited[index], filter)
		here, allowed, err := fields.SelectFilterValues(here, inherited[index])
		if err != nil {
			return nil, err
		}
		here, requested, err := fields.SelectFilterValues(here, filter)
		if err != nil {
			return nil, err
		}
		if !sourceSubset(requested, allowed) {
			return nil, fmt.Errorf("filament: unsupported options for data source filter %q", filter.Name())
		}
		options[filter.Name()] = here
	}

	return filters, nil
}
