package filament

import (
	"encoding/json"
	"fmt"
	"strings"

	"go.laravel.com/auth"
)

type columnManager struct {
	visible     []Column
	hasEditable bool
	headers     []map[string]any
	groups      []map[string]any
	hiddenSort  map[string]string
	props       map[string]any
	sessionKey  string
	preferences *columnPreferences
}

type columnPreferences struct {
	Reordered *bool          `json:"reordered"`
	Columns   []columnChoice `json:"columns"`
}

type columnChoice struct {
	Name    *string `json:"name"`
	Visible *bool   `json:"visible"`
}

// Validate filters, searches and sorts against the full authorized selection, independently
// of which columns the user has chosen to display.
func (r listRead) resolveTable(ctx *Context, defaults *RecordList, request ListOptions, fields map[string]resourceField) (*resolvedList, error) {
	hidden, err := r.table.columnsLayout.hiddenColumns(r.table.layoutContext(ctx))
	if err != nil {
		return nil, err
	}
	r.hiddenColumns = hidden
	selection, err := defaults.resolve(ctx, request, fields, r)
	if err != nil {
		return nil, err
	}
	selection.hiddenColumns = hidden
	if r.arguments == nil {
		return selection, nil
	}
	if r.table.hasColumnsLayout && len(hidden) > 0 {
		r.table.columnsLayout.keepOnlyFixedHidden(hidden)
	}
	selection.columns, err = r.table.resolveColumns(ctx, selection, r.arguments, r.controlsOnly)

	return selection, err
}

func (t *Table) resolveColumns(ctx *Context, selection *resolvedList, arguments *tableArguments, controlsOnly bool) (*columnManager, error) {
	manager := &columnManager{headers: make([]map[string]any, 0, len(t.columns))}
	columns := map[string]Column{}
	toggleable := map[string]bool{}
	var names []string
	var enabled bool
	for _, column := range t.columns {
		settings := column.columnBase()
		if selection.hiddenColumns[settings.name] {
			continue
		}
		if isPivotAttribute(settings.attributeCase) {
			// A pivot column is hidden, and its values withheld, without access on the owner.
			visible, err := t.canViewPivotColumn(ctx, settings)
			if err != nil {
				return nil, err
			}
			if !visible {
				continue
			}
		}
		readable, err := selection.columnVisible(ctx, column)
		if err != nil {
			return nil, err
		}
		if !readable {
			continue
		}
		if !t.hasColumnsLayout {
			allowed, err := settings.toggleable.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			enabled = enabled || allowed
			toggleable[settings.name] = allowed
		}
		names = append(names, settings.name)
		columns[settings.name] = column
	}
	var reorderable bool
	if !t.hasColumnsLayout {
		var err error
		reorderable, err = t.reorderableColumns.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		enabled = enabled || reorderable
		if t.columnManager != nil {
			enabled, err = t.columnManager.Resolve(ctx)
			if err != nil {
				return nil, err
			}
		}
	}

	var choices map[string]*bool
	var reordered bool
	if enabled {
		state, err := manager.load(ctx, t, arguments)
		if err != nil {
			return nil, err
		}
		if state != nil {
			names, choices, err = state.reconcile(names, columns, reorderable)
			if err != nil {
				return nil, err
			}
			reordered = reorderable && *state.Reordered
			if reordered {
				names = t.keepGroupsTogether(names)
			}
			if arguments.ColumnManager != nil && manager.sessionKey != "" {
				manager.preferences = &columnPreferences{Reordered: &reordered}
			}
		}
	}

	var items []map[string]any
	for _, name := range names {
		column := columns[name]
		settings := column.columnBase()
		label, err := settings.label.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		visible := true
		if toggleable[name] {
			if choice := choices[name]; choice != nil {
				visible = *choice
			} else {
				hidden, err := settings.toggledHiddenByDefault.Resolve(ctx)
				if err != nil {
					return nil, err
				}
				visible = !hidden
			}
		}
		if visible {
			_, editable := column.(editableColumn)
			manager.hasEditable = manager.hasEditable || editable
			manager.visible = append(manager.visible, column)
		}
		// A sort can outlive the visible column, and controls-only reads have no current sort.
		if visible || controlsOnly {
			header := map[string]any{"name": name, "label": label, "sortable": selection.sortable[name]}
			if !t.hasColumnsLayout {
				here := t.layoutContext(ctx)
				if err := column.layoutBase().visibilityProps(here, header); err != nil {
					return nil, err
				}
				if err := headerProps(here, column, header); err != nil {
					return nil, err
				}
			}
			if _, ok := selection.search.individual[name]; ok {
				header["individuallySearchable"] = true
			}
			manager.headers = append(manager.headers, header)
		} else if arguments.Sort != nil && *arguments.Sort == name && selection.sortable[name] {
			manager.hiddenSort = map[string]string{"name": name, "label": label}
		}
		if !enabled {
			continue
		}
		if strings.TrimSpace(label) == "" {
			if reorderable {
				return nil, fmt.Errorf("filament: reorderable column %q needs a label", name)
			}

			continue
		}
		items = append(items, map[string]any{"name": name, "label": label, "toggleable": toggleable[name], "visible": visible})
		if preferences := manager.preferences; preferences != nil {
			choice := columnChoice{Name: &name}
			if toggleable[name] {
				choice.Visible = &visible
			}
			preferences.Columns = append(preferences.Columns, choice)
		}
	}
	// The menu's items are numbered before the headings.
	groups, err := t.numberColumnGroups(ctx, items, manager.headers)
	if err != nil {
		return nil, err
	}
	manager.groups = groups
	if len(items) > 0 {
		deferred, err := t.deferColumnManager.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		manager.props = map[string]any{
			"columns": items, "reorderable": reorderable, "reordered": reordered,
			"deferred": deferred, "persists": manager.sessionKey != "",
		}
	}

	return manager, nil
}

// numberColumnGroups sends only the groups of listed or shown columns,
// numbered in the order they first appear.
func (t *Table) numberColumnGroups(ctx *Context, lists ...[]map[string]any) ([]map[string]any, error) {
	if len(t.columnGroups) == 0 {
		return nil, nil
	}
	here := t.layoutContext(ctx)
	var groups []map[string]any
	numbers := map[int]int{}
	for _, list := range lists {
		for _, item := range list {
			index, grouped := t.groupIndexes[item["name"].(string)]
			if !grouped {
				continue
			}
			number, numbered := numbers[index]
			if !numbered {
				props, err := t.columnGroups[index].headerProps(here)
				if err != nil {
					return nil, err
				}
				number = len(groups)
				numbers[index] = number
				groups = append(groups, props)
			}
			item["group"] = number
		}
	}

	return groups, nil
}

// keepGroupsTogether moves each group's columns to where its first column
// is, keeping their order.
func (t *Table) keepGroupsTogether(names []string) []string {
	result := make([]string, 0, len(names))
	placed := map[int]bool{}
	for _, name := range names {
		group, grouped := t.groupIndexes[name]
		if !grouped {
			result = append(result, name)

			continue
		}
		if placed[group] {
			continue
		}
		placed[group] = true
		for _, member := range names {
			if index, ok := t.groupIndexes[member]; ok && index == group {
				result = append(result, member)
			}
		}
	}

	return result
}

// Repeated names keep their first position and last visibility choice. New
// columns follow the user's order only after an explicit reorder.
func (p *columnPreferences) reconcile(names []string, columns map[string]Column, reorderable bool) ([]string, map[string]*bool, error) {
	if p.Reordered == nil || p.Columns == nil {
		return nil, nil, InvalidSelection("columnManager")
	}
	reordered := reorderable && *p.Reordered
	choices := map[string]*bool{}
	var order []string
	for _, item := range p.Columns {
		if item.Name == nil {
			return nil, nil, InvalidSelection("columnManager")
		}
		name := *item.Name
		if columns[name] == nil {
			continue
		}
		if _, seen := choices[name]; reordered && !seen {
			order = append(order, name)
		}
		choices[name] = item.Visible
	}
	if !reordered {
		return names, choices, nil
	}
	for _, name := range names {
		if _, seen := choices[name]; !seen {
			order = append(order, name)
		}
	}

	return order, choices, nil
}

func (t *Table) sessionKey(ctx *Context, persist Prop[bool], suffix string) (string, error) {
	request := ctx.Request()
	if request == nil || !request.HasSession() {
		return "", nil
	}
	if enabled, err := persist.Resolve(ctx); err != nil || !enabled {
		return "", err
	}
	panel, tenant, err := recordScope(ctx)
	if err != nil {
		return "", err
	}
	memo := memoOf(ctx)
	identity := []any{
		panel, tenant, fmt.Sprintf("%T", memo.panel.auth), auth.ID(ctx),
		request.Route().URI, memo.surfacePath, ctx.where.surfaceOwnerKey(), t.GetKey(),
	}
	if relation := t.relationship; relation != nil {
		identity = append(identity, relation.name, relation.owner)
	}

	return "filament.tables." + fingerprint(identity) + "." + suffix, nil
}

func (m *columnManager) load(ctx *Context, table *Table, arguments *tableArguments) (*columnPreferences, error) {
	key, err := table.sessionKey(ctx, table.persistColumnsInSession, "columns")
	if err != nil {
		return nil, err
	}
	raw := arguments.ColumnManager
	if key != "" {
		m.sessionKey = key
		if raw == nil {
			state, _ := ctx.Request().Session().Value[*columnPreferences](key)

			return state, nil
		}
	} else if raw == nil {
		raw = arguments.ColumnState
	}
	var state *columnPreferences
	if raw != nil && json.Unmarshal(raw, &state) != nil {
		return nil, InvalidSelection("columnManager")
	}

	return state, nil
}

func (m *columnManager) persist(ctx *Context) {
	if m.sessionKey == "" {
		return
	}
	session := ctx.Request().Session()
	if m.preferences == nil || m.props == nil {
		session.Forget(m.sessionKey)
	} else {
		session.Put(m.sessionKey, m.preferences)
	}
}
