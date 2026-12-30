package filament

import (
	"context"
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

// summaryEntry is a summary the caller may read. Its column holds the
// attribute in the summarized rows.
type summaryEntry struct {
	listSummary
	related *relatedValue
	column  string
}

// summaryPlan is what one read summarizes, before it has a query.
type summaryPlan struct {
	entries []summaryEntry
	// render describes the summaries as table props.
	render     bool
	groupsOnly bool
	label      string
	// request holds the IDs an API read requests for each scope.
	request map[string][]string
}

type summaryGroup struct {
	value, record any
	key           *string
	title         string
	continues     bool
	values        map[string]any
}

// listSummaries calculates a list's summaries in the database over the records a query matches.
type listSummaries struct {
	*summaryPlan
	// rows reads each matching record once, unordered, with related values.
	rows *db.Query
	// ordered reads the matching records in display order, with their group values.
	ordered     *db.Query
	table       string
	key         string
	dialect     db.Dialect
	grouping    *Group
	groupColumn string
	groupType   reflect.Type
	text        bool
	// customKey is the group's GroupQueryUsing expression, if any.
	customKey string
}

var summaryScopes = []string{"all", "page", "groups"}

// summaryEntries chooses the summaries of the attributes the caller may read.
// A per-record view check can't apply to a total, so a summary needs an
// attribute the caller may view without a record. A related value must be
// one value per record or an aggregate, through a readable relationship. A
// table passes the related values it displays, including aggregates; other
// reads summarize a readable to-one value of the list's own fields.
func (s *resolvedList) summaryEntries(ctx context.Context, visible map[string]bool, ids []string, related map[string]*relatedValue) ([]summaryEntry, error) {
	var entries []summaryEntry
	for _, summary := range s.definition.summarizers {
		if ids != nil && !slices.Contains(ids, summary.id) || visible != nil && !visible[summary.attribute] {
			continue
		}
		hidden, err := summary.settings.isHidden(ctx)
		if err != nil {
			return nil, err
		}
		// A custom summary without Using has nothing to calculate from a query.
		if hidden || summary.settings.kind == summaryCustom && summary.settings.using == nil {
			continue
		}
		entry := summaryEntry{listSummary: summary, column: summary.attribute}
		field, readable := s.fields[summary.attribute]
		if !readable {
			field, readable = s.summaryFields[summary.attribute]
		}
		switch value := related[summary.attribute]; {
		case value != nil:
			entry.related, field = value, value.field
		case !readable:
			continue
		case field.related != nil:
			entry.related = &relatedValue{name: summary.attribute, field: field}
		}
		if field.attribute.checksView() || entry.related != nil && entry.related.operation == "" && field.related.many {
			continue
		}
		entries = append(entries, entry)
	}

	return entries, nil
}

// canSummarizeGroups reports whether the database can find the active group's keys.
func (s *resolvedList) canSummarizeGroups() bool {
	return s.grouping != nil && summarizesGroup(s.grouping, s.groupField, s.mode)
}

// summarizesGroup reports whether a group's summaries can be calculated. A
// custom key needs GroupQueryUsing, cursor pages don't know where a group
// starts or ends, and a per-record view rule on the group attribute can't
// apply to a key.
func summarizesGroup(group *Group, field resourceField, mode PaginationMode) bool {
	return (group.key == nil || group.summaryKey != nil) && mode != PaginationModeCursor && !field.attribute.checksView()
}

// bindSummaries prepares the plan's summaries over the filtered records, in display order.
func bindSummaries[T any](ctx context.Context, selection *resolvedList, filtered *model.Builder[T]) (*listSummaries, error) {
	plan := selection.summaries
	if plan == nil || len(plan.entries) == 0 && plan.request == nil {
		return nil, nil
	}
	// Summaries read the request's connection.
	if !reflect.DeepEqual(filtered, filtered.On(nil)) {
		return nil, errors.New("filament: summaries require a query on the request connection")
	}
	key, _ := modelKey[T]()
	qualified := modelTable[T]()
	table := qualified[strings.LastIndex(qualified, ".")+1:]
	summaries := &listSummaries{summaryPlan: plan, table: table, key: key.Column, dialect: db.From(ctx).Dialect()}
	var columns []string
	for _, field := range db.Fields(reflect.TypeFor[T]()) {
		columns = append(columns, field.Column)
	}
	// Name each record's columns once, so joins can't repeat or rename them.
	rows := filtered.Reorder().Select(columns...)
	ordered := filtered.Select(columns...)
	aliases := map[string]string{}
	for index := range plan.entries {
		entry := &plan.entries[index]
		if entry.related == nil {
			continue
		}
		if alias, selected := aliases[entry.attribute]; selected {
			entry.column = alias

			continue
		}
		if entry.related.query == nil {
			entry.related.correlate[T](newContext(ctx, nil), nil)
		}
		sub, err := entry.related.scalar()
		if err != nil {
			return nil, err
		}
		entry.column = fmt.Sprintf("filament_summary_%d", len(aliases))
		aliases[entry.attribute] = entry.column
		rows = rows.SelectSub(sub, entry.column)
	}

	if selection.canSummarizeGroups() {
		field := selection.groupField
		summaries.grouping, summaries.groupColumn = selection.grouping, field.Column
		fieldType := field.columnType
		for fieldType != nil && fieldType.Kind() == reflect.Pointer {
			fieldType = fieldType.Elem()
		}
		summaries.text = fieldType != nil && fieldType.Kind() == reflect.String
		switch {
		case summaries.grouping.date || fieldType == nil:
			summaries.groupType = reflect.TypeFor[any]()
		case summaries.text:
			summaries.groupType = reflect.TypeFor[*string]()
		default:
			summaries.groupType = reflect.PointerTo(fieldType)
		}
		if key := summaries.grouping.summaryKey; key != nil {
			expression, err := key(ctx)
			if err != nil {
				return nil, err
			}
			// The expression is reused in selects and conditions alongside their own arguments.
			if len(expression.Args) > 0 || strings.TrimSpace(expression.SQL) == "" {
				return nil, errors.New("filament: a GroupQueryUsing key must be one SQL expression without arguments")
			}
			summaries.customKey, summaries.groupType = "("+expression.SQL+")", reflect.TypeFor[any]()
		} else if field.related != nil {
			value, err := relatedGroupValue[T](ctx, field)
			if err != nil {
				return nil, err
			}
			value = value.Select("filament_related." + field.Column)
			summaries.groupColumn = "filament_group_value"
			rows, ordered = rows.SelectSub(value, summaries.groupColumn), ordered.SelectSub(value, summaries.groupColumn)
		}
		summaries.ordered = ordered
	}
	summaries.rows = rows

	return summaries, nil
}

func (l *listSummaries) ids() []string {
	ids := make([]string, len(l.entries))
	for index, entry := range l.entries {
		ids[index] = entry.id
	}

	return ids
}

func (l *listSummaries) entry(id string) *summaryEntry {
	for index := range l.entries {
		if l.entries[index].id == id {
			return &l.entries[index]
		}
	}

	return nil
}

// outer names the derived table after the model's table, so a summary's
// Query can refer to its columns as usual.
func (l *listSummaries) outer(rows *db.Query) *db.Query {
	// tenantquery:allow db.TableSub: The rows are the scoped and filtered records.
	return db.TableSub(rows, l.table)
}

func (l *listSummaries) column(name string) string { return l.dialect.Quote(l.table + "." + name) }

func (l *listSummaries) all(ctx context.Context, ids []string) (map[string]any, error) {
	return l.calculate(ctx, l.outer(l.rows), ids)
}

func (l *listSummaries) page(ctx context.Context, ids []string, rows []Record) (map[string]any, error) {
	keys := make([]any, len(rows))
	for index, row := range rows {
		keys[index] = row.Key
	}

	// Filter by key after naming the rows, which a union reads without the model's table.
	return l.calculate(ctx, l.outer(l.rows).WhereIn(l.table+"."+l.key, keys), ids)
}

// calculate selects the built-in calculations together. Narrowed and custom
// summaries run in their own queries.
func (l *listSummaries) calculate(ctx context.Context, outer *db.Query, ids []string) (map[string]any, error) {
	values := make(map[string]any, len(ids))
	selects, builtins, separate, err := l.selects(ctx, ids, false)
	if err != nil {
		return nil, err
	}
	if len(selects) > 0 {
		row, err := firstSummaryRow(ctx, outer, selects)
		if err != nil {
			return nil, err
		}
		for _, index := range builtins {
			values[ids[index]] = l.entry(ids[index]).settings.stateFromSelected(row, summaryPrefix(index))
		}
	}
	for _, index := range separate {
		if values[ids[index]], err = l.separately(ctx, outer, l.entry(ids[index])); err != nil {
			return nil, err
		}
	}
	for _, index := range builtins {
		if _, calculated := values[ids[index]]; !calculated {
			values[ids[index]] = nil
		}
	}

	return values, nil
}

func (l *listSummaries) separately(ctx context.Context, outer *db.Query, entry *summaryEntry) (any, error) {
	query, err := entry.settings.narrow(ctx, outer)
	if err != nil {
		return nil, err
	}
	if entry.settings.using != nil {
		return entry.settings.using(ctx, query, entry.column)
	}
	selects, err := entry.settings.selects(ctx, l.column(entry.column))
	if err != nil {
		return nil, err
	}
	if len(selects) == 0 {
		return nil, nil
	}
	row, err := firstSummaryRow(ctx, query, selects)

	return entry.settings.stateFromSelected(row, ""), err
}

// selects returns the aliased aggregates of the built-in summaries, their
// indexes, and the indexes of the summaries that need their own query.
func (l *listSummaries) selects(ctx context.Context, ids []string, separately bool) ([]summarySelect, []int, []int, error) {
	var selects []summarySelect
	var builtins, separate []int
	for index, id := range ids {
		entry := l.entry(id)
		if !separately && (entry.settings.query != nil || entry.settings.using != nil) {
			separate = append(separate, index)

			continue
		}
		aggregates, err := entry.settings.selects(ctx, l.column(entry.column))
		if err != nil {
			return nil, nil, nil, err
		}
		for _, aggregate := range aggregates {
			selects = append(selects, summarySelect{summaryPrefix(index) + aggregate.alias, aggregate.sql})
		}
		builtins = append(builtins, index)
	}

	return selects, builtins, separate, nil
}

func summaryPrefix(index int) string { return fmt.Sprintf("filament_%d_", index) }

// keyExpressions groups by the same keys as the records' groups: dates by
// calendar day, and text exactly, with blanks sharing the null key. It
// returns the stored key value and the expression to group by.
func (l *listSummaries) keyExpressions(column string, blank bool) (string, []any, string, []any) {
	if l.customKey != "" {
		return l.customKey, nil, l.customKey, nil
	}
	if l.grouping.date {
		value := "cast(" + column + " as date)"
		if l.dialect == db.SQLite {
			value = "date(" + column + ")"
		}

		return value, nil, value, nil
	}
	if !l.text {
		return column, nil, column, nil
	}
	value, args := column, []any(nil)
	if blank {
		switch l.dialect {
		case db.SQLite:
			value, args = "case when trim("+column+", ?) = '' then null else "+column+" end", []any{groupWhitespace}
		case db.Postgres:
			value, args = "case when btrim("+column+"::text, ?) = '' then null else "+column+" end", []any{groupWhitespace}
		default:
			value, args = "case when "+column+" not regexp ? then null else "+column+" end", []any{"[^" + groupWhitespace + "]"}
		}
	}
	// Keys differing only in case stay apart under a case-insensitive collation.
	switch l.dialect {
	case db.Postgres:
		return value, args, "cast(" + value + " as text) collate \"C\"", args
	case db.SQLite:
		return value, args, value, args
	default:
		return value, args, "cast(" + value + " as binary)", args
	}
}

// grouped groups the summarized rows by each record's group key, selecting the stored key.
func (l *listSummaries) grouped(outer *db.Query) (*db.Query, summarySelect) {
	value, valueArgs, group, groupArgs := l.keyExpressions(l.column(l.groupColumn), true)
	columns := l.dialect.Quote(l.table) + ".*, " + value + " as " + l.dialect.Quote("filament_group_key")
	args := valueArgs
	key := summarySelect{"filament_group_key", l.dialect.Quote("filament_group_key")}
	by := "filament_group_key"
	if group != value {
		// Every stored value in a group has the same bytes, so any of them is the key.
		columns += ", " + group + " as " + l.dialect.Quote("filament_group_bucket")
		args = append(slices.Clip(args), groupArgs...)
		key.sql, by = l.minimum(key.sql), "filament_group_bucket"
	}

	return l.outer(outer.SelectRaw(columns, args...)).GroupBy(by), key
}

// minimum selects any value of a group. PostgreSQL has no min() for some types, such as uuid.
func (l *listSummaries) minimum(expression string) string {
	if l.dialect == db.Postgres {
		return "min(cast(" + expression + " as text))"
	}

	return "min(" + expression + ")"
}

// restrict narrows the summarized rows to the groups of the records on the page.
func (l *listSummaries) restrict(outer *db.Query, rows []Record) *db.Query {
	keys := make([]any, len(rows))
	for index, row := range rows {
		keys[index] = row.Key
	}
	_, _, group, args := l.keyExpressions(l.column(l.groupColumn), true)
	// The page's rows take the summarized rows' name, so the group expression refers to them.
	page := func() *db.Query {
		return l.outer(l.rows).WhereIn(l.table+"."+l.key, keys)
	}
	restricted := l.outer(outer.SelectRaw(l.dialect.Quote(l.table)+".*, "+group+" as "+l.dialect.Quote("filament_page_group"), args...))

	return restricted.WhereGroup(func(query *db.Query) *db.Query {
		return query.WhereIn(l.table+".filament_page_group", page().SelectRaw(group, args...)).
			OrWhereGroup(func(query *db.Query) *db.Query {
				return query.WhereNull(l.table + ".filament_page_group").WhereExists(page().SelectRaw("1").WhereRaw(group+" is null", args...))
			})
	})
}

// scope narrows the summarized rows to the group whose stored key the grouped query returned.
func (l *listSummaries) scope(outer *db.Query, value any) *db.Query {
	_, _, group, args := l.keyExpressions(l.column(l.groupColumn), true)
	if value == nil {
		return outer.WhereRaw(group+" is null", args...)
	}
	// A stored key isn't blank, so its group expression is its exact value.
	parameter := "?"
	if l.customKey == "" {
		_, _, parameter, _ = l.keyExpressions("?", false)
	}

	return outer.WhereRaw("("+group+") = ("+parameter+")", append(slices.Clip(args), value)...)
}

func (l *listSummaries) groupKey(ctx context.Context, value any) (*string, error) {
	key, err := l.grouping.format(ctx, value, false)
	if err != nil || strings.TrimSpace(key) == "" {
		return nil, err
	}

	return &key, nil
}

// groupWindow is the offset and number of groups a groups-only page reads, in the order of their keys.
type groupWindow struct {
	direction     string
	offset, limit int
}

// countGroups counts the groups of the summarized records.
func (l *listSummaries) countGroups(ctx context.Context) (int, error) {
	query, key := l.grouped(l.outer(l.rows))

	// tenantquery:allow db.TableSub: The groups are of the scoped and filtered records.
	return db.TableSub(query.SelectRaw(joinSelects(l.dialect, []summarySelect{key})), "filament_groups").Count(ctx)
}

// groups summarizes the groups of the records on a page, or without a page
// a window of every group in the order of their keys, each with one of its records.
func (l *listSummaries) groups(ctx context.Context, ids []string, page []Record, window *groupWindow) ([]summaryGroup, error) {
	outer := l.outer(l.rows)
	if page != nil {
		outer = l.restrict(outer, page)
	}
	query, key := l.grouped(outer)
	selects, builtins, separate, err := l.selects(ctx, ids, false)
	if err != nil {
		return nil, err
	}
	selects = append([]summarySelect{key}, selects...)
	if window != nil {
		selects = append(selects, summarySelect{"filament_group_record", l.minimum(l.column(l.key))})
		// Groups order by their keys, without a custom group order. Keys can
		// tie under a case-insensitive collation, so a record breaks ties.
		if window.direction == "desc" {
			query = query.OrderByDesc("filament_group_key").OrderByDesc("filament_group_record")
		} else {
			query = query.OrderBy("filament_group_key").OrderBy("filament_group_record")
		}
		query = query.Offset(window.offset).Limit(window.limit)
	}
	rows, err := scanSummaryRows(ctx, query.SelectRaw(joinSelects(l.dialect, selects)), selects, l.groupType)
	if err != nil {
		return nil, err
	}
	groups := make([]summaryGroup, len(rows))
	for index, row := range rows {
		groups[index] = summaryGroup{value: row["filament_group_key"], record: row["filament_group_record"], values: map[string]any{}}
		if groups[index].key, err = l.groupKey(ctx, groups[index].value); err != nil {
			return nil, err
		}
		for _, position := range builtins {
			groups[index].values[ids[position]] = l.entry(ids[position]).settings.stateFromSelected(row, summaryPrefix(position))
		}
	}
	if len(groups) == 0 {
		return groups, nil
	}
	if window != nil && len(separate) > 0 {
		// The other summaries read only the window's groups.
		outer = outer.WhereGroup(func(query *db.Query) *db.Query {
			for _, group := range groups {
				query = query.OrWhereGroup(func(query *db.Query) *db.Query { return l.scope(query, group.value) })
			}

			return query
		})
	}

	for _, position := range separate {
		entry := l.entry(ids[position])
		if entry.settings.using != nil {
			for index := range groups {
				if groups[index].values[entry.id], err = l.separately(ctx, l.scope(outer, groups[index].value), entry); err != nil {
					return nil, err
				}
			}

			continue
		}
		narrowed, err := entry.settings.narrow(ctx, outer)
		if err != nil {
			return nil, err
		}
		query, key := l.grouped(narrowed)
		aggregates, err := entry.settings.selects(ctx, l.column(entry.column))
		if err != nil {
			return nil, err
		}
		aggregates = append([]summarySelect{key}, aggregates...)
		rows, err := scanSummaryRows(ctx, query.SelectRaw(joinSelects(l.dialect, aggregates)), aggregates, l.groupType)
		if err != nil {
			return nil, err
		}
		states := map[string]any{}
		for _, row := range rows {
			key, err := l.groupKey(ctx, row["filament_group_key"])
			if err != nil {
				return nil, err
			}
			states[valueOrEmpty(key)] = entry.settings.stateFromSelected(row, "")
		}
		for index := range groups {
			state, found := states[valueOrEmpty(groups[index].key)]
			if !found {
				state = entry.settings.stateFromSelected(map[string]any{}, "")
			}
			groups[index].values[entry.id] = state
		}
	}

	return groups, nil
}

// nextGroupKey reads the group of the record at offset in display order.
func (l *listSummaries) nextGroupKey(ctx context.Context, offset int) (*string, bool, error) {
	value, args, _, _ := l.keyExpressions(l.column(l.groupColumn), true)
	selects := []summarySelect{{"filament_group_key", value}}
	rows, err := scanSummaryRows(ctx, l.outer(l.ordered.Offset(offset).Limit(1)).SelectRaw(joinSelects(l.dialect, selects), args...), selects, l.groupType)
	if err != nil || len(rows) == 0 {
		return nil, false, err
	}
	key, err := l.groupKey(ctx, rows[0]["filament_group_key"])

	return key, true, err
}

func valueOrEmpty(value *string) string {
	if value == nil {
		return ""
	}

	return *value
}

func joinSelects(dialect db.Dialect, selects []summarySelect) string {
	columns := make([]string, len(selects))
	for index, selected := range selects {
		columns[index] = selected.sql + " as " + dialect.Quote(selected.alias)
	}

	return strings.Join(columns, ", ")
}

func firstSummaryRow(ctx context.Context, query *db.Query, selects []summarySelect) (map[string]any, error) {
	rows, err := scanSummaryRows(ctx, query.SelectRaw(joinSelects(db.From(ctx).Dialect(), selects)), selects, nil)
	if err != nil || len(rows) == 0 {
		return map[string]any{}, err
	}

	return rows[0], nil
}

// scanSummaryRows reads the selected aliases, with the group key as keyType.
func scanSummaryRows(ctx context.Context, query *db.Query, selects []summarySelect, keyType reflect.Type) ([]map[string]any, error) {
	fields := make([]reflect.StructField, len(selects))
	for index, selected := range selects {
		fieldType := reflect.TypeFor[any]()
		if selected.alias == "filament_group_key" && keyType != nil {
			fieldType = keyType
		}
		fields[index] = reflect.StructField{Name: fmt.Sprintf("Value%d", index), Type: fieldType, Tag: reflect.StructTag(fmt.Sprintf("db:%q", selected.alias))}
	}
	scanned := reflect.New(reflect.SliceOf(reflect.StructOf(fields)))
	if err := query.GetInto(ctx, scanned.Interface()); err != nil {
		return nil, err
	}
	rows := make([]map[string]any, scanned.Elem().Len())
	for index := range rows {
		row := scanned.Elem().Index(index)
		rows[index] = make(map[string]any, len(selects))
		for position, selected := range selects {
			value := row.Field(position)
			if value.Kind() == reflect.Interface {
				rows[index][selected.alias] = summaryValue(value.Interface())
			} else {
				rows[index][selected.alias] = displayValue(value)
			}
		}
	}

	return rows, nil
}

// pageProps summarizes a page of records as table props.
func (l *listSummaries) pageProps(ctx context.Context, selection *resolvedList, page *RecordPage) (map[string]any, error) {
	rows := page.items
	if len(rows) == 0 {
		return nil, nil
	}
	ids := l.ids()
	showPage, showAll, err := selection.definition.summaryScopes(ctx, selection.mode)
	if err != nil {
		return nil, err
	}
	hasPages := selection.hasSummaryPages(page)
	values := map[string]map[string]any{}
	if showAll {
		if values["all"], err = l.all(ctx, ids); err != nil {
			return nil, err
		}
	}
	if showPage && (hasPages || !showAll) {
		if values["page"], err = l.page(ctx, ids, rows); err != nil {
			return nil, err
		}
	}
	if l.grouping == nil {
		return l.props(ctx, selection, values, nil, hasPages)
	}

	summaries, err := l.groups(ctx, ids, rows, nil)
	if err != nil {
		return nil, err
	}
	groups := pageGroups(summaries, rows)
	options := selection.options
	last := rows[len(rows)-1].Group
	isLastPage := len(rows) < options.PerPage || selection.mode == PaginationModeSimple && !selection.hasMore ||
		selection.mode == PaginationModeDefault && page.total <= options.Page*options.PerPage
	if !isLastPage && last != nil && len(groups) > 0 && valueOrEmpty(groups[len(groups)-1].key) == valueOrEmpty(last.Key) {
		next, found, err := l.nextGroupKey(ctx, options.Page*options.PerPage)
		if err != nil {
			return nil, err
		}
		groups[len(groups)-1].continues = found && valueOrEmpty(next) == valueOrEmpty(last.Key) && (next == nil) == (last.Key == nil)
	}
	if !l.grouping.summariesInHeader {
		// A trailing summary follows the group's last record, so it waits for the page that has it.
		groups = slices.DeleteFunc(groups, func(group summaryGroup) bool { return group.continues })
	}
	props, err := l.props(ctx, selection, values, groups, hasPages)
	if err != nil {
		return nil, err
	}
	if l.grouping.summariesInHeader {
		if props == nil {
			props = map[string]any{}
		}
		props["summariesInHeader"] = true
	}

	return props, nil
}

// pageGroups gives each group summary the title its records show, in the order the groups appear.
func pageGroups(summaries []summaryGroup, rows []Record) []summaryGroup {
	var groups []summaryGroup
	seen := map[string]bool{}
	for _, row := range rows {
		if row.Group == nil || seen[valueOrEmpty(row.Group.Key)] {
			continue
		}
		seen[valueOrEmpty(row.Group.Key)] = true
		for _, summary := range summaries {
			if valueOrEmpty(summary.key) == valueOrEmpty(row.Group.Key) {
				summary.title = row.Group.Title
				groups = append(groups, summary)

				break
			}
		}
	}

	return groups
}

// groupsOnlyPage summarizes a page of groups in place of the records, with
// the number of groups as the pagination total.
func (l *listSummaries) groupsOnlyPage(ctx context.Context, selection *resolvedList, representatives func([]any) ([]Record, error)) (*RecordPage, error) {
	ids := l.ids()
	options := selection.options
	total, err := l.countGroups(ctx)
	if err != nil {
		return nil, err
	}
	start := (options.Page - 1) * options.PerPage
	selection.groupsOnly, selection.hasMore = true, start+options.PerPage < total
	page := &RecordPage{total: total, items: []Record{}, selection: selection}
	if total == 0 {
		return page, nil
	}
	groups, err := l.groups(ctx, ids, nil, &groupWindow{direction: options.GroupingDirection, offset: start, limit: options.PerPage})
	if err != nil {
		return nil, err
	}

	// Each group takes its title from one of its records, read as the table reads records.
	records := make([]any, len(groups))
	for index, group := range groups {
		records[index] = group.record
	}
	var rows []Record
	if len(groups) > 0 {
		if rows, err = representatives(records); err != nil {
			return nil, err
		}
	}
	titles := map[string]string{}
	for _, row := range rows {
		if identity, err := keys.Model(row.Key); err == nil && row.Group != nil {
			titles[identity] = row.Group.Title
		}
	}
	for index, group := range groups {
		identity, _ := keys.Model(group.record)
		groups[index].title = titles[identity]
	}
	values := map[string]map[string]any{}
	if _, showAll, err := selection.definition.summaryScopes(ctx, selection.mode); err != nil {
		return nil, err
	} else if showAll {
		if values["all"], err = l.all(ctx, ids); err != nil {
			return nil, err
		}
	}
	selection.summaryProps, err = l.props(ctx, selection, values, groups, total > options.PerPage)

	return page, err
}

func (l *listSummaries) props(ctx context.Context, selection *resolvedList, values map[string]map[string]any, groups []summaryGroup, hasPages bool) (map[string]any, error) {
	props, err := l.summaryPlan.props(ctx, values, hasPages, selection.groupsOnly)
	if err != nil || groups == nil {
		return props, err
	}
	summaries := make([]map[string]any, len(groups))
	for index, group := range groups {
		columns, err := l.columns(ctx, group.values)
		if err != nil {
			return nil, err
		}
		heading := group.title
		if !selection.groupsOnly {
			heading = localization.Get(ctx, "filament-tables::table.summary.subheadings.group", "group", group.title, "label", l.label)
		}
		summaries[index] = map[string]any{"id": selection.grouping.id, "key": group.key, "heading": heading, "columns": columns}
	}
	if props == nil {
		props = map[string]any{}
	}
	props["groupSummaries"] = summaries
	if selection.groupsOnly {
		props["groupsOnly"] = true
	}

	return props, nil
}

func (p *summaryPlan) props(ctx context.Context, values map[string]map[string]any, hasPages, groupsOnly bool) (map[string]any, error) {
	rows := map[string]any{}
	_, hasAll := values["all"]
	_, hasPage := values["page"]
	hasPageRow := hasPage && (hasPages || !hasAll) && !groupsOnly
	if hasPageRow {
		key := "filament-tables::table.summary.heading"
		if hasPages {
			key = "filament-tables::table.summary.subheadings.page"
		}
		columns, err := p.columns(ctx, values["page"])
		if err != nil {
			return nil, err
		}
		rows["page"] = map[string]any{"heading": localization.Get(ctx, key), "columns": columns}
	}
	if hasAll {
		heading := localization.Get(ctx, "filament-tables::table.summary.heading")
		if hasPageRow {
			heading = localization.Get(ctx, "filament-tables::table.summary.subheadings.all", "label", p.label)
		}
		columns, err := p.columns(ctx, values["all"])
		if err != nil {
			return nil, err
		}
		rows["all"] = map[string]any{"heading": heading, "columns": columns}
	}
	if len(rows) == 0 {
		return nil, nil
	}

	return map[string]any{"summaries": rows}, nil
}

// columns formats the values under each column, in the list's order.
func (p *summaryPlan) columns(ctx context.Context, values map[string]any) (map[string][]map[string]any, error) {
	columns := map[string][]map[string]any{}
	for _, entry := range p.entries {
		state, calculated := values[entry.id]
		if !calculated {
			continue
		}
		value, err := entry.settings.value(ctx, state)
		if err != nil {
			return nil, err
		}
		columns[entry.attribute] = append(columns[entry.attribute], value)
	}

	return columns, nil
}

func (s *resolvedList) hasSummaryPages(page *RecordPage) bool {
	return s.options.Page > 1 || s.mode == PaginationModeDefault && page.total > s.options.PerPage || s.hasMore ||
		s.previousCursor != nil || s.nextCursor != nil
}

// finish describes the summaries of a page that a table or API read requested.
func (l *listSummaries) finish(ctx context.Context, selection *resolvedList, page *RecordPage) error {
	if l == nil {
		return nil
	}
	var err error
	if l.render {
		selection.summaryProps, err = l.pageProps(ctx, selection, page)
	}
	if err == nil && l.request != nil {
		selection.apiSummaries, err = l.apiValues(ctx, selection, page.items)
	}

	return err
}

// apiValues calculates the raw summaries an API read requests. Each must be
// one the list offers for that scope.
func (l *listSummaries) apiValues(ctx context.Context, selection *resolvedList, rows []Record) (map[string]any, error) {
	showPage, showAll, err := selection.definition.summaryScopes(ctx, selection.mode)
	if err != nil {
		return nil, err
	}
	result := map[string]any{}
	for _, scope := range summaryScopes {
		ids, requested := l.request[scope]
		if !requested {
			continue
		}
		allowed := map[string]bool{"all": showAll, "page": showPage, "groups": l.grouping != nil}[scope]
		if !allowed || slices.ContainsFunc(ids, func(id string) bool { return l.entry(id) == nil }) {
			return nil, InvalidSelection("summaries." + scope)
		}
	}
	if ids, requested := l.request["all"]; requested {
		if result["all"], err = l.all(ctx, ids); err != nil {
			return nil, err
		}
	}
	if ids, requested := l.request["page"]; requested {
		if result["page"], err = l.page(ctx, ids, rows); err != nil {
			return nil, err
		}
	}
	if ids, requested := l.request["groups"]; requested {
		var groups []summaryGroup
		if len(rows) > 0 {
			if groups, err = l.groups(ctx, ids, rows, nil); err != nil {
				return nil, err
			}
		}
		onPage := map[string]bool{}
		for _, row := range rows {
			if row.Group != nil {
				onPage[valueOrEmpty(row.Group.Key)] = true
			}
		}
		values := []map[string]any{}
		for _, group := range groups {
			if onPage[valueOrEmpty(group.key)] {
				values = append(values, map[string]any{"id": selection.grouping.id, "key": group.key, "values": group.values})
			}
		}
		result["groups"] = values
	}

	return result, nil
}

// summarizeRecords summarizes the records a table's Records callback
// supplies. Only summaries with UsingRecords apply, as there is no query to
// calculate the others with. Like other summaries, each needs an attribute
// the caller may view without a record.
func (t *Table) summarizeRecords(ctx *Context, selection *resolvedList, page *RecordPage, options ListOptions) error {
	visible := selection.visibleColumns()
	plan := &summaryPlan{label: t.summaryLabel(ctx)}
	for _, summary := range selection.definition.summarizers {
		field, bound := selection.fields[summary.attribute]
		if !visible[summary.attribute] || summary.settings.usingRecords == nil || !bound || field.attribute.checksView() {
			continue
		}
		hidden, err := summary.settings.isHidden(ctx)
		if err != nil {
			return err
		}
		if !hidden {
			plan.entries = append(plan.entries, summaryEntry{listSummary: summary, column: summary.attribute})
		}
	}
	if len(plan.entries) == 0 || len(page.items) == 0 {
		return nil
	}
	showPage, showAll, err := selection.definition.summaryScopes(ctx, selection.mode)
	if err != nil {
		return err
	}
	hasPages := selection.hasSummaryPages(page)
	values := map[string]map[string]any{}
	for _, scope := range []SummaryScope{SummaryScopeAll, SummaryScopePage} {
		if scope == SummaryScopeAll && !showAll || scope == SummaryScopePage && (!showPage || !hasPages && showAll) {
			continue
		}
		values[string(scope)] = map[string]any{}
		for _, entry := range plan.entries {
			summary := SummaryRecords{Attribute: entry.attribute, Scope: scope, Options: options}
			if scope == SummaryScopePage {
				summary.Records = page.items
			}
			if values[string(scope)][entry.id], err = entry.settings.usingRecords(ctx, summary); err != nil {
				return err
			}
		}
	}
	selection.summaryProps, err = plan.props(ctx, values, hasPages, false)

	return err
}

// visibleColumns names the columns a table shows, which summaries appear under.
func (s *resolvedList) visibleColumns() map[string]bool {
	visible := map[string]bool{}
	for _, column := range s.columns.visible {
		visible[column.columnBase().name] = true
	}

	return visible
}

func (t *Table) summaryLabel(ctx context.Context) string {
	if t.pluralModelLabel != "" {
		return t.pluralModelLabel
	}

	return localization.Get(ctx, "filament-tables::table.default_plural_model_label")
}

// SummariesPageCondition chooses whether the current page has summaries.
// On a resource table, it applies when the list doesn't set it.
func (t *Table) SummariesPageCondition[V bool | func(context.Context) (bool, error)](condition V) *Table {
	t.defaults.SummariesPageCondition(condition)

	return t
}

// SummariesAllTableCondition chooses whether every matching record has
// summaries. On a resource table, it applies when the list doesn't set it.
func (t *Table) SummariesAllTableCondition[V bool | func(context.Context) (bool, error)](condition V) *Table {
	t.defaults.SummariesAllTableCondition(condition)

	return t
}

// checkGroupsOnly rejects cursor pagination, whose pages can't count groups.
func (t *Table) checkGroupsOnly(ctx *Context, selection *resolvedList) error {
	if selection.mode != PaginationModeCursor || t.picker != nil {
		return nil
	}
	groupsOnly, err := t.groupsOnly.Resolve(ctx)
	if err == nil && groupsOnly {
		err = errors.New("filament: groups-only tables need numbered or simple pagination")
	}

	return err
}

// tableSummaryPlan chooses the summaries under the table's visible columns.
// Pickers list choices, so they have no summaries.
func (t *Table) tableSummaryPlan(ctx *Context, selection *resolvedList, related map[string]*relatedValue) (*summaryPlan, error) {
	if selection.columns == nil || selection.reordering != nil || t.picker != nil || len(selection.definition.summarizers) == 0 {
		return nil, nil
	}
	visible := selection.visibleColumns()
	entries, err := selection.summaryEntries(ctx, visible, nil, related)
	if err != nil || len(entries) == 0 {
		return nil, err
	}
	groupsOnly, err := t.groupsOnly.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return &summaryPlan{entries: entries, render: true, groupsOnly: groupsOnly && selection.canSummarizeGroups(), label: t.summaryLabel(ctx)}, nil
}
