package filament

import (
	"net/http"
	"slices"

	"go.laravel.com/auth"
	"go.laravel.com/web"
)

// Keep the model type and the resource selected on this request together.
// A table supplied by Records has no model editor.
type tableEditor struct {
	key       string
	authorize func(*Context, []Record) error
	save      func(*Context, Field) error
}

func newTableEditor[T any](resource *Resource[T], key string) *tableEditor {
	editor := &tableEditor{key: key}
	if resource != nil {
		// A shared or differently scoped resource can display models outside
		// the panel's write scope. Check ownership once per selected page.
		checkScope := !resource.isScopedToTenant || resource.ownership != ""
		var owned map[string]bool
		editor.authorize = func(ctx *Context, rows []Record) error {
			if checkScope {
				var err error
				owned, err = ownedTableRecords[T](ctx, key, rows)
				if err != nil {
					return err
				}
				checkScope = false
			}
			record := ctx.subjectInstance().(*T)
			if owned != nil && !owned[persistenceKey(record)] {
				return auth.DenyAsNotFound()
			}

			return resource.AuthorizeEdit(ctx, record)
		}
	}
	editor.save = func(ctx *Context, field Field) error {
		mapping := NewModelPersistence[T]().AuthorizeUsing(func(ctx *Context, operation PersistenceOperation) error {
			if operation != PersistenceOperationUpdate {
				return auth.Allow(false)
			}
			if resource == nil {
				return nil
			}
			record := ctx.subjectInstance().(*T)
			if err := resource.AuthorizeView(ctx, record); err != nil {
				return err
			}

			return resource.AuthorizeEdit(ctx, record)
		})
		if resource != nil {
			mapping.editResource = resource.recordsForActions()
		}

		return mapping.form().save(ctx, []Component{field}, true)
	}

	return editor
}

func ownedTableRecords[T any](ctx *Context, key string, rows []Record) (map[string]bool, error) {
	ownership, err := scopedOwnership[T](ctx)
	if err != nil || ownership == nil {
		return nil, err
	}
	keys := make([]any, len(rows))
	for index, row := range rows {
		keys[index] = row.Key
	}
	records, err := ownership.newQuery().WhereIn(key, keys).Select(key).Get[T](ctx)
	if err != nil {
		return nil, err
	}
	owned := make(map[string]bool, len(records))
	for index := range records {
		owned[persistenceKey(&records[index])] = true
	}

	return owned, nil
}

func (p *selectedTablePage) authorizeEdit(ctx *Context) error {
	editor := p.selection.editor
	if editor == nil || editor.authorize == nil {
		return nil
	}

	return editor.authorize(ctx, p.rows)
}

func (t *Table) hasEditableColumns() bool {
	return slices.ContainsFunc(t.columns, func(column Column) bool {
		_, editable := column.(editableColumn)

		return editable
	})
}

func (t *Table) hasOptionSearchColumns() bool {
	return slices.ContainsFunc(t.columns, func(column Column) bool {
		editable, ok := column.(editableColumn)

		return ok && editable.searchesOptions()
	})
}

func (t *Table) updateTableColumnState(ctx *Context, input map[string]any) (any, error) {
	value, present := input["input"]
	if !present {
		return nil, auth.DenyAsNotFound()
	}
	cell, err := t.editableCell(ctx, input)
	if err != nil {
		return nil, err
	}
	if err := cell.column.updateState(cell.here, cell.selected.selection.editor, cell.current, value); err != nil {
		return nil, err
	}

	result, err := t.refreshEditedRecord(ctx, cell.arguments, cell.key)
	if err != nil {
		return nil, unconfirmedColumnSave(ctx, cell.column.columnBase().name, err)
	}
	if cell.selected.selection.links != nil {
		result["reload"] = true
	}

	return result, nil
}

// searchTableColumnOptions runs a cell's option search, such as a select
// column's, with the arguments the field's own search method takes.
func (t *Table) searchTableColumnOptions(ctx *Context, input map[string]any) (any, error) {
	cell, err := t.editableCell(ctx, input)
	if err != nil {
		return nil, err
	}
	arguments, ok := input["arguments"].(map[string]any)
	if !ok {
		return nil, auth.DenyAsNotFound()
	}

	return cell.column.searchOptions(cell.here, cell.selected.selection.editor, cell.current, arguments)
}

// editedCell is the editable cell that a table method's key and column name.
type editedCell struct {
	column    editableColumn
	here      *Context
	current   any
	selected  *selectedTablePage
	arguments tableArguments
	key       string
}

// editableCell returns the cell that key and column name, in the context of
// its row's subject, with its displayed state, after checking the user may
// edit the row.
func (t *Table) editableCell(ctx *Context, input map[string]any) (*editedCell, error) {
	key, _ := input["key"].(string)
	name, _ := input["column"].(string)
	var column editableColumn
	for _, candidate := range t.columns {
		if candidate.columnBase().name == name {
			column, _ = candidate.(editableColumn)

			break
		}
	}
	if _, bulk := input["selection"]; bulk || key == "" || column == nil {
		return nil, auth.DenyAsNotFound()
	}
	arguments, err := decodeMethodArguments[tableArguments](ctx, input)
	if err != nil {
		return nil, err
	}
	// Only getRecords can apply or reset preferences. Edits use the session or columnState.
	arguments.ColumnManager = nil
	// Computed and related values need the same display inputs for authorization as for rendering.
	selected, err := t.selectedRecords(ctx, arguments, refreshRecord)
	if err != nil {
		return nil, err
	}
	index := slices.Index(selected.identities, key)
	if index < 0 || !slices.ContainsFunc(selected.selection.columns.visible, func(candidate Column) bool {
		return candidate.columnBase().name == name
	}) {
		return nil, auth.DenyAsNotFound()
	}
	hidden, err := t.columnsLayout.hiddenColumns(t.rowLayoutContext(ctx, selected, index, nil))
	if err != nil {
		return nil, err
	}
	if hidden[name] {
		return nil, auth.DenyAsNotFound()
	}
	here, err := selected.actionContext(ctx, index)
	if err != nil {
		return nil, err
	}
	if here == nil {
		return nil, auth.DenyAsNotFound()
	}
	display := selected.selection.recordFor(selected.rows[index], name)
	readable, err := column.canRead(here, display)
	if err != nil {
		return nil, err
	}
	if !readable {
		return nil, auth.DenyAsNotFound()
	}
	if err := selected.authorizeEdit(here); err != nil {
		return nil, err
	}
	cell, err := column.columnBase().cell(here, column, display, nil)
	if err != nil {
		return nil, err
	}

	return &editedCell{column: column, here: here, current: cell.Props.(map[string]any)["state"], selected: selected, arguments: arguments, key: key}, nil
}

func unconfirmedColumnSave(ctx *Context, name string, err error) error {
	// A wrapped InputError would still expose validation errors in the JSON response.
	ctx.Request().Report(web.Errorf(http.StatusInternalServerError, "filament: could not confirm the save for column %q: %w", name, err))

	return &web.Error{Status: http.StatusInternalServerError}
}

func (t *Table) refreshEditedRecord(ctx *Context, arguments tableArguments, key string) (map[string]any, error) {
	// The save or an after hook may have moved the row off this page.
	selected, err := t.selectedRecords(ctx, arguments, refreshRecord)
	if err != nil {
		return nil, err
	}
	index := slices.Index(selected.identities, key)
	if index < 0 {
		return map[string]any{"record": nil}, nil
	}
	here, err := selected.actionContext(ctx, index)
	if err != nil || here == nil {
		return map[string]any{"record": nil}, err
	}
	visible := selected.visibleColumns()
	record, err := t.renderRecord(ctx, here, selected, index, visible, nil)
	if err != nil {
		return nil, err
	}
	if selected.selection.tableRecords != nil {
		available, err := selected.selection.tableRecords.collectTargets(ctx, selected, false, 0)
		if err != nil {
			return nil, err
		}
		_, selectable := available[key]
		record["selectable"] = selectable
	}
	columns := make([]string, len(visible))
	for index, column := range visible {
		columns[index] = column.columnBase().name
	}

	return map[string]any{"columns": columns, "record": record}, nil
}
