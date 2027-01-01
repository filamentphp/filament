package filamenttest

import (
	"encoding/json"
	"iter"
	"maps"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type renderedTable struct {
	*node
	owner      *form
	records    []any
	filters    map[string]any
	forms      map[string]any
	indicators []any
}

type bulkResult struct {
	Results  []filament.BulkActionResult `json:"bulkResults"`
	Deselect bool                        `json:"deselectRecordsAfterCompletion"`
}

// Table selects a table by its component key for subsequent checks and requests.
func (p *TestPage) Table(key string) *TestPage {
	p.t.Helper()

	if key == "" {
		p.fail("expected a table component key")
	}
	p.tableKey = key

	return p
}

// AssertCanSeeTableRecords checks the current page for models, records or exact keys,
// passed individually or as a slice.
func (p *TestPage) AssertCanSeeTableRecords(records ...any) *TestPage {
	p.t.Helper()

	return p.checkTableRecords(records, true, false)
}

// AssertCanSeeTableRecordsInOrder checks relative order, allowing other rows in between.
func (p *TestPage) AssertCanSeeTableRecordsInOrder(records ...any) *TestPage {
	p.t.Helper()

	return p.checkTableRecords(records, true, true)
}

// AssertCanNotSeeTableRecords checks that none of the records appear on this page.
func (p *TestPage) AssertCanNotSeeTableRecords(records ...any) *TestPage {
	p.t.Helper()

	return p.checkTableRecords(records, false, false)
}

// AssertCountTableRecords checks the total across all pages of a counted table.
func (p *TestPage) AssertCountTableRecords(want int) *TestPage {
	p.t.Helper()

	total, ok := p.currentTable().Props["total"].(float64)
	if !ok {
		p.fail("this table does not count records")
	}
	if int(total) != want {
		p.fail("table records: got %d, want %d", int(total), want)
	}

	return p
}

// SelectTableRecords adds records from the current page to the selection.
// Pass no records or an empty slice to clear it.
func (p *TestPage) SelectTableRecords(records ...any) *TestPage {
	p.t.Helper()

	table := p.currentTable()
	arguments := tableSelection(table.Props)
	if keys := p.tableRecordKeys(records); len(keys) != 0 {
		selectable := false
		for component := range p.tableActions(table, nil) {
			if !component.Hidden && component.Props["bulk"] == true && component.Props["hiddenTrigger"] != true {
				selectable = true

				break
			}
		}
		if !selectable {
			p.fail("table %q has no visible bulk action trigger", table.Key)
		}
		arguments["select"] = keys
	} else {
		delete(arguments, "selection")
	}

	return p.loadTableRecords(p.mounted, table, arguments)
}

// AssertTableColumnExists checks a column and optionally its rendered properties.
func (p *TestPage) AssertTableColumnExists(name string, checks ...func(map[string]any) bool) *TestPage {
	p.t.Helper()

	_, column := p.currentTable().column(name)
	if column == nil {
		p.fail("table column %q not found", name)
	}
	for _, check := range checks {
		if !check(p.copyValues(column)) {
			p.fail("rendered properties of table column %q failed the check", name)
		}
	}

	return p
}

// AssertTableColumnDoesNotExist checks that the table omitted the column.
func (p *TestPage) AssertTableColumnDoesNotExist(name string) *TestPage {
	p.t.Helper()

	if _, column := p.currentTable().column(name); column != nil {
		p.fail("unexpected table column %q", name)
	}

	return p
}

// AssertTableColumnVisible checks for a rendered column.
func (p *TestPage) AssertTableColumnVisible(name string) *TestPage {
	p.t.Helper()

	return p.AssertTableColumnExists(name)
}

// AssertTableColumnStateSet compares the formatted cell value or ordered list of values.
func (p *TestPage) AssertTableColumnStateSet(name string, want, record any) *TestPage {
	p.t.Helper()

	if got := p.tableColumnState(name, record); !p.equal(got, want) {
		p.fail("state of table column %q: got %#v, want %#v", name, got, want)
	}

	return p
}

// AssertTableColumnStateNotSet checks for a different value in an existing cell.
func (p *TestPage) AssertTableColumnStateNotSet(name string, value, record any) *TestPage {
	p.t.Helper()

	if p.equal(p.tableColumnState(name, record), value) {
		p.fail("unexpected state %#v for table column %q", value, name)
	}

	return p
}

// GoToTablePage opens a numbered page on a counted table.
func (p *TestPage) GoToTablePage(page int) *TestPage {
	p.t.Helper()

	table := p.currentTable()
	if len(table.Props["paginationPageOptions"].([]any)) == 0 {
		p.fail("this table is not paginated")
	}
	total, ok := table.Props["total"].(float64)
	if !ok {
		p.fail("use NextTablePage() or PreviousTablePage() on this table")
	}
	last := (int(total)-1)/int(table.Props["perPage"].(float64)) + 1
	if page < 1 || page > max(1, last) {
		p.fail("table page %d is out of range", page)
	}

	return p.requestTableRecords(table, map[string]any{"page": page})
}

// NextTablePage opens the next page, including on simple and cursor tables.
func (p *TestPage) NextTablePage() *TestPage {
	p.t.Helper()

	return p.moveTablePage(true)
}

// PreviousTablePage opens the preceding page in display order.
func (p *TestPage) PreviousTablePage() *TestPage {
	p.t.Helper()

	return p.moveTablePage(false)
}

// SortTable cycles through ascending, descending and default order unless given an explicit direction.
func (p *TestPage) SortTable(name string, direction ...db.Direction) *TestPage {
	p.t.Helper()

	table := p.currentTable()
	sorts, _ := table.Props["sorts"].([]any)
	if _, column := table.column(name); column["sortable"] != true && !slices.ContainsFunc(sorts, func(item any) bool {
		return item.(map[string]any)["name"] == name
	}) {
		p.fail("cannot sort the table by %q", name)
	}
	order := db.Asc
	if len(direction) > 1 {
		p.fail("expected one sort direction for %q", name)
	}
	if len(direction) == 1 {
		order = direction[0]
	} else if table.Props["sort"] == name {
		if table.Props["direction"] == "desc" {
			return p.ResetTableSort()
		}
		order = db.Desc
	}

	return p.requestTableRecords(table, map[string]any{"sort": name, "direction": order.String()})
}

// ResetTableSort restores the default order.
func (p *TestPage) ResetTableSort() *TestPage {
	p.t.Helper()

	return p.requestTableRecords(p.currentTable(), map[string]any{"sort": nil, "direction": db.Asc.String()})
}

// SearchTable searches the table or clears the search with an empty string.
func (p *TestPage) SearchTable(search string) *TestPage {
	p.t.Helper()

	table := p.currentTable()
	if table.Props["searchable"] != true {
		p.fail("this table is not searchable")
	}
	changes := map[string]any{"search": nil}
	if search != "" {
		changes["search"] = search
	}

	return p.requestTableRecords(table, changes)
}

// SearchTableColumns replaces the individual column searches without changing
// the table search. Pass nil to clear all column searches.
func (p *TestPage) SearchTableColumns(searches map[string]string) *TestPage {
	p.t.Helper()

	table := p.currentTable()
	terms := map[string]string{}
	for name, search := range searches {
		if _, column := table.column(name); column["individuallySearchable"] != true {
			p.fail("cannot search table column %q", name)
		}
		if search != "" {
			terms[name] = search
		}
	}
	changes := map[string]any{"columnSearches": nil}
	if len(terms) != 0 {
		changes["columnSearches"] = terms
	}

	return p.requestTableRecords(table, changes)
}

// AssertTableFilterExists checks a filter and optionally its rendered properties.
func (p *TestPage) AssertTableFilterExists(name string, checks ...func(map[string]any) bool) *TestPage {
	p.t.Helper()

	filter, _ := p.tableFilter(p.currentTable(), name)
	for _, check := range checks {
		if !check(p.copyValues(filter.Props)) {
			p.fail("rendered properties of table filter %q failed the check", name)
		}
	}

	return p
}

// AssertTableFilterVisible checks for a visible filter.
func (p *TestPage) AssertTableFilterVisible(name string) *TestPage {
	p.t.Helper()

	filter, _ := p.tableFilter(p.currentTable(), name)
	if filter.Hidden {
		p.fail("table filter %q is hidden", name)
	}

	return p
}

// AssertTableFilterHidden checks for an existing but hidden filter.
func (p *TestPage) AssertTableFilterHidden(name string) *TestPage {
	p.t.Helper()

	filter, _ := p.tableFilter(p.currentTable(), name)
	if !filter.Hidden {
		p.fail("table filter %q is visible", name)
	}

	return p
}

// FilterTable applies a filter value or a map of form fields. Checkboxes and
// toggles default to true when no value is supplied.
func (p *TestPage) FilterTable(name string, data ...any) *TestPage {
	p.t.Helper()

	table := p.currentTable()
	drafts, _ := table.Props["filterDrafts"].(map[string]any)
	for key, draft := range drafts {
		if _, applied := table.filters[key]; !applied {
			table.filters[key] = draft
		}
	}
	filter, shown := p.tableFilter(table, name)
	if filter.Hidden || filter.Props["disabled"] == true || filter.Props["readOnly"] == true {
		p.fail("table filter %q is hidden, disabled or read-only", name)
	}
	var value any
	if len(data) > 1 {
		p.fail("expected one value for table filter %q", name)
	}
	if len(data) == 1 {
		value = data[0]
	}
	if value == nil && (filter.Type == "checkbox" || filter.Type == "toggle") {
		value = true
	} else if value != nil && filter.Type == "select" {
		value = p.tableRecordKey(value)
	}
	if filter.Type == "form" {
		table.filters[name] = p.copyValues(value)
	} else {
		shown[name] = value
	}

	// Each filter form has its own schema and values, separate from the ordinary fields.
	for key, schema := range table.forms {
		fields, _ := table.filters[key].(map[string]any)
		if len(fields) == 0 {
			continue
		}
		_, values := p.shownTableFields(schema, fields)
		for _, field := range values {
			if field != nil && field != "" && field != false {
				shown[key] = values

				break
			}
		}
	}
	maps.DeleteFunc(shown, func(_ string, value any) bool { return value == nil || value == "" })

	return p.requestTableRecords(table, map[string]any{"filters": shown})
}

// ResetTableFilters restores the defaults from the server.
func (p *TestPage) ResetTableFilters() *TestPage {
	p.t.Helper()

	return p.requestTableRecords(p.currentTable(), map[string]any{"filters": nil})
}

// RemoveTableFilter clears an applied filter or a single field of its form.
func (p *TestPage) RemoveTableFilter(name string, field ...string) *TestPage {
	p.t.Helper()

	table := p.currentTable()
	value, applied := table.filters[name]
	if !applied {
		p.fail("table filter %q is not applied", name)
	}
	if len(field) > 1 {
		p.fail("expected one field for table filter %q", name)
	}
	for _, item := range table.indicators {
		indicator := item.(map[string]any)
		if indicator["filter"] == name && indicator["removable"] == false && (len(field) == 0 || indicator["removeField"] == field[0]) {
			p.fail("table filter %q cannot be removed", name)
		}
	}
	delete(table.filters, name)
	if len(field) != 0 {
		data, _ := value.(map[string]any)
		if _, exists := data[field[0]]; !exists || table.forms[name] == nil {
			p.fail("field %q not found in table filter %q", field[0], name)
		}
		data = maps.Clone(data)
		delete(data, field[0])
		if len(data) > 0 {
			table.filters[name] = data
		}
	}

	return p.requestTableRecords(table, nil)
}

// RemoveTableFilters clears both searches and all filters except those with a non-removable indicator.
func (p *TestPage) RemoveTableFilters() *TestPage {
	p.t.Helper()

	table := p.currentTable()
	locked := map[string]any{}
	for _, item := range table.indicators {
		indicator := item.(map[string]any)
		if indicator["removable"] == false {
			name := indicator["filter"].(string)
			locked[name] = table.filters[name]
		}
	}

	return p.requestTableRecords(table, map[string]any{"filters": locked, "search": nil, "columnSearches": nil})
}

func (p *TestPage) currentTable() *renderedTable {
	p.t.Helper()

	if p.failedStatus != 0 {
		p.fail("the last request failed with HTTP %d", p.failedStatus)
	}
	if p.methodsURL == "" {
		p.fail("no rendered page for %q (HTTP %d)", p.url, p.Response.Status)
	}
	table := p.findTable(p.tableKey)
	if table == nil {
		p.fail("no visible table found for key %q", p.tableKey)
	}

	return table
}

func (p *TestPage) findTable(key string) *renderedTable {
	p.t.Helper()

	var table *renderedTable
	find := func(schema []*node, owner *form, state map[string]any) {
		p.t.Helper()
		for component := range components(schema, state, false) {
			if component.Type != "table" || component.Hidden || component.Key == "" || key != "" && component.Key != key {
				continue
			}
			records, ok := component.Props["records"].([]any)
			if !ok {
				continue
			}
			if table != nil {
				p.fail("multiple visible tables; select one with Table(key)")
			}
			table = &renderedTable{node: component, owner: owner, records: records, filters: map[string]any{}}
			filters, _ := component.Props["appliedFilters"].(map[string]any)
			maps.Copy(table.filters, filters)
			table.forms, _ = component.Props["filterForms"].(map[string]any)
			table.indicators, _ = component.Props["filterIndicators"].([]any)
		}
	}
	find(p.schema, nil, nil)
	for _, owner := range p.forms {
		find(owner.Schema, owner, owner.shown())
	}

	return table
}

func (p *TestPage) tableActions(table *renderedTable, key any) iter.Seq[*node] {
	p.t.Helper()

	var state map[string]any
	if table.owner != nil {
		state = table.owner.shown()
	}
	tableComponents := func(schema []*node) iter.Seq[*node] {
		return walkComponents(schema, state, false, true)
	}
	if key != nil {
		row := p.tableRecord(table, key.(string))

		return tableComponents(p.tableSchema(row["recordActions"]))
	}
	var custom, header, toolbar bool
	for _, slot := range table.Schema {
		if slot.Props["slot"] != "header" && slot.Props["slot"] != "footer" {
			continue
		}
		custom = custom || slot.Props["slot"] == "header"
		for component := range tableComponents([]*node{slot}) {
			if !component.Hidden {
				header = header || component.Type == "table-header-actions"
				toolbar = toolbar || component.Type == "table-toolbar-actions"
			}
		}
	}
	var slots []*node
	for _, slot := range table.Schema {
		switch slot.Props["slot"] {
		case "headerActions":
			if !custom || header {
				slots = append(slots, slot)
			}
		case "toolbarActions":
			if !custom || toolbar {
				slots = append(slots, slot)
			}
		case "header", "footer":
			slots = append(slots, slot)
		}
	}

	return tableComponents(slots)
}

func (p *TestPage) tableRecordKey(record any) string {
	p.t.Helper()

	value := reflect.Indirect(reflect.ValueOf(record))
	format := keys.Identity
	if value.Kind() == reflect.Struct {
		if row, ok := value.Interface().(filament.Record); ok {
			record = row.Key
		} else if field, err := model.KeyField(value.Type()); err == nil {
			key, err := value.FieldByIndexErr(field.Index)
			if err != nil {
				p.fail("reading table record key: %v", err)
			}
			record = key.Interface()
			format = keys.Model
		}
	}
	text, err := format(record)
	if err != nil {
		p.fail("reading table record key: %v", err)
	}

	return text
}

func (p *TestPage) tableRecordKeys(records []any) []string {
	p.t.Helper()

	list := reflect.ValueOf(records)
	if len(records) == 1 && reflect.ValueOf(records[0]).Kind() == reflect.Slice {
		list = reflect.ValueOf(records[0])
	}
	keys := make([]string, list.Len())
	for index := range keys {
		keys[index] = p.tableRecordKey(list.Index(index).Interface())
	}

	return keys
}

func (p *TestPage) checkTableRecords(records []any, visible, inOrder bool) *TestPage {
	p.t.Helper()

	positions := map[string]int{}
	for index, item := range p.currentTable().records {
		positions[item.(map[string]any)["key"].(string)] = index
	}
	previous := -1
	for _, key := range p.tableRecordKeys(records) {
		position, found := positions[key]
		if found != visible {
			p.fail("record %q on the current table page: got %t, want %t", key, found, visible)
		}
		if inOrder && position <= previous {
			p.fail("record %q is out of order", key)
		}
		previous = position
	}

	return p
}

func (t *renderedTable) column(name string) (int, map[string]any) {
	for index, item := range t.Props["columns"].([]any) {
		column := item.(map[string]any)
		if column["name"] == name {
			return index, column
		}
	}

	return -1, nil
}

func (p *TestPage) tableRecord(table *renderedTable, key string) map[string]any {
	p.t.Helper()

	for _, item := range table.records {
		row := item.(map[string]any)
		if row["key"] == key {
			return row
		}
	}
	p.fail("record %q not found on the current table page", key)

	return nil
}

func (p *TestPage) tableColumnState(name string, record any) any {
	p.t.Helper()

	table := p.currentTable()
	index, column := table.column(name)
	if column == nil {
		p.fail("table column %q not found", name)
	}
	row := p.tableRecord(table, p.tableRecordKey(record))
	cell := row["cells"].([]any)[index].(map[string]any)
	props := cell["props"].(map[string]any)
	if items, list := props["items"].([]any); list && (cell["type"] == "text-column" || cell["type"] == "color-column") {
		values := make([]any, 0, len(items))
		for _, item := range items {
			// A color list keeps its blank swatches in place.
			if value := item.(map[string]any)["state"]; cell["type"] == "color-column" || (value != nil && value != "") {
				values = append(values, value)
			}
		}

		return values
	}

	state, ok := props["state"]
	if !ok {
		p.fail("table column %q has no displayed state for record %q", name, row["key"])
	}

	return state
}

func (p *TestPage) tableFilter(table *renderedTable, name string) (*node, map[string]any) {
	p.t.Helper()

	filters, shown := p.shownTableFields(table.Props["filters"], table.filters)
	if schema, ok := table.forms[name]; ok {
		return &node{Type: "form", Props: map[string]any{"name": name, "schema": schema}}, shown
	}
	for field := range components(filters, shown, false) {
		if field.Props["name"] == name || field.Hidden && field.Props["name"] == nil && field.Key == name {
			return field, shown
		}
	}
	p.fail("table filter %q not found", name)

	return nil, nil
}

func (p *TestPage) tableSchema(schema any) []*node {
	p.t.Helper()

	data, err := json.Marshal(schema)
	if err != nil {
		p.fail("encoding table schema: %v", err)
	}
	var nodes []*node
	if err := json.Unmarshal(data, &nodes); err != nil {
		p.fail("decoding table schema: %v", err)
	}

	return nodes
}

func (p *TestPage) shownTableFields(schema any, values map[string]any) ([]*node, map[string]any) {
	p.t.Helper()

	filters := p.tableSchema(schema)
	shown := (&form{node: &node{Schema: filters}, state: values}).shown()
	maps.DeleteFunc(shown, func(name string, _ any) bool {
		_, present := values[name]

		return !present
	})

	return filters, shown
}

func (p *TestPage) moveTablePage(forward bool) *TestPage {
	p.t.Helper()

	table := p.currentTable()
	if len(table.Props["paginationPageOptions"].([]any)) == 0 {
		p.fail("this table is not paginated")
	}
	if page, numbered := table.Props["page"].(float64); numbered {
		next := int(page) - 1
		if forward {
			more, simple := table.Props["hasMore"].(bool)
			if !simple {
				more = page*table.Props["perPage"].(float64) < table.Props["total"].(float64)
			}
			if !more {
				p.fail("no next table page")
			}
			next = int(page) + 1
		} else if next < 1 {
			p.fail("no previous table page")
		}

		return p.requestTableRecords(table, map[string]any{"page": next})
	}
	cursor := table.Props["previousCursor"]
	if forward {
		cursor = table.Props["nextCursor"]
	}
	if cursor == nil {
		p.fail("no further table page")
	}

	return p.requestTableRecords(table, map[string]any{"cursor": cursor})
}

func tableSelection(props map[string]any) map[string]any {
	arguments := map[string]any{
		"sort": props["sort"], "direction": props["direction"],
		"perPage": props["perPage"], "filters": props["appliedFilters"],
	}
	if selected, ok := props["recordSelection"].(map[string]any); ok {
		arguments["selection"] = selected["token"]
	}
	if tab := props["activeTab"]; tab != nil {
		arguments["tab"] = tab
	}
	for _, name := range []string{"search", "columnSearches", "page", "cursor"} {
		if value := props[name]; value != nil {
			arguments[name] = value
		}
	}

	return arguments
}

// A dialog can only stay open or be replaced while its original target is still rendered.
func (p *TestPage) finishTableAction(selection map[string]any, response *result) bool {
	p.t.Helper()

	bulk := response.bulk
	if bulk != nil && response.Outcome == "" {
		counts := map[string]int{}
		for _, record := range bulk.Results {
			counts[record.Status]++
		}
		completed := counts["completed"]
		switch {
		case counts["unknown"] > 0:
			response.Outcome = "unknown"
		case completed == 0:
			response.Outcome = "failure"
		case completed < len(bulk.Results):
			response.Outcome = "partialSuccess"
		}
		if response.Message == nil && response.Outcome != "" {
			if response.Outcome == "unknown" {
				response.Message = new(p.translate("filament-tables::table.bulk_actions.feedback.unknown"))
			} else {
				response.Message = new(p.translate("filament-tables::table.bulk_actions.feedback.incomplete", "completed", completed, "count", len(bulk.Results)))
			}
		}
	}

	table := p.findTable(selection["component"].(string))
	if table == nil {
		return false
	}
	if bulk != nil {
		arguments := maps.Clone(selection)
		delete(arguments, "component")
		if bulk.Deselect {
			delete(arguments, "selection")
		}
		p.loadTableRecords(p.mounted, table, arguments).AssertOK()
	} else if response.refreshTable && (response.Outcome == "" || response.Outcome == "success" || response.Outcome == "partialSuccess") {
		p.loadTableRecords(p.mounted, table, tableSelection(table.Props)).AssertOK()
	}
	if key := selection["key"]; key != nil {
		return slices.ContainsFunc(table.Props["records"].([]any), func(item any) bool {
			return item.(map[string]any)["key"] == key
		})
	}
	if selection["selection"] == nil {
		return true
	}
	selected, _ := table.Props["recordSelection"].(map[string]any)

	return selected["token"] == selection["selection"]
}

func (p *TestPage) refreshFormTables(mounted *mountedAction, owner *form, nodes map[string]*node) {
	p.t.Helper()

	selections := owner.tableSelections
	owner.tableSelections = map[string]map[string]any{}
	var replaced map[string]bool
	if nodes != nil {
		replaced = map[string]bool{}
		for component := range components(slices.Collect(maps.Values(nodes)), owner.shown(), false) {
			if component.Type == "table" {
				replaced[component.Key] = true
			}
		}
	}
	response := p.Response
	for component := range components(owner.Schema, owner.shown(), false) {
		arguments := selections[component.Key]
		if component.Type != "table" || component.Hidden || component.Props["records"] == nil || arguments == nil {
			continue
		}
		if replaced != nil && !replaced[component.Key] {
			owner.tableSelections[component.Key] = arguments

			continue
		}
		p.loadTableRecords(mounted, &renderedTable{node: component, owner: owner}, arguments)
		if p.failedStatus != 0 {
			return
		}
	}
	p.Response = response
}

func (p *TestPage) requestTableRecords(table *renderedTable, changes map[string]any) *TestPage {
	p.t.Helper()

	arguments := tableSelection(table.Props)
	arguments["filters"] = table.filters
	delete(arguments, "cursor")
	if table.Props["page"] != nil {
		arguments["page"] = 1
	}
	maps.Copy(arguments, changes)
	// An empty object clears the filters. Omitting them restores defaults.
	for _, name := range []string{"filters", "search", "columnSearches"} {
		if arguments[name] == nil {
			delete(arguments, name)
		}
	}
	if _, changed := changes["filters"]; changed {
		table.Props = maps.Clone(table.Props)
		delete(table.Props, "filterDrafts")
	}

	return p.loadTableRecords(p.mounted, table, arguments)
}

func (p *TestPage) loadTableRecords(mounted *mountedAction, table *renderedTable, arguments map[string]any) *TestPage {
	p.t.Helper()

	response := p.call(mounted, table.owner, nil, table.Key, "getRecords", arguments, read)
	if response == nil {
		return p
	}
	var result map[string]any
	if err := json.Unmarshal(response.Result, &result); err != nil {
		p.fail("decoding records for table %q: %v", table.Key, err)
	}
	if _, ok := result["records"].([]any); !ok {
		p.fail("table %q did not return records", table.Key)
	}
	if drafts := table.Props["filterDrafts"]; drafts != nil {
		result["filterDrafts"] = drafts
	}
	schema := p.schema
	if table.owner != nil {
		schema = table.owner.Schema
		if table.owner.tableSelections == nil {
			table.owner.tableSelections = map[string]map[string]any{}
		}
		table.owner.tableSelections[table.Key] = tableSelection(result)
	}
	table.Props = result
	table.Schema = append(p.tableSchema(result["emptyState"]), p.tableSchema(result["layoutSlots"])...)
	replaceNodes(schema, map[string]*node{table.Key: table.node})

	return p
}
