package forms

import (
	"errors"
	"fmt"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
)

type blockFlag interface {
	bool | func(*filament.Context) (bool, error) | filament.Expression[bool]
}

// BuilderBlock defines one type of content a [Builder] can hold.
type BuilderBlock struct {
	name           string
	group          string
	children       []*BuilderBlock
	schema         filament.Prop[*filament.Schema]
	layout         filament.ItemLayout
	label          filament.Prop[string]
	translateLabel filament.Prop[bool]
	hiddenLabel    filament.Prop[bool]
	icon           filament.Prop[string]
	preview        filament.Prop[string]
	maximum        *filament.Prop[int]
	visibility     filament.Prop[bool]
	visibleWhen    bool
	authorize      func(*filament.Context) error
}

// NewBuilderBlock names the type stored alongside each block's data.
func NewBuilderBlock(name string) *BuilderBlock {
	if strings.TrimSpace(name) == "" {
		panic("filament: a builder block needs a name")
	}

	return &BuilderBlock{name: name, schema: filament.NewSchemaProp(filament.NewSchema())}
}

// NewBuilderBlockGroup places blocks under one heading in the picker.
func NewBuilderBlockGroup(label string, blocks ...*BuilderBlock) *BuilderBlock {
	return &BuilderBlock{group: label, children: append([]*BuilderBlock{}, blocks...)}
}

// Schema sets the fields inside this type's data, fixed or resolved there.
func (b *BuilderBlock) Schema[V filament.SchemaContent](schema V) *BuilderBlock {
	b.requireBlock()
	b.schema = filament.NewSchemaProp(schema)

	return b
}

// Columns sets the column counts inside this block, including its editor.
func (b *BuilderBlock) Columns[V filament.ColumnSetting](columns V) *BuilderBlock {
	b.requireBlock()
	b.layout.Columns(columns)

	return b
}

// Gap sets whether the block's fields have space between them.
func (b *BuilderBlock) Gap[V filament.SpacingSetting](gap V) *BuilderBlock {
	b.requireBlock()
	b.layout.Gap(gap)

	return b
}

// WithoutGap restores the block schema's gap setting.
func (b *BuilderBlock) WithoutGap() *BuilderBlock {
	b.requireBlock()
	b.layout.WithoutGap()

	return b
}

// Dense halves the space between the block's fields.
func (b *BuilderBlock) Dense[V filament.SpacingSetting](dense V) *BuilderBlock {
	b.requireBlock()
	b.layout.Dense(dense)

	return b
}

// WithoutDense restores the block schema's density setting.
func (b *BuilderBlock) WithoutDense() *BuilderBlock {
	b.requireBlock()
	b.layout.WithoutDense()

	return b
}

// Label names the block beside the builder in the picker and inside each
// item's data in its header. Blank labels fall back to the block's name.
func (b *BuilderBlock) Label[V filament.TextContent](label V) *BuilderBlock {
	b.requireBlock()
	b.label = filament.PlainTextProp(label)

	return b
}

// TranslateLabel looks up the resolved label in the request's locale.
func (b *BuilderBlock) TranslateLabel[V blockFlag](condition V) *BuilderBlock {
	b.requireBlock()
	b.translateLabel = filament.NewProp[bool](condition)

	return b
}

// HiddenLabel hides the label in an item's header, not in the picker.
func (b *BuilderBlock) HiddenLabel[V blockFlag](condition V) *BuilderBlock {
	b.requireBlock()
	b.hiddenLabel = filament.NewProp[bool](condition)

	return b
}

// Icon selects the picker's icon and, with [Builder.BlockIcons], the header icon.
func (b *BuilderBlock) Icon[V string | func(*filament.Context) (string, error) | filament.Expression[string]](icon V) *BuilderBlock {
	b.requireBlock()
	b.icon = filament.NewProp[string](icon)

	return b
}

// WithoutIcon removes the icon from the picker and header.
func (b *BuilderBlock) WithoutIcon() *BuilderBlock { return b.Icon("") }

// Preview names a registered React preview, or leaves the fields inline for "".
func (b *BuilderBlock) Preview[V string | func(*filament.Context) (string, error)](name V) *BuilderBlock {
	b.requireBlock()
	b.preview = filament.NewProp[string](name)

	return b
}

// WithoutPreview shows the block's fields inline again.
func (b *BuilderBlock) WithoutPreview() *BuilderBlock { return b.Preview("") }

// MaxItems limits this block type across the builder. Zero allows none.
func (b *BuilderBlock) MaxItems[V int | func(*filament.Context) (int, error) | filament.Expression[int]](count V) *BuilderBlock {
	b.requireBlock()
	b.maximum = new(filament.NewProp[int](count))

	return b
}

// WithoutMaxItems removes this type's limit, leaving the builder's limits intact.
func (b *BuilderBlock) WithoutMaxItems() *BuilderBlock {
	b.requireBlock()
	b.maximum = nil

	return b
}

// Hidden hides the block without dropping existing items or restricting access.
func (b *BuilderBlock) Hidden[V blockFlag](condition V) *BuilderBlock {
	b.requireBlock()
	b.visibility, b.visibleWhen = filament.NewProp[bool](condition), false

	return b
}

// Visible replaces Hidden with the opposite condition.
func (b *BuilderBlock) Visible[V blockFlag](condition V) *BuilderBlock {
	b.requireBlock()
	b.visibility, b.visibleWhen = filament.NewProp[bool](condition), true

	return b
}

// Authorize checks access beside the builder, before resolving an item's schema.
// Return an *auth.Denial to deny access, or another error to fail the request.
func (b *BuilderBlock) Authorize[V bool | func(*filament.Context) error | func(*filament.Context) (bool, error)](decision V) *BuilderBlock {
	b.requireBlock()
	if check, ok := any(decision).(func(*filament.Context) error); ok {
		if check == nil {
			panic("filament: a builder block authorization callback cannot be nil")
		}
		b.authorize = func(ctx *filament.Context) error { return check(ctx.Clone()) }
	} else {
		setting := filament.NewProp[bool](decision)
		b.authorize = func(ctx *filament.Context) error {
			allowed, err := setting.Resolve(ctx)
			if err != nil {
				return err
			}

			return auth.Allow(allowed)
		}
	}

	return b
}

func (b *BuilderBlock) requireBlock() {
	if b.children != nil {
		panic("filament: configure individual builder blocks, not the picker group")
	}
}

func (b *BuilderBlock) getSchema(ctx *filament.Context) (*filament.Schema, error) {
	resolved, err := b.schema.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return b.layout.Apply(resolved), nil
}

func (b *BuilderBlock) authorization(ctx *filament.Context) error {
	if b.authorize != nil {
		return b.authorize(ctx)
	}

	return nil
}

func (b *BuilderBlock) visible(ctx *filament.Context) (bool, error) {
	condition, err := b.visibility.Resolve(ctx)

	return condition == b.visibleWhen, err
}

func (b *BuilderBlock) getLabel(ctx *filament.Context) (string, error) {
	label, err := filament.OrIfBlank(b.label, fields.DefaultLabel(b.name)).Resolve(ctx)
	if err != nil {
		return "", err
	}
	if translate, err := b.translateLabel.Resolve(ctx); !translate || err != nil {
		return label, err
	}

	return localization.Get(ctx, label), nil
}

func (b *BuilderBlock) maxItems(ctx *filament.Context) (int, error) {
	if b.maximum == nil {
		return -1, nil
	}
	maximum, err := b.maximum.Resolve(ctx)
	if err == nil && maximum < 0 {
		return 0, fmt.Errorf("filament: builder block %q has a negative MaxItems", b.name)
	}

	return maximum, err
}

func (b *BuilderBlock) full(ctx *filament.Context, items filament.Items) (bool, error) {
	maximum, err := b.maxItems(ctx)
	if err != nil || maximum < 0 {
		return false, err
	}
	for _, item := range items {
		if item.Values["type"] == b.name {
			maximum--
		}
	}

	return maximum <= 0, nil
}

// A block may be reused under a different group in another builder.
func normalizeBlocks(blocks []*BuilderBlock) ([]*BuilderBlock, error) {
	var ungrouped, grouped []*BuilderBlock
	names := map[string]bool{}
	for _, definition := range blocks {
		if definition == nil {
			return nil, errors.New("filament: a builder block cannot be nil")
		}
		children := definition.children
		if children == nil {
			children = []*BuilderBlock{definition}
		}
		for _, block := range children {
			if block == nil || block.name == "" || names[block.name] {
				return nil, errors.New("filament: each builder block needs a unique name")
			}
			names[block.name] = true
			if definition.children == nil {
				ungrouped = append(ungrouped, block)
			} else {
				copy := *block
				copy.group = definition.group
				grouped = append(grouped, &copy)
			}
		}
	}

	return slices.Concat(ungrouped, grouped), nil
}
