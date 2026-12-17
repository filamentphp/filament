package filament

import (
	"cmp"
	"slices"
)

// API selects the reads a resource exposes over HTTP.
type API struct {
	enabled     bool
	record      bool
	defaultList bool
	lists       []string
	only        []string
}

// NewAPI enables lookup by key and the default list, if present.
func NewAPI() *API {
	return &API{enabled: true, record: true, defaultList: true}
}

// Enabled turns all routes on or off without changing the individual selections.
func (a *API) Enabled(enabled bool) *API {
	a.enabled = enabled

	return a
}

// Record controls lookup by key independently of the lists.
func (a *API) Record(enabled bool) *API {
	a.record = enabled

	return a
}

// DefaultList controls the resource's unnamed list.
func (a *API) DefaultList(enabled bool) *API {
	a.defaultList = enabled

	return a
}

// Lists replaces the named lists exposed by the API. None are exposed by default.
func (a *API) Lists(names ...string) *API {
	a.lists = slices.Clone(names)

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

// API enables or disables HTTP reads, replaces their settings, or enables and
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
	api.defaultList = api.defaultList && r.list != nil

	return api
}

func (r *Resource[T]) hasList(name string) bool { return r.lists[name] != nil }
