package filament

import (
	"cmp"
	"context"
	"fmt"
	"maps"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// API selects the reads and writes a resource exposes over HTTP.
type API struct {
	readNarrowing
	create, update, delete bool
	createOnly, updateOnly []string
	attributeSchemas       map[string]map[string]any
}

// NewAPI enables lookup by key and the default list, if present, for
// resources with declared attributes.
func NewAPI() *API {
	return &API{readNarrowing: newReadNarrowing()}
}

// Enabled turns all routes on or off without changing the individual selections.
func (a *API) Enabled(enabled bool) *API {
	a.enabled = enabled

	return a
}

// Create exposes the resource's registered create action on the collection.
func (a *API) Create(enabled bool) *API {
	a.create = enabled

	return a
}

// CreateOnly narrows the attributes accepted on create, or accepts none with no arguments.
func (a *API) CreateOnly(columns ...string) *API {
	a.createOnly = append([]string{}, columns...)

	return a
}

// WithoutCreateOnly restores all writable attributes on create.
func (a *API) WithoutCreateOnly() *API {
	a.createOnly = nil

	return a
}

// Update exposes the resource's registered edit action on individual records.
func (a *API) Update(enabled bool) *API {
	a.update = enabled

	return a
}

// UpdateOnly narrows the attributes accepted on update, or accepts none with no arguments.
func (a *API) UpdateOnly(columns ...string) *API {
	a.updateOnly = append([]string{}, columns...)

	return a
}

// WithoutUpdateOnly restores all writable attributes on update.
func (a *API) WithoutUpdateOnly() *API {
	a.updateOnly = nil

	return a
}

// Delete exposes the resource's registered delete action on individual records.
func (a *API) Delete(enabled bool) *API {
	a.delete = enabled

	return a
}

// Record controls lookup by key independently of the lists.
func (a *API) Record(enabled bool) *API {
	a.record = enabled

	return a
}

// RecordOnly narrows lookups by key without changing any list.
func (a *API) RecordOnly(columns ...string) *API {
	a.recordOnly = append([]string{}, columns...)

	return a
}

// WithoutRecordOnly removes the lookup restriction, retaining [API.Only].
func (a *API) WithoutRecordOnly() *API {
	a.recordOnly = nil

	return a
}

// DefaultList enables the unnamed route with API-specific settings, or resets
// its settings and turns the route on or off with a boolean. A callback gets
// a fresh list for each read, including OpenAPI. Returning nil keeps that list.
func (a *API) DefaultList[V bool | *RecordList | func(context.Context, *RecordList) (*RecordList, error)](list V) *API {
	a.setDefaultList(list)

	return a
}

// Lists replaces the named lists exposed by the API. None are exposed by default.
func (a *API) Lists(names ...string) *API {
	a.lists = slices.Clone(names)

	return a
}

// ModifyListUsing configures a fresh set of overrides for each read of a
// named list without exposing it. Returning nil keeps the supplied builder.
func (a *API) ModifyListUsing[V func(*RecordList) *RecordList | func(*RecordList) | func(context.Context, *RecordList) (*RecordList, error)](name string, modify V) *API {
	if modify == nil {
		panic("filament: use WithoutModifyListUsing to reset a named API list")
	}
	a.setListModifier(name, modify)

	return a
}

// WithoutModifyListUsing restores the resource's settings for this named route.
func (a *API) WithoutModifyListUsing(name string) *API {
	a.removeListModifier(name)

	return a
}

// Only narrows every API read to these attributes, or none for keys only.
func (a *API) Only(columns ...string) *API {
	a.only = append([]string{}, columns...)

	return a
}

// WithoutOnly removes the API restriction, retaining resource and list restrictions.
func (a *API) WithoutOnly() *API {
	a.only = nil

	return a
}

// AttributeSchema describes an attribute in OpenAPI without exposing it or
// validating its values.
func (a *API) AttributeSchema(name string, schema map[string]any) *API {
	if schema == nil {
		panic("filament: use WithoutAttributeSchema to remove an attribute schema")
	}
	snapshot, err := wire.Object(schema)
	if err != nil {
		panic(fmt.Errorf("filament: invalid API attribute schema for %q: %w", name, err))
	}
	// Registered panels and copies of the API retain their own settings.
	a.attributeSchemas = maps.Clone(a.attributeSchemas)
	if a.attributeSchemas == nil {
		a.attributeSchemas = map[string]map[string]any{}
	}
	a.attributeSchemas[name] = snapshot

	return a
}

// WithoutAttributeSchema restores type inference for an attribute.
func (a *API) WithoutAttributeSchema(name string) *API {
	a.attributeSchemas = maps.Clone(a.attributeSchemas)
	delete(a.attributeSchemas, name)

	return a
}

// listRead marks the shared read settings as an API read, which decodes
// query builder values sent as JSON text.
func (a API) listRead(name string) listRead {
	read := a.readNarrowing.listRead(name)
	read.fromAPI = true

	return read
}

// API enables or disables HTTP routes, replaces their settings, or enables and
// customizes a copy of the current settings. Returning nil keeps that copy.
func (r *Resource[T]) API[V bool | *API | func(*API) *API | func(*API)](api V) *Resource[T] {
	current := new(r.api).Enabled(true)
	switch configure := any(api).(type) {
	case bool:
		current.enabled = configure
	case *API:
		if configure == nil {
			panic("filament: use API(false) to disable the API")
		}
		current = configure
	case func(*API) *API:
		current = cmp.Or(configure(current), current)
	case func(*API):
		configure(current)
	}
	r.api = *current

	return r
}

func (r *Resource[T]) resourceAPI() API {
	api := r.api
	if r.attributes == nil {
		// Opted-in actions still have routes, but no stored result fields.
		api.Record(false).DefaultList(false).Lists().Only().Create(false).Update(false)
	}
	api.defaultList = api.defaultList && r.list != nil
	if r.source != nil {
		r.source.restrictReads(&api.readNarrowing)
		if api.enabled && (api.create && !r.source.supports(abilityCreate) || api.update && !r.source.supports(abilityEdit) || api.delete && !r.source.supports(abilityDelete)) {
			panic("filament: the data source does not support the configured API write")
		}
	}

	return api
}

func (r *Resource[T]) apiReader() ResourceReader { return r.withoutTable() }

// Drop table defaults on a request-local copy, including inferred columns
// and aggregate aliases. Keep the same scope and authorization callbacks.
func (r Resource[T]) withoutTable() *Resource[T] {
	r.table = nil

	return &r
}

func (r *Resource[T]) hasList(name string) bool { return r.lists[name] != nil }
