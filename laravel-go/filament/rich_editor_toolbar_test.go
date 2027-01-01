package filament_test

import (
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"golang.org/x/net/html"
)

type citationPlugin struct{}

func (citationPlugin) TipTapGoExtensions() []forms.TipTapExtension {
	return []forms.TipTapExtension{
		{Name: "bold", Tag: "strong", Mark: true, Attributes: []string{"data-weight", "onclick", "style"}},
		{Name: "link", Tag: "a", Mark: true, Attributes: []string{"data-weight"}},
		{Name: "textColor", Tag: "span", Mark: true, Attributes: []string{"data-weight"}},
		{Name: "keyboard", Mark: true, Tag: "kbd", RenderHTML: func(_ map[string]any, content string) string {
			return `<kbd onclick="attack()" style="display:none">` + content + `</kbd>`
		}},
		{Name: "citation", Mark: true, Tag: "cite", Attributes: []string{"data-ref"}},
		{Name: "note", Tag: "aside", Attributes: []string{
			"data-kind", "title", "source", "data-color", "onclick", "style", "href", "class", "constructor",
		}},
		{Name: "timestamp", RenderHTML: func(map[string]any, string) string {
			return `<time datetime="2026-12-04T09:30:00Z" data-ref="` + strings.Repeat("🙂", 512) +
				`" title="` + strings.Repeat("🙂", 513) + `" data-note="bad` + "\u0085" + `text" class="bad/class" onclick="attack()">Today</time>`
		}},
		{Name: "highlight", Mark: true, Attributes: []string{"color"}, ParseHTML: func(element *html.Node) (map[string]any, bool) {
			if element.Data == "mark" {
				for _, attribute := range element.Attr {
					if attribute.Key == "data-color" {
						return map[string]any{"color": attribute.Val}, true
					}
				}
			}

			return nil, false
		}, RenderHTML: func(node map[string]any, content string) string {
			attributes, _ := node["attrs"].(map[string]any)
			if color, ok := attributes["color"].(string); ok {
				return `<mark data-color="` + color + `" style="background-color: ` + color + `;">` + content + `</mark>`
			}

			return "<mark>" + content + "</mark>"
		}},
		{Name: "raw", RenderHTML: func(map[string]any, string) string {
			return `<script>attack()</script><a href="javascript:attack()">Keep</a><img src=x onerror=attack()>`
		}},
	}
}

func (citationPlugin) TipTapJSExtensions() []string { return []string{"citation"} }

func (citationPlugin) EditorTools() []*forms.RichEditorTool {
	return []*forms.RichEditorTool{forms.NewRichEditorTool("insertCitation").Action("citation")}
}

func (citationPlugin) EditorActions() map[string]filament.Surface {
	return map[string]filament.Surface{
		"citation": schemas.NewModal().Heading("Citation").Schema(filament.NewSchema(
			forms.NewForm("source").Schema(filament.NewSchema(forms.NewTextInput("author").Required(true))),
		)).ApplyUsing("source", func(_ *filament.Context, data map[string]any, _ any) (map[string]any, error) {
			return data, nil
		}),
	}
}

func (citationPlugin) EnabledToolbarButtons() forms.ToolbarButtons {
	return forms.ToolbarButtons{forms.Buttons("insertCitation", "h1", "h3")}
}

func (citationPlugin) DisabledToolbarButtons() []string { return []string{"bold"} }

func TestRichEditorRoundTripsDeclaredPluginTextThroughJSONAndEscapedHTML(t *testing.T) {
	var received map[string]any
	content := forms.NewRichContent().Plugins([]forms.RichContentPlugin{citationPlugin{}})
	editor := forms.NewRichEditor("body").RichContent(content)
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(
		editor, forms.NewRichEditor("copy").RichContent(content).JSON(true),
	)))
	for _, test := range []struct{ reference, escaped string }{
		{"ABC/123", "ABC/123"},
		{"O'Reilly", "O&#039;Reilly"},
		{"2026-12-04T09:30:00Z", "2026-12-04T09:30:00Z"},
		{`A & B"><img src=x onerror="attack()">`, `A &amp; B&quot;&gt;&lt;img src=x onerror=&quot;attack()&quot;&gt;`},
		{strings.Repeat("é", 128), strings.Repeat("é", 128)},
	} {
		mark := map[string]any{"type": "citation", "attrs": map[string]any{"data-ref": test.reference}}
		document := map[string]any{"type": "doc", "content": []any{
			map[string]any{"type": "paragraph", "content": []any{
				map[string]any{"type": "text", "text": "Source", "marks": []any{mark}},
			}},
		}}
		markup := `<p><cite data-ref="` + test.escaped + `">Source</cite></p>`
		state, err := editor.BrowserState(nil, document)
		if err != nil {
			t.Fatal(err)
		}
		assertSubmitted(t, submit(client, map[string]any{"body": state, "copy": state}))
		assertJSONEqual(t, received, map[string]any{"body": markup, "copy": document})
		assertJSONEqual(t, string(content.Renderer(document).ToHTML()), markup)
		assertJSONEqual(t, content.Renderer(markup).ToArray(), document)
	}
}

func TestRichContentBoundsDeclaredPluginTextSeparatelyFromDisplayAttributes(t *testing.T) {
	content := forms.NewRichContent().Plugins([]forms.RichContentPlugin{citationPlugin{}})
	for _, title := range []string{"", "bad\xfftext", "bad\ntext", "bad\u0085text", strings.Repeat("é", 128) + "x"} {
		renderer := content.Renderer(map[string]any{"type": "doc", "content": []any{
			map[string]any{"type": "note", "attrs": map[string]any{
				"data-kind": "tip", "source": "book/1:2", "title": title, "data-color": "red; position:fixed",
				"onclick": "attack()", "style": "position:fixed", "href": "javascript:attack()", "class": "hidden", "constructor": "bad",
			}},
		}})
		assertJSONEqual(t, renderer.ToArray()["content"].([]any)[0].(map[string]any)["attrs"], map[string]any{"data-kind": "tip", "source": "book/1:2"})
		assertJSONEqual(t, string(renderer.ToHTML()), `<aside data-kind="tip"></aside>`)
	}

	timestamp := content.Renderer(map[string]any{"type": "doc", "content": []any{map[string]any{"type": "timestamp"}}})
	assertJSONEqual(t, string(timestamp.ToHTML()), `<time datetime="2026-12-04T09:30:00Z" data-ref="`+strings.Repeat("🙂", 512)+`">Today</time>`)
}

func TestRichContentFiltersPluginAttributesHTMLAndNodeProcessors(t *testing.T) {
	content := forms.NewRichContent().Plugins([]forms.RichContentPlugin{citationPlugin{}})
	const inline = `<aside data-kind="tip"><strong>New</strong> <em>York</em></aside>`
	assertJSONEqual(t, content.Renderer(inline).ToText(), "New York")
	assertJSONEqual(t, string(content.Renderer(content.Renderer(inline).ToArray()).ToHTML()), inline)
	assertJSONEqual(t, content.Renderer(`<aside><p>New</p><p>York</p></aside>`).ToText(), "New\nYork")
	formatted := content.Renderer(`<p><strong data-weight="heavy" onclick="attack()" style="display:none">Bold</strong><a href="javascript:attack()">Link</a><span class="color" data-color="red;display:none">Color</span></p>`)
	assertJSONEqual(t, string(content.Renderer(formatted.ToArray()).ToHTML()), `<p><strong data-weight="heavy">Bold</strong>LinkColor</p>`)

	renderer := content.Renderer(`<aside data-kind="tip" onclick="attack()" style="display:none"><p><kbd>Esc</kbd><mark data-color="#abc">Next</mark></p></aside>`)
	const want = `<aside data-kind="tip"><p><kbd>Esc</kbd><mark data-color="#abc" style="background-color: #abc;">Next</mark></p></aside>`
	assertJSONEqual(t, string(renderer.ToHTML()), want)
	document := renderer.ToArray()
	assertJSONEqual(t, content.Renderer(want).ToArray(), document)
	blocks := document["content"].([]any)
	attributes := blocks[0].(map[string]any)["attrs"].(map[string]any)
	assertJSONEqual(t, attributes, map[string]any{"data-kind": "tip"})
	attributes["onclick"], attributes["title"], attributes["other"] = "attack()", []any{"script"}, "undeclared"
	document["content"] = append(blocks, map[string]any{"type": "raw"})
	renderer = forms.NewRichContentRenderer(document).Plugins([]forms.RichContentPlugin{citationPlugin{}})
	assertJSONEqual(t, string(renderer.ToHTML()), want+"Keep")
	renderer.ProcessNodesUsing(func(node map[string]any) {
		if node["type"] == "note" {
			attributes := node["attrs"].(map[string]any)
			attributes["data-kind"], attributes["onclick"] = "info", "attack()"
		}
	})
	assertJSONEqual(t, string(renderer.ToHTML()), strings.Replace(want, "tip", "info", 1)+"Keep")
	assertJSONEqual(t, renderer.ToArray()["content"].([]any)[0].(map[string]any)["attrs"], map[string]any{"data-kind": "tip"})
}

func TestRichEditorKeepsNonTextContentButCountsOnlyTextForLength(t *testing.T) {
	var received map[string]any
	content := forms.NewRichContent().Plugins([]forms.RichContentPlugin{citationPlugin{}})
	editor := forms.NewRichEditor("body").RichContent(content).Required(true)
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(
		editor, forms.NewRichEditor("copy").RichContent(content).JSON(true).Required(true), forms.NewRichEditor("summary").MinLength(1),
	)))
	for _, source := range []string{
		`<blockquote><hr></blockquote>`, `<details></details>`, `<table><tr><td></td></tr></table>`,
		`<div class="grid-layout"><div class="grid-layout-col"></div></div>`, `<blockquote><aside data-kind="tip"></aside></blockquote>`,
	} {
		state, err := editor.BrowserState(nil, source)
		if err != nil {
			t.Fatal(err)
		}
		assertSubmitted(t, submit(client, map[string]any{"body": state, "copy": state, "summary": nil}))
		assertJSONEqual(t, received["body"], string(content.Renderer(source).ToHTML()))
		assertJSONEqual(t, received["copy"], content.Renderer(source).ToArray())
	}
	rule := richEditorState(t, "<hr>")
	assertErrors(t, submit(client, map[string]any{"body": rule, "copy": rule, "summary": rule}), "summary")
}

func TestRichContentBoundsExpandedLayoutsAndPreservesText(t *testing.T) {
	for _, test := range []struct{ source, want string }{
		{`<table><tr><td colspan="100" rowspan="2">A<tr><td>B</table>`, "AB"},
		{`<table><tr><td colspan="100">A` + strings.Repeat(`<tr><td>B`, 100) + `</table>`, "A" + strings.Repeat("B", 100)},
		{`<div class="grid-layout">` + strings.Repeat(`<div class="grid-layout-col">Note</div>`, 13) + `</div>`, strings.Repeat("Note\n", 12) + "Note"},
	} {
		renderer := forms.NewRichContentRenderer(test.source)
		assertJSONEqual(t, renderer.ToText(), test.want)
		assertJSONEqual(t, string(renderer.ToHTML()), "<p>"+test.want+"</p>")
	}
	const table = `<table><tr><th colspan="2" colwidth="0,10000">A<td colwidth="10001">B</table>`
	assertJSONEqual(t, string(forms.NewRichContentRenderer(table).ToHTML()), `<table><tbody><tr><th colspan="2" data-colwidth="0,10000"><p>A</p></th><td><p>B</p></td></tr></tbody></table>`)
}

func TestRichEditorResolvesPluginsAndDropdownsWithoutMutatingSharedSettings(t *testing.T) {
	headings := forms.NewToolbarButtonGroup("Heading").Buttons(func(ctx *filament.Context) ([]string, error) {
		if ctx.String("format") == "essay" {
			return []string{"h1", "h2"}, nil
		}

		return []string{"h2"}, nil
	}).Icon("heading").TextualButtons(true)
	editor := forms.NewRichEditor("body").RichContent(forms.NewRichContent().Plugins([]forms.RichContentPlugin{citationPlugin{}})).
		DisableAllToolbarButtons(true).
		ToolbarButtons(forms.ToolbarButtons{forms.Button("bold"), forms.Button("italic"), forms.Buttons(), forms.Button("link"), forms.ToolbarButtons{headings}, forms.Buttons("underline")}).
		FloatingToolbars(func(ctx *filament.Context) ([]forms.FloatingToolbar, error) {
			if ctx.String("format") != "essay" {
				return nil, nil
			}

			return []forms.FloatingToolbar{
				{Node: "paragraph", Buttons: forms.Buttons("italic")},
				{Node: "heading", Buttons: forms.ToolbarButtons{headings}},
			}, nil
		}).
		DisableToolbarButtons(func(*filament.Context) ([]string, error) { return []string{"h2", "h3", "underline"}, nil }).
		EnableToolbarButtons(forms.ToolbarButtons{forms.Button("bold"), forms.Buttons("h1", "bold", "strike", "strike")})
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(forms.NewTextInput("format").Default("essay"), editor)))
	const props = "page.schema.0.schema.1.props."
	client.Get(editPage).AssertOK().AssertProp(props+"toolbarButtons", [][]any{
		{"italic", "link"},
		{map[string]any{"label": "Heading", "buttons": []string{"h1"}, "icon": "heading", "textualButtons": true}},
		{"insertCitation"},
		{"bold"},
		{"strike"},
	}).AssertProp(props+"floatingToolbars.0.node", "paragraph").AssertProp(props+"floatingToolbars.1.node", "heading").
		AssertProp(props+"floatingToolbars.1.buttons.0.buttons", []string{"h1", "h2"})
	client.PostJSON(methodsURL, update("format", map[string]any{"format": "note", "body": nil})).AssertOK().
		AssertJSONPath("schema.1.props.floatingToolbars.0.node", "grid").AssertJSONPath("schema.1.props.floatingToolbars.1.node", "table").
		AssertJSONPath("schema.1.props.toolbarButtons", [][]string{{"italic", "link"}, {"insertCitation", "h1"}, {"bold"}, {"strike"}})
}

func TestRichEditorRechecksDynamicPluginsWhenApplyingModalActions(t *testing.T) {
	editor := forms.NewRichEditor("body").
		Tools([]*forms.RichEditorTool{forms.NewRichEditorTool("insertCitation").Label("Overridden")}).
		Tools(func(*filament.Context) (*forms.RichEditorTool, error) {
			return forms.NewRichEditorTool("formatQuote").Icon("quote").IconAlias("quote-alias").HiddenLabel(false).Toggle(true).
				Action("formatQuote").ActiveKey("blockquote").ActiveOptions(func(ctx *filament.Context) (map[string]any, error) {
				return map[string]any{"format": ctx.String("format")}, nil
			}).DisabledWhenNotActive(true).ActiveStyling(false).
				ExtraAttributes(map[string]string{"class": "quote"}).MergeExtraAttributes(map[string]string{"class": "custom"}), nil
		}).Plugins(func(ctx *filament.Context) ([]forms.RichContentPlugin, error) {
		if ctx.String("format") == "essay" {
			return []forms.RichContentPlugin{citationPlugin{}}, nil
		}

		return nil, nil
	}).Surface("formatQuote", schemas.NewModal().Heading("Quote"))
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(forms.NewTextInput("format").Default("essay"), editor)))
	const path = "page.schema.0.schema.1."
	client.Get(editPage).AssertOK().AssertProp(path+"props.tools", []map[string]any{
		{"name": "insertCitation", "label": "Insert citation", "action": "citation"},
		{
			"name": "formatQuote", "label": "Format quote", "action": "formatQuote", "icon": "quote", "iconAlias": "quote-alias",
			"activeKey": "blockquote", "activeOptions": map[string]any{"format": "essay"}, "toggle": true, "disabledWhenNotActive": true,
			"activeStyling": false, "hiddenLabel": false, "extraAttributes": map[string]any{"class": "quote custom"},
		},
	}).AssertProp(path+"props.extensions", []string{"citation"}).AssertProp(path+"surfaces.citation.props.heading", "Citation")
	state := map[string]any{"format": "essay", "body": nil}
	request := call("form.body", "applySurface", map[string]any{
		"surface": "citation", "key": "citation", "request": call("source", "submit", map[string]any{}, map[string]any{"author": "Ada", "ignored": true}),
	}, state)
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.result", map[string]any{"author": "Ada"})
	state["format"] = "note"
	client.PostJSON(methodsURL, request).AssertNotFound()
}

func TestRichEditorUsesTheOwnersPaletteAndRequiresOptInForCustomColors(t *testing.T) {
	content := forms.NewRichContent().TextColors([]forms.TextColor{{Name: "brand", Label: `Brand & "Co"`, Color: "#123456", DarkColor: "#abcdef"}}).CustomTextColors(true)
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("format").Default("essay"),
		forms.NewRichEditor("body").RichContent(content).TextColors([][2]string{{"#fff", "White"}}).WithoutTextColors().
			CustomTextColors(filament.State("format").Is("essay")).WithoutMinHeight().MaxHeight("28rem").StickyToolbar(filament.State("format").Is("essay")).
			DisableAllToolbarButtons(true).EnableToolbarButtons([]string{"textColor"}).DisableAllToolbarButtons(false).FloatingToolbars([]forms.FloatingToolbar{}),
	)))
	const path = "page.schema.0.schema.1.props."
	client.Get(editPage).AssertOK().AssertProp(path+"minHeight", nil).AssertProp(path+"maxHeight", "28rem").AssertProp(path+"stickyToolbar", true).
		AssertProp(path+"toolbarButtons", [][]string{{"textColor"}}).AssertProp(path+"floatingToolbars", []any{}).
		AssertProp(path+"textColors.brand.darkColor", "#abcdef")
	state := map[string]any{"format": "essay", "body": nil}
	for _, test := range []struct{ color, field string }{{"brand", "color"}, {"#abc", "customColor"}} {
		mount := map[string]any{"surface": "textColor", "mount": map[string]any{"color": test.color}}
		client.PostJSON(methodsURL, call("form.body", "prepareSurface", mount, state)).AssertOK().AssertJSONPath("result.schema.0.props.state."+test.field, test.color).
			AssertJSONPath("result.schema.0.schema.0.props.options.0.label", map[string]any{
				"html":  `<span class="fi-fo-rich-editor-text-color-select-option"><span class="color" data-color="brand" style="--color: #123456; --dark-color: #abcdef"></span><span>Brand &amp; &quot;Co&quot;</span></span>`,
				"plain": `Brand & "Co"`,
			}).
			AssertJSONPath("result.schema.0.schema.1.type", "color-picker")
		arguments := map[string]any{"surface": "textColor", "key": "textColor", "request": call("textColor", "submit", map[string]any{}, map[string]any{test.field: test.color})}
		client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.result.color", test.color)
	}
	state["format"] = "note"
	arguments := map[string]any{"surface": "textColor", "key": "textColor", "request": call("textColor", "submit", map[string]any{}, map[string]any{"customColor": "#abc"})}
	client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.result.color", nil)
	arguments["request"] = call("textColor", "submit", map[string]any{}, map[string]any{"color": "unknown"})
	client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().AssertJSONPathWhere("result.errors.color", func(message string) bool { return message != "" })
}

func TestRichEditorGridPresetsApplyEditableSpansAndValidateBothLayouts(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(forms.NewRichEditor("body"))))
	state := map[string]any{"body": nil}
	prepared := client.PostJSON(methodsURL, call("form.body", "prepareSurface", map[string]any{"surface": "grid"}, state)).AssertOK().
		AssertJSONPath("result.schema.0.props.state.columns", 2).AssertJSONPath("result.schema.0.props.state.fromBreakpoint", "lg").JSON[map[string]any]()
	old := prepared["result"].(map[string]any)["schema"].([]any)[0].(map[string]any)["props"].(map[string]any)["state"].(map[string]any)
	change := call("grid", "afterStateUpdated", map[string]any{}, holding(old, map[string]any{"preset": "two_end_fourth"}))
	change["updated"], change["old"] = []string{"preset"}, old
	arguments := map[string]any{"surface": "grid", "key": "grid", "request": change}
	response := client.PostJSON(methodsURL, call("form.body", "surface", arguments, state)).AssertOK().
		AssertJSONPath("result.state.isAsymmetric", true).AssertJSONPath("result.state.startSpan", 3).AssertJSONPath("result.state.endSpan", 1).JSON[map[string]any]()
	draft := response["result"].(map[string]any)["state"].(map[string]any)
	draft["endSpan"] = 2
	arguments["request"] = call("grid", "submit", map[string]any{}, draft)
	client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.result.columns", []int{3, 2})
	draft["startSpan"] = 13
	client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().AssertJSONPathWhere("result.errors.startSpan", func(message string) bool { return message != "" })
	arguments["request"] = call("grid", "submit", map[string]any{}, map[string]any{"columns": 4, "fromBreakpoint": "sm"})
	client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.result.columns", []int{1, 1, 1, 1})
	arguments["request"] = call("grid", "submit", map[string]any{}, map[string]any{"columns": 1000, "fromBreakpoint": "bogus"})
	client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().AssertJSONCount("result.errors", 2)
}
