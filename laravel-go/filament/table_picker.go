package filament

import (
	"context"
	"errors"
	"maps"
	"slices"
	"strconv"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
)

func init() {
	fields.PickerAction = func(request context.Context, button any, props map[string]any) error {
		ctx, action := request.(*Context), button.(*Action)
		hidden, err := action.hidden.Resolve(ctx)
		if err != nil {
			return err
		}
		if authorize := action.authorizer(); !hidden && authorize != nil {
			allowed, err := resourceAllowed(authorize(ctx.Clone()))
			if err != nil {
				return err
			}
			hidden = !allowed
		}
		if hidden || action.surfaces["modal"] == nil {
			if props == nil {
				return errDisabledComponent(ctx)
			}

			return nil
		}
		if props == nil {
			disabled, err := action.disabled.Resolve(ctx)
			if disabled {
				return errDisabledComponent(ctx)
			}

			return err
		}
		trigger, err := action.triggerWithModal(ctx)
		if err != nil {
			return err
		}
		// The default trigger depends on the browser's unsubmitted selection.
		presentation := trigger["props"].(map[string]any)
		if action.trigger == nil && action.defaultTrigger == nil && len(action.callbacks) == 0 {
			delete(presentation, "trigger")
		}
		props["selectAction"] = presentation
		props["modal"] = trigger["modal"].(map[string]any)["props"]

		return nil
	}
	fields.PickerMethod = func(prepare func(context.Context, bool) (*fields.TablePicker, error)) any {
		return NewMethod(func(ctx *Context, arguments tableArguments) (any, error) {
			tree := ctx.where.tree
			if usable, _, err := tree.usable(ctx, tree.indexOf(ctx.where.key), ctx.State, true); !usable {
				return nil, err
			}
			picker, err := prepare(ctx, arguments.Initialize)
			if err != nil {
				return nil, err
			}
			definition := picker.Table.(*Table)
			if definition == nil {
				return nil, errors.New("filament: TableConfiguration must return a table")
			}
			if picker.Maximum > 0 && len(picker.Initial) > picker.Maximum {
				return nil, selectionLimitError(ctx, picker.Maximum)
			}
			table := definition.clone().WithoutRecordURL().WithoutReordering().PersistColumnsInSession(false).
				SelectCurrentPageOnly(false).DeselectAllRecordsWhenFiltered(false).WithoutMaxSelectableRecords()
			table.picker = picker
			table.tabs, table.slots, table.recordActions = nil, nil, nil
			if picker.Maximum > 0 {
				table.MaxSelectableRecords(picker.Maximum)
			}
			if table.query == nil && table.records == nil && picker.DefaultQuery != nil {
				picker.DefaultQuery(table)
			}
			if err := table.Validate(); err != nil {
				return nil, err
			}
			if !arguments.Confirm {
				return table.read(ctx, arguments, getRecords)
			}

			// Confirmation checks the frozen keys, never just the currently visible page.
			page, err := table.selectedRecords(ctx, arguments, resolveActionFilters)
			if err != nil {
				return nil, err
			}
			props := map[string]any{}
			if err := table.selectionControls(ctx, arguments, page, nil, props); err != nil {
				return nil, err
			}

			return map[string]any{"selectedOptions": props["selectedOptions"]}, nil
		})
	}
}

// TableArguments returns the modal table select's configured arguments, not the browser's filters or selection.
func (c *Context) TableArguments() map[string]any {
	arguments, _ := cloneValue(c.Value(fields.TableArguments{})).(map[string]any)

	return arguments
}

// A policy or disabled option cannot be expressed in SQL. Count only eligible
// records and retain one page, stopping at the lookahead for uncounted modes.
type pickerWindow[T any] struct {
	list        *resolvedList
	skip, total int
	rows        []T
	key         func(*T) (string, error)
	allowed     func(*Context, T) (bool, error)
}

func (w *pickerWindow[T]) add(ctx *Context, batch []T) (bool, error) {
	keys := make([]string, len(batch))
	for index := range batch {
		key, err := w.key(&batch[index])
		if err != nil {
			return false, err
		}
		keys[index] = key
	}
	table := w.list.pickerTable
	labels, err := table.picker.Labels(keys)
	if err != nil {
		return false, err
	}
	for index, record := range batch {
		if _, enabled := labels[keys[index]]; !enabled {
			continue
		}
		if w.allowed != nil {
			allowed, err := w.allowed(ctx, record)
			if err != nil {
				return false, err
			}
			if !allowed {
				continue
			}
		}
		w.total++
		if w.total <= w.skip {
			continue
		}
		if !table.paginatedRecords && table.records != nil || len(w.rows) <= w.list.options.PerPage {
			w.rows = append(w.rows, record)
			if w.list.mode != PaginationModeDefault && len(w.rows) > w.list.options.PerPage {
				return true, nil
			}
		}
	}

	return false, nil
}

func (t *Table) pickerModels[T any](ctx *Context, query *model.Builder[T], list *resolvedList) ([]T, int, error) {
	source := list.tableRecords.(*tableSource[T])
	ranges, err := list.cursorRanges(ctx, query, source.key.Column)
	if err != nil {
		return nil, 0, err
	}
	window := pickerWindow[T]{
		list: list, skip: (list.options.Page - 1) * list.options.PerPage, key: source.recordKey,
		allowed: func(ctx *Context, record T) (bool, error) {
			allowed, err := resourceAllowed(source.authorizeView(ctx, &record))
			if err != nil || !allowed || source.selectable == nil {
				return allowed, err
			}

			return source.selectable(ctx, record)
		},
	}
	for _, bounded := range ranges {
		for batch, err := range bounded.Chunk(ctx, 100) {
			if err != nil {
				return nil, 0, err
			}
			if done, err := window.add(ctx, batch); err != nil || done {
				return window.rows, window.total, err
			}
		}
	}

	return window.rows, window.total, nil
}

func (t *Table) eachPickerBatch(ctx *Context, list *resolvedList, options ListOptions, visit func(*Context, []Record) (bool, error)) error {
	options.Page, options.Cursor = 1, ""
	options.IsPaginated, options.PaginationMode = t.paginatedRecords, list.mode
	for {
		rows, page, err := t.records(ctx.Clone(), options)
		if err != nil {
			return err
		}
		if page != nil {
			if _, err := customPage(ctx, new(*list), page); err != nil {
				return err
			}
			if numbered, ok := page.(interface{ CurrentPage() int }); ok && numbered.CurrentPage() != options.Page {
				return InvalidSelection("page")
			}
		}
		done, err := visit(ctx, rows)
		if err != nil || done || page == nil || !page.HasMorePages() {
			return err
		}
		if cursor, ok := page.(*pagination.CursorPaginator[Record]); ok {
			next := cursor.NextCursor().String()
			if next == "" || next == options.Cursor {
				return InvalidSelection("cursor")
			}
			options.Cursor = next
		} else {
			options.Page++
		}
	}
}

func (t *Table) pickerRecords(ctx *Context, list *resolvedList, options ListOptions) (*RecordPage, error) {
	window := pickerWindow[Record]{
		list: list, skip: (options.Page - 1) * options.PerPage, allowed: t.selectable,
		key: func(record *Record) (string, error) { return t.recordKey(record.Key) },
	}
	// A provider's page boundary may fall inside a page of eligible choices.
	// Keep its cursor private and expose only the protected eligible offset.
	if options.Cursor != "" {
		offset, err := strconv.Atoi(options.Cursor)
		if err != nil || offset < 0 || offset%options.PerPage != 0 {
			return nil, InvalidSelection("cursor")
		}
		window.skip = offset
	}
	if err := t.eachPickerBatch(ctx, list, options, window.add); err != nil {
		return nil, err
	}
	if options.IsPaginated && len(window.rows) > options.PerPage {
		window.rows = window.rows[:options.PerPage]
		list.hasMore = true
	}
	if list.mode == PaginationModeCursor {
		var err error
		if window.skip > 0 {
			list.previousCursor, err = list.protectCursor(ctx, cursorPosition{Native: strconv.Itoa(window.skip - options.PerPage)}, true)
		}
		if err == nil && list.hasMore {
			list.nextCursor, err = list.protectCursor(ctx, cursorPosition{Native: strconv.Itoa(window.skip + options.PerPage)}, false)
		}
		if err != nil {
			return nil, err
		}
	}

	return &RecordPage{items: window.rows, total: window.total, selection: list}, nil
}

func (t *Table) pickerTargets(ctx *Context, page *selectedTablePage, snapshot *tableSelection, initialize bool) (map[string]string, map[string]any, error) {
	if snapshot.Order == nil {
		snapshot.Order = []string{}
	}
	keys := slices.Clone(snapshot.Order)
	seen := make(map[string]bool, len(keys))
	for _, key := range keys {
		if key == "" || seen[key] {
			return nil, nil, wire.InvalidArguments("arguments.selection", localization.Get(ctx, "filament-tables::validation.select_again"))
		}
		seen[key] = true
	}
	for _, key := range page.identities {
		if !seen[key] {
			keys = append(keys, key)
		}
	}
	labels, err := t.picker.Labels(keys)
	if err != nil {
		return nil, nil, err
	}
	targets := map[string]string{}
	if source := page.selection.tableRecords; source != nil {
		targets, err = source.collectKeys(ctx, slices.Collect(maps.Keys(labels)))
		if err != nil {
			return nil, nil, err
		}
	} else {
		for key := range labels {
			targets[key] = ""
		}
		if len(seen) > 0 && (initialize || page.page == nil) {
			// A label alone cannot prove the provider still offers a chosen key.
			options := page.selection.options
			options.Filters, options.Search, options.ColumnSearches = nil, nil, nil
			options.SearchWords, options.ColumnSearchWords = nil, nil
			err := t.eachPickerBatch(ctx, page.selection, options, func(ctx *Context, batch []Record) (bool, error) {
				for _, record := range batch {
					key, err := t.recordKey(record.Key)
					if err != nil {
						return false, err
					}
					if !seen[key] {
						continue
					}
					if t.selectable != nil {
						allowed, err := t.selectable(ctx, record)
						if err != nil || !allowed {
							return true, err
						}
					}
					delete(seen, key)
				}

				return len(seen) == 0, nil
			})
			if err != nil {
				return nil, nil, err
			}
			for key := range seen {
				delete(targets, key)
			}
		}
	}
	for _, key := range snapshot.Order {
		identity, eligible := targets[key]
		if !eligible || !initialize && snapshot.Targets[key] != identity {
			return nil, nil, wire.InvalidArguments("arguments.selection", localization.Get(ctx, "filament-tables::validation.select_again"))
		}
		snapshot.Targets[key] = identity
	}
	available := map[string]string{}
	for _, key := range page.identities {
		if identity, ok := targets[key]; ok {
			available[key] = identity
		}
	}

	return available, labels, nil
}
