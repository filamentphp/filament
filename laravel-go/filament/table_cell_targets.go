package filament

import (
	"encoding/json"
	"net/http"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/web"
)

type cellTarget struct {
	url             string
	openURLInNewTab bool
	action          actionComponent
	clickDisabled   bool
}

// rowActions returns the record actions and the cell actions, which share each row's action keys.
func (t *Table) rowActions() []Component {
	actions := slices.Clip(t.recordActions)
	for _, column := range t.columns {
		if action := column.columnBase().action; action != nil {
			actions = append(actions, action)
		}
	}

	return actions
}

func (t *Table) hasCellActions() bool {
	return slices.ContainsFunc(t.columns, func(column Column) bool { return column.columnBase().action != nil })
}

// Cell actions render for the row's subject, and a relation manager links
// only the rows its user may view, as its row URLs do. Pickers have no cell targets.
func (t *Table) cellSubjects() bool {
	return t.picker == nil && slices.ContainsFunc(t.columns, func(column Column) bool {
		settings := column.columnBase()

		return settings.action != nil || t.relationship != nil && settings.url != nil
	})
}

// clickTarget works out what clicking the cell does instead of the row's URL
// or action, or nil when it does what the row does.
func (c *columnSettings) clickTarget(ctx *Context, record Record) (*cellTarget, error) {
	if c.clickDisabled != nil {
		disabled, err := c.clickDisabled(ctx.Clone(), cloneValue(record).(Record))
		if err != nil || disabled {
			return &cellTarget{clickDisabled: true}, err
		}
	}
	if c.url != nil {
		url, err := c.url(ctx.Clone(), cloneValue(record).(Record))
		if err != nil {
			return nil, err
		}
		if url != "" {
			target := &cellTarget{url: url}
			if c.openURLInNewTab != nil {
				target.openURLInNewTab, err = c.openURLInNewTab(ctx.Clone(), cloneValue(record).(Record))
			}

			return target, err
		}
	}
	if c.action != nil {
		return &cellTarget{action: c.action}, nil
	}

	return nil, nil
}

func (t *Table) renderCellTargets(ctx, here *Context, selected *selectedTablePage, index int, visible []visibleColumn, hidden map[string]bool, record map[string]any) error {
	targets := map[string]any{}
	var names []string
	var actions []Component
	for _, column := range visible {
		settings := column.columnBase()
		if hidden[settings.name] {
			continue
		}
		target, err := settings.clickTarget(ctx, selected.selection.recordFor(selected.rows[index], settings.name))
		if err != nil {
			return err
		}
		switch {
		case target == nil:
		case target.action != nil:
			if here != nil {
				names, actions = append(names, settings.name), append(actions, target.action)
			}
		case target.url != "":
			if t.relationship == nil || here != nil {
				link := map[string]any{"url": true}
				if target.openURLInNewTab {
					link["openUrlInNewTab"] = true
				}
				targets[settings.name] = link
			}
		default:
			targets[settings.name] = map[string]any{"clickDisabled": true}
		}
	}

	if len(actions) > 0 {
		root := recordActionsKey(here.where.key, selected.identities[index])
		resolved, err := resolveTableActions(here, root, true, actions...)
		if err != nil {
			return err
		}
		nodes, err := resolved.renderRoots(here, here.State)
		if err != nil {
			return err
		}
		// The tree leaves out actions that can't run here, such as writing
		// actions in read-only relationships, so match nodes by key.
		for position, action := range actions {
			key := root + "." + settingsOf(action).ownKey()
			if at := slices.IndexFunc(nodes, func(node wireNode) bool { return node.Key == key }); at >= 0 {
				targets[names[position]] = map[string]any{"action": nodes[at]}
			}
		}
	}

	if len(targets) > 0 {
		record["cellTargets"] = targets
	}

	return nil
}

// openCellURL resolves a cell's URL after checking that its row and column are still shown.
func (t *Table) openCellURL(ctx *Context, arguments tableArguments) (any, error) {
	var name string
	if json.Unmarshal(arguments.Column, &name) != nil {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	position := slices.IndexFunc(t.columns, func(column Column) bool { return column.columnBase().name == name })
	if position < 0 || t.columns[position].columnBase().url == nil || arguments.Key == "" || arguments.Reordering || t.picker != nil {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	settings := t.columns[position].columnBase()
	// Only getRecords can apply or reset preferences.
	arguments.ColumnManager = nil
	selected, err := t.selectedRecords(ctx, arguments, openCell)
	if err != nil {
		return nil, err
	}
	index := slices.Index(selected.identities, arguments.Key)
	if index < 0 || !slices.ContainsFunc(selected.selection.columns.visible, func(column Column) bool { return column.columnBase().name == name }) {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	hidden, err := t.columnsLayout.hiddenColumns(t.rowLayoutContext(ctx, selected, index, nil))
	if err != nil {
		return nil, err
	}
	if hidden[name] {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	if t.relationship != nil {
		here, err := selected.actionContext(ctx, index)
		if err != nil {
			return nil, err
		}
		if here == nil {
			return nil, auth.DenyAsNotFound()
		}
	}

	target, err := settings.clickTarget(ctx, selected.selection.recordFor(selected.rows[index], name))
	if err != nil {
		return nil, err
	}
	if target == nil || target.url == "" {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}

	return target.url, nil
}

// shownRowActions returns the record actions and the actions of the cells
// the row shows. A removed row can still report its action's result, so the
// cells of its visible columns keep their actions.
func (t *Table) shownRowActions(ctx *Context, selected *selectedTablePage, index int) ([]Component, error) {
	var hidden map[string]bool
	if index >= 0 {
		var err error
		hidden, err = t.columnsLayout.hiddenColumns(t.rowLayoutContext(ctx, selected, index, nil))
		if err != nil {
			return nil, err
		}
	}
	actions := slices.Clip(t.recordActions)
	for _, column := range selected.selection.columns.visible {
		settings := column.columnBase()
		if settings.action == nil || hidden[settings.name] {
			continue
		}
		if index < 0 {
			actions = append(actions, settings.action)

			continue
		}
		target, err := settings.clickTarget(ctx, selected.selection.recordFor(selected.rows[index], settings.name))
		if err != nil {
			return nil, err
		}
		if target != nil && target.action != nil {
			actions = append(actions, target.action)
		}
	}

	return actions, nil
}
