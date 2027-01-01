package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"
)

// NewResourceFromSource uses the source's name, attributes and list without registering any routes.
func NewResourceFromSource(source *DataSource) *Resource[Record] {
	if source == nil || !apiSegment.MatchString(source.name) {
		panic("filament: a resource data source needs a name containing only letters, numbers, underscores and hyphens")
	}
	resource := newResource[Record](source.name).RecordTitleAttribute(source.titleAttribute)
	if source.attributes != nil {
		resource.Attributes(source.attributes)
	}
	resource.source = source
	if !source.supportsLists() {
		resource.WithoutList()
	}

	return resource
}

// Only NewResourceFromSource sets source, and always with Record as the subject type.
func (r *Resource[T]) sourceResource() *Resource[Record] {
	return any(r).(*Resource[Record])
}

func (r *Resource[T]) sourceContext(ctx *Context) (*Context, error) {
	if _, err := r.verifiedTenant(ctx); err != nil {
		return nil, err
	}
	if r.parent != nil {
		// The provider is never called without an accessible parent, which its callbacks read with ParentRecord.
		if _, err := r.verifiedParent(ctx); err != nil {
			return nil, err
		}
		here := *ctx
		here.Context = context.WithValue(ctx.Context, sourceResourceKey{}, ResourceReader(r))
		ctx = &here
	}
	if !r.isScopedToTenant {
		here := *ctx
		here.Context = context.WithValue(ctx.Context, tenantKey{}, struct{}{})

		return &here, nil
	}
	// A standalone action inherits the request's tenant without registering a resource.
	if memo := memoOf(ctx); memo != nil && memo.panel != nil && memo.panel.HasTenancy() {
		tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant)
		if !ok || tenant.panel != memo.panel {
			return nil, auth.Allow(false)
		}
	}

	return ctx, nil
}

func (r *Resource[T]) findSourceRecord(ctx context.Context, key any, requireView bool) (*Record, error) {
	if !r.source.record || r.source.records == nil {
		return nil, errors.New("filament: this data source does not support record lookups")
	}
	if allowed, err := r.CanViewAny(ctx); err != nil || !allowed {
		return nil, err
	}
	value, ok := dataKey(key)
	if !ok {
		return nil, errors.New("filament: a source key must be a non-empty string or integer")
	}
	here, err := r.sourceContext(newContext(ctx, nil))
	if err != nil {
		return nil, err
	}
	page, err := r.source.load(here, DataSourceOptions{ListOptions: ListOptions{Direction: "asc", Page: 1, PerPage: 1}, Keys: []string{value}}, nil, nil)
	if err != nil || len(page.items) == 0 {
		return nil, err
	}
	if requireView {
		if allowed, err := r.sourceResource().CanView(ctx, &page.items[0]); err != nil || !allowed {
			return nil, err
		}
	}

	return &page.items[0], nil
}

// Resource attributes select source cases by name. A manual declaration
// must not replace a case's permissions, validation rules or choices.
func (s *DataSource) resolveAttributes(ctx context.Context, definitions []ResourceAttribute, declared map[string]bool, read bool) (attributeDefinitions, error) {
	if s == nil || s.attributes == nil {
		return resolveAttributeGroups(ctx, definitions, declared, read)
	}
	if declared == nil {
		declared = map[string]bool{}
	}
	selected, err := resolveAttributeGroups(ctx, definitions, declared, read)
	if err != nil {
		return nil, err
	}
	cases := make(map[string]*Attribute, len(s.attributes))
	for _, definition := range s.attributes {
		cases[definition.Name()] = definition.(*Attribute)
	}
	for name := range declared {
		if cases[name] == nil {
			return nil, fmt.Errorf("filament: unknown data source attribute %q", name)
		}
	}
	for index, local := range selected {
		original := cases[local.name]
		if original == local {
			continue
		}
		attribute := *original
		if local.attributeCase != nil && !reflect.DeepEqual(original.attributeCase, local.attributeCase) {
			return nil, fmt.Errorf("filament: cannot replace the data source case for %q", local.name)
		}
		attribute.view, attribute.update = local.view, local.update
		attribute.sortable = narrowSourceFlag(original.sortable, local.sortable)
		attribute.searchable = narrowSourceFlag(original.searchable, local.searchable)
		if original.searchable == nil && s.list != nil && slices.Contains(s.list.searchable, local.name) {
			// The provider can also opt in through its list rather than the case.
			attribute.searchable = local.searchable
		}
		if local.readable != nil {
			attribute.readableUsing = original.readableUsing || local.readableUsing
			attribute.readable = func(ctx context.Context) (bool, error) {
				if allowed, err := isReadable(ctx, original.readable, original.readableUsing); err != nil || !allowed {
					return allowed, err
				}

				return local.readable(ctx)
			}
		}
		if local.attributeCase == nil {
			attribute.rules = slices.Concat(original.rules, local.rules)
		} else if len(local.rules) > len(original.rules) {
			attribute.rules = slices.Concat(original.rules, local.rules[len(original.rules):])
		}
		if original.options == nil {
			attribute.options = local.options
		}
		selected[index] = &attribute
	}

	return selected, nil
}

func narrowSourceFlag(provider, local func(context.Context) (bool, error)) func(context.Context) (bool, error) {
	if provider == nil || local == nil {
		return provider
	}

	return func(ctx context.Context) (bool, error) {
		if allowed, err := provider(ctx); err != nil || !allowed {
			return allowed, err
		}

		return local(ctx)
	}
}

func sourceFields(attributes []*Attribute) map[string]resourceField {
	fields := make(map[string]resourceField, len(attributes))
	for order, attribute := range attributes {
		fields[attribute.name] = resourceField{Field: db.Field{Column: attribute.name}, attribute: attribute, order: order}
	}

	return fields
}

func sourceRow(ctx context.Context, record Record, fields map[string]resourceField) (Record, error) {
	values := make(map[string]any, len(fields))
	for name, field := range fields {
		value, exists := record.Attributes[name]
		if !exists {
			continue
		}
		allowed, err := resourceAllowed(field.attribute.ViewAuthorization(ctx, record.Attributes))
		if err != nil {
			return Record{}, err
		}
		if allowed {
			values[name] = value
		}
	}

	return Record{Key: record.Key, Attributes: values}, nil
}

func (r *Resource[T]) projectSourceRecord(ctx context.Context, record *Record, only []string) (*Record, error) {
	fields, _, err := r.fields(ctx, intersectAllowed(only, intersectAllowed(r.source.only, r.source.recordOnly)), nil)
	if err != nil {
		return nil, err
	}
	result, err := sourceRow(ctx, *record, fields)
	if err != nil {
		return nil, err
	}
	result.ReadIdentifier, err = r.sourceResource().readIdentifier(ctx, record)

	return &result, err
}

func (r *Resource[T]) resolveSourceList(ctx context.Context, read listRead, request ListOptions) (*resolvedList, error) {
	if !r.source.supportsLists() || request.List == "" && r.list == nil || request.List != "" && r.lists[request.List] == nil {
		return nil, errors.New("filament: unknown resource list")
	}
	lists := []*RecordList{cmp.Or(r.source.list, NewRecordList())}
	appendOverride := func(configure listOverride) error {
		if configure == nil {
			return nil
		}
		list := NewRecordList()
		override, err := configure(ctx, list)
		if err != nil {
			return err
		}
		lists = append(lists, cmp.Or(override, list))

		return nil
	}
	if err := appendOverride(r.source.defaultOverride); err != nil {
		return nil, err
	}
	providerLists := len(lists)
	lists = append(lists, r.list, r.lists[request.List])
	channel := "resource"
	if read.table != nil {
		if err := read.checkSourceTable(ctx.(*Context)); err != nil {
			return nil, err
		}
		lists = append(lists, &read.table.defaults)
	} else if read.fromAPI {
		channel = "api"
	} else if read.offered != nil {
		channel = "data"
	}
	if err := appendOverride(read.override); err != nil {
		return nil, err
	}
	fields := read.offered
	if fields == nil {
		read.declared = map[string]bool{}
		attributes, err := r.selectAttributes(ctx, nil, read.declared)
		if err != nil {
			return nil, err
		}
		fields = sourceFields(attributes)
	}
	if read.table != nil {
		for binding := range read.table.bindings {
			field, ok := fields[binding.name]
			if !ok || !binding.checksView() || reflect.DeepEqual(binding.attributeCase, field.attribute.attributeCase) {
				continue
			}
			attribute := *field.attribute
			attribute.view = func(ctx *Context) error {
				if err := authorizeAttribute(ctx, binding.attributeCase.Attribute().view, ctx.subject); err != nil {
					return err
				}

				return authorizeAttribute(ctx, field.attribute.view, ctx.subject)
			}
			combined := field
			combined.attribute = &attribute
			fields[binding.name] = combined
		}
	}
	denied, err := deniedWithoutRecord(ctx, fields)
	if err != nil {
		return nil, err
	}
	read.denied, read.sourceList = denied, true
	definition, err := r.source.narrowList(ctx, lists, providerLists, read.declared, fields)
	if err != nil {
		return nil, err
	}
	// A data source has no summaries, so any requested scope is unknown.
	for _, scope := range summaryScopes {
		if _, requested := read.summaries[scope]; requested {
			return nil, InvalidSelection("summaries." + scope)
		}
	}
	read.only = intersectAllowed(read.only, r.source.only)
	if definition.only != nil {
		maps.DeleteFunc(fields, func(name string, _ resourceField) bool { return !slices.Contains(definition.only, name) })
	}
	var selection *resolvedList
	if read.table != nil {
		selection, err = read.resolveTable(ctx.(*Context), definition, request, fields)
	} else {
		selection, err = definition.resolve(ctx, request, fields, read)
	}
	if err != nil {
		return nil, err
	}
	selection.source = []any{channel, r.slug}
	if read.table != nil {
		selection.source = selection.tableCursorSource(ctx.(*Context), read)
	}

	return selection, nil
}

func (r listRead) checkSourceTable(ctx *Context) error {
	table := r.table
	if table.reorderColumn != nil || table.hasBulkActions(ctx) || table.hasEditableColumns() {
		return errors.New("filament: bulk actions, inline editing and reordering require a model-backed resource table")
	}
	for _, tab := range table.tabs {
		badge, err := tab.hasBadge.Resolve(ctx)
		if err != nil {
			return err
		}
		if tab.modify != nil || badge {
			return errors.New("filament: list tab queries and badges require a model-backed resource table")
		}
	}
	if table.search.using != nil || len(table.search.extra.columns)+len(table.search.extra.queries) > 0 {
		return errors.New("filament: define source searches on the record list")
	}
	for _, column := range table.columns {
		settings := column.columnBase()
		if settings.aggregate != nil || settings.sortQuery != nil || settings.search.query != nil || strings.Contains(settings.name, ".") {
			return errors.New("filament: relationship columns, aggregates and query callbacks require a model-backed resource table")
		}
	}
	if args := r.arguments; args != nil && (args.Reordering || args.Selection != nil || args.Select != nil || args.Deselect != nil || args.SelectAll != nil) {
		return InvalidSelection("selection")
	}

	return nil
}

func (r *Resource[T]) sourcePage(ctx context.Context, read listRead, options ...ListOptions) (*RecordPage, *resolvedList, error) {
	selection, err := r.resolveList(ctx, read, options...)
	if err != nil || read.controlsOnly {
		return nil, selection, err
	}
	if err := selection.resolveCursor(ctx, []any{"source", r.source.name, selection.source}); err != nil {
		return nil, nil, err
	}
	fields := selection.fields
	if read.table != nil {
		available := fields
		selection.fields = map[string]resourceField{}
		for binding := range read.table.bindings {
			if field, ok := available[binding.name]; ok {
				selection.fields[binding.name] = field
			}
		}
		fields = maps.Clone(selection.fields)
		if selection.columns != nil {
			selection.inputs = map[string][]string{}
			for _, column := range selection.columns.visible {
				settings := column.columnBase()
				names, err := settings.requires.Resolve(ctx.(*Context))
				if err != nil {
					return nil, nil, err
				}
				selection.inputs[settings.name] = names
				for _, name := range names {
					if field, ok := available[name]; ok {
						fields[name] = field
					}
				}
			}
		}
	}
	resource := r.sourceResource()
	load := DataSourceOptions{ListOptions: selection.options}
	if read.key != "" {
		// A dialog link names a record on any page of the filtered list.
		load.Keys = []string{read.key}
	}
	page, err := r.source.load(ctx, load, selection, resource)
	if err != nil {
		return nil, nil, err
	}
	if read.withSubjects {
		selection.actionSubjects = map[string]func(*Context) (*Context, error){}
	}
	inputs := selection.groupInputs(fields)
	for index, record := range page.items {
		row, err := sourceRow(ctx, record, inputs)
		if err != nil {
			return nil, nil, err
		}
		row.ReadIdentifier, err = resource.readIdentifier(ctx, &record)
		if err != nil {
			return nil, nil, err
		}
		page.items[index] = row
		if read.withSubjects {
			key, _ := dataKey(record.Key)
			selection.actionSubjects[key] = func(ctx *Context) (*Context, error) {
				here := recordContext(ctx, &record)
				here.subject.resource = resource

				return here, nil
			}
		}
	}
	if err := selection.describeGroups(ctx, page.items, fields); err != nil {
		return nil, nil, err
	}

	return page, selection, nil
}
