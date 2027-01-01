package forms

import (
	"errors"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

// ToolbarButtons mixes named buttons, dropdowns and groups. Consecutive loose
// items form one group. Use []string or [][]string for a names-only toolbar.
type ToolbarButtons []ToolbarButton

// ToolbarButton is a Button, a *ToolbarButtonGroup or a nested ToolbarButtons.
type ToolbarButton interface{ toolbarButton() }

// Button names one tool in a mixed toolbar.
type Button string

func (Button) toolbarButton()              {}
func (*ToolbarButtonGroup) toolbarButton() {}
func (ToolbarButtons) toolbarButton()      {}

// Buttons groups names together in a mixed toolbar.
func Buttons(names ...string) ToolbarButtons {
	buttons := make(ToolbarButtons, len(names))
	for index, name := range names {
		buttons[index] = Button(name)
	}

	return buttons
}

type toolbarSetting interface {
	[]string | [][]string | ToolbarButtons | func(*filament.Context) ([]string, error) | func(*filament.Context) ([][]string, error) | func(*filament.Context) (ToolbarButtons, error)
}

type toolbarModification struct {
	enable     filament.Prop[ToolbarButtons]
	disable    filament.Prop[ToolbarButtons]
	disableAll filament.Prop[bool]
}

// ToolbarButtons replaces the initial layout and clears previous changes.
func (r *RichEditor) ToolbarButtons[V toolbarSetting](buttons V) *RichEditor {
	r.toolbar = toolbarProp(buttons)
	r.modifications = nil

	return r
}

// WithoutToolbarButtons restores the default toolbar and clears previous changes.
func (r *RichEditor) WithoutToolbarButtons() *RichEditor {
	r.toolbar = filament.Prop[ToolbarButtons]{}
	r.modifications = nil

	return r
}

// EnableToolbarButtons appends tools that are not already present.
func (r *RichEditor) EnableToolbarButtons[V toolbarSetting](buttons V) *RichEditor {
	r.modifications = append(r.modifications, toolbarModification{enable: toolbarProp(buttons)})

	return r
}

// DisableToolbarButtons removes the named tools from groups and dropdowns.
func (r *RichEditor) DisableToolbarButtons[V toolbarSetting](buttons V) *RichEditor {
	r.modifications = append(r.modifications, toolbarModification{disable: toolbarProp(buttons)})

	return r
}

// DisableAllToolbarButtons clears the resolved toolbar when condition is true.
func (r *RichEditor) DisableAllToolbarButtons[V bool | func(*filament.Context) (bool, error)](condition V) *RichEditor {
	r.modifications = append(r.modifications, toolbarModification{disableAll: filament.NewProp[bool](condition)})

	return r
}

// FloatingToolbar shows its buttons when the named node is selected.
type FloatingToolbar struct {
	Node    string
	Buttons ToolbarButtons
}

// FloatingToolbars replaces the toolbars in the order Alt+F10 visits them.
func (r *RichEditor) FloatingToolbars[V []FloatingToolbar | func(*filament.Context) ([]FloatingToolbar, error)](toolbars V) *RichEditor {
	r.floating = filament.NewProp[[]FloatingToolbar](toolbars)

	return r
}

// WithoutFloatingToolbars restores the default grid and table toolbars.
func (r *RichEditor) WithoutFloatingToolbars() *RichEditor {
	r.floating = filament.Prop[[]FloatingToolbar]{}

	return r
}

// HasCustomToolbarButtons reports whether this editor replaces the default layout.
func (r *RichEditor) HasCustomToolbarButtons(ctx *filament.Context) (bool, error) {
	buttons, err := r.toolbar.Resolve(ctx)
	return buttons != nil, err
}

// HasToolbarButton reports whether the toolbar includes any of the named buttons.
func (r *RichEditor) HasToolbarButton(ctx *filament.Context, names ...string) (bool, error) {
	plugins, err := r.resolvePlugins(ctx)
	if err != nil {
		return false, err
	}
	blocks, err := r.resolveBlocks(ctx)
	if err != nil {
		return false, err
	}
	tags, err := r.resolveMergeTags(ctx)
	if err != nil {
		return false, err
	}
	buttons, _, err := r.resolveToolbar(ctx, plugins, len(blocks.order) > 0, len(tags) > 0)
	if err != nil {
		return false, err
	}

	return buttons.has(names...), nil
}

func (b resolvedToolbar) has(names ...string) bool {
	for _, button := range b {
		for _, name := range names {
			if slices.Contains(button.names, name) {
				return true
			}
		}
	}

	return false
}

func toolbarProp[V toolbarSetting](buttons V) filament.Prop[ToolbarButtons] {
	switch value := any(buttons).(type) {
	case []string:
		return filament.NewProp[ToolbarButtons](Buttons(value...))
	case [][]string:
		return filament.NewProp[ToolbarButtons](buttonGroups(value))
	case func(*filament.Context) ([]string, error):
		return filament.NewProp[ToolbarButtons](func(ctx *filament.Context) (ToolbarButtons, error) {
			names, err := value(ctx)
			if names == nil {
				return nil, err
			}

			return Buttons(names...), err
		})
	case func(*filament.Context) ([][]string, error):
		return filament.NewProp[ToolbarButtons](func(ctx *filament.Context) (ToolbarButtons, error) {
			groups, err := value(ctx)
			return buttonGroups(groups), err
		})
	}

	return filament.NewProp[ToolbarButtons](buttons)
}

func buttonGroups(groups [][]string) ToolbarButtons {
	if groups == nil {
		return nil
	}
	buttons := make(ToolbarButtons, len(groups))
	for index, group := range groups {
		buttons[index] = Buttons(group...)
	}

	return buttons
}

type resolvedToolbarButton struct {
	group    int
	dropdown *ToolbarButtonGroup
	names    []string
}

type resolvedToolbar []resolvedToolbarButton

func (b resolvedToolbar) add(ctx *filament.Context, buttons ToolbarButtons, deduplicate bool) (resolvedToolbar, error) {
	seen := map[string]bool{}
	group := 0
	for _, button := range b {
		group = max(group, button.group)
		for _, name := range button.names {
			seen[name] = true
		}
	}
	for _, button := range buttons {
		items, grouped := button.(ToolbarButtons)
		groupID := 0
		if grouped {
			group++
			groupID = group
		} else {
			items = ToolbarButtons{button}
		}
		for _, item := range items {
			resolved := resolvedToolbarButton{group: groupID}
			switch value := item.(type) {
			case Button:
				if strings.TrimSpace(string(value)) == "" || deduplicate && seen[string(value)] {
					continue
				}
				resolved.names = []string{string(value)}
			case *ToolbarButtonGroup:
				names, err := value.buttons.Resolve(ctx)
				if err != nil {
					return nil, err
				}
				if len(names) == 0 {
					continue
				}
				resolved.names, resolved.dropdown = slices.Clone(names), value
			default:
				return nil, errors.New("filament: toolbar groups must contain named buttons or dropdowns")
			}
			for _, name := range resolved.names {
				seen[name] = true
			}
			b = append(b, resolved)
		}
	}

	return b, nil
}

func (b resolvedToolbar) remove(names []string) resolvedToolbar {
	if len(names) == 0 {
		return b
	}
	kept := b[:0]
	for _, button := range b {
		button.names = slices.DeleteFunc(button.names, func(name string) bool { return slices.Contains(names, name) })
		if len(button.names) != 0 {
			kept = append(kept, button)
		}
	}

	return kept
}

func (r *RichEditor) resolveToolbar(ctx *filament.Context, plugins []RichContentPlugin, showBlocks, showTags bool) (resolvedToolbar, bool, error) {
	// Without an upload transport the button still edits an existing image.
	showButton := r.uploadPolicy() != nil
	canUpload := showButton && (ctx == nil || len(ctx.AncestorDrafts()) == 0)
	if canUpload && r.fileAttachments != nil {
		allowed, err := r.fileAttachments.Resolve(ctx)
		if err != nil {
			return nil, false, err
		}
		showButton, canUpload = allowed, allowed
	}
	buttons, err := r.toolbarButtons(ctx, plugins, showButton, showBlocks, showTags)
	if err != nil {
		return nil, false, err
	}

	return buttons, canUpload && r.saveAttachment != nil && (r.fileAttachments != nil || buttons.has("attachFiles")), nil
}

func (r *RichEditor) toolbarButtons(ctx *filament.Context, plugins []RichContentPlugin, showAttachFiles, showBlocks, showTags bool) (resolvedToolbar, error) {
	initial, err := r.toolbar.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if initial == nil {
		insert := Buttons("table")
		if showAttachFiles {
			insert = append(insert, Button("attachFiles"))
		}
		if showBlocks {
			insert = append(insert, Button("customBlocks"))
		}
		if showTags {
			insert = append(insert, Button("mergeTags"))
		}
		initial = ToolbarButtons{
			Buttons("bold", "italic", "underline", "strike", "subscript", "superscript", "link"),
			Buttons("h2", "h3"), Buttons("alignStart", "alignCenter", "alignEnd"),
			Buttons("blockquote", "codeBlock", "bulletList", "orderedList"), insert, Buttons("undo", "redo"),
		}
	}
	buttons, err := resolvedToolbar{}.add(ctx, initial, false)
	if err != nil {
		return nil, err
	}
	for _, plugin := range plugins {
		if changes, ok := plugin.(HasToolbarButtons); ok {
			buttons, err = buttons.add(ctx, changes.EnabledToolbarButtons(), true)
			if err != nil {
				return nil, err
			}
			buttons = buttons.remove(changes.DisabledToolbarButtons())
		}
	}
	for _, change := range r.modifications {
		clearAll, err := change.disableAll.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if clearAll {
			buttons = nil
		}
		disabled, err := change.disable.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		items, err := resolvedToolbar{}.add(ctx, disabled, false)
		if err != nil {
			return nil, err
		}
		for _, item := range items {
			buttons = buttons.remove(item.names)
		}
		enabled, err := change.enable.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if len(enabled) > 0 {
			buttons, err = buttons.add(ctx, enabled, true)
			if err != nil {
				return nil, err
			}
		}
	}

	return buttons, nil
}

func (b resolvedToolbar) props(ctx *filament.Context) ([][]any, error) {
	groups := [][]any{}
	for index, button := range b {
		if index == 0 || b[index-1].group != button.group {
			groups = append(groups, []any{})
		}
		var item any = button.names[0]
		if button.dropdown != nil {
			props, err := button.dropdown.props(ctx, button.names)
			if err != nil {
				return nil, err
			}
			item = props
		}
		groups[len(groups)-1] = append(groups[len(groups)-1], item)
	}

	return groups, nil
}

func (r *RichEditor) floatingProps(ctx *filament.Context) ([]map[string]any, error) {
	toolbars, err := r.floating.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if toolbars == nil {
		toolbars = []FloatingToolbar{
			{Node: "grid", Buttons: Buttons("gridAddColumnBefore", "gridAddColumnAfter", "gridDeleteColumn", "gridDelete")},
			{Node: "table", Buttons: Buttons("tableAddColumnBefore", "tableAddColumnAfter", "tableDeleteColumn",
				"tableAddRowBefore", "tableAddRowAfter", "tableDeleteRow", "tableMergeCells", "tableSplitCell",
				"tableToggleHeaderRow", "tableToggleHeaderCell", "tableDelete")},
		}
	}
	props := make([]map[string]any, len(toolbars))
	for index, toolbar := range toolbars {
		buttons, err := resolvedToolbar{}.add(ctx, toolbar.Buttons, false)
		if err != nil {
			return nil, err
		}
		groups, err := buttons.props(ctx)
		if err != nil {
			return nil, err
		}
		props[index] = map[string]any{"node": toolbar.Node, "buttons": append([]any{}, slices.Concat(groups...)...)}
	}

	return props, nil
}
