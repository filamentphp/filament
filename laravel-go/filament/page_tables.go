package filament

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// PageTableQuery returns the authorized query of the page's table with its
// active tab, filters and searches, covering every matching record on every
// page, without a sort. It fails when the page has no table or several, or
// when the table doesn't list T. Use [Context.PageTableQueryFor] to choose
// one of several tables.
func (c *Context) PageTableQuery[T any]() (*model.Builder[T], error) {
	return pageTableQuery[T](c, "", false)
}

// PageTableQueryFor returns the query of the page's table with the absolute
// key table, as [Context.PageTableQuery] does.
func (c *Context) PageTableQueryFor[T any](table string) (*model.Builder[T], error) {
	return pageTableQuery[T](c, table, true)
}

func pageTableQuery[T any](ctx *Context, key string, named bool) (*model.Builder[T], error) {
	// Visibility and schema callbacks may run before the page's tables exist.
	if reads := pageStateOf(ctx); reads == nil || len(reads.frames) == 0 || ctx.where.tree == nil {
		return nil, errors.New("filament: read the page table in a stat's value, description or chart, not in visibility or schema callbacks")
	}
	resolved := ctx.where.tree
	// A keyless reader can't be refreshed on its own when the table changes.
	if strings.TrimSpace(ctx.where.key) == "" {
		return nil, errors.New("filament: a component that reads the page table needs a key")
	}
	// A form or surface resolves its own tree, which the page table's state doesn't reach.
	if memo := memoOf(ctx); len(resolved.rootKeys) > 0 || memo != nil && len(memo.surfacePath) > 0 {
		return nil, errors.New("filament: only components outside forms and modals can read the page table")
	}
	var found []int
	for index := range resolved.entries {
		if _, ok := resolved.entries[index].component.(*Table); !ok || named && resolved.entries[index].key != key {
			continue
		}
		// Tables inside forms and other tables aren't the page's own.
		if !slices.ContainsFunc(resolved.ancestors(index), func(ancestor int) bool {
			_, nested := resolved.entries[ancestor].component.(*Table)
			return nested || resolved.entries[ancestor].form() != nil
		}) {
			found = append(found, index)
		}
	}
	switch {
	case len(found) == 1:
	case named:
		return nil, fmt.Errorf("filament: the page has no table with the key [%s]", key)
	case len(found) == 0:
		return nil, errors.New("filament: the page has no table to read")
	default:
		return nil, errors.New("filament: the page has several tables; pass the key of the table to read")
	}

	// Each refresh of the reader would render the table again with its initial state.
	reader := resolved.indexOf(ctx.where.key)
	if reader >= 0 && (reader == found[0] || slices.Contains(resolved.ancestors(found[0]), reader)) {
		return nil, errors.New("filament: the page table can't be read by the table or a component that contains it")
	}

	index := found[0]
	key = resolved.entries[index].key
	state := copyState(ctx.State)
	if usable, _, err := resolved.usable(ctx, index, state, false); err != nil || !usable {
		if err == nil {
			err = web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
		}

		return nil, err
	}
	table := resolved.entries[index].component.(*Table)
	if table.query == nil {
		return nil, errors.New("filament: page table queries require a model-backed table")
	}
	here := resolved.contextFor(ctx, index, state)

	sent, err := ctx.ReadPageState("pageTables." + key)
	if err != nil {
		return nil, err
	}
	if sent == nil {
		arguments, restored, err := table.initialPageState(here)
		if err != nil {
			return nil, err
		}
		query, err := pageQuery[T](here, table, arguments)
		if restored && invalidRestoredFilters(err) {
			// The table forgets filters that no longer validate, so read what it shows instead.
			query, err = pageQuery[T](here, table, tableArguments{})
		}

		return query, pageQueryError(ctx, key, err)
	}
	object, ok := sent.(map[string]any)
	if !ok {
		return nil, wire.InvalidArguments("pageTables."+key, localization.Get(ctx, "filament-tables::validation.invalid_selection"))
	}
	kept := map[string]any{}
	for _, name := range []string{"tab", "filters", "search", "columnSearches"} {
		if value, ok := object[name]; ok {
			kept[name] = value
		}
	}
	var arguments tableArguments
	raw, err := json.Marshal(kept)
	if err == nil {
		err = json.Unmarshal(raw, &arguments)
	}
	if err != nil {
		return nil, wire.InvalidArguments("pageTables."+key, localization.Get(ctx, "filament-tables::validation.invalid_selection"))
	}

	query, err := pageQuery[T](here, table, arguments)

	return query, pageQueryError(ctx, key, err)
}

// initialPageState is the state the table first renders with, before the
// browser sends its own: its filters in the session when it persists them.
func (t *Table) initialPageState(ctx *Context) (arguments tableArguments, restored bool, err error) {
	key, err := t.sessionKey(ctx, t.persistFiltersInSession, "filters")
	if err != nil || key == "" {
		return arguments, false, err
	}
	arguments.Filters, _ = ctx.Request().Session().Value[map[string]any](key)

	return arguments, arguments.Filters != nil, nil
}

// pageQuery reads the table as an export does, keeping its tab, filters and
// searches, and drops its page and sort.
func pageQuery[T any](ctx *Context, table *Table, arguments tableArguments) (*model.Builder[T], error) {
	tab, err := table.activeTab(ctx, arguments.Tab)
	if err != nil {
		return nil, err
	}
	options, err := arguments.options()
	if err != nil {
		return nil, err
	}
	_, list, err := table.load(ctx, options, listRead{table: table, tab: tab, unpaginated: true})
	if err != nil {
		return nil, err
	}
	if list.tableRecords == nil {
		return nil, errors.New("filament: page table queries require a model-backed table")
	}
	source, ok := list.tableRecords.(*tableSource[T])
	if !ok {
		return nil, fmt.Errorf("filament: the page table lists %s records, not %s", list.tableRecords.resourceModel(), reflect.TypeFor[T]())
	}

	return source.filtered.Reorder(), nil
}

// pageQueryError reports the table's errors under the page state that
// replaces its arguments, such as `pageTables.orders.filters.status`.
func pageQueryError(ctx *Context, key string, err error) error {
	if field, invalid := errors.AsType[InvalidSelection](err); invalid {
		return wire.InvalidArguments("pageTables."+key+"."+string(field), localization.Get(ctx, "filament-tables::validation.invalid_selection"))
	}
	input, invalid := errors.AsType[*web.InputError](err)
	if !invalid {
		return err
	}
	renamed := *input
	renamed.Fields = make(validation.Errors, len(input.Fields))
	for index, failure := range input.Fields {
		if rest, ok := strings.CutPrefix(failure.Field, "arguments"); ok && (rest == "" || strings.HasPrefix(rest, ".")) {
			failure.Field = "pageTables." + key + rest
		}
		renamed.Fields[index] = failure
	}
	if _, malformed := errors.AsType[*wire.RequestError](err); malformed {
		return &wire.RequestError{InputError: &renamed}
	}

	return &renamed
}
