package forms

import (
	"context"
	"encoding/json"
	"slices"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// RichEditor edits a TipTap document and submits HTML unless JSON is enabled.
type RichEditor struct {
	filament.FieldBase[*RichEditor]

	content                    *RichContent
	upload                     *filament.Upload
	saveAttachment             func(*filament.Context, string) (string, error)
	fileAttachments            *filament.Prop[bool]
	resizableImages            filament.Prop[bool]
	uploadingFileMessage       *filament.Prop[string]
	json                       *filament.Prop[bool]
	protocols                  *filament.Prop[[]string]
	colors                     *filament.Prop[[]TextColor]
	customColors               *filament.Prop[bool]
	minHeight, maxHeight       filament.Prop[string]
	stickyToolbar              filament.Prop[bool]
	blocks                     *filament.Prop[[]RichContentCustomBlock]
	mentions                   filament.Prop[[]*MentionProvider]
	mergeTags                  filament.Prop[[]MergeTag]
	noMergeTagSearchResults    any
	activePanel                filament.Prop[string]
	stickyPanels               filament.Prop[bool]
	customBlocksGrid           filament.Prop[bool]
	searchableCustomBlocks     filament.Prop[bool]
	minimalCustomBlockControls filament.Prop[bool]
	toolbar                    filament.Prop[ToolbarButtons]
	modifications              []toolbarModification
	floating                   filament.Prop[[]FloatingToolbar]
	tools                      []filament.Prop[[]*RichEditorTool]
	plugins                    []filament.Prop[[]RichContentPlugin]
	defaultActions             map[string]filament.Surface
	placeholder                filament.Prop[string]
	loadingPlaceholder         filament.Prop[string]
	lengths                    fields.TextLengths[filament.Context, filament.Prop[int]]
}

var _ filament.HasDefaultActions = (*RichEditor)(nil)

// NewRichEditor returns a rich editor for the form value name.
func NewRichEditor(name string) *RichEditor {
	field := &RichEditor{content: NewRichContent()}
	field.FieldBase = filament.NewFieldBase(field, "rich-editor", name)
	field.defaultActions = map[string]filament.Surface{
		"grid":      gridAction(),
		"textColor": field.textColorAction(),
		"link": richEditorModal("link").
			Schema(field.linkSchema).
			ApplyUsing("link", func(_ *filament.Context, data map[string]any, _ any) (map[string]any, error) {
				return data, nil
			}),
	}

	return field.MinHeight("10rem")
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

// RichContent shares settings with other editors and renderers.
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

// LinkProtocols overrides the shared link protocols for this editor. A nil
// callback result inherits them and an empty slice allows only relative links.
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

// MinHeight sets the editor's minimum CSS height. It defaults to 10rem.
func (r *RichEditor) MinHeight[V string | func(*filament.Context) (string, error) | filament.Expression[string]](height V) *RichEditor {
	r.minHeight = filament.NewProp[string](height)
	return r
}

// WithoutMinHeight removes the minimum height.
func (r *RichEditor) WithoutMinHeight() *RichEditor { return r.MinHeight("") }

// MaxHeight limits the editor's height, scrolling longer content inside it.
func (r *RichEditor) MaxHeight[V string | func(*filament.Context) (string, error) | filament.Expression[string]](height V) *RichEditor {
	r.maxHeight = filament.NewProp[string](height)
	return r
}

// WithoutMaxHeight lets the editor grow with its content.
func (r *RichEditor) WithoutMaxHeight() *RichEditor { return r.MaxHeight("") }

// StickyToolbar keeps the toolbar visible while scrolling the page.
func (r *RichEditor) StickyToolbar[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *RichEditor {
	r.stickyToolbar = filament.NewProp[bool](condition)
	return r
}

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

// Validate checks fixed providers at registration, before there is a form state.
func (r *RichEditor) Validate() error {
	if err := r.FieldBase.Validate(); err != nil {
		return err
	}
	_, _, err := r.resolveReferences(nil, false)

	return err
}

// Methods exposes read-only previews and lookups only for configured features.
func (r *RichEditor) Methods() map[string]filament.Method {
	methods := map[string]filament.Method{}
	if r.blocks != nil || len(r.content.blocks.order) != 0 {
		methods["getCustomBlockPreviewsForJs"] = filament.NewMethod(r.customBlockPreviews)
	}
	providers, fixed := r.mentions.Value()
	if !fixed || len(providers) != 0 || providers == nil && len(r.content.mentions.order) != 0 {
		methods["getMentionSearchResultsForJs"] = filament.NewMethod(r.mentionSearchResults)
		methods["getMentionLabelsForJs"] = filament.NewMethod(r.mentionLabels)
	}

	return methods
}

// BrowserState fills the editor with a clean document from either storage format.
func (r *RichEditor) BrowserState(ctx *filament.Context, value any) (any, error) {
	content, err := r.settings(ctx)
	if err != nil {
		return nil, err
	}
	document := content.Renderer(value).storageDocument()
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
func (r *RichEditor) ValidateBrowserState(ctx context.Context, path string, value any) error {
	if value == nil {
		return nil
	}
	state, _ := value.(map[string]any)
	if decodeRichDocument(state) == nil {
		return wire.InvalidArguments(path, localization.Get(ctx, "filament-forms::validation.rich_editor.document"))
	}

	return nil
}

// SubmittedState converts the browser document to safe HTML or JSON, or nil for an empty document.
func (r *RichEditor) SubmittedState(ctx *filament.Context, value any) (any, error) {
	content, err := r.settings(ctx)
	if err != nil {
		return nil, err
	}
	parser := content.Renderer(value).parser()
	document := parser.document(value)
	if parser.empty(document) {
		return nil, nil
	}
	asJSON, err := r.IsJSON(ctx)
	if err != nil {
		return nil, err
	}
	if asJSON {
		return document, nil
	}

	parser.forStorage = true

	return parser.render(document, true), nil
}

// ValidateState checks block, mention and image access and the length of the stored text.
func (r *RichEditor) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	content, err := r.settings(ctx)
	if err != nil {
		return "", err
	}
	parser := content.Renderer(value).parser()
	document := parser.document(value)
	if parser.empty(document) {
		return field.RequiredError(nil), nil
	}

	if message, err := r.validateCustomBlocks(ctx, parser, document, field); message != "" || err != nil {
		return message, err
	}
	if message, err := r.validateMentions(ctx, parser, document, field); message != "" || err != nil {
		return message, err
	}
	if message, err := r.validateAttachments(ctx, document, field); message != "" || err != nil {
		return message, err
	}
	text := parser.render(document, false)

	return r.lengths.Validate(ctx, field.ValidationMessage, utf8.RuneCountInString(text), true, false)
}

// Props resolves the toolbar and browser extension registrations for this field.
func (r *RichEditor) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	content, err := r.settings(ctx)
	if err != nil {
		return nil, err
	}
	blocks, err := r.resolveBlocks(ctx)
	if err != nil {
		return nil, err
	}
	providers, tags, err := r.resolveReferences(ctx, true)
	if err != nil {
		return nil, err
	}
	buttons, canUpload, err := r.resolveToolbar(ctx, content.plugins, len(blocks.order) > 0, len(tags) > 0)
	if err != nil {
		return nil, err
	}
	toolbar, err := buttons.props(ctx)
	if err != nil {
		return nil, err
	}
	floating, err := r.floatingProps(ctx)
	if err != nil {
		return nil, err
	}

	props := map[string]any{
		"placeholder":        filament.MapProp(r.placeholder, wire.TextOrNull),
		"loadingPlaceholder": filament.OrIfBlank(r.loadingPlaceholder, localization.Get(ctx, "filament::loading.label")),
		"linkProtocols":      slices.Clone(content.protocols),
		"minHeight":          filament.MapProp(r.minHeight, wire.TextOrNull),
		"maxHeight":          filament.MapProp(r.maxHeight, wire.TextOrNull),
		"stickyToolbar":      r.stickyToolbar,
		"toolbarButtons":     toolbar,
		"floatingToolbars":   floating,
		"textColors":         content.palette(),
	}
	if content.upload != nil {
		attachments, err := r.attachmentProps(ctx, field, content, canUpload)
		if err != nil {
			return nil, err
		}
		props["fileAttachments"] = attachments
	}
	if err := r.addTools(ctx, props, content.plugins); err != nil {
		return nil, err
	}
	if err := r.addCustomBlocks(ctx, props, blocks); err != nil {
		return nil, err
	}
	if len(tags) > 0 {
		props["mergeTags"] = tags
		message := r.noMergeTagSearchResults
		if message == nil {
			message = localization.Get(ctx, "filament-forms::components.rich_editor.no_merge_tag_search_results_message")
		}
		props["noMergeTagSearchResultsMessage"] = message
	}
	if props["customBlocks"] != nil || len(tags) > 0 {
		props["stickyPanels"] = r.stickyPanels
		props["activePanel"] = filament.MapProp(r.activePanel, wire.TextOrNull)
	}
	if len(providers.order) > 0 {
		mentions := make([]map[string]any, len(providers.order))
		for index, provider := range providers.order {
			mentions[index], err = provider.props(ctx)
			if err != nil {
				return nil, err
			}
		}
		props["mentions"] = mentions
	}

	return props, nil
}

func (r *RichEditor) settings(ctx *filament.Context) (*RichContent, error) {
	content := *r.content
	content.upload = r.uploadPolicy()
	if r.protocols != nil {
		protocols, err := r.protocols.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if _, fixed := r.protocols.Value(); fixed || protocols != nil {
			content.LinkProtocols(protocols)
		}
	}
	if r.colors != nil {
		colors, err := r.colors.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if colors != nil {
			content.colors = colors
		}
	}
	if r.customColors != nil {
		custom, err := r.customColors.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		content.customColors = custom
	}
	plugins, err := r.resolvePlugins(ctx)
	if err != nil {
		return nil, err
	}
	content.plugins = plugins

	return &content, nil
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
			NewTextInput("url").Label(localization.Get(ctx, richEditorActions+"link.modal.form.url.label")).InputMode("url").Autofocus(true).Trim(true).
				Rule(rule.Func(func(ctx context.Context, field validation.Field) error {
					url, ok := field.Value.(string)
					if !ok || !content.AllowsLink(url) {
						return field.Fail(localization.Get(ctx, "filament-forms::validation.rich_editor.link"))
					}

					return nil
				})),
			NewCheckbox("shouldOpenInNewTab").Label(localization.Get(ctx, richEditorActions+"link.modal.form.should_open_in_new_tab.label")),
		})}, nil
}
