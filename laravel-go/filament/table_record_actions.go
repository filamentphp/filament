package filament

import (
	"cmp"
	"context"
	"encoding/hex"
	"fmt"
	"net/http"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/web"
)

// RecordActionsPosition places the actions relative to a row's cells or content.
type RecordActionsPosition string

// BeforeCells puts actions before the selection checkbox, while BeforeColumns puts them after it.
const (
	RecordActionsPositionAfterCells    RecordActionsPosition = "after_cells"
	RecordActionsPositionAfterColumns  RecordActionsPosition = "after_columns"
	RecordActionsPositionAfterContent  RecordActionsPosition = "after_content"
	RecordActionsPositionBeforeCells   RecordActionsPosition = "before_cells"
	RecordActionsPositionBeforeColumns RecordActionsPosition = "before_columns"
)

// RecordActions replaces the actions and groups shown on each record.
func (t *Table) RecordActions(actions ...ActionGroupItem) *Table {
	t.recordActions = nil

	return t.PushRecordActions(actions...)
}

// PushRecordActions appends actions without changing the existing placements.
func (t *Table) PushRecordActions(actions ...ActionGroupItem) *Table {
	for _, item := range actions {
		if nilResourceDefinition(item) {
			panic("filament: a record action cannot be nil")
		}
		if action, ok := item.(*Action); ok {
			action = action.snapshot().DefaultTrigger(new(Link).Size(SizeSmall))
			if t.modifyUngrouped != nil {
				t.modifyUngrouped(action)
			}
			item = action
		}
		t.recordActions = append(t.recordActions, item)
	}

	return t
}

// ModifyUngroupedRecordActionsUsing configures each top-level action as it is added.
func (t *Table) ModifyUngroupedRecordActionsUsing(modify func(*Action)) *Table {
	if modify == nil {
		panic("filament: use WithoutModifyUngroupedRecordActionsUsing to remove the callback")
	}
	t.modifyUngrouped = modify

	return t
}

// WithoutModifyUngroupedRecordActionsUsing leaves subsequent actions unchanged.
func (t *Table) WithoutModifyUngroupedRecordActionsUsing() *Table {
	t.modifyUngrouped = nil

	return t
}

// RecordActionsPosition moves the actions from their default after the columns.
func (t *Table) RecordActionsPosition[V RecordActionsPosition | func(*Context) (RecordActionsPosition, error)](position V) *Table {
	t.actionsPosition = NewProp[RecordActionsPosition](position)

	return t
}

// WithoutRecordActionsPosition restores the default position.
func (t *Table) WithoutRecordActionsPosition() *Table {
	t.actionsPosition = Prop[RecordActionsPosition]{}

	return t
}

// RecordActionsAlignment aligns the actions within their column.
func (t *Table) RecordActionsAlignment[V Alignment | func(*Context) (Alignment, error) | Expression[Alignment]](alignment V) *Table {
	t.actionsAlignment = new(NewProp[Alignment](alignment))

	return t
}

// WithoutRecordActionsAlignment restores the default alignment.
func (t *Table) WithoutRecordActionsAlignment() *Table {
	t.actionsAlignment = nil

	return t
}

// RecordActionsColumnLabel sets a text or HTML heading for the action column.
func (t *Table) RecordActionsColumnLabel[V TextContent](label V) *Table {
	t.actionsLabel = TextContentProp(label).(anyProp)

	return t
}

// WithoutRecordActionsColumnLabel removes the action column heading.
func (t *Table) WithoutRecordActionsColumnLabel() *Table {
	t.actionsLabel = nil

	return t
}

// RecordAction selects the action to open when a row without a RecordURL is clicked.
func (t *Table) RecordAction[V textSetting](name V) *Table {
	t.recordAction, t.hasRecordAction = new(NewProp[string](name)), true

	return t
}

// WithoutRecordAction clears the row click action without removing its trigger.
func (t *Table) WithoutRecordAction() *Table {
	t.recordAction, t.hasRecordAction = nil, true

	return t
}

func (t *Table) recordActionsProps(ctx *Context, props map[string]any) error {
	if len(t.recordActions) == 0 {
		return nil
	}
	position, err := t.actionsPosition.Resolve(ctx)
	if err != nil {
		return err
	}
	position = cmp.Or(position, RecordActionsPositionAfterColumns)
	switch position {
	case RecordActionsPositionBeforeCells, RecordActionsPositionBeforeColumns, RecordActionsPositionAfterColumns, RecordActionsPositionAfterCells, RecordActionsPositionAfterContent:
		props["recordActionsPosition"] = position
	default:
		return fmt.Errorf("filament: unsupported record actions position [%s]", position)
	}
	if t.actionsAlignment != nil {
		alignment, err := AlignmentProp(ctx, *t.actionsAlignment)
		if err != nil {
			return err
		}
		if expression, ok := alignment.(Prop[Alignment]); ok {
			alignment, err = expression.Resolve(ctx)
			if err != nil {
				return err
			}
		}
		props["recordActionsAlignment"] = alignment
	}
	if t.actionsLabel != nil {
		label, _, err := t.actionsLabel.resolveProp(ctx)
		if err != nil {
			return err
		}
		props["recordActionsColumnLabel"] = label
	}

	return nil
}

func (p *selectedTablePage) actionContext(ctx *Context, index int) (*Context, error) {
	if p.selection.actionSubjects == nil {
		return recordContext(ctx, &p.rows[index]), nil
	}

	key := p.identities[index]
	if p.selection.links != nil {
		var err error
		key, err = keys.Model(p.rows[index].Key)
		if err != nil {
			return nil, err
		}
	}

	return p.selection.actionSubjects[key](ctx)
}

func recordActionsKey(table, key string) string {
	return table + ".recordActions-" + hex.EncodeToString([]byte(key))
}

type recordActionTarget struct {
	key     string
	missing bool
}

func resolveTableActions(ctx *Context, root string, recordActions bool, actions ...Component) (*tree, error) {
	// Only the component keys are table-specific. State, expressions and form
	// refresh targets still belong to the containing page or form.
	source := ctx.where.tree
	resolved := &tree{source: source, rootKeys: source.rootKeys, flags: map[int]ownFlags{}, hiddenUsing: map[int]bool{}, values: ctx.State, stale: true}
	mode := resolveMode{live: true, recordActions: recordActions, ctx: ctx, state: ctx.State, entryScope: ctx.where.entryScope}
	if index := source.indexOf(ctx.where.key); index >= 0 {
		mode.readOnlyRelation = source.entries[index].readOnlyRelation
		if table, ok := source.entries[index].component.(*Table); ok {
			mode.actionTable = table
			mode.usesLinkKeys = table.usesLinkKeys()
		}
	}
	if err := resolved.walk(NewSchema(actions...), levels(root), ctx.where.container, -1, mode); err != nil {
		return nil, err
	}
	resolved.index()
	if repeated := resolved.duplicateKeys(); len(repeated) > 0 {
		return nil, fmt.Errorf("filament: more than one component has the key %q", repeated[0])
	}
	if targets := memoOf(ctx).formTargets; targets != nil {
		if err := resolved.checkFormTargets(targets, mode); err != nil {
			return nil, err
		}
	}

	return resolved, nil
}

func (t *Table) renderRecordActions(ctx *Context, key string, row map[string]any) error {
	resolved, err := resolveTableActions(ctx, recordActionsKey(ctx.where.key, key), true, t.recordActions...)
	if err != nil {
		return err
	}
	nodes, err := resolved.renderRoots(ctx, ctx.State)
	row["recordActions"] = nodes
	// A row that links to the view page keeps that link.
	if err != nil || t.recordURL != nil || row["hasRecordUrl"] == true || ctx.where.locked {
		return err
	}
	var names []string
	switch {
	case t.recordAction != nil:
		name, err := t.recordAction.Resolve(ctx)
		if err != nil {
			return err
		}
		names = []string{name}
	case t.defaultsToRecordDialogs && !t.hasRecordAction:
		names = []string{"view", "edit"}
	}
	for _, name := range names {
		if strings.TrimSpace(name) == "" {
			continue
		}
		for _, entry := range resolved.entries {
			action, ok := entry.component.(actionComponent)
			if !ok || action.componentBase().key != name {
				continue
			}
			// A default never replaces a link the user can already see in the row.
			link, _ := entry.component.(interface{ isURLAction() bool })
			if canOpenRecordAction(nodes, entry.key) && (t.hasRecordAction || link == nil || !link.isURLAction()) {
				row["recordAction"] = entry.key

				return nil
			}

			break
		}
	}

	return nil
}

// The browser can reveal or enable an action or its group without a server read.
func canOpenRecordAction(nodes []wireNode, key string) bool {
	for _, node := range nodes {
		props, _ := node.Props.(map[string]any)
		if node.Hidden || props["disabled"] == true && node.Expressions["disabled"] == nil {
			continue
		}
		if node.Key == key || canOpenRecordAction(node.Schema, key) {
			return true
		}
	}

	return false
}

// Attach just the requested row to the ordinary method tree. Its ancestors
// still govern access, but a form refresh must not render it as a table slot.
func (t *tree) appendRecordActions(ctx context.Context, request *methodRequest, state *FormState) error {
	key, _ := request.Table["key"].(string)
	component, _ := request.Table["component"].(string)
	root := recordActionsKey(component, key)
	if key == "" || component == "" || !strings.HasPrefix(request.Component, root+".") {
		return nil
	}
	if _, bulk := request.Table["selection"]; bulk {
		return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	index := t.indexOf(component)
	if index < 0 {
		return nil
	}
	owner := &t.entries[index]
	table, ok := owner.component.(*Table)
	if !ok || len(table.rowActions()) == 0 {
		return nil
	}
	if usable, _, err := t.usable(ctx, index, state, true); !usable {
		return err
	}
	source := t.contextFor(ctx, index, state)
	arguments, err := decodeMethodArguments[tableArguments](source, request.Table)
	if err != nil {
		return err
	}
	// Only getRecords can apply or reset preferences.
	arguments.ColumnManager = nil
	selected, err := table.selectedRecords(source, arguments, resolveRecord)
	if err != nil {
		return err
	}
	actions := table.recordActions
	position := slices.Index(selected.identities, key)
	if !arguments.Reordering && table.hasCellActions() {
		actions, err = table.shownRowActions(source, selected, position)
		if err != nil {
			return err
		}
	}
	var here *Context
	if position >= 0 {
		here, err = selected.actionContext(source, position)
		if err != nil {
			return err
		}
		if table.usesLinkKeys() {
			link := key
			// Receipt targets identify the model, never a link with the same key.
			key, err = keys.Model(selected.rows[position].Key)
			if err != nil {
				return err
			}
			// A related record action changes this row's link, not every link to the record.
			if memo := memoOf(ctx); memo != nil {
				memo.rowLink = &rowLink{model: key, link: link}
			}
		}
	}
	var missingFrom ResourceReader
	if here == nil {
		// Only a registered result read can outlive its row. Never inherit a page subject.
		if request.Method != "actionResult" || table.resource == nil || table.usesLinkKeys() {
			return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-actions::action.errors.record_unavailable"))
		}
		missingFrom, err = table.resource(source)
		if err != nil {
			return err
		}
		here = source.Clone()
		here.subject = &subjectScope{subjectType: missingFrom.resourceModel(), parent: source.subject}
	}
	children := owner.children
	mode := resolveMode{live: true, recordActions: true, actionTable: table, ctx: here, state: state, entryScope: owner.entryScope}
	mode.readOnlyRelation = owner.readOnlyRelation
	mode.usesLinkKeys = table.usesLinkKeys()
	if err := t.walk(NewSchema(actions...), levels(root), owner.container, index, mode); err != nil {
		return err
	}
	t.entries[index].children = children
	t.index()
	if repeated := t.duplicateKeys(); len(repeated) > 0 {
		return fmt.Errorf("filament: more than one component has the key %q", repeated[0])
	}
	if target := t.indexOf(request.Component); target >= 0 {
		if missingFrom != nil {
			action, ok := t.entries[target].component.(*Action)
			if !ok || action.receipts == nil || action.recordBinding == nil || action.lookup == nil || action.lookup.source != missingFrom {
				return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-actions::action.errors.record_unavailable"))
			}
		}
		t.entries[target].recordAction = &recordActionTarget{key: key, missing: missingFrom != nil}
	}

	return nil
}
