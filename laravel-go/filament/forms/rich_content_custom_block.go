package forms

import (
	"encoding/json"
	"errors"
	"maps"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/str"
)

// RichContentCustomBlock identifies a block stored in a rich document. Blocks
// may also implement Label, Icon, ConfigureEditorAction, PreviewLabel,
// ToPreviewHTML, ShouldApplyProseStylingToPreview and ToHTML. Both HTML
// methods return trusted markup; escape all user-supplied configuration.
type RichContentCustomBlock interface {
	ID() string
}

// CustomBlock adds a picker group or render data to one registration.
type CustomBlock struct {
	RichContentCustomBlock
	group string
	data  func() map[string]any
}

// NewCustomBlock wraps a block without changing its ID or behaviour.
func NewCustomBlock(block RichContentCustomBlock) *CustomBlock {
	return &CustomBlock{RichContentCustomBlock: block}
}

// Group places the block under a heading. Ungrouped blocks appear first.
func (b *CustomBlock) Group(label string) *CustomBlock {
	b.group = label

	return b
}

// Data supplies additional values to ToHTML, never to editor previews.
func (b *CustomBlock) Data[V map[string]any | func() map[string]any](data V) *CustomBlock {
	switch value := any(data).(type) {
	case map[string]any:
		values := filament.NewFormState(value)
		b.data = values.All
	case func() map[string]any:
		b.data = value
	}

	return b
}

// CustomBlocks replaces the blocks shared by editors and renderers.
func (c *RichContent) CustomBlocks(blocks []RichContentCustomBlock) *RichContent {
	registered, err := registerCustomBlocks(blocks)
	if err != nil {
		panic(err)
	}
	c.blocks = registered

	return c
}

// WithoutCustomBlocks clears the shared blocks.
func (c *RichContent) WithoutCustomBlocks() *RichContent {
	c.blocks = customBlocks{}

	return c
}

// CustomBlocks replaces the shared blocks for this renderer only.
func (r *RichContentRenderer) CustomBlocks(blocks []RichContentCustomBlock) *RichContentRenderer {
	r.blocks = &NewRichContent().CustomBlocks(blocks).blocks

	return r
}

// WithoutCustomBlocks restores the shared blocks.
func (r *RichContentRenderer) WithoutCustomBlocks() *RichContentRenderer {
	r.blocks = nil

	return r
}

type customBlocks struct {
	order []string
	byID  map[string]*CustomBlock
}

func registerCustomBlocks(blocks []RichContentCustomBlock) (customBlocks, error) {
	registered := customBlocks{byID: make(map[string]*CustomBlock, len(blocks))}
	for _, block := range blocks {
		registration, ok := block.(*CustomBlock)
		if !ok {
			registration = NewCustomBlock(block)
		}
		if registration == nil || registration.RichContentCustomBlock == nil {
			return customBlocks{}, errors.New("filament: a custom block cannot be nil")
		}
		id := block.ID()
		if !validBlockID(id) || registered.byID[id] != nil {
			return customBlocks{}, errors.New("filament: each custom block needs a unique, non-empty ID")
		}
		registered.order = append(registered.order, id)
		registered.byID[id] = registration
	}

	return registered, nil
}

func validBlockID(id string) bool {
	return validRichAttributeText(id) && strings.TrimSpace(id) != "" && !strings.ContainsRune(id, '\uFFFD')
}

// Keep the same JSON numbers and depth limit for previews and stored blocks.
func blockConfiguration(value any) map[string]any {
	encoded, _ := json.Marshal(value)
	if config := decodeRichObject(string(encoded), 64); config != nil {
		return config
	}

	return map[string]any{}
}

func (b *CustomBlock) label() string {
	if block, ok := b.RichContentCustomBlock.(interface{ Label() string }); ok {
		return block.Label()
	}

	return str.Headline(b.ID())
}

func (p *richParser) customBlockHTML(attributes map[string]any) string {
	id := attributes["id"].(string)
	config := attributes["config"].(map[string]any)
	if p.forStorage {
		encoded, _ := json.Marshal(config)

		return `<div data-type="customBlock" data-id="` + richEscape.Replace(id) + `" data-config="` + richEscape.Replace(string(encoded)) + `"></div>`
	}
	registration := p.configuration.blocks.byID[id]
	if registration == nil {
		return ""
	}
	block, ok := registration.RichContentCustomBlock.(interface {
		ToHTML(config, data map[string]any) string
	})
	if !ok {
		return ""
	}
	data := map[string]any{}
	if registration.data != nil {
		maps.Copy(data, registration.data())
	}

	return block.ToHTML(config, data)
}
