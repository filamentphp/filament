package filament

import (
	"context"
	"errors"
	"slices"
	"time"
)

type tableSearch struct {
	enabled     *bool
	extra       searchTargets
	using       any
	split       func(context.Context) (bool, error)
	placeholder Prop[string]
	debounce    Prop[time.Duration]
	onBlur      Prop[bool]
}

// Searchable enables or disables global search, or sets extra fields to search.
func (t *Table) Searchable[V bool | []string](condition V) *Table {
	switch value := any(condition).(type) {
	case bool:
		t.search.enabled = &value
		if !value {
			t.search.extra = searchTargets{}
		}
	case []string:
		t.search.enabled = new(len(value) > 0)
		t.search.extra = searchTargets{columns: slices.Clone(value)}
	}

	return t
}

// SearchableQuery adds a grouped alternative for each global search term.
func (t *Table) SearchableQuery[T any](query searchQuery[T]) *Table {
	if query == nil {
		panic("filament: SearchableQuery takes a callback, not nil")
	}
	t.search.enabled = new(true)
	t.search.extra.queries = append(slices.Clip(t.search.extra.queries), searchAlternative{query: query})

	return t
}

// SearchUsing replaces global matching with a condition on the entire search.
func (t *Table) SearchUsing[T any](query searchQuery[T]) *Table {
	if query == nil {
		panic("filament: SearchUsing takes a callback, not nil")
	}
	t.search.using = query

	return t
}

// WithoutSearchUsing restores built-in global matching.
func (t *Table) WithoutSearchUsing() *Table {
	t.search.using = nil

	return t
}

// SplitSearchTerms matches words and double-quoted phrases separately by default.
func (t *Table) SplitSearchTerms[V bool | func(context.Context) (bool, error)](condition V) *Table {
	t.search.split = resourceSetting[bool](condition)

	return t
}

// SearchPlaceholder sets the hint in the global search input.
func (t *Table) SearchPlaceholder[V string | func(*Context) (string, error)](placeholder V) *Table {
	t.search.placeholder = NewProp[string](placeholder)

	return t
}

// WithoutSearchPlaceholder restores the default hint.
func (t *Table) WithoutSearchPlaceholder() *Table {
	return t.SearchPlaceholder(translated("filament-tables::table.fields.search.placeholder"))
}

// SearchDebounce sets how long typing must pause before searching.
func (t *Table) SearchDebounce[V time.Duration | func(*Context) (time.Duration, error)](debounce V) *Table {
	t.search.debounce = NewProp[time.Duration](debounce)

	return t
}

// WithoutSearchDebounce restores the default half-second delay.
func (t *Table) WithoutSearchDebounce() *Table { return t.SearchDebounce(500 * time.Millisecond) }

// SearchOnBlur waits for focus to leave the input instead of searching while typing.
func (t *Table) SearchOnBlur[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.search.onBlur = NewProp[bool](condition)

	return t
}

func (t *Table) searchTargets(ctx context.Context, search *listSearch, read listRead) error {
	search.split, search.using = t.search.split, t.search.using
	search.related = read.related
	search.splitIndividual = map[string]func(context.Context) (bool, error){}
	allowed := func(name string) bool {
		return read.searchFields[name] || t.records != nil && !read.denied[name]
	}
	for _, column := range t.columns {
		settings := column.columnBase()
		options := settings.search
		bound := settings.bound() || t.records == nil && settings.state == nil
		if read.hiddenColumns[settings.name] || options.enabled == nil || bound && !allowed(settings.name) {
			continue
		}
		enabled, err := options.enabled(ctx)
		if err != nil {
			return err
		}
		if !enabled {
			continue
		}
		if !bound {
			denial, err := attributeDenial(ctx, settings.attributeCase, false, nil)
			if err != nil {
				return err
			}
			if denial != nil {
				continue
			}
		}
		var targets searchTargets
		if options.query != nil {
			targets.queries = []searchAlternative{{column: settings.name, query: options.query}}
		} else {
			columns := options.columns
			if columns == nil && bound {
				columns = []string{settings.name}
			}
			for _, name := range columns {
				if t.records == nil {
					name = settings.mappedName(name)
				}
				if allowed(name) {
					targets.columns = append(targets.columns, name)
				}
			}
			if len(targets.columns) == 0 {
				continue
			}
		}
		if options.global {
			search.global.columns = append(search.global.columns, targets.columns...)
			search.global.queries = append(search.global.queries, targets.queries...)
		}
		if options.individual {
			search.individual[settings.name] = targets
			search.splitIndividual[settings.name] = settings.splitIndividual
		}
	}
	for _, name := range t.search.extra.columns {
		if allowed(name) {
			search.global.columns = append(search.global.columns, name)
		}
	}
	search.global.queries = append(search.global.queries, t.search.extra.queries...)
	search.enabled = len(search.global.columns) > 0 || len(search.global.queries) > 0
	if t.search.enabled != nil {
		custom := search.using != nil || t.records != nil && len(t.search.extra.columns) == 0
		search.enabled = *t.search.enabled && (search.enabled || custom)
	}

	return nil
}

func validateTableDebounce(debounce time.Duration) error {
	if debounce != 0 && debounce < time.Millisecond {
		return errors.New("filament: SearchDebounce must be zero or at least one millisecond")
	}

	return nil
}

func (t *Table) searchProps(ctx *Context, selection *resolvedList, props map[string]any) error {
	if !selection.search.enabled && len(selection.search.individual) == 0 {
		return nil
	}
	if selection.search.enabled {
		placeholder, err := t.search.placeholder.Resolve(ctx)
		if err != nil {
			return err
		}
		props["searchable"], props["searchPlaceholder"] = true, placeholder
	}
	debounce, err := t.search.debounce.Resolve(ctx)
	if err != nil {
		return err
	}
	if err := validateTableDebounce(debounce); err != nil {
		return err
	}
	onBlur, err := t.search.onBlur.Resolve(ctx)
	if err != nil {
		return err
	}
	props["searchDebounce"], props["searchOnBlur"] = debounce.Milliseconds(), onBlur
	if selection.options.Search != nil {
		props["search"] = *selection.options.Search
	}
	if len(selection.options.ColumnSearches) > 0 {
		props["columnSearches"] = selection.options.ColumnSearches
	}

	return nil
}
