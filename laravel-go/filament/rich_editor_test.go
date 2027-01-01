package filament_test

import (
	"context"
	"encoding/json"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/lang"
)

func richEditorAttachmentsPage() *filament.Page {
	content := forms.NewRichContent().Upload(filament.NewUpload("photos").
		ScopeUsing(func(*filament.Context) (string, error) { return "member", nil }).
		AcceptedFileTypes("image/png").MaxSize(1).
		ResolveExistingUsing(func(*filament.Context, string) (string, error) { return "", nil }).
		PreviewURLUsing(func(*filament.Context, filament.UploadFile) (string, error) { return "/preview", nil }))

	return filament.NewPage("rich-editor-attachments").Content([]filament.Component{
		forms.NewForm("post").Schema([]filament.Component{
			forms.NewRichEditor("body").RichContent(content).ResizableImages(true).
				SaveUploadedFileAttachmentUsing(func(*filament.Context, string) (string, error) { return "7", nil }),
		}).SubmitUsing(func(*filament.Context, map[string]any) error { return nil }),
		infolists.NewTextEntry("preview").RichContent(content).State(`<img data-id="7" src="/fake" alt="Forest">`),
	})
}

func richEditorFormattingPage() *filament.Page {
	content := forms.NewRichContent().TextColors([]forms.TextColor{{Name: "brand", Label: "Brand", Color: "#123456", DarkColor: "#abcdef"}}).CustomTextColors(true)

	return filament.NewPage("rich-editor-formatting").Content([]filament.Component{
		forms.NewForm("post").Schema([]filament.Component{
			forms.NewRichEditor("body").RichContent(content).
				ToolbarButtons(func(*filament.Context) (forms.ToolbarButtons, error) {
					return forms.ToolbarButtons{
						forms.ToolbarButtons{forms.NewToolbarButtonGroup("Style").Buttons([]string{"paragraph", "h2", "h3"}).TextualButtons(true)},
						forms.Buttons("bold", "textColor", "grid"),
					}, nil
				}).DisableToolbarButtons([]string{"h3", "bold"}).EnableToolbarButtons([]string{"citation"}).
				Tools([]*forms.RichEditorTool{forms.NewRichEditorTool("citation").Label("Cite").Toggle(true).ActiveKey("blockquote")}).
				FloatingToolbars([]forms.FloatingToolbar{{Node: "paragraph", Buttons: forms.Buttons("bold", "link")}}).
				MinHeight("12rem").MaxHeight("28rem").StickyToolbar(true),
		}),
		infolists.NewTextEntry("preview").RichContent(content).
			State(`<p style="text-align: end"><span class="color" data-color="brand" style="display:none">News</span></p>`),
	})
}

func TestRichContentEntriesKeepOrdinaryFormatterStringsSeparateFromRenderedHTML(t *testing.T) {
	content := forms.NewRichContent().Plugins([]forms.RichContentPlugin{citationPlugin{}})
	const source = `<p><cite data-ref="ABC/123" onclick="attack()">Source</cite></p>`
	const markup = `<p><cite data-ref="ABC/123">Source</cite></p>`
	newPage(t,
		infolists.NewTextEntry("preview").RichContent(content).State(source),
		infolists.NewTextEntry("formatted").RichContent(content).State(source).
			FormatStateUsing(func(_ *filament.Context, state any) (string, error) {
				return "Formatted: " + state.(string), nil
			}),
	).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.items.0.text", map[string]any{"html": markup, "plain": "Source"}).
		AssertProp("page.schema.1.props.items.0.text", "Formatted: "+markup)
}

func TestRichContentImportsStoredHTMLWithBrowserRecoveryAndSafeLinks(t *testing.T) {
	data, err := os.ReadFile("../../conformance/rich-editor.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []struct{ HTML, Expected string }
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	for _, test := range cases {
		renderer := forms.NewRichContentRenderer(test.HTML)
		for _, value := range []any{test.HTML, renderer.ToArray(), test.Expected} {
			if got := string(renderer.Content(value).ToHTML()); got != test.Expected {
				t.Errorf("for %v got %q, want %q", value, got, test.Expected)
			}
		}
	}
}

func TestRichContentRendersSupportedFormattingAndLinksFromEitherStorageFormat(t *testing.T) {
	content := forms.NewRichContent().LinkProtocols([]string{"https", "javascript"})
	renderer := content.Renderer(`<div><h2>Opening hours</h2><ol start="3"><li><a href="/may?x=1&amp;y=2" target="_blank" onclick="attack()">May</a></li><li><a href="java&#9;script:alert(1)">June</a><svg>hidden</svg></li></ol></div>`)
	const want = `<h2>Opening hours</h2><ol start="3"><li><p><a href="/may?x=1&amp;y=2" target="_blank" rel="noopener noreferrer">May</a></p></li><li><p>June</p></li></ol>`
	for _, source := range []*forms.RichContentRenderer{renderer, content.Renderer(renderer.ToArray())} {
		if got := source.ToHTML(); got != want {
			t.Fatalf("got %s, want %s", got, want)
		}
		assertJSONEqual(t, source.ToText(), "Opening hours\nMay\nJune")
		assertJSONEqual(t, source.ToHTML(), map[string]any{"html": want, "plain": "Opening hours May June"})
	}
}

func TestRichContentRebuildsMalformedDocumentsWithoutTrustingTheirAttributes(t *testing.T) {
	renderer := forms.NewRichContentRenderer(map[string]any{"type": "doc", "content": []any{
		map[string]any{"type": "heading", "attrs": map[string]any{"level": "2 onclick=attack()"}, "content": []any{
			map[string]any{"type": "text", "text": []any{"bad"}},
			map[string]any{"type": "text", "text": "<script>", "marks": []any{
				map[string]any{"type": "link", "attrs": map[string]any{"href": "//elsewhere.test"}},
				map[string]any{"type": "bold", "attrs": map[string]any{"onclick": "attack()"}},
			}},
		}},
		map[string]any{"type": "script"},
	}})
	const want = `<h1><strong>&lt;script&gt;</strong></h1>`
	if got := renderer.ToHTML(); got != want {
		t.Fatalf("got %s, want %s", got, want)
	}
	assertJSONEqual(t, renderer.ToArray(), forms.NewRichContentRenderer(want).ToArray())
}

func TestRichContentPreservesParagraphsCodeAndMarkOrder(t *testing.T) {
	renderer := forms.NewRichContentRenderer(`<div><p>First<br>line</p><div><i><b>Second</b></i></div><blockquote>Third</blockquote></div><hr><pre><code>a &lt; b
  &amp; c</code></pre><p><u><s><code>code</code></s></u></p>`)
	const want = `<p>First<br>line</p><p><strong><em>Second</em></strong></p><blockquote><p>Third</p></blockquote><hr><pre><code>a &lt; b
  &amp; c</code></pre><p><code>code</code></p>`
	if got := renderer.ToHTML(); got != want {
		t.Fatalf("got %s, want %s", got, want)
	}
	assertJSONEqual(t, renderer.ToText(), "First\nline\nSecond\nThird\n\na < b\n  & c\ncode")
}

func TestRichContentRendererOverridesAndRestoresSharedProtocols(t *testing.T) {
	const link = `<p><a href="https://example.com">Link</a></p>`
	content := forms.NewRichContent().LinkProtocols([]string{"https"})
	renderer := forms.NewRichContentRenderer("old").LinkProtocols([]string{"mailto"}).RichContent(content).Content(link)
	if got := renderer.ToHTML(); got != "<p>Link</p>" {
		t.Fatalf("got %s, want the link removed", got)
	}
	if got := content.Renderer(link).ToHTML(); got != link {
		t.Fatalf("got %s, want shared protocols unchanged", got)
	}
	if got := renderer.WithoutLinkProtocols().ToHTML(); got != link {
		t.Fatalf("got %s, want shared protocols restored", got)
	}
	assertJSONEqual(t, renderer.WithoutContent().ToArray(), map[string]any{"type": "doc", "content": []any{}})
}

func TestRichContentRendersOptionalHTMLAndDocumentValues(t *testing.T) {
	html := "<p>Optional</p>"
	content := forms.NewRichContent()
	document := content.Renderer(html).ToArray()
	renderer := content.Renderer(&html)
	assertJSONEqual(t, renderer.ToArray(), document)
	assertJSONEqual(t, renderer.Content(&document).ToText(), "Optional")
	for _, value := range []any{(*string)(nil), (*map[string]any)(nil), nil} {
		assertJSONEqual(t, renderer.Content(value).ToArray(), map[string]any{"type": "doc", "content": []any{}})
	}
}

func TestRichContentDecodesOnlyOneCompactDocumentAndNormalizesIt(t *testing.T) {
	const document = `{"type":"doc","content":[{"type":"text","text":"<b>","marks":[{"type":"link","attrs":{"href":"http://example.com"}}]}]}`
	state := map[string]any{"document": document}
	renderer := forms.NewRichContent().LinkProtocols([]string{"https"}).Renderer(state)
	if got := renderer.ToHTML(); got != "<p>&lt;b&gt;</p>" {
		t.Fatalf("got %s, want normalized text without the link", got)
	}
	brackets := strings.Repeat("[", 210)
	quoted := strings.Replace(document, "<b>", `\"`+brackets, 1)
	assertJSONEqual(t, forms.NewRichContentRenderer(map[string]any{"document": quoted}).ToText(), `"`+brackets)

	nested, err := json.Marshal(state)
	if err != nil {
		t.Fatal(err)
	}
	for _, invalid := range []map[string]any{
		{"document": document, "extra": true},
		{"document": renderer.ToArray()},
		{"document": string(nested)},
		{"document": `"<p>Not a document</p>"`},
		{"document": `[` + document + `]`},
		{"document": strings.Replace(document, `"doc"`, `"paragraph"`, 1)},
		{"document": document + `{}`},
		{"document": document + `!`},
		{"document": `{"extra":` + strings.Repeat("[", 209) + strings.Repeat("]", 209) + `,` + document[1:]},
	} {
		assertJSONEqual(t, renderer.Content(invalid).ToArray(), map[string]any{"type": "doc", "content": []any{}})
	}
}

func TestRichContentRequiresIntegerAttributesInCompactDocuments(t *testing.T) {
	const encoded = `{"type":"doc","content":[
		{"type":"heading","attrs":{"level":2.0}},
		{"type":"heading","attrs":{"level":3}},
		{"type":"orderedList","attrs":{"start":1e2},"content":[{"type":"listItem"}]}
	]}`
	renderer := forms.NewRichContentRenderer(map[string]any{"document": encoded + "\n"})
	assertJSONEqual(t, string(renderer.ToHTML()), `<h1></h1><h3></h3><ol><li><p></p></li></ol>`)

	var decoded map[string]any
	if err := json.Unmarshal([]byte(encoded), &decoded); err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, string(renderer.Content(decoded).ToHTML()), `<h2></h2><h3></h3><ol start="100"><li><p></p></li></ol>`)
}

func TestRichContentOnlyAllowsRelativeLinksAndSupportedProtocols(t *testing.T) {
	content := forms.NewRichContent()
	for _, url := range []string{"/posts", "../about", "#section", "?next=https://example.com", "HTTPS://example.com/İ", "http://example.com", "MAILTO:test:notes@example.com", "tel:+123"} {
		if !content.AllowsLink(url) {
			t.Errorf("rejected %q", url)
		}
	}
	for _, url := range []string{"", "//example.com", `/\example.com`, "javascript:alert(1)", "data:text/html,x", "https://example.com/\u0085", "foo bar", "ja\nvascript:", "MAİLTO:test@example.com"} {
		if content.AllowsLink(url) {
			t.Errorf("accepted %q", url)
		}
	}
}

func TestRichContentBoundsDeeplyNestedDocuments(t *testing.T) {
	quote := map[string]any{"type": "blockquote"}
	quote["content"] = []any{quote}
	for _, value := range []any{
		map[string]any{"type": "doc", "content": []any{quote}},
		strings.Repeat("<blockquote>", 100) + "deep",
	} {
		if got := forms.NewRichContentRenderer(value).ToHTML(); got != "" {
			t.Fatalf("got %d bytes, want no HTML", len(got))
		}
	}
}

func TestRichContentKeepsLinksOnHardBreaksAndDeduplicatesMarks(t *testing.T) {
	renderer := forms.NewRichContentRenderer(`<a href="/hours"><b><strong>May</strong></b><br>June</a>`)
	const want = `<p><a href="/hours"><strong>May</strong></a><a href="/hours"><br></a><a href="/hours">June</a></p>`
	if got := renderer.ToHTML(); got != want {
		t.Fatalf("got %s, want %s", got, want)
	}
	assertJSONEqual(t, renderer.ToText(), "May\nJune")
}

func TestRichContentLimitsRepeatedHTMLLinksWithoutDroppingTextOrJSONLinks(t *testing.T) {
	for _, test := range []struct{ size, links int }{{50_000, 20}, {125_000, 10}} {
		url := "/" + strings.Repeat("x", test.size-1)
		renderer := forms.NewRichContentRenderer(`<a href="` + url + `">` + strings.Repeat("<b>link</b>", 25) + `</a>`)
		html := string(renderer.ToHTML())
		assertJSONEqual(t, strings.Count(html, "<a "), test.links)
		assertJSONEqual(t, strings.Count(html, "<strong>link</strong>"), 25)
	}

	link := map[string]any{"type": "link", "attrs": map[string]any{"href": "/" + strings.Repeat("x", 125_000)}}
	var nodes []any
	for range 12 {
		nodes = append(nodes, map[string]any{"type": "text", "text": "link", "marks": []any{link, link}})
	}
	renderer := forms.NewRichContentRenderer(map[string]any{"type": "doc", "content": nodes})
	assertJSONEqual(t, strings.Count(string(renderer.ToHTML()), "<a "), 12)
}

func richEditorState(t *testing.T, html string) map[string]any {
	t.Helper()

	encoded, err := json.Marshal(forms.NewRichContentRenderer(html).ToArray())
	if err != nil {
		t.Fatal(err)
	}

	return map[string]any{"document": string(encoded)}
}

func TestRichEditorRequiresASeparateStatePathFromPlainTextEvenWhenOneFieldIsHidden(t *testing.T) {
	for _, test := range []struct {
		name                string
		richFirst, hideRich bool
	}{
		{"hidden editor last", false, true},
		{"hidden editor first", true, true},
		{"hidden textarea first", false, false},
		{"hidden textarea last", true, false},
	} {
		t.Run(test.name, func(t *testing.T) {
			fields := []filament.Component{
				forms.NewTextarea("body").Key("plain").Hidden(!test.hideRich),
				forms.NewRichEditor("body").Key("rich").Hidden(test.hideRich),
			}
			if test.richFirst {
				fields[0], fields[1] = fields[1], fields[0]
			}

			client := newPage(t, forms.NewForm("form").Schema(fields))
			client.Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
				return strings.Contains(err.Error(), `the fields at "body" use different browser state formats; give them separate state paths`)
			})
		})
	}
}

func TestRichEditorsWithDifferentKeysCanShareAStatePath(t *testing.T) {
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewRichEditor("body").Key("main").Default("Draft"),
		forms.NewRichEditor("body").Key("alternate").Hidden(true),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.body", richEditorState(t, "Draft"))
	assertSubmitted(t, submit(client, map[string]any{"body": richEditorState(t, "Edited")}))
	assertJSONEqual(t, received["body"], "<p>Edited</p>")
}

func TestRichEditorRejectsBrowserHTMLBeforeSiblingDefaultsReadIt(t *testing.T) {
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewRichEditor("body"),
		forms.NewTextInput("summary").Default(func(ctx *filament.Context) (string, error) {
			body := ctx.Get("body")
			if _, raw := body.(string); raw {
				t.Error("browser HTML reached the summary default")
			}

			return forms.NewRichContentRenderer(body).ToText(), nil
		}),
	)))
	submit(client, map[string]any{"body": "<p>Draft</p>"}).AssertUnprocessable().AssertInvalid("body")
	assertSubmitted(t, submit(client, map[string]any{"body": richEditorState(t, "Draft")}))
	assertJSONEqual(t, received["summary"], "Draft")
}

func TestRichEditorRejectsMalformedCurrentAndOldValuesBeforeRunningHooks(t *testing.T) {
	var calls int
	client := newRawInputPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRepeater("posts").DefaultItems(0).Schema(filament.NewSchema(
			forms.NewRichEditor("body").AfterStateUpdated(func(ctx *filament.Context) error {
				calls++
				ctx.Set("body", "<p>From the hook</p>")

				return nil
			}),
		)),
	)))
	const path = "posts.first.body"
	state := map[string]any{"posts": []string{"first"}, path: nil}
	request := update(path, state)
	for _, value := range []any{
		"", "<p>HTML</p>", false,
		[]any{},
		map[string]any{"document": nil},
		map[string]any{"document": `{"type":"doc"}`},
		map[string]any{"document": `{"type":"doc","content":null}`},
		map[string]any{"document": `{"type":"paragraph","content":[]}`},
		map[string]any{"document": `{"type":"doc","content":[]} null`},
	} {
		state[path] = value
		client.PostJSON(methodsURL, request).AssertUnprocessable().AssertInvalid(path)
	}
	state[path] = map[string]any{"document": `{"type":"doc","content":[]}`}
	request["old"] = map[string]any{path: "<p>HTML</p>"}
	client.PostJSON(methodsURL, request).AssertUnprocessable().AssertInvalid(path)
	assertJSONEqual(t, calls, 0)

	request["old"] = map[string]any{path: richEditorState(t, "Before")}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("state", map[string]any{path: richEditorState(t, "From the hook")})
	assertJSONEqual(t, calls, 1)
}

func TestRichEditorChecksBrowserValuesWhenASiblingOrHookSwitchesTheFieldType(t *testing.T) {
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewTextInput("format").AfterStateUpdated(func(ctx *filament.Context) error {
			if ctx.String("format") == "replace" {
				ctx.Set("body", "<p>Server</p>")
			}
			ctx.Set("format", "rich")

			return nil
		}),
		schemas.NewSection("Post").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("format") == "rich" {
				return []filament.Component{forms.NewRichEditor("body"), forms.NewRichEditor("notes").Default("Default")}, nil
			}

			return []filament.Component{forms.NewTextInput("body")}, nil
		}),
	)))
	state := map[string]any{"format": "rich", "body": "<p>Draft</p>"}
	submit(client, state).AssertUnprocessable().AssertInvalid("body")
	state["format"] = "plain"
	request := map[string]any{"component": "form", "method": "submit", "updated": []string{"format"}, "state": state}
	client.PostJSON(methodsURL, request).AssertUnprocessable().AssertInvalid("body")

	// An ordinary form discards unknown paths even if a hook later reveals them.
	state["format"] = "replace"
	state["notes"] = "<p>Unknown</p>"
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	assertJSONEqual(t, received["body"], "<p>Server</p>")
	assertJSONEqual(t, received["notes"], "<p>Default</p>")
}

func TestRichEditorChecksRetainedBrowserValuesWhenAHookRevealsTheField(t *testing.T) {
	article := persistedArticle{ID: 1, Title: "Stored"}
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &article, nil
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema(filament.NewSchema(
		forms.NewTextInput("show").Submitted(false),
		forms.NewTextInput("trigger").Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("show", "yes")
			if ctx.String("trigger") == "replace" {
				ctx.Set("title", forms.NewRichContentRenderer("Server").ToArray())
			}

			return nil
		}),
		schemas.NewSection("Post").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("show") != "yes" {
				return nil, nil
			}

			return []filament.Component{forms.NewRichEditor("title")}, nil
		}),
	)))
	state := map[string]any{"show": "no", "trigger": "open", "title": "<p>Browser</p>"}
	client.PostJSON(methodsURL, update("trigger", state)).AssertUnprocessable().AssertInvalid("title")
	state["trigger"] = "replace"
	client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state.title", richEditorState(t, "Server"))
}

func TestRichEditorAndRendererRestoreDefaultsForNilRichContent(t *testing.T) {
	const link = `<p><a href="http://example.com">Site</a></p>`
	content := forms.NewRichContent().JSON(true).LinkProtocols([]string{"https"})
	assertJSONEqual(t, string(content.Renderer(link).RichContent(nil).ToHTML()), link)

	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewRichEditor("body").RichContent(content).RichContent(nil).LoadingPlaceholder("  "),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.loadingPlaceholder", "Loading…")
	assertSubmitted(t, submit(client, map[string]any{"body": richEditorState(t, link)}))
	assertJSONEqual(t, received["body"], link)
}

func TestRichEditorOverridesStorageWithoutChangingSiblingFields(t *testing.T) {
	content := forms.NewRichContent().JSON(true).LinkProtocols([]string{"https"})
	const html = `<p><a href="http://example.com">One</a></p>`
	document := content.Renderer(`<p><a href="https://example.com">Two</a></p>`).ToArray()
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewRichEditor("html").Default(html).JSON(false).LinkProtocols([]string{"http"}).RichContent(content),
		forms.NewRichEditor("document").Default(document).RichContent(content).JSON(false).WithoutJSON().LinkProtocols([]string{}).WithoutLinkProtocols(),
		forms.NewRichEditor("plain").Default("Three").RichContent(content).WithoutRichContent(),
	)))
	state := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, received, map[string]any{"html": html, "document": document, "plain": "<p>Three</p>"})
}

func TestRichEditorEditsLongPostsWithoutExhaustingTheFormInputLimit(t *testing.T) {
	var received map[string]any
	const paragraph = "<p>A <strong>word</strong></p>"
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewRichEditor("body").Default(strings.Repeat(paragraph, 84)).Required(true),
	)))
	response := client.Get(editPage).AssertOK()
	old := response.Prop[map[string]any]("page.schema.0.props.state")
	encoded := response.Prop[string]("page.schema.0.props.state.body.document")
	assertJSONEqual(t, old["body"], map[string]any{"document": encoded})
	assertJSONEqual(t, forms.NewRichContentRenderer(old["body"]).ToText(), strings.Repeat("A word\n", 83)+"A word")

	updated := strings.Replace(encoded, `"A "`, `"B "`, 1)
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "submit", "updated": []string{"body"}, "old": old,
		"state": map[string]any{"body": map[string]any{"document": updated}},
	}))
	assertJSONEqual(t, received["body"], "<p>B <strong>word</strong></p>"+strings.Repeat(paragraph, 83))
}

func TestRichEditorFillsDocumentsAndValidatesVisibleCharactersWithDynamicSettings(t *testing.T) {
	var received map[string]any
	client := newRawInputPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewTextInput("format").Default("json"),
		forms.NewRichEditor("body").Default(func(*filament.Context) (string, error) { return `<p>🙂</p><p>&amp;</p>`, nil }).
			Placeholder(filament.When(filament.State("format").Is("json"), "Post", "Draft")).
			LoadingPlaceholder(func(ctx *filament.Context) (string, error) { return "Loading " + ctx.String("format"), nil }).
			JSON(filament.State("format").Is("json")).
			Length(func(*filament.Context) (int, error) { return 3, nil }).ValidationMessages(map[string]string{"size": "Use three characters."}),
		forms.NewRichEditor("summary").JSON(func(ctx *filament.Context) (bool, error) { return ctx.String("format") != "json", nil }),
	)))
	response := client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.placeholder", "Post").
		AssertProp("page.schema.0.schema.1.props.loadingPlaceholder", "Loading json")
	state := response.Prop[map[string]any]("page.schema.0.props.state")
	assertJSONEqual(t, state["summary"], nil)
	state["summary"] = richEditorState(t, "<p><br></p>")
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, received["body"], forms.NewRichContentRenderer("<p>🙂</p><p>&amp;</p>").ToArray())
	assertJSONEqual(t, received["summary"], nil)
	state["format"] = "html"
	state["summary"] = richEditorState(t, "Note")
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, received["body"], "<p>🙂</p><p>&amp;</p>")
	assertJSONEqual(t, received["summary"], forms.NewRichContentRenderer("Note").ToArray())
	state["body"] = richEditorState(t, "<p>🙂&amp;</p>")
	assertJSONEqual(t, assertErrors(t, submit(client, state), "body")["body"], "Use three characters.")
}

func TestRichEditorPreservesInlineSpacesAndTreatsNonBreakingSpacesAsBlank(t *testing.T) {
	var received map[string]any
	client := newRawInputPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewRichEditor("body").Required(true), forms.NewRichEditor("summary").JSON(true),
	)))
	assertErrors(t, submit(client, map[string]any{"body": richEditorState(t, "<p>&nbsp;</p>")}), "body")
	assertSubmitted(t, submit(client, map[string]any{
		"body":    richEditorState(t, "<p>A  B\t\nC\rD</p>\n  <p> E </p>"),
		"summary": richEditorState(t, "<p>&nbsp;</p>"),
	}))
	assertJSONEqual(t, received, map[string]any{"body": "<p>A  B  C D</p><p> E </p>", "summary": nil})
}

func TestRichEditorInheritsLinkProtocolsOnlyWhenTheCallbackReturnsNil(t *testing.T) {
	content := forms.NewRichContent().LinkProtocols([]string{"https"})
	var received map[string]any
	client := newRawInputPage(t, recordingForm(&received).Schema(filament.NewSchema(
		forms.NewRichEditor("body").RichContent(content).Placeholder("Post").Placeholder("").
			LinkProtocols(func(*filament.Context) ([]string, error) { return nil, nil }),
		forms.NewRichEditor("summary").RichContent(content).LinkProtocols([]string(nil)),
		forms.NewRichEditor("footer").RichContent(content).LinkProtocols(func(*filament.Context) ([]string, error) { return []string{}, nil }),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.placeholder", nil).
		AssertProp("page.schema.0.schema.0.props.linkProtocols", []string{"https"}).
		AssertProp("page.schema.0.schema.1.props.linkProtocols", []string{}).
		AssertProp("page.schema.0.schema.2.props.linkProtocols", []string{})
	const html = `<p><a href="https://example.com">Site</a> <a href="/hours">Hours</a></p>`
	const want = `<p>Site <a href="/hours">Hours</a></p>`
	assertSubmitted(t, submit(client, map[string]any{"body": richEditorState(t, html), "summary": richEditorState(t, html), "footer": richEditorState(t, html)}))
	assertJSONEqual(t, received, map[string]any{"body": html, "summary": want, "footer": want})
}

func TestRichEditorLocalizesSharedDialogsAndBrowserStateErrorsPerRequest(t *testing.T) {
	colors := forms.DefaultTextColors()[:2]
	colors[1].Label = "Graphite"
	colors = append(colors, forms.TextColor{Name: "red", Label: "Red", Color: "#f00"})
	english := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRichEditor("body").TextColors(colors).LoadingPlaceholder(" ").AfterStateUpdated(func(*filament.Context) error { return nil }),
	)))
	arabic := english.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })
	const editor = "page.schema.0.schema.0."
	arabic.Get(editPage).AssertOK().AssertProp(editor+"props.loadingPlaceholder", "جارٍ التحميل…").
		AssertProp(editor+"surfaces.link.props.heading", "رابط").
		AssertProp(editor+"surfaces.grid.props.submitActionLabel", "تطبيق")
	english.Get(editPage).AssertOK().AssertProp(editor+"props.loadingPlaceholder", "Loading…").
		AssertProp(editor+"surfaces.link.props.heading", "Link")

	state := map[string]any{"body": nil}
	prepare := call("form.body", "prepareSurface", map[string]any{"surface": "textColor", "mount": map[string]any{"color": "slate"}}, state)
	const options = "result.schema.0.schema.0.props.options."
	arabic.PostJSON(methodsURL, prepare).AssertOK().AssertJSONPath("result.schema.0.props.state.color", "slate").
		AssertJSONPath(options+"0.label.plain", "إردوازي").AssertJSONPath(options+"0.value", "slate").
		AssertJSONPath(options+"1.label.plain", "Graphite").AssertJSONPath(options+"2.label.plain", "Red")
	english.PostJSON(methodsURL, prepare).AssertOK().AssertJSONPath(options+"0.label.plain", "Slate")
	arabic.PostJSON(methodsURL, call("form.body", "prepareSurface", map[string]any{"surface": "grid"}, state)).AssertOK().
		AssertJSONPath(options+"0.label", "عمودان").AssertJSONPath(options+"0.value", "two").
		AssertJSONPath("result.schema.0.props.state.fromBreakpoint", "lg")

	arguments := map[string]any{
		"surface": "link", "key": "link",
		"request": call("link", "submit", map[string]any{}, map[string]any{"url": "invalid link"}),
	}
	arabic.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().
		AssertJSONPath("result.errors.url", "أدخل رابطًا صالحًا.")
	invalid := map[string]any{"body": "not a document"}
	old := update("body", state)
	old["old"] = invalid
	for _, request := range []map[string]any{update("body", invalid), old} {
		arabic.PostJSON(methodsURL, request).AssertUnprocessable().AssertJSONPath("errors.body.0", "يجب أن تكون قيمة المحرر مستندًا.")
		english.PostJSON(methodsURL, request).AssertUnprocessable().AssertJSONPath("errors.body.0", "The editor value must be a document.")
	}
}

func TestRichEditorLinkDialogUsesTheOwnerProtocolCallback(t *testing.T) {
	client := newRawInputPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("protocol").Default("https"),
		forms.NewRichEditor("body").LinkProtocols(func(ctx *filament.Context) ([]string, error) {
			return []string{ctx.String("protocol"), "javascript"}, nil
		}).LoadingPlaceholder("Custom").WithoutLoadingPlaceholder(),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.linkProtocols", []string{"https"}).
		AssertProp("page.schema.0.schema.1.props.loadingPlaceholder", "Loading…")
	state := map[string]any{"protocol": "https", "body": nil}
	arguments := map[string]any{
		"surface": "link", "key": "link",
		"request": call("link", "submit", map[string]any{}, map[string]any{"url": "mailto:editor@example.com", "shouldOpenInNewTab": true, "extra": "ignored"}),
	}
	client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().
		AssertJSONPath("result.errors.url", "Enter a valid link.")
	state["protocol"] = "mailto"
	client.PostJSON(methodsURL, call("form.body", "applySurface", arguments, state)).AssertOK().
		AssertJSONPath("result.result", map[string]any{"url": "mailto:editor@example.com", "shouldOpenInNewTab": true})
}
