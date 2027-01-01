package filament

import (
	"context"
	"database/sql"
	"fmt"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

// RecordSelection freezes the permitted keys and read identifiers on the server.
type RecordSelection[T any] struct {
	records       *modelRecords[T]
	owner         selectionOwner
	request       ListOptions
	filters       map[string]listCondition
	targets       map[string]string
	searchTargets map[string]selectionSearchTargets
	table         *Table
	tableContext  *Context
	tableFilters  func(context.Context) (*resolvedList, error)
	tableQuery    func() (*model.Builder[T], error)
	models        map[string]T
	selectable    func(context.Context, T) (bool, error)
}

type selectionOwner struct {
	actor, panel, tenant, parents string
	connection                    *sql.DB
}

// SelectRecords selects the listed keys across all pages of a resource list.
func (r *Resource[T]) SelectRecords[K any](ctx context.Context, include []K, options ...ListOptions) (*RecordSelection[T], error) {
	return r.selectRecords(ctx, include, false, options...)
}

// SelectAllOption accepts ListOptions or keys to exclude with Except.
type SelectAllOption interface {
	applySelection(*selectionOptions)
}

type selectionOptions struct {
	lists  []ListOptions
	except []any
}

type exceptKeys []any

// Except leaves the given keys out of SelectAllRecords.
func Except[K any](values []K) SelectAllOption {
	except := make(exceptKeys, len(values))
	for index, value := range values {
		except[index] = value
	}

	return except
}

func (e exceptKeys) applySelection(options *selectionOptions) {
	options.except = append(options.except, e...)
}

func (o ListOptions) applySelection(options *selectionOptions) {
	options.lists = append(options.lists, o)
}

// SelectAllRecords selects all current matches across pages.
func (r *Resource[T]) SelectAllRecords(ctx context.Context, options ...SelectAllOption) (*RecordSelection[T], error) {
	var settings selectionOptions
	for _, option := range options {
		option.applySelection(&settings)
	}

	return r.selectRecords(ctx, settings.except, true, settings.lists...)
}

func (r *Resource[T]) selectRecords[K any](ctx context.Context, requested []K, all bool, options ...ListOptions) (*RecordSelection[T], error) {
	owner, err := currentSelectionOwner(ctx)
	if err != nil {
		return nil, err
	}
	if len(options) > 1 {
		return nil, InvalidSelection("list")
	}
	s := &RecordSelection[T]{records: r.recordsForActions(), owner: owner, targets: map[string]string{}}
	if len(options) == 1 {
		s.request = ListOptions{List: options[0].List, Filters: cloneValue(options[0].Filters).(map[string]any)}
	}
	s.filters = map[string]listCondition{}
	list, err := r.selectionList(ctx, s.request, s.filters)
	if err != nil {
		return nil, err
	}
	query, err := s.query(ctx, list)
	if err != nil {
		return nil, err
	}
	if err := s.collect(ctx, query, requested, all, 0); err != nil {
		return nil, err
	}

	return s, nil
}

func (s *RecordSelection[T]) collect[K any](ctx context.Context, query *model.Builder[T], requested []K, all bool, maximum int) error {
	selected := make(map[string]bool, len(requested))
	var included []K
	for _, value := range requested {
		key, err := keys.Model(value)
		if err != nil {
			return err
		}
		if !all && !selected[key] {
			included = append(included, value)
		}
		selected[key] = true
	}
	if all {
		return s.capture(ctx, query, selected, true, maximum)
	}
	for batch := range slices.Chunk(included, 250) {
		if err := s.capture(ctx, query.WhereIn(s.records.key.Column, batch), selected, false, 0); err != nil {
			return err
		}
	}

	return nil
}

func (s *RecordSelection[T]) capture(ctx context.Context, query *model.Builder[T], selected map[string]bool, all bool, maximum int) error {
	r := s.records
	for record, err := range query.LazyByID(ctx, 250) {
		if err != nil {
			return err
		}
		key, err := r.recordKey(&record)
		if err != nil {
			return err
		}
		if selected[key] == all {
			continue
		}
		allowed, err := resourceAllowed(r.authorizeView(ctx, &record))
		if err != nil {
			return err
		}
		if !allowed {
			continue
		}
		if err := s.captureVisible(ctx, key, record, maximum); err != nil {
			return err
		}
	}

	return nil
}

func (s *RecordSelection[T]) captureVisible(ctx context.Context, key string, record T, maximum int) error {
	if s.selectable != nil {
		if allowed, err := s.selectable(ctx, record); err != nil || !allowed {
			return err
		}
	}
	if maximum > 0 && len(s.targets) >= maximum {
		return selectionLimitError(ctx, maximum)
	}
	identifier, err := s.records.host.readIdentifier(ctx, &record)
	if err != nil {
		return err
	}
	if s.models != nil {
		if identifier == s.targets[key] {
			s.models[key] = record
		}

		return nil
	}
	s.targets[key] = identifier

	return nil
}

// selectedModels loads the listed frozen keys that still match the table's query and checks.
func (s *RecordSelection[T]) selectedModels(ctx context.Context, query *model.Builder[T], keys []string) (map[string]T, error) {
	s.models = make(map[string]T, len(keys))
	defer func() { s.models = nil }()
	if err := s.collect(ctx, query, keys, false, 0); err != nil {
		return nil, err
	}

	return s.models, nil
}

// checkTarget locks a frozen key in the current transaction and checks that it
// still matches the table's query, read identifier, view access and selectability.
func (s *RecordSelection[T]) checkTarget(ctx context.Context, query *model.Builder[T], key string) error {
	record, err := query.WhereEq(s.records.key.Column, key).LockForUpdate().First(ctx)
	if err != nil {
		return err
	}
	identifier, err := s.records.host.readIdentifier(ctx, &record)
	if err != nil {
		return err
	}
	if identifier != s.targets[key] {
		return ErrStaleRecord
	}
	if err := s.records.authorizeView(ctx, &record); err != nil {
		return err
	}
	if s.selectable != nil {
		allowed, err := s.selectable(ctx, record)
		if err != nil {
			return err
		}
		if !allowed {
			return InvalidSelection("key")
		}
	}

	return nil
}

func currentSelectionOwner(ctx context.Context) (selectionOwner, error) {
	actor := auth.ID(ctx)
	if actor == "" {
		return selectionOwner{}, auth.ErrUnauthenticated
	}
	panel, tenant, err := recordScope(ctx)
	if err != nil {
		return selectionOwner{}, err
	}

	// A selection under one nested resource parent never applies under another.
	request, _ := parentRoute(ctx)
	var parents string
	if current := routeParents(request); len(current) > 0 {
		parents = fmt.Sprint(current)
	}

	return selectionOwner{actor, panel, tenant, parents, db.From(ctx).Pool()}, nil
}

func (s *RecordSelection[T]) validate(ctx context.Context, resource *Resource[T], request ListOptions) (*resolvedList, error) {
	owner, err := currentSelectionOwner(ctx)
	if err != nil {
		return nil, err
	}
	if s.records == nil || resource == nil || resource != s.records.host || owner != s.owner || request.List != s.request.List {
		return nil, InvalidSelection("scope")
	}
	if s.tableFilters != nil {
		if !reflect.DeepEqual(request.Filters, s.request.Filters) {
			return nil, InvalidSelection("filters")
		}
		if err := resource.AuthorizeViewAny(ctx); err != nil {
			return nil, err
		}

		return s.tableFilters(ctx)
	}
	filters := map[string]listCondition{}
	list, err := resource.selectionList(ctx, request, filters)
	if err != nil {
		return nil, err
	}
	if !reflect.DeepEqual(s.filters, filters) {
		return nil, InvalidSelection("filters")
	}

	return list, nil
}

func (r *Resource[T]) selectionList(ctx context.Context, request ListOptions, filters map[string]listCondition) (*resolvedList, error) {
	if err := r.AuthorizeViewAny(ctx); err != nil {
		return nil, err
	}
	list, err := r.resolveList(ctx, listRead{activeFilters: filters}, ListOptions{List: request.List, Filters: request.Filters})
	if err != nil {
		return nil, err
	}
	// Attribute comparisons are scalar. Custom form inputs and validated data
	// are detached snapshots, compared by value when the selection is reused.
	for _, values := range []map[string]any{request.Filters, list.options.Filters} {
		for name, value := range values {
			if _, ok := value.(map[string]any); ok && filters[name].column == "" {
				continue
			}
			// A multiple select filter compares a list of keys.
			items := reflect.ValueOf(value)
			if items.Kind() != reflect.Slice {
				items = reflect.ValueOf([]any{value})
			}
			for index := range items.Len() {
				kind := reflect.ValueOf(items.Index(index).Interface()).Kind()
				if !keys.IsScalar(kind) && kind != reflect.Bool && kind != reflect.Float32 && kind != reflect.Float64 {
					return nil, InvalidSelection("filters." + name)
				}
			}
		}
	}

	return list, nil
}

func (s *RecordSelection[T]) query(ctx context.Context, list *resolvedList) (*model.Builder[T], error) {
	r := s.records.host
	query, err := r.tableQuery(ctx, list.definition, list.tab, PaginationModeDefault)
	if err != nil {
		return nil, err
	}
	if s.table != nil {
		// Keep the verified owner but run the mandatory scopes in this target's transaction.
		transaction := s.tableContext.Clone()
		transaction.Context = ctx
		query, err = s.table.restrictQuery(transaction, query, list, r.key.Column)
		if err != nil {
			return nil, err
		}
	}

	return list.filteredQuery(ctx, query, r.key.Column, PaginationModeDefault)
}
