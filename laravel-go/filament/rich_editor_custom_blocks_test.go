package filament_test

import (
	"context"
	"encoding/json"
	"html"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/webtest"
)

type heroBlock struct{}

var _ forms.RichContentCustomBlock = heroBlock{}

func (heroBlock) ID() string { return "hero" }

func (heroBlock) Icon() string { return filament.HeroiconOutlinedPhoto }

func (heroBlock) ConfigureEditorAction(action *actions.Action) *actions.Action {
	return action.Schema([]filament.Component{
		forms.NewTextInput("heading").Required(true),
		forms.NewTextInput("owner").Default("staff").Disabled(true).SubmittedWhenDisabled(true),
	})
}

func (b heroBlock) ToPreviewHTML(config map[string]any) string {
	return b.ToHTML(config, nil)
}

func (heroBlock) ToHTML(config, data map[string]any) string {
	heading, _ := config["heading"].(string)
	prefix, _ := data["prefix"].(string)

	return `<h2 class="hero">` + html.EscapeString(prefix+heading) + `</h2>`
}

type confirmedDividerBlock struct{}

func (confirmedDividerBlock) ID() string { return "divider" }

func (confirmedDividerBlock) ConfigureEditorAction(action *actions.Action) *actions.Action {
	return action.RequiresConfirmation(true)
}

func richEditorBlocksPage() *filament.Page {
	content := forms.NewRichContent().JSON(true).CustomBlocks([]forms.RichContentCustomBlock{
		forms.NewCustomBlock(heroBlock{}).Group("Layout"),
		forms.NewCustomBlock(confirmedDividerBlock{}).Group("Layout"),
	})

	return filament.NewPage("rich-editor-blocks").Content([]filament.Component{
		recordingConformanceFormWithFill("post", map[string]any{},
			forms.NewRichEditor("body").RichContent(content).CustomBlocksGrid(true).SearchableCustomBlocks(true).ActivePanel("customBlocks"),
		),
		infolists.NewTextEntry("preview").RichContent(content).State(`<div data-type="customBlock" data-id="hero" data-config="{&quot;heading&quot;:&quot;Sale&quot;}">Forged</div>`),
	})
}

type restrictedHeroBlock struct{ heroBlock }

func (b restrictedHeroBlock) ConfigureEditorAction(action *actions.Action) *actions.Action {
	return b.heroBlock.ConfigureEditorAction(action).AuthorizeUsing(func(ctx *filament.Context) error {
		return auth.Allow(ctx.String("format") != "restricted")
	}).Disabled(filament.State("format").Is("locked")).Hidden(filament.State("format").Is("private"))
}

func TestRichEditorRechecksBlockRegistrationAndActionBeforePreviewOpenAndApply(t *testing.T) {
	content := forms.NewRichContent().CustomBlocks([]forms.RichContentCustomBlock{
		forms.NewCustomBlock(restrictedHeroBlock{}).Group("Layout").Data(func() map[string]any {
			panic("editor resolved data intended only for display")
		}),
	})
	editor := forms.NewRichEditor("body").RichContent(content).CustomBlocks(func(ctx *filament.Context) ([]forms.RichContentCustomBlock, error) {
		if ctx.String("format") == "essay" {
			return []forms.RichContentCustomBlock{}, nil
		}

		return nil, nil
	})
	client := newPage(t, forms.NewForm("post").Schema(filament.NewSchema(forms.NewTextInput("format").Default("restricted"), editor)))
	const path = "page.schema.0.schema.1."
	const surface = "customBlock_6865726f"
	client.Get(editPage).AssertOK().AssertPropMissing(path + "props.customBlocks").AssertPropMissing(path + "surfaces." + surface)
	state := map[string]any{"format": "landing", "body": nil}
	mount := map[string]any{"mode": "edit", "config": map[string]any{"heading": "Old"}}
	open := map[string]any{"surface": surface, "key": surface, "mount": mount}
	apply := map[string]any{"surface": surface, "key": surface, "mount": mount, "request": call("form", "submit", map[string]any{}, map[string]any{"heading": "New"})}
	preview := map[string]any{"customBlocks": []any{map[string]any{"id": "hero", "key": 1}}}
	arabic := client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })
	arabic.PostJSON(methodsURL, call("post.body", "prepareSurface", open, state)).AssertOK().AssertJSONPath("result.submitActionLabel", "حفظ").AssertJSONPath("result.schema.0.props.state.heading", "Old")
	client.PostJSON(methodsURL, call("post.body", "prepareSurface", open, state)).AssertOK().AssertJSONPath("result.submitActionLabel", "Save")
	for _, format := range []string{"essay", "restricted", "locked", "private"} {
		state["format"] = format
		client.PostJSON(methodsURL, call("post.body", "getCustomBlockPreviewsForJs", preview, state)).AssertOK().AssertJSONPath("result", []any{})
		client.PostJSON(methodsURL, call("post.body", "prepareSurface", open, state)).AssertNotFound()
		client.PostJSON(methodsURL, call("post.body", "applySurface", apply, state)).AssertNotFound()
	}
	preview["customBlocks"] = make([]any, 101)
	client.PostJSON(methodsURL, call("post.body", "getCustomBlockPreviewsForJs", preview, state)).AssertUnprocessable()
}

type priceBlock struct{}

func (priceBlock) ID() string { return "price" }

func (b priceBlock) ToPreviewHTML(config map[string]any) string { return b.ToHTML(config, nil) }

func (priceBlock) ToHTML(config, _ map[string]any) string {
	price, _ := config["price"].(json.Number)

	return `<strong>` + price.String() + `</strong>`
}

func TestRichEditorPreviewsAndRendersTheSameNumericSettings(t *testing.T) {
	content := forms.NewRichContent().CustomBlocks([]forms.RichContentCustomBlock{priceBlock{}})
	client := newPage(t, forms.NewForm("post").Schema(filament.NewSchema(forms.NewRichEditor("body").RichContent(content))))
	const expected = `<strong>12.5</strong>`
	arguments := map[string]any{"customBlocks": []any{map[string]any{"key": 1, "id": "price", "config": map[string]any{"price": 12.5}}}}
	client.PostJSON(methodsURL, call("post.body", "getCustomBlockPreviewsForJs", arguments, map[string]any{"body": nil})).AssertOK().
		AssertJSONPath("result.0.preview", expected)
	if got := content.Renderer(`<div data-type="customBlock" data-id="price" data-config='{"price":12.5}'></div>`).ToHTML(); got != expected {
		t.Fatalf("got %q, want %q", got, expected)
	}
}

type dividerBlock struct{}

func (dividerBlock) ID() string    { return "divider" }
func (dividerBlock) Label() string { return "Section break" }
func (dividerBlock) PreviewLabel(config map[string]any) string {
	label, _ := config["title"].(string)
	return label
}
func (dividerBlock) ShouldApplyProseStylingToPreview(config map[string]any) bool {
	return config["prose"] == true
}

func TestRichEditorGroupsFormlessBlocksWithoutGivingThemASurface(t *testing.T) {
	content := forms.NewRichContent().CustomBlocks([]forms.RichContentCustomBlock{
		forms.NewCustomBlock(heroBlock{}).Group("Layout"), dividerBlock{},
	})
	client := newPage(t, forms.NewForm("post").Schema(filament.NewSchema(
		forms.NewRichEditor("body").RichContent(content).CustomBlocks([]forms.RichContentCustomBlock{}).WithoutCustomBlocks().
			SearchableCustomBlocks(true).SearchableCustomBlocks(false).ActivePanel("customBlocks").WithoutActivePanel().
			StickyPanels(func(*filament.Context) (bool, error) { return true, nil }).MinimalCustomBlockControls(true),
		forms.NewRichEditor("excerpt").RichContent(content).CustomBlocks([]forms.RichContentCustomBlock{}),
	)))
	const props = "page.schema.0.schema.0.props."
	client.Get(editPage).AssertOK().AssertProp(props+"toolbarButtons.4", []string{"table", "customBlocks"}).
		AssertProp(props+"customBlocks.0", map[string]any{"label": "", "blocks": []any{map[string]any{"id": "divider", "label": "Section break", "icon": nil}}}).
		AssertProp(props+"customBlocks.1.label", "Layout").AssertProp(props+"activePanel", nil).
		AssertProp(props+"stickyPanels", true).AssertProp(props+"minimalCustomBlockControls", true).AssertProp(props+"searchableCustomBlocks", false).
		AssertPropMissing("page.schema.0.schema.1.props.customBlocks").AssertProp("page.schema.0.schema.1.props.toolbarButtons.4", []string{"table"})
	arguments := map[string]any{"customBlocks": []any{
		map[string]any{"id": "divider", "key": 1, "config": map[string]any{"title": "Break", "prose": true}, "preview": "forged"},
		map[string]any{"id": "hero", "key": "wrong"}, nil,
	}}
	client.PostJSON(methodsURL, call("post.body", "getCustomBlockPreviewsForJs", arguments, map[string]any{"body": nil})).AssertOK().
		AssertJSONPath("result", []any{map[string]any{"key": 1, "label": "Break", "preview": nil, "shouldApplyProseStylingToPreview": true}})
}

func TestRichEditorOpeningArgumentsCannotAuthorizeImages(t *testing.T) {
	client := newPage(t, actions.NewAction("edit").FillFormFromArgument("config").Schema([]filament.Component{
		forms.NewRichEditor("body").Upload(richImageUpload()),
	}).Action(filament.NewWriteMethod(func(_ *filament.Context, data map[string]any) (map[string]any, error) { return data, nil })))
	if err := client.Disk("local").Put(client.Context(), "images/photo.png", webtest.FakeImage("file", "photo.png", 8, 8).Content); err != nil {
		t.Fatal(err)
	}
	const image = `<p><img data-id="7" alt="Forest"></p>`
	const previews = "result.schema.0.schema.0.props.fileAttachments.previews"
	arguments := map[string]any{"surface": "modal", "key": "modal", "mount": map[string]any{"config": map[string]any{"body": image}}}
	prepare := call("edit", "prepareSurface", arguments, nil)
	client.PostJSON(methodsURL+"?member=1", prepare).AssertOK().AssertJSONPath(previews, map[string]string{"7": "/preview/7"})
	client.PostJSON(methodsURL+"?member=2", prepare).AssertOK().AssertJSONMissingPath(previews)
	arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{"body": richEditorState(t, image)})
	client.PostJSON(methodsURL+"?member=2", call("edit", "applySurface", arguments, nil)).AssertOK().
		AssertJSONStructure(map[string]any{"result": map[string]any{"errors": []any{"body"}}})
}

func TestRichContentStoresOnlyBlockConfigurationAndRendersOnlyRegisteredHTML(t *testing.T) {
	for _, plugins := range [][]forms.RichContentPlugin{nil, {citationPlugin{}}} {
		calls := 0
		blocks := []forms.RichContentCustomBlock{forms.NewCustomBlock(heroBlock{}).Group("Layout").Data(func() map[string]any {
			calls++
			return map[string]any{"prefix": "Offer: "}
		})}
		content := forms.NewRichContent().Plugins(plugins).CustomBlocks(blocks)
		config := map[string]any{"heading": `"<em>Sale</em> & 夏`, "links": []any{map[string]any{"label": "Shop", "external": false}}}
		document := map[string]any{"type": "doc", "content": []any{
			map[string]any{"type": "customBlock", "attrs": map[string]any{"id": "hero", "config": config}},
		}}
		input := map[string]any{"type": "doc", "content": []any{
			map[string]any{"type": "customBlock", "attrs": map[string]any{"id": "hero", "config": config, "label": "forged", "preview": "forged"}},
			map[string]any{"type": "renderedCustomBlock", "html": `<img src="forged">`},
		}}
		editor := forms.NewRichEditor("body").RichContent(content)
		browser, err := editor.BrowserState(nil, input)
		if err != nil {
			t.Fatal(err)
		}
		stored, err := editor.SubmittedState(nil, browser)
		if err != nil {
			t.Fatal(err)
		}
		value, ok := stored.(string)
		if !ok || !strings.Contains(value, `data-type="customBlock"`) || strings.Contains(value, "forged") || strings.Contains(value, "<em>") || calls != 0 {
			t.Fatalf("unexpected stored value %q after %d render calls", value, calls)
		}
		renderer := forms.NewRichContentRenderer(stored)
		assertJSONEqual(t, renderer.ToArray(), document)
		if renderer.ToHTML() != "" || renderer.RichContent(content).CustomBlocks([]forms.RichContentCustomBlock{}).ToHTML() != "" {
			t.Fatal("rendered an unregistered block")
		}
		const want = `<h2 class="hero">Offer: &#34;&lt;em&gt;Sale&lt;/em&gt; &amp; 夏</h2>`
		if got := renderer.WithoutCustomBlocks().ToHTML(); got != want || calls != 1 {
			t.Fatalf("got %q after %d calls, want %q after one call", got, calls, want)
		}
		fixed := []forms.RichContentCustomBlock{forms.NewCustomBlock(heroBlock{}).Data(map[string]any{"prefix": "Offer: "})}
		if got := forms.NewRichContentRenderer(document).CustomBlocks(fixed).ToHTML(); got != want {
			t.Fatalf("got %q, want %q", got, want)
		}
		const markup = `<p onclick="bad()">First</p><div data-type="customBlock" data-id="hero" data-config="invalid"><h2>Forged</h2></div><div data-type="renderedCustomBlock"><b>Forged</b></div><script>attack()</script><p>Last</p>`
		const clean = `<p>First</p><h2 class="hero">Offer: </h2><p>Last</p>`
		if got := content.Renderer(markup).ToHTML(); got != clean {
			t.Fatalf("got %q, want %q", got, clean)
		}
	}
}
