package forms

import (
	"errors"
	"maps"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/grid"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
)

const builderTranslations = "filament-forms::components.builder."

var pickerWidths = map[int]filament.Width{
	2: filament.WidthMedium, 3: filament.WidthTwoExtraLarge, 4: filament.WidthFourExtraLarge,
	5: filament.WidthSixExtraLarge, 6: filament.WidthSevenExtraLarge,
}

// Builder edits an ordered list of blocks with a type and a data object.
// The type selects a schema. Each occurrence has its own stable item key.
type Builder struct {
	filament.ItemsBase[*Builder]
	repeatingField[*Builder]
	blocks           filament.Prop[[]*BuilderBlock]
	invalidBlocks    error
	defaults         defaultItems
	blockLabels      filament.Prop[bool]
	blockIcons       filament.Prop[bool]
	blockPreviews    filament.Prop[bool]
	interactive      filament.Prop[bool]
	pickerColumns    []filament.Prop[filament.Columns]
	pickerWidth      filament.Prop[filament.Width]
	searchable       filament.Prop[bool]
	searchPrompt     filament.Prop[string]
	noSearchResults  filament.Prop[string]
	editAction       func()
	extraItemActions []func(*filament.Context) ([]filament.Component, error)
}

var _ filament.Field = (*Builder)(nil)

// NewBuilder returns an empty builder for the form value name.
func NewBuilder(name string) *Builder {
	b := &Builder{}
	b.ItemsBase = filament.NewItemsBase(b, "builder", name)
	b.repeatingField = newRepeatingField(b, builderTranslations+"actions.")

	return b.BlockNumbers(true).BlockLabels(true).AddBetween(true).Reorderable(true).AddAction(true).AddBetweenAction(true)
}

// NewBuilderFromAttribute uses the attribute's name, label and rules.
func NewBuilderFromAttribute(attributeCase filament.HasAttribute) *Builder {
	return filament.FromAttribute(attributeCase, NewBuilder)
}

// Blocks replaces the catalogue. A callback reads fields beside the builder.
func (b *Builder) Blocks[V []*BuilderBlock | func(*filament.Context) ([]*BuilderBlock, error)](blocks V) *Builder {
	b.invalidBlocks = nil
	switch blocks := any(blocks).(type) {
	case []*BuilderBlock:
		ordered, err := normalizeBlocks(blocks)
		b.blocks, b.invalidBlocks = filament.NewProp[[]*BuilderBlock](ordered), err
	case func(*filament.Context) ([]*BuilderBlock, error):
		if blocks == nil {
			panic("filament: a builder needs a non-nil blocks callback")
		}
		b.blocks = filament.NewProp[[]*BuilderBlock](func(ctx *filament.Context) ([]*BuilderBlock, error) {
			resolved, err := blocks(ctx)
			if err != nil {
				return nil, err
			}

			return normalizeBlocks(resolved)
		})
	}

	return b
}

// Default supplies initial blocks when the form has no value for the builder.
func (b *Builder) Default[V []any | []map[string]any | func(*filament.Context) (any, error)](items V) *Builder {
	b.defaults = newDefaultItems(b, items)

	return b
}

// BlockLabels controls the labels in block headers, on by default.
func (b *Builder) BlockLabels[V blockFlag](condition V) *Builder {
	b.blockLabels = filament.NewProp[bool](condition)

	return b
}

// BlockHeaders controls the headers containing labels and actions.
func (b *Builder) BlockHeaders[V blockFlag](condition V) *Builder {
	b.itemHeaders = filament.NewProp[bool](condition)

	return b
}

// BlockIcons shows the picker's icons in the block headers too.
func (b *Builder) BlockIcons[V blockFlag](condition V) *Builder {
	b.blockIcons = filament.NewProp[bool](condition)

	return b
}

// BlockNumbers controls numbering in block headers, on by default.
func (b *Builder) BlockNumbers[V blockFlag](condition V) *Builder {
	b.itemNumbers = filament.NewProp[bool](condition)

	return b
}

// TruncateBlockLabel keeps long labels on one line by default.
func (b *Builder) TruncateBlockLabel[V blockFlag](condition V) *Builder {
	b.truncateItemLabel = filament.NewProp[bool](condition)

	return b
}

// BlockPreviews opens a modal for adding and editing blocks and resets
// interactivity. Call BlockPreviewsAreInteractive afterwards to enable it.
func (b *Builder) BlockPreviews[V blockFlag](condition V) *Builder {
	b.blockPreviews = filament.NewProp[bool](condition)
	b.interactive = filament.NewProp[bool](false)
	if b.editAction == nil {
		b.EditAction(true)
	} else {
		b.editAction()
	}

	return b
}

// BlockPreviewsAreInteractive lets users interact with the preview instead
// of opening the editor when they click it.
func (b *Builder) BlockPreviewsAreInteractive[V blockFlag](condition V) *Builder {
	b.interactive = filament.NewProp[bool](condition)

	return b
}

// EditAction customizes the button that opens the preview editor.
func (b *Builder) EditAction[V actionCustomizer](configure V) *Builder {
	b.editAction = func() { b.customizeAction("EditAction", "edit", nil, configure) }
	b.editAction()

	return b
}

// BlockPickerColumns merges responsive column counts. An integer sets lg.
func (b *Builder) BlockPickerColumns[V int | filament.Columns | func(*filament.Context) (filament.Columns, error) | func(*filament.Context) (int, error)](columns V) *Builder {
	var setting filament.Prop[filament.Columns]
	switch value := any(columns).(type) {
	case int:
		setting = grid.Setting(filament.Columns{"lg": value})
	case filament.Columns:
		setting = grid.Setting(value)
	case func(*filament.Context) (filament.Columns, error):
		setting = grid.Setting(value)
	case func(*filament.Context) (int, error):
		setting = grid.Setting(func(ctx *filament.Context) (filament.Columns, error) {
			count, err := value(ctx)

			return filament.Columns{"lg": count}, err
		})
	}
	b.pickerColumns = append(slices.Clip(b.pickerColumns), setting)

	return b
}

// BlockPickerWidth overrides the width calculated from the largest column count.
func (b *Builder) BlockPickerWidth[V filament.Width | func(*filament.Context) (filament.Width, error) | filament.Expression[filament.Width]](width V) *Builder {
	b.pickerWidth = filament.NewProp[filament.Width](width)

	return b
}

// WithoutBlockPickerWidth restores the calculated width.
func (b *Builder) WithoutBlockPickerWidth() *Builder { return b.BlockPickerWidth(filament.Width("")) }

// Searchable enables local filtering of block labels in the picker.
func (b *Builder) Searchable[V blockFlag](condition V) *Builder {
	b.searchable = filament.NewProp[bool](condition)

	return b
}

// SearchPrompt sets the picker's search hint.
func (b *Builder) SearchPrompt[V filament.TextContent](message V) *Builder {
	b.searchPrompt = filament.PlainTextProp(message)

	return b
}

// NoSearchResultsMessage sets the message for an empty search result.
func (b *Builder) NoSearchResultsMessage[V filament.TextContent](message V) *Builder {
	b.noSearchResults = filament.PlainTextProp(message)

	return b
}

// WithoutMinItems removes the minimum total block count.
func (b *Builder) WithoutMinItems() *Builder { return b.MinItems(0) }

// WithoutMaxItems removes the maximum total, leaving per-type limits intact.
func (b *Builder) WithoutMaxItems() *Builder { return b.MaxItems(0) }

// ItemIdentity carries the block type separately from its editable fields.
func (b *Builder) ItemIdentity() string { return "type" }

// ItemDataPath places the block's fields under data.
func (b *Builder) ItemDataPath() string { return "data" }

// ItemType selects the block renderer.
func (b *Builder) ItemType() string { return "builder-item" }

// FixedItemSchemas exposes each static alternative for startup validation.
func (b *Builder) FixedItemSchemas() []*filament.Schema {
	blocks, _ := b.blocks.Value()
	var schemas []*filament.Schema
	for _, block := range blocks {
		if schema, fixed := block.schema.Value(); fixed {
			schemas = append(schemas, schema)
		}
	}

	return schemas
}

// ItemSchema resolves only the selected block after checking its authorization.
func (b *Builder) ItemSchema() *filament.Prop[*filament.Schema] {
	return new(filament.NewSchemaProp(func(ctx *filament.Context) (*filament.Schema, error) {
		block, err := b.block(b.CollectionContext(ctx), ctx.String("type"))
		if err != nil {
			return nil, err
		}

		return block.getSchema(ctx.Inside("data"))
	}))
}

// DefaultState returns an empty list unless [Builder.Default] sets one.
func (b *Builder) DefaultState(ctx *filament.Context) (any, error) {
	if !b.defaults.set {
		return []any{}, nil
	}

	return b.defaults.resolve(ctx, b)
}

// FilledItems accepts a list or keyed map of blocks, each with an object of data.
func (b *Builder) FilledItems(value any) (any, error) {
	var items []any
	switch blocks := value.(type) {
	case nil:
		return []any{}, nil
	case []any:
		items = blocks
	case map[string]any:
		items = slices.Collect(maps.Values(blocks))
	default:
		return nil, errors.New("filament: a builder must be filled with a list of blocks")
	}
	for _, item := range items {
		block, _ := item.(map[string]any)
		name, _ := block["type"].(string)
		if data, _ := block["data"].(map[string]any); data == nil || strings.TrimSpace(name) == "" {
			return nil, errors.New("filament: a builder block needs a type and a data object")
		}
	}

	return value, nil
}

// Validate checks the catalogue, actions and total item limits without a request.
func (b *Builder) Validate() error {
	if b.FieldBase.ItemIdentity() != "" {
		return errors.New("a builder stores blocks in one attribute; use a repeater for related records")
	}
	problems := append(b.itemCount.problems(), b.invalidActions.problems()...)

	return errors.Join(b.FieldBase.Validate(), b.invalidBlocks, joinProblems(problems))
}

// ValidateState checks the total count and the maximum for each type.
func (b *Builder) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if message := field.RequiredError(value); message != "" {
		return message, nil
	}
	items, _ := value.(filament.Items)
	if message, err := b.itemCount.error(ctx, field, len(items)); message != "" || err != nil {
		return message, err
	}
	blocks, err := b.blocks.Resolve(ctx)
	if err != nil {
		return "", err
	}
	counts := map[string]int{}
	for _, item := range items {
		name, _ := item.Values["type"].(string)
		counts[name]++
	}
	for _, block := range blocks {
		maximum, err := block.maxItems(ctx)
		if err != nil {
			return "", err
		}
		if maximum >= 0 && counts[block.name] > maximum {
			label, err := block.getLabel(ctx)
			if err != nil {
				return "", err
			}

			return localization.Get(ctx, "filament-forms::validation.builder.max_items", "block", label, "max", maximum), nil
		}
	}

	return "", nil
}

// Props resolves the picker beside the builder, showing only available blocks.
func (b *Builder) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	props, err := b.repeatingProps(ctx, field, b.reorderable)
	if err != nil {
		return nil, err
	}
	blocks, err := b.blocks.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	items := b.Items(ctx)
	picker := []map[string]any{}
	for _, block := range blocks {
		if err := block.authorization(ctx); err != nil {
			if _, denied := errors.AsType[*auth.Denial](err); denied {
				continue
			}

			return nil, err
		}
		if visible, err := block.visible(ctx); err != nil {
			return nil, err
		} else if !visible {
			continue
		}
		if full, err := block.full(ctx, items); err != nil {
			return nil, err
		} else if full {
			continue
		}
		label, err := block.getLabel(ctx)
		if err != nil {
			return nil, err
		}
		icon, err := block.icon.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		picker = append(picker, map[string]any{"name": block.name, "group": wire.TextOrNull(block.group), "label": label, "icon": wire.TextOrNull(icon)})
	}
	columns := filament.Columns{"default": 1}
	for _, setting := range b.pickerColumns {
		resolved, err := setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		maps.Copy(columns, resolved)
	}
	props["blockPickerColumns"] = columns
	props["blockPickerWidth"], err = filament.WidthProp(ctx, b.pickerWidth, pickerWidths[slices.Max(slices.Collect(maps.Values(columns)))])
	if err != nil {
		return nil, err
	}
	props["compact"] = false
	props["blocks"] = picker
	props["blockLabels"] = b.blockLabels
	props["interactiveBlockPreviews"] = b.interactive
	props["searchable"] = b.searchable
	props["searchPrompt"] = orTranslated(b.searchPrompt, builderTranslations+"block_picker.search_prompt")
	props["noSearchResultsMessage"] = orTranslated(b.noSearchResults, builderTranslations+"block_picker.no_search_results_message")
	props["blockPreviews"], err = b.blockPreviews.Resolve(ctx)

	return props, err
}

// ItemProps resolves labels, icons and previews in the block's own data.
func (b *Builder) ItemProps(ctx *filament.Context) (map[string]any, error) {
	owner := b.CollectionContext(ctx)
	block, err := b.block(owner, ctx.String("type"))
	if err != nil {
		return nil, err
	}
	props := b.itemProps()
	props["visible"], err = block.visible(owner)
	if err != nil {
		return nil, err
	}
	if full, err := block.full(owner, b.Items(owner)); err != nil {
		return nil, err
	} else if full {
		props["cloneable"] = false
	}
	data := ctx.Inside("data")
	props["label"], props["icon"], props["preview"] = nil, nil, nil
	if hidden, err := block.hiddenLabel.Resolve(data); err != nil {
		return nil, err
	} else if !hidden {
		label, err := block.getLabel(data)
		if err != nil {
			return nil, err
		}
		props["label"] = label
	}
	if icons, err := b.blockIcons.Resolve(owner); err != nil {
		return nil, err
	} else if icons {
		icon, err := block.icon.Resolve(data)
		if err != nil {
			return nil, err
		}
		props["icon"] = wire.TextOrNull(icon)
	}
	if previews, err := b.blockPreviews.Resolve(owner); err != nil {
		return nil, err
	} else if previews {
		preview, err := block.preview.Resolve(data)
		if err != nil {
			return nil, err
		}
		props["preview"] = wire.TextOrNull(preview)
	}

	return props, nil
}

func (b *Builder) block(ctx *filament.Context, name string) (*BuilderBlock, error) {
	blocks, err := b.blocks.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	for _, block := range blocks {
		if block.name == name {
			return block, block.authorization(ctx)
		}
	}

	return nil, wire.InvalidArguments("state", localization.Get(ctx, "filament-forms::validation.builder.invalid_block"))
}
