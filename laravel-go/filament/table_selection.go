package filament

import (
	"context"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"regexp"
	"slices"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/cache"
	"go.laravel.com/model"
	"go.laravel.com/str"
)

var tableSelectionToken = regexp.MustCompile(`^[a-zA-Z0-9]{40}$`)

// Only scalar identities and applied state survive a request. Never cache the
// resource, a builder, a model or the callback that authorized a target.
type tableSelection struct {
	Filters        string
	Columns        map[string]string
	Search         string
	ColumnSearches map[string]string
	SearchTargets  map[string]selectionSearchTargets
	Mode           PaginationMode
	Page, PerPage  int
	Cursor         string
	Targets        map[string]string
	Order          []string
	All            bool
	Excluded       map[string]bool
}

type selectionRules struct {
	owner           selectionOwner
	scope, token    string
	maximum         int
	pageOnly, clear bool
	changed         bool
}

type selectionSearchTargets struct {
	Columns []string
	Queries []string
}

func (targets searchTargets) selectionTargets() selectionSearchTargets {
	captured := selectionSearchTargets{Columns: targets.columns}
	for _, alternative := range targets.queries {
		captured.Queries = append(captured.Queries, alternative.column)
	}

	return captured
}

func (s *resolvedList) selectionSearchTargets() map[string]selectionSearchTargets {
	targets := map[string]selectionSearchTargets{}
	if s.options.Search != nil {
		targets[""] = s.search.global.selectionTargets()
	}
	for name := range s.options.ColumnSearches {
		targets[name] = s.search.individual[name].selectionTargets()
	}

	return targets
}

func (s *tableSelection) valid() bool {
	if len(s.Targets) == 0 || s.Excluded == nil || s.Columns == nil || s.Page < 1 || s.PerPage < 1 {
		return false
	}
	if _, empty := s.Targets[""]; empty {
		return false
	}
	for key, excluded := range s.Excluded {
		if _, selected := s.Targets[key]; selected || !s.All || !excluded || key == "" {
			return false
		}
	}
	var filters map[string]jsontext.Value
	if err := json.Unmarshal([]byte(s.Filters), &filters); err != nil || filters == nil {
		return false
	}
	for name := range filters {
		if _, captured := s.Columns[name]; !captured {
			return false
		}
	}

	return s.Mode == PaginationModeDefault || s.Mode == PaginationModeSimple || s.Mode == PaginationModeCursor
}

func (s *resolvedList) matchesSearchTargets(expected map[string]selectionSearchTargets) bool {
	for name, captured := range expected {
		targets, allowed := s.search.individual[name]
		if name == "" {
			targets, allowed = s.search.global, s.search.enabled
		}
		if !allowed || !slices.Equal(captured.Columns, targets.columns) || !slices.Equal(captured.Queries, targets.selectionTargets().Queries) {
			return false
		}
	}

	return true
}

// Keeping keys across edits doesn't authorize remapped filters or unavailable searches.
func (s *tableSelection) matchesColumns(list *resolvedList) bool {
	if !list.matchesSearchTargets(s.SearchTargets) {
		return false
	}
	matched := 0
	for _, filter := range list.filters {
		if column, captured := s.Columns[filter.Name()]; captured && column == filter.Column() {
			matched++
		}
	}

	return matched == len(s.Columns)
}

func (t *Table) restoreSelection(ctx *Context, list *resolvedList, arguments tableArguments) (rules selectionRules, snapshot tableSelection, err error) {
	if t.picker == nil && list.tableRecords == nil {
		return rules, snapshot, errors.New("filament: bulk actions require a table query")
	}
	if t.maximum != nil {
		rules.maximum, err = t.maximum.Resolve(ctx)
		if err != nil {
			return rules, snapshot, err
		}
		if rules.maximum < 1 {
			return rules, snapshot, errors.New("filament: MaxSelectableRecords needs a positive integer")
		}
	}
	if rules.pageOnly, err = t.pageOnly.Resolve(ctx); err != nil {
		return rules, snapshot, err
	}
	if rules.clear, err = t.clearWhenFiltered.Resolve(ctx); err != nil {
		return rules, snapshot, err
	}
	if t.picker == nil && arguments.Selection == nil && arguments.Select == nil && arguments.SelectAll == nil && arguments.Deselect == nil {
		return rules, snapshot, nil
	}
	rules.owner, err = currentSelectionOwner(ctx)
	if err != nil {
		return rules, snapshot, err
	}
	kind := "table-selection"
	if t.picker != nil {
		kind = "table-picker"
	}
	var slug, host string
	if t.list != nil && !list.standaloneQuery {
		slug = t.list.slug
	}
	if record := reflect.Indirect(reflect.ValueOf(ctx.subjectInstance())); record.IsValid() && record.Kind() == reflect.Struct {
		if field, err := model.KeyField(record.Type()); err == nil {
			value, err := record.FieldByIndexErr(field.Index)
			if err != nil {
				return rules, snapshot, err
			}
			key, err := keys.Identity(value.Interface())
			if err != nil {
				return rules, snapshot, err
			}
			host, err = subjects.ModelDigest(ctx, record.Type(), key)
			if err != nil {
				return rules, snapshot, err
			}
		}
	}
	var identity string
	if list.tableRecords != nil {
		identity, err = subjects.ModelDigest(ctx, list.tableRecords.resourceModel(), slug)
		if err != nil {
			return rules, snapshot, err
		}
	}
	var tab string
	if list.tab != nil {
		tab = list.tab.key
	}
	scope, err := subjects.Digest(ctx, kind, rules.owner.actor, rules.owner.panel, rules.owner.tenant,
		identity, host, t.listName(list.tab), ctx.Request().Host, ctx.Request().URL.Path, tab, ctx.where.key, fmt.Sprintf("%q", ctx.where.container), fmt.Sprintf("%q", memoOf(ctx).surfacePath))
	if err != nil {
		return rules, snapshot, err
	}
	rules.scope = "filament:table-selection:" + scope + ":"
	filters, err := json.Marshal(list.options.Filters, json.Deterministic(true))
	if err != nil {
		return rules, snapshot, err
	}
	options := list.options
	snapshot = tableSelection{
		Filters: string(filters), Mode: list.mode, Page: options.Page, PerPage: options.PerPage, Cursor: options.Cursor,
		ColumnSearches: options.ColumnSearches, SearchTargets: list.selectionSearchTargets(),
		Columns: map[string]string{}, Targets: map[string]string{}, Excluded: map[string]bool{},
	}
	if options.Search != nil {
		snapshot.Search = *options.Search
	}
	for name, condition := range list.activeFilters {
		snapshot.Columns[name] = condition.column
	}
	if arguments.Selection == nil || !tableSelectionToken.MatchString(*arguments.Selection) {
		return rules, snapshot, nil
	}
	stored, found, err := cache.Get[tableSelection](ctx, rules.scope+*arguments.Selection)
	if err != nil {
		// An unreadable snapshot has expired for this request. Store failures still propagate.
		_, malformed := errors.AsType[*jsontext.SyntacticError](err)
		_, incompatible := errors.AsType[*json.SemanticError](err)
		if malformed || incompatible {
			return rules, snapshot, nil
		}

		return rules, snapshot, err
	}
	if !found || !stored.valid() || t.picker != nil && (stored.All || len(stored.Order) != len(stored.Targets)) {
		return rules, snapshot, nil
	}
	if rules.pageOnly && (stored.All || stored.Mode != list.mode || stored.Page != options.Page || stored.PerPage != options.PerPage || stored.Cursor != options.Cursor) {
		return rules, snapshot, nil
	}
	if !stored.matchesColumns(list) {
		return rules, snapshot, nil
	}
	if stored.Filters != snapshot.Filters || stored.Search != snapshot.Search || !maps.Equal(stored.ColumnSearches, snapshot.ColumnSearches) {
		if rules.clear {
			return rules, snapshot, nil
		}
		// The original keys no longer represent all matches of the displayed query.
		stored.All, stored.Excluded = false, map[string]bool{}
		stored.Filters, stored.Search, stored.ColumnSearches = snapshot.Filters, snapshot.Search, snapshot.ColumnSearches
		maps.Copy(stored.Columns, snapshot.Columns)
		maps.Copy(snapshot.SearchTargets, stored.SearchTargets)
		stored.SearchTargets = snapshot.SearchTargets
		rules.changed = true
	}
	rules.token = *arguments.Selection
	if arguments.SelectAll != nil || (rules.maximum == 1 && arguments.Select != nil) {
		// Replace the whole snapshot, including its filters and page position.
		return rules, snapshot, nil
	}

	return rules, stored, nil
}

func (t *Table) selectionControls(ctx *Context, arguments tableArguments, page *selectedTablePage, records []map[string]any, props map[string]any) error {
	list, keys := page.selection, page.identities
	rules, snapshot, err := t.restoreSelection(ctx, list, arguments)
	if err != nil {
		return err
	}
	selecting, deselecting, all := arguments.Select != nil, arguments.Deselect != nil, arguments.SelectAll != nil
	changed := selecting || deselecting || all
	if (selecting && deselecting) || (all && (selecting || deselecting)) || ((changed || t.picker != nil) && arguments.Selection != nil && rules.token == "") {
		return wire.InvalidArguments("arguments.selection", localization.Get(ctx, "filament-tables::validation.select_again"))
	}
	if arguments.SelectAll.Kind() == 'n' {
		return wire.InvalidArguments("arguments.selection", localization.Get(ctx, "filament-tables::validation.choose_by_key"))
	}
	if all && (t.picker != nil || rules.pageOnly || arguments.SelectAll.Kind() != 't') {
		return wire.InvalidArguments("arguments.selection", localization.Get(ctx, "filament-tables::validation.select_on_page"))
	}
	var available map[string]string
	var labels map[string]any
	if t.picker != nil {
		if rules.token == "" {
			snapshot.Order = t.picker.Initial
			rules.changed = len(snapshot.Order) > 0
		}
		available, labels, err = t.pickerTargets(ctx, page, &snapshot, rules.token == "")
	} else {
		available, err = list.tableRecords.collectTargets(ctx, page, all, rules.maximum)
	}
	if err != nil {
		return err
	}
	if all {
		snapshot.Targets, snapshot.All, snapshot.Excluded = available, true, map[string]bool{}
	} else if changed {
		if err := snapshot.change(ctx, arguments, available); err != nil {
			return err
		}
	}
	if t.picker != nil {
		options := make([]map[string]any, len(snapshot.Order))
		for index, key := range snapshot.Order {
			options[index] = map[string]any{"value": key, "label": labels[key]}
		}
		props["selectedOptions"] = options
	}
	if rules.maximum > 0 {
		props["maxSelectableRecords"] = rules.maximum
	}
	if rules.pageOnly {
		props["selectsCurrentPageOnly"] = true
		changed = snapshot.restrictToPage(keys) || changed
	}
	if len(snapshot.Targets) > 0 {
		if err := snapshot.checkLimit(ctx, rules.maximum); err != nil {
			return err
		}
		if changed || rules.changed {
			// Each mutation forks a new token. A late response cannot overwrite a newer selection.
			rules.token = str.Random(40)
			if err := cache.Put(ctx, rules.scope+rules.token, snapshot, time.Hour); err != nil {
				return err
			}
		}
		props["recordSelection"] = map[string]any{"token": rules.token, "count": len(snapshot.Targets), "all": snapshot.All, "excluded": len(snapshot.Excluded)}
	}
	for index, key := range keys {
		_, selectable := available[key]
		if t.picker != nil {
			if !selectable {
				continue
			}
			records[index] = map[string]any{}
		}
		records[index]["selectable"] = selectable
		if _, selected := snapshot.Targets[key]; selected {
			records[index]["selected"] = true
		}
	}

	return nil
}

func (s *tableSelection) change(ctx context.Context, arguments tableArguments, available map[string]string) error {
	input := arguments.Select
	if input == nil {
		input = arguments.Deselect
	}
	var keys []string
	if err := json.Unmarshal(input, &keys); err != nil || len(keys) == 0 || slices.Contains(keys, "") {
		return wire.InvalidArguments("arguments.selection", localization.Get(ctx, "filament-tables::validation.choose_by_key"))
	}
	for _, key := range keys {
		_, selected := s.Targets[key]
		if arguments.Deselect != nil {
			delete(s.Targets, key)
			if selected && s.All {
				s.Excluded[key] = true
			}

			continue
		}
		identifier, ok := available[key]
		if !ok {
			return wire.InvalidArguments("arguments.selection", localization.Get(ctx, "filament-tables::validation.choose_selectable"))
		}
		if !selected {
			s.Targets[key] = identifier
			if s.Order != nil {
				s.Order = append(s.Order, key)
			}
		}
		delete(s.Excluded, key)
	}
	if arguments.Deselect != nil && len(s.Order) > 0 {
		s.Order = slices.DeleteFunc(s.Order, func(key string) bool {
			_, selected := s.Targets[key]

			return !selected
		})
	}

	return nil
}

func (s *tableSelection) restrictToPage(keys []string) bool {
	before := len(s.Targets)
	page := make(map[string]bool, len(keys))
	for _, key := range keys {
		page[key] = true
	}
	maps.DeleteFunc(s.Targets, func(key, _ string) bool { return !page[key] })

	return len(s.Targets) != before
}

func (s *tableSelection) checkLimit(ctx context.Context, maximum int) error {
	if maximum > 0 && len(s.Targets) > maximum {
		return selectionLimitError(ctx, maximum)
	}

	return nil
}

func selectionLimitError(ctx context.Context, maximum int) error {
	return wire.InvalidArguments("arguments.selection", localization.Get(ctx, "filament-tables::validation.max_selectable_records", "max", maximum))
}
