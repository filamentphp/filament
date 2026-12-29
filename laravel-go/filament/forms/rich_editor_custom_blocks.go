package forms

import (
	"encoding/hex"
	"errors"
	"math"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// CustomBlocks replaces the shared registrations. A callback returning nil
// inherits them, while an empty slice disables blocks.
func (r *RichEditor) CustomBlocks[V []RichContentCustomBlock | func(*filament.Context) ([]RichContentCustomBlock, error)](blocks V) *RichEditor {
	r.blocks = new(filament.NewProp[[]RichContentCustomBlock](blocks))

	return r
}

// WithoutCustomBlocks restores the shared registrations.
func (r *RichEditor) WithoutCustomBlocks() *RichEditor {
	r.blocks = nil

	return r
}

// MinimalCustomBlockControls keeps preview controls beside the block.
func (r *RichEditor) MinimalCustomBlockControls[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *RichEditor {
	r.minimalCustomBlockControls = filament.NewProp[bool](condition)

	return r
}

// CustomBlocksGrid replaces the list of blocks with a grid.
func (r *RichEditor) CustomBlocksGrid[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *RichEditor {
	r.customBlocksGrid = filament.NewProp[bool](condition)

	return r
}

// SearchableCustomBlocks lets users filter blocks by label or group.
func (r *RichEditor) SearchableCustomBlocks[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *RichEditor {
	r.searchableCustomBlocks = filament.NewProp[bool](condition)

	return r
}

// StickyPanels keeps the side panel visible while scrolling.
func (r *RichEditor) StickyPanels[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *RichEditor {
	r.stickyPanels = filament.NewProp[bool](condition)

	return r
}

// ActivePanel opens a panel such as "customBlocks" on load.
func (r *RichEditor) ActivePanel[V string | func(*filament.Context) (string, error) | filament.Expression[string]](panel V) *RichEditor {
	r.activePanel = filament.NewProp[string](panel)

	return r
}

// WithoutActivePanel starts the editor with its panels closed.
func (r *RichEditor) WithoutActivePanel() *RichEditor { return r.ActivePanel("") }

// Methods exposes read-only previews only when blocks are configured.
func (r *RichEditor) Methods() map[string]filament.Method {
	if r.blocks == nil && len(r.content.blocks.order) == 0 {
		return nil
	}

	return map[string]filament.Method{"getCustomBlockPreviewsForJs": filament.NewMethod(r.customBlockPreviews)}
}

func (r *RichEditor) resolveBlocks(ctx *filament.Context) (customBlocks, error) {
	if r.blocks == nil {
		return r.content.blocks, nil
	}
	blocks, fixed := r.blocks.Value()
	if !fixed {
		if ctx == nil {
			return customBlocks{}, nil
		}
		var err error
		blocks, err = r.blocks.Resolve(ctx)
		if err != nil {
			return customBlocks{}, err
		}
		if blocks == nil {
			return r.content.blocks, nil
		}
	}

	return registerCustomBlocks(blocks)
}

func (b *CustomBlock) editorAction(ctx *filament.Context) (*filament.Action, *filament.Modal, bool, error) {
	block, ok := b.RichContentCustomBlock.(interface {
		ConfigureEditorAction(*filament.Action) *filament.Action
	})
	if !ok {
		return nil, nil, true, nil
	}
	modal := schemas.NewModal().Width(filament.WidthLarge).SubmitActionLabel(func(ctx *filament.Context) (string, error) {
		const prefix = richEditorActions + "custom_block.modal.actions."
		if ctx.MountArguments()["mode"] == "edit" {
			return localization.Get(ctx, prefix+"save.label"), nil
		}

		return localization.Get(ctx, prefix+"insert.label"), nil
	})
	action := block.ConfigureEditorAction(filament.NewAction("customBlock_" + hex.EncodeToString([]byte(b.ID()))).
		Label(b.label()).Modal(modal).FillFormFromArgument("config").
		Action(filament.NewWriteMethod(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			return data, nil
		})))
	if action == nil {
		return nil, nil, false, errors.New("filament: ConfigureEditorAction must return an action")
	}
	form, available, err := action.GetActionFormModal(ctx)

	return action, form, available, err
}

func (r *RichEditor) addCustomBlocks(ctx *filament.Context, props map[string]any, registered customBlocks) error {
	if len(registered.order) == 0 {
		return nil
	}
	labels := []string{""}
	groups := map[string][]map[string]any{"": nil}
	for _, id := range registered.order {
		block := registered.byID[id]
		action, modal, available, err := block.editorAction(ctx)
		if err != nil {
			return err
		}
		if !available {
			continue
		}
		item := map[string]any{"id": id, "label": block.label(), "icon": nil}
		if icon, ok := block.RichContentCustomBlock.(interface{ Icon() string }); ok {
			item["icon"] = wire.TextOrNull(icon.Icon())
		}
		if modal != nil {
			item["action"] = action.GetKey()
			if !action.HasActionSchema() {
				item["confirmationOnly"] = true
			}
		}
		if _, exists := groups[block.group]; !exists {
			labels = append(labels, block.group)
		}
		groups[block.group] = append(groups[block.group], item)
	}
	var panel []map[string]any
	for _, label := range labels {
		if blocks := groups[label]; len(blocks) != 0 {
			panel = append(panel, map[string]any{"label": label, "blocks": blocks})
		}
	}
	if len(panel) > 0 {
		props["customBlocks"] = panel
		props["minimalCustomBlockControls"] = r.minimalCustomBlockControls
		props["customBlocksGrid"] = r.customBlocksGrid
		props["searchableCustomBlocks"] = r.searchableCustomBlocks
		props["stickyPanels"] = r.stickyPanels
		props["activePanel"] = filament.MapProp(r.activePanel, wire.TextOrNull)
	}

	return nil
}

func (r *RichEditor) customBlockPreviews(ctx *filament.Context, arguments map[string]any) ([]map[string]any, error) {
	items, ok := arguments["customBlocks"].([]any)
	if !ok || len(items) > 100 {
		return nil, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.invalid_arguments"))
	}
	registered, err := r.resolveBlocks(ctx)
	if err != nil {
		return nil, err
	}
	allowed := map[string]bool{}
	previews := []map[string]any{}
	for _, value := range items {
		item, _ := value.(map[string]any)
		id, _ := item["id"].(string)
		block := registered.byID[id]
		key, ok := item["key"].(float64)
		if block == nil || !ok || math.Trunc(key) != key {
			continue
		}
		switch item["config"].(type) {
		case nil, map[string]any, []any:
		default:
			continue
		}
		if _, checked := allowed[id]; !checked {
			_, _, allowed[id], err = block.editorAction(ctx)
			if err != nil {
				return nil, err
			}
		}
		if allowed[id] {
			previews = append(previews, block.preview(key, blockConfiguration(item["config"])))
		}
	}

	return previews, nil
}

func (b *CustomBlock) preview(key float64, config map[string]any) map[string]any {
	label := b.label()
	if block, ok := b.RichContentCustomBlock.(interface{ PreviewLabel(map[string]any) string }); ok {
		label = block.PreviewLabel(config)
	}
	var preview any
	if block, ok := b.RichContentCustomBlock.(interface{ ToPreviewHTML(map[string]any) string }); ok {
		preview = block.ToPreviewHTML(config)
	}
	prose := false
	if block, ok := b.RichContentCustomBlock.(interface{ ShouldApplyProseStylingToPreview(map[string]any) bool }); ok {
		prose = block.ShouldApplyProseStylingToPreview(config)
	}

	return map[string]any{"key": key, "label": label, "preview": preview, "shouldApplyProseStylingToPreview": prose}
}
