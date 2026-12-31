package filament

import (
	"context"
	"errors"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/db"
)

// Groups replaces the choices. A callback receives copies of inherited groups.
func (r *RecordList) Groups[V []string | []*Group | func(context.Context, []*Group) ([]*Group, error)](groups V) *RecordList {
	r.inheritedGroups, r.dynamicGroups = nil, false
	var definitions []*Group
	switch value := any(groups).(type) {
	case []string:
		for _, name := range value {
			definitions = append(definitions, NewGroup(name))
		}
	case []*Group:
		for _, group := range value {
			if group == nil || group.id == "" {
				panic("filament: expected a group with an ID")
			}
			definitions = append(definitions, new(*group))
		}
	case func(context.Context, []*Group) ([]*Group, error):
		if value == nil {
			panic("filament: Groups takes a callback, not nil")
		}
		r.groups, r.dynamicGroups = value, true

		return r
	}
	r.groups = func(context.Context, []*Group) ([]*Group, error) { return definitions, nil }

	return r
}

// DefaultGroup uses the matching choice, or fixes the group if it is not a choice.
func (r *RecordList) DefaultGroup[V string | *Group | func(context.Context) (string, error) | func(context.Context) (*Group, error)](group V) *RecordList {
	r.groupDirection = nil
	switch value := any(group).(type) {
	case string:
		r.defaultGroup = resourceSetting[*Group](NewGroup(value))
	case *Group:
		if value == nil || value.id == "" {
			panic("filament: use WithoutDefaultGroup to remove the default grouping")
		}
		r.defaultGroup = resourceSetting[*Group](new(*value))
	case func(context.Context) (string, error):
		if value == nil {
			panic("filament: DefaultGroup takes a callback, not nil")
		}
		r.defaultGroup = func(ctx context.Context) (*Group, error) {
			name, err := value(ctx)
			if err != nil || name == "" {
				return nil, err
			}

			return NewGroup(name), nil
		}
	case func(context.Context) (*Group, error):
		r.defaultGroup = resourceSetting[*Group](value)
	}

	return r
}

// DefaultGroupDirection sets the direction used when no group is requested.
func (r *RecordList) DefaultGroupDirection[V db.Direction | func(context.Context) (db.Direction, error)](direction V) *RecordList {
	if fixed, ok := any(direction).(db.Direction); ok && fixed != db.Asc && fixed != db.Desc {
		panic("filament: invalid default grouping direction")
	}
	r.groupDirection = resourceSetting[db.Direction](direction)

	return r
}

// WithoutDefaultGroup starts ungrouped, including on a list with an inherited default.
func (r *RecordList) WithoutDefaultGroup() *RecordList {
	r.defaultGroup, r.groupDirection = resourceSetting[*Group]((*Group)(nil)), nil

	return r
}

func (r *RecordList) resolvedGroups(ctx context.Context, inherited []*Group) ([]*Group, error) {
	if !r.restrictGroups && r.inheritedGroups != nil {
		var err error
		inherited, err = r.inheritedGroups.resolvedGroups(ctx, nil)
		if err != nil {
			return nil, err
		}
	}
	if r.groups == nil {
		return inherited, nil
	}
	copies := make([]*Group, len(inherited))
	for index, group := range inherited {
		copies[index] = new(*group)
	}
	definitions, err := r.groups(ctx, copies)
	if err != nil {
		return nil, err
	}
	indices := map[string]int{}
	var groups []*Group
	for _, group := range definitions {
		if group == nil || group.id == "" {
			return nil, errors.New("filament: expected a group with an ID")
		}
		if index, exists := indices[group.id]; exists {
			groups[index] = group
			continue
		}
		indices[group.id] = len(groups)
		groups = append(groups, group)
	}
	if r.restrictGroups {
		// A narrower interface can remove choices but cannot redefine their inputs or queries.
		return slices.DeleteFunc(inherited, func(group *Group) bool { _, allowed := indices[group.id]; return !allowed }), nil
	}

	return groups, nil
}

func (r *RecordList) resolveGrouping(ctx context.Context, selection *resolvedList, read listRead) error {
	options := &selection.options
	requested, direction := options.Grouping, options.GroupingDirection
	options.Grouping, options.GroupingDirection = nil, "asc"
	if direction != "" && (requested == nil || strings.TrimSpace(*requested) == "" || direction != "asc" && direction != "desc") {
		return InvalidSelection("groupingDirection")
	}
	source := r
	if r.restrictGroups {
		source = r.inheritedGroups
	}
	groups, err := source.resolvedGroups(ctx, nil)
	if err != nil {
		return err
	}
	var fallback, fixed *Group
	if source.defaultGroup != nil {
		fallback, err = source.defaultGroup(ctx)
		if err != nil {
			return err
		}
		if fallback != nil && !slices.ContainsFunc(groups, func(group *Group) bool { return group.id == fallback.id }) {
			fixed = fallback
			groups = append(groups, fixed)
		}
	}
	if r.restrictGroups {
		groups, err = r.resolvedGroups(ctx, groups)
		if err != nil {
			return err
		}
		if r.defaultGroup != nil {
			fallback, err = r.defaultGroup(ctx)
			if err != nil {
				return err
			}
		}
	}
	var chosen string
	if fallback != nil && slices.ContainsFunc(groups, func(group *Group) bool { return group.id == fallback.id }) {
		chosen = fallback.id
	}
	if requested != nil {
		chosen = *requested
	} else if chosen != "" && r.groupDirection != nil {
		order, err := r.groupDirection(ctx)
		if err != nil {
			return err
		}
		if order != db.Asc && order != db.Desc {
			return errors.New("filament: invalid default grouping direction")
		}
		direction = order.String()
	}
	if selection.mode == PaginationModeCursor {
		if requested == nil && chosen != "" {
			return errors.New("filament: cursor pagination does not support grouping")
		}
		groups = nil
	}
	fields := selection.fields
	if len(groups) > 0 && read.groupFields != nil {
		names := make([]string, 0, len(groups))
		for _, group := range groups {
			column := group.GetColumn()
			if read.only == nil || slices.Contains(read.only, column) {
				names = append(names, column)
			}
		}
		fields, err = read.groupFields(names)
		if err != nil {
			return err
		}
	}
	for _, group := range groups {
		field, allowed := fields[group.GetColumn()]
		if !allowed || (field.related != nil && field.related.many) {
			continue
		}
		if group == fixed {
			selection.fixedGrouping = true
		}
		selection.groups = append(selection.groups, group)
		selection.summarizesGroups = selection.summarizesGroups || summarizesGroup(group, field, selection.mode)
		if group.id == chosen {
			selection.grouping, selection.groupField = group, field
			options.Grouping = new(chosen)
			if direction != "" {
				options.GroupingDirection = direction
			}
		}
	}
	if requested != nil && chosen != "" && selection.grouping == nil {
		return InvalidSelection("grouping")
	}

	return nil
}

// An inferred table projection isn't an authorization boundary. Check group
// inputs separately without making them available for filtering or sorting.
func (r *Resource[T]) groupingFields(ctx context.Context, names, only []string, definitions attributeDefinitions, table *Table) (map[string]resourceField, error) {
	names = intersectAllowed(names, only)
	bindings := map[string]*Attribute{}
	if table != nil {
		for _, column := range table.columns {
			settings := column.columnBase()
			if settings.state != nil || settings.aggregate != nil || !slices.Contains(names, settings.name) {
				continue
			}
			if settings.attributeCase != nil && !settings.bound() {
				attribute := settings.attributeCase.Attribute()
				readable, err := isReadable(ctx, attribute.readable, attribute.readableUsing)
				if err != nil {
					return nil, err
				}
				if !readable {
					names = slices.DeleteFunc(names, func(name string) bool { return name == settings.name })
					continue
				}
			}
			bindings[settings.name] = settings.Attribute
		}
	}
	var attributes []*Attribute
	if r != nil && r.attributes != nil {
		var err error
		attributes, err = definitions.readable(ctx, names)
		if err != nil {
			return nil, err
		}
		for index, attribute := range attributes {
			binding := bindings[attribute.name]
			if binding == nil || binding.attributeCase == nil || reflect.DeepEqual(binding.attributeCase, attribute.attributeCase) {
				continue
			}
			// Keep both case decisions for discovery and for each projected record.
			combined := *attribute
			combined.view = func(ctx *Context) error {
				if err := authorizeAttribute(ctx, binding.attributeCase.Attribute().view, ctx.subject); err != nil {
					return err
				}

				return authorizeAttribute(ctx, attribute.view, ctx.subject)
			}
			attributes[index] = &combined
		}
	} else {
		for _, name := range names {
			attribute := bindings[name]
			if attribute == nil {
				attribute = NewAttribute(name)
			}
			attributes = append(attributes, attribute)
		}
	}
	attributes, _, err := viewableWithoutRecord(ctx, attributes)
	if err != nil {
		return nil, err
	}

	return r.modelFieldsForTable(ctx, attributes, table)
}
