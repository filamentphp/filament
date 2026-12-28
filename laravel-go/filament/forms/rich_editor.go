package forms

import (
	"context"
	"encoding/json"
	"slices"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// RichEditor edits a TipTap document and submits HTML unless JSON is enabled.
type RichEditor struct {
	filament.FieldBase[*RichEditor]

	content            *RichContent
	json               *filament.Prop[bool]
	protocols          *filament.Prop[[]string]
	placeholder        filament.Prop[string]
	loadingPlaceholder filament.Prop[string]
	lengths            fields.TextLengths[filament.Context, filament.Prop[int]]
}

var _ filament.Field = (*RichEditor)(nil)

// NewRichEditor returns a rich editor for the form value name.
func NewRichEditor(name string) *RichEditor {
	field := &RichEditor{content: NewRichContent()}
	field.FieldBase = filament.NewFieldBase(field, "rich-editor", name)

	return field.Surface("link", schemas.NewModal().Heading("Link").Width(filament.WidthLarge).SubmitActionLabel("Apply").Lazy(true).
		Schema(field.linkSchema).
		ApplyUsing("link", func(_ *filament.Context, data map[string]any, _ any) (map[string]any, error) {
			return data, nil
		}))
}

// NewRichEditorFromAttribute uses the attribute's name, label and rules.
func NewRichEditorFromAttribute(attributeCase filament.HasAttribute) *RichEditor {
	return filament.FromAttribute(attributeCase, NewRichEditor)
}

// Default starts the editor with HTML or a decoded TipTap document.
func (r *RichEditor) Default[V string | map[string]any | func(*filament.Context) (string, error) | func(*filament.Context) (map[string]any, error) | filament.Expression[string] | filament.Expression[map[string]any]](value V) *RichEditor {
	switch value := any(value).(type) {
	case func(*filament.Context) (string, error):
		return r.FieldBase.Default(func(ctx *filament.Context) (any, error) { return value(ctx) })
	case func(*filament.Context) (map[string]any, error):
		return r.FieldBase.Default(func(ctx *filament.Context) (any, error) { return value(ctx) })
	}

	return r.FieldBase.Default(value)
}

// RichContent shares storage and link settings with other editors and renderers.
func (r *RichEditor) RichContent(content *RichContent) *RichEditor {
	if content == nil {
		content = NewRichContent()
	}
	r.content = content

	return r
}

// WithoutRichContent removes shared settings, keeping any field overrides.
func (r *RichEditor) WithoutRichContent() *RichEditor { return r.RichContent(nil) }

// JSON overrides the shared storage format. Pass false for HTML.
func (r *RichEditor) JSON[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *RichEditor {
	r.json = new(filament.NewProp[bool](condition))

	return r
}

// WithoutJSON restores the shared storage format, HTML by default.
func (r *RichEditor) WithoutJSON() *RichEditor {
	r.json = nil

	return r
}

// IsJSON resolves the editor's storage format for this submission.
func (r *RichEditor) IsJSON(ctx *filament.Context) (bool, error) {
	if r.json != nil {
		return r.json.Resolve(ctx)
	}

	return r.content.IsJSON(), nil
}

// LinkProtocols overrides the shared link protocols for this editor.
func (r *RichEditor) LinkProtocols[V []string | func(ctx *filament.Context) ([]string, error)](protocols V) *RichEditor {
	r.protocols = new(filament.NewProp[[]string](protocols))

	return r
}

// WithoutLinkProtocols restores the shared protocols.
func (r *RichEditor) WithoutLinkProtocols() *RichEditor {
	r.protocols = nil

	return r
}

// Placeholder sets the hint shown while the editor is empty.
func (r *RichEditor) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *RichEditor {
	r.placeholder = filament.NewProp[string](placeholder)

	return r
}

// LoadingPlaceholder sets the message shown until the editor loads.
func (r *RichEditor) LoadingPlaceholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *RichEditor {
	r.loadingPlaceholder = filament.NewProp[string](placeholder)

	return r
}

// WithoutLoadingPlaceholder restores the default loading placeholder.
func (r *RichEditor) WithoutLoadingPlaceholder() *RichEditor { return r.LoadingPlaceholder("") }

// Length requires exactly this many visible characters, setting both limits.
func (r *RichEditor) Length[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *RichEditor {
	r.lengths.Exact = filament.NewProp[int](length)
	r.lengths.Max = r.lengths.Exact
	r.lengths.Min = r.lengths.Exact

	return r
}

// MinLength requires at least this many visible characters.
func (r *RichEditor) MinLength[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *RichEditor {
	r.lengths.Min = filament.NewProp[int](length)

	return r
}

// MaxLength limits the number of visible characters.
func (r *RichEditor) MaxLength[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *RichEditor {
	r.lengths.Max = filament.NewProp[int](length)

	return r
}

// BrowserState fills the editor with a clean document from either storage format.
func (r *RichEditor) BrowserState(ctx *filament.Context, value any) (any, error) {
	content, err := r.settings(ctx)
	if err != nil {
		return nil, err
	}
	document := content.Renderer(value).ToArray()
	if len(document["content"].([]any)) == 0 {
		return nil, nil
	}

	// Keep the document a single form value regardless of its paragraph count.
	encoded, err := json.Marshal(document)
	if err != nil {
		return nil, err
	}

	return map[string]any{"document": string(encoded)}, nil
}

// BrowserStateFormat identifies the TipTap document used for both storage formats.
func (r *RichEditor) BrowserStateFormat() string { return "tiptap" }

// ValidateBrowserState accepts only compact documents or null, never stored HTML.
func (r *RichEditor) ValidateBrowserState(path string, value any) error {
	if value == nil {
		return nil
	}
	state, _ := value.(map[string]any)
	if decodeRichDocument(state) == nil {
		return wire.InvalidArguments(path, "The editor value must be a document.")
	}

	return nil
}

// SubmittedState converts the browser document to safe HTML or JSON, or nil for blank text.
func (r *RichEditor) SubmittedState(ctx *filament.Context, value any) (any, error) {
	content, err := r.settings(ctx)
	if err != nil {
		return nil, err
	}
	document := content.Renderer(value).ToArray()
	if strings.TrimSpace(renderRichContent(document, false)) == "" {
		return nil, nil
	}
	asJSON, err := r.IsJSON(ctx)
	if err != nil {
		return nil, err
	}
	if asJSON {
		return document, nil
	}

	return renderRichContent(document, true), nil
}

// ValidateState checks visible text, not formatting or encoded entities.
func (r *RichEditor) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	text := NewRichContentRenderer(value).ToText()
	if strings.TrimSpace(text) == "" {
		return field.RequiredError(nil), nil
	}

	return r.lengths.Validate(ctx, field.ValidationMessage, utf8.RuneCountInString(text), true, false)
}

// Props returns the placeholders and the protocols the editor may insert.
func (r *RichEditor) Props(ctx *filament.Context, _ filament.ResolvedField) (any, error) {
	content, err := r.settings(ctx)
	if err != nil {
		return nil, err
	}

	return map[string]any{
		"placeholder":        filament.MapProp(r.placeholder, wire.TextOrNull),
		"loadingPlaceholder": filament.OrIfBlank(r.loadingPlaceholder, "Loading…"),
		"linkProtocols":      slices.Clone(content.protocols),
	}, nil
}

func (r *RichEditor) settings(ctx *filament.Context) (*RichContent, error) {
	if r.protocols == nil {
		return r.content, nil
	}
	protocols, err := r.protocols.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	content := *r.content

	return content.LinkProtocols(protocols), nil
}

func (r *RichEditor) linkSchema(ctx *filament.Context) ([]filament.Component, error) {
	content, err := r.settings(ctx)
	if err != nil {
		return nil, err
	}

	return []filament.Component{NewForm("link").SubmitActionLabel("").
		FillUsing(func(ctx *filament.Context) (any, error) {
			arguments := ctx.MountArguments()
			url, _ := arguments["url"].(string)

			return map[string]any{"url": url, "shouldOpenInNewTab": arguments["shouldOpenInNewTab"] == true}, nil
		}).
		Schema([]filament.Component{
			NewTextInput("url").Label("URL").InputMode("url").Autofocus(true).Trim(true).
				Rule(rule.Func(func(_ context.Context, field validation.Field) error {
					url, ok := field.Value.(string)
					if !ok || !content.AllowsLink(url) {
						return field.Fail("Enter a valid link.")
					}

					return nil
				})),
			NewCheckbox("shouldOpenInNewTab").Label("Open in a new tab"),
		})}, nil
}
