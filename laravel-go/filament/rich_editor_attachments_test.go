package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/lang"
	"go.laravel.com/webtest"
)

func richImageUpload() *filament.Upload {
	return filament.NewUpload("images").Directory("images").AcceptedFileTypes("image/png", "text/plain").
		ScopeUsing(func(ctx *filament.Context) (string, error) { return ctx.Request().URL.Query().Get("member"), nil }).
		ResolveExistingUsing(func(ctx *filament.Context, reference string) (string, error) {
			if ctx.UploadScope() == "1" && reference == "7" {
				return "images/photo.png", nil
			}

			return "", nil
		}).
		PreviewURLUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
			return "/preview/" + file.Reference, nil
		})
}

type photoReference struct {
	filament.FieldBase[*photoReference]
	policy *filament.Upload
	stored string
}

var _ filament.Field = (*photoReference)(nil)

func (p *photoReference) UploadPolicy() *filament.Upload {
	return p.policy.ForAttachments(func(ctx *filament.Context) (bool, error) {
		return ctx.Request().URL.Query().Get("editOnly") == "", nil
	})
}

func (p *photoReference) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return p.UploadPolicy().TransferSettings(), nil
}

func (p *photoReference) ValidateState(ctx *filament.Context, value any, _ filament.ResolvedField) (string, error) {
	reference, _ := value.(string)
	_, _, err := ctx.CurrentUpload().Inspect(reference, false)
	if err != nil {
		return "Invalid photo.", nil
	}

	return "", nil
}

func (p *photoReference) SaveFileAttachments(ctx *filament.Context, value any) (any, error) {
	return ctx.CurrentUpload().StoreNewUsing(value.(string), func(ctx *filament.Context, reference string) (string, error) {
		path, err := ctx.CurrentUpload().Store(reference)
		p.stored = path

		return "7", err
	})
}

func TestRichContentAttachmentHooksWorkForAnIndependentCustomField(t *testing.T) {
	var submitted map[string]any
	photo := &photoReference{policy: richImageUpload()}
	photo.FieldBase = filament.NewFieldBase(photo, "photo-reference", "body")
	photo.SubmitUsing(func(_ *filament.Context, value any) (any, error) { return "photo:" + value.(string), nil })
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		photo,
		actions.NewAction("preview").ValidateParentForm(true).Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return ctx.ParentData()["body"], nil
		})),
	}), actions.NewAction("draft").Schema([]filament.Component{photo}).Action(filament.NewWriteMethod(func(_ *filament.Context, data map[string]string) (string, error) {
		return data["body"], nil
	})))
	const target = methodsURL + "?member=1"
	image := webtest.FakeImage("file", "photo.png", 8, 8)
	file := uploadFile(client, target, "form.body", image).AssertCreated().JSON[filament.UploadFile]()
	state := map[string]any{"body": file.Reference}
	client.PostJSON(target+"&editOnly=1", call("form.preview", "action", map[string]any{}, state)).AssertOK().AssertJSONPath("errors.body", "Invalid photo.")
	client.PostJSON(target, call("form.preview", "action", map[string]any{}, state)).AssertOK().AssertJSONPath("result", "photo:"+file.Reference)
	if photo.stored != "" || submitted != nil {
		t.Fatal("parent validation stored or submitted the photo")
	}
	assertSubmitted(t, client.PostJSON(target, call("form", "submit", nil, state)))
	assertJSONEqual(t, submitted, map[string]any{"body": "photo:7"})
	client.Disk("local").AssertContents(photo.stored, string(image.Content))

	if err := client.Disk("local").Put(client.Context(), "images/photo.png", image.Content); err != nil {
		t.Fatal(err)
	}
	apply := call("draft", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state)}, nil)
	client.PostJSON(target, apply).AssertOK().AssertJSONPath("result.errors.body", "Invalid photo.")
	state["body"] = "7"
	client.PostJSON(target, apply).AssertOK().AssertJSONPath("result.result", "photo:7")
	client.PostJSON(methodsURL+"?member=2", apply).AssertOK().AssertJSONPath("result.errors.body", "Invalid photo.")
}

func TestRichEditorSavesEachTemporaryImageOnceAfterValidation(t *testing.T) {
	for _, format := range []string{"html", "json"} {
		t.Run(format, func(t *testing.T) {
			var received map[string]any
			var saved []string
			policy := richImageUpload()
			enabled := true
			client := newPage(t, recordingForm(&received).Schema([]filament.Component{
				forms.NewRichEditor("body").RichContent(forms.NewRichContent().Upload(policy)).JSON(format == "json").Required(true).
					FileAttachments(func(*filament.Context) (bool, error) { return enabled, nil }).
					SaveUploadedFileAttachmentUsing(func(ctx *filament.Context, reference string) (string, error) {
						stored, err := ctx.CurrentUpload().Store(reference)
						saved = append(saved, stored)

						return "7", err
					}),
				forms.NewTextInput("title").Required(true),
				actions.NewAction("check").ValidateParentForm(true).Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })),
			}))
			const target = methodsURL + "?member=1"
			client.Get(target).AssertOK().AssertProp("page.schema.0.schema.0.props.toolbarButtons.4", []string{"table", "attachFiles"}).
				AssertProp("page.schema.0.schema.0.props.fileAttachments.acceptedFileTypes", []string{"image/png"})
			assertJSONEqual(t, policy.TransferSettings().AcceptedFileTypes, []string{"image/png", "text/plain"})
			uploadFile(client, target, "form.body", webtest.File{Field: "file", Name: "tree.png", Content: []byte("Not an image")}).AssertUnprocessable()
			image := webtest.FakeImage("file", "tree.png", 8, 8)
			file := uploadFile(client, target, "form.body", image).AssertCreated().JSON[filament.UploadFile]()
			node := map[string]any{"type": "image", "attrs": map[string]any{"id": file.Reference, "alt": "Tree", "width": 310, "src": "/fake"}}
			text := "Oak\t" + file.Reference
			paragraph := map[string]any{"type": "paragraph", "content": []any{map[string]any{"type": "text", "text": text}}}
			document, err := json.Marshal(map[string]any{"type": "doc", "content": []any{node, paragraph, map[string]any{"type": "blockquote", "content": []any{node}}}})
			if err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"body": map[string]any{"document": string(document)}}
			request := call("form", "submit", nil, state)
			assertErrors(t, client.PostJSON(target, request), "title")
			state["title"] = "Forest"
			assertErrors(t, client.PostJSON(methodsURL+"?member=2", request), "body")
			enabled = false
			assertErrors(t, client.PostJSON(target, request), "body")
			enabled = true
			client.PostJSON(target, call("form.check", "action", map[string]any{}, state)).AssertOK().AssertJSONPath("errors", map[string]any{})
			if len(saved) != 0 || received != nil {
				t.Fatalf("saved %v and submitted %v before the form was valid and submitted", saved, received)
			}
			assertSubmitted(t, client.PostJSON(target, request))
			if len(saved) != 1 {
				t.Fatalf("got %d saved files, want 1", len(saved))
			}
			client.Disk("local").AssertContents(saved[0], string(image.Content))
			if format == "json" {
				stored := map[string]any{"type": "paragraph", "content": []any{map[string]any{"type": "image", "attrs": map[string]any{"id": "7", "alt": "Tree", "width": 310}}}}
				assertJSONEqual(t, received["body"], map[string]any{"type": "doc", "content": []any{stored, paragraph, map[string]any{"type": "blockquote", "content": []any{stored}}}})
			} else {
				const stored = `<p><img data-id="7" alt="Tree" width="310"></p>`
				assertJSONEqual(t, received["body"], stored+"<p>"+text+"</p><blockquote>"+stored+"</blockquote>")
			}
		})
	}
}

func TestRichEditorValidatesAndStoresImagesAtTheDocumentDepthLimit(t *testing.T) {
	var received map[string]any
	var saved []string
	var path string
	policy := richImageUpload().ResolveExistingUsing(func(ctx *filament.Context, reference string) (string, error) {
		if ctx.UploadScope() == "1" && reference == `a&"b` {
			return path, nil
		}

		return "", nil
	}).PreviewURLUsing(func(*filament.Context, filament.UploadFile) (string, error) { return "/tree.png", nil })
	content := forms.NewRichContent().Upload(policy)
	client := newPage(t, recordingForm(&received).Schema([]filament.Component{
		forms.NewRichEditor("body").RichContent(content).SaveUploadedFileAttachmentUsing(func(ctx *filament.Context, reference string) (string, error) {
			saved = append(saved, reference)
			var err error
			path, err = ctx.CurrentUpload().Store(reference)

			return `a&"b`, err
		}),
	}), infolists.NewTextEntry("saved").RichContent(content).State(func(*filament.Context) (any, error) {
		return received["body"], nil
	}))
	const target = methodsURL + "?member=1"
	file := uploadFile(client, target, "form.body", webtest.FakeImage("file", "tree.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	// The image is the 100th document level. HTML adds a `tbody` wrapper to the table.
	document := `{"type":"image","attrs":{"id":"` + file.Reference + `"}}`
	for _, kind := range []string{"paragraph", "tableCell", "tableRow", "table"} {
		document = `{"type":"` + kind + `","content":[` + document + `]}`
	}
	document = `{"type":"doc","content":[` + strings.Repeat(`{"type":"blockquote","content":[`, 95) + document + strings.Repeat(`]}`, 96)
	request := call("form", "submit", nil, map[string]any{"body": map[string]any{"document": document}})
	assertErrors(t, client.PostJSON(methodsURL+"?member=2", request), "body")
	assertSubmitted(t, client.PostJSON(target, request))
	assertJSONEqual(t, saved, []string{file.Reference})
	start := strings.Repeat("<blockquote>", 95) + "<table><tbody><tr><td><p>"
	end := "</p></td></tr></tbody></table>" + strings.Repeat("</blockquote>", 95)
	assertJSONEqual(t, received["body"], start+`<img data-id="a&amp;&quot;b" alt="">`+end)
	reopened, err := forms.NewRichEditor("body").SubmittedState(nil, received["body"])
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, reopened, received["body"])
	client.Get(editPage+"?member=1").AssertOK().AssertProp("page.schema.1.props.items.0.text", map[string]any{
		"html": start + `<img src="/tree.png" alt="">` + end, "plain": "",
	})
}

func TestRichEditorSeparatesEditingExistingImagesFromEnablingNewUploads(t *testing.T) {
	policy := richImageUpload()
	save := func(*filament.Context, string) (string, error) { return "7", nil }
	checks := 0
	client := newPage(t, forms.NewForm("post").Schema([]filament.Component{
		forms.NewRichEditor("existing").RichContent(forms.NewRichContent().Upload(policy)).SaveUploadedFileAttachmentUsing(save).WithoutSaveUploadedFileAttachmentUsing(),
		forms.NewRichEditor("dynamic").Upload(policy).SaveUploadedFileAttachmentUsing(save).FileAttachments(func(*filament.Context) (bool, error) {
			checks++

			return false, nil
		}),
		forms.NewRichEditor("custom").Upload(policy).SaveUploadedFileAttachmentUsing(save).FileAttachments(false).ToolbarButtons([]string{"attachFiles"}),
		forms.NewRichEditor("reset").Upload(policy).SaveUploadedFileAttachmentUsing(save).FileAttachments(false).WithoutFileAttachments().UploadingFileMessage("Sending…"),
		forms.NewRichEditor("plain").RichContent(forms.NewRichContent().Upload(policy).WithoutUpload()).Upload(policy).WithoutUpload(),
		forms.NewRichEditor("paste").Upload(policy).SaveUploadedFileAttachmentUsing(save).FileAttachments(true).ToolbarButtons([]string{"bold"}),
	}))
	const editor = "page.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp(editor+"0.props.toolbarButtons.4", []string{"table", "attachFiles"}).AssertProp(editor+"0.props.fileAttachments.enabled", false).
		AssertProp(editor+"1.props.toolbarButtons.4", []string{"table"}).AssertProp(editor+"1.props.fileAttachments.enabled", false).
		AssertProp(editor+"2.props.toolbarButtons.0", []string{"attachFiles"}).AssertProp(editor+"2.props.fileAttachments.enabled", false).
		AssertProp(editor+"3.props.toolbarButtons.4", []string{"table", "attachFiles"}).AssertProp(editor+"3.props.fileAttachments.enabled", true).
		AssertProp(editor+"3.props.fileAttachments.uploadingFileMessage", "Sending…").
		AssertProp(editor+"4.props.toolbarButtons.4", []string{"table"}).AssertPropMissing(editor+"4.props.fileAttachments").
		AssertProp(editor+"5.props.toolbarButtons.0", []string{"bold"}).AssertProp(editor+"5.props.fileAttachments.enabled", true)
	assertJSONEqual(t, checks, 1)
}

func TestRichEditorChecksFilledImagesForEveryReaderAndSubmissionWithUploadsDisabled(t *testing.T) {
	const stored = `<img data-id="7" src="/forged" alt="Forest">`
	content := forms.NewRichContent().Upload(richImageUpload())
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema([]filament.Component{
		forms.NewRichEditor("body").RichContent(content).Default(stored).FileAttachments(false).
			SaveUploadedFileAttachmentUsing(func(*filament.Context, string) (string, error) {
				return "", errors.New("an existing image was saved twice")
			}),
	}), infolists.NewTextEntry("saved").RichContent(content).State(stored))
	image := webtest.FakeImage("file", "photo.png", 8, 8)
	if err := client.Disk("local").Put(client.Context(), "images/photo.png", image.Content); err != nil {
		t.Fatal(err)
	}
	const target = methodsURL + "?member=1"
	const denied = methodsURL + "?member=2"
	const editor = "page.schema.0.schema.0."
	const text = "page.schema.1.props.items.0.text"
	state := client.Get(target).AssertOK().AssertProp(editor+"props.fileAttachments.enabled", false).
		AssertProp(editor+"props.toolbarButtons.4", []string{"table"}).
		AssertPropMissing(editor+"props.fileAttachments.previews").
		AssertProp(text, map[string]any{"html": `<p><img src="/preview/7" alt="Forest"></p>`, "plain": ""}).
		Prop[map[string]any]("page.schema.0.props.state")
	assertJSONEqual(t, state["body"], richEditorState(t, `<img data-id="7" alt="Forest">`))
	uploadFile(client, target, "form.body", image).AssertForbidden()
	metadata(client, target, "form.body", "7").AssertOK().AssertJSONPath("previewUrl", "/preview/7")
	metadata(client, target, "form.body", "images/photo.png").AssertNotFound()
	request := call("form", "submit", nil, state)
	assertSubmitted(t, client.PostJSON(target, request))
	assertJSONEqual(t, received["body"], `<p><img data-id="7" alt="Forest"></p>`)
	client.Get(denied).AssertOK().AssertProp(text, map[string]any{"html": "<p>Forest</p>", "plain": "Forest"})
	metadata(client, denied, "form.body", "7").AssertNotFound()
	assertErrors(t, client.PostJSON(denied, request), "body")
	assertErrors(t, client.PostJSON(methodsURL, request), "body")
	arabic := client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })
	arabic.Get(target).AssertOK().AssertProp(editor+"surfaces.attachFiles.props.heading", "تعديل الصورة").
		AssertProp(editor+"props.fileAttachments.uploadingFileMessage", "جارٍ رفع الملف...")
	arabic.PostJSON(denied, request).AssertOK().AssertJSONPath("errors.body", "إحدى الصور غير متاحة. احذفها أو استبدلها ثم حاول مرة أخرى.")
	prepare := call("form.body", "prepareSurface", map[string]any{"surface": "attachFiles", "mount": map[string]any{"alt": "Forest"}}, state)
	arabic.PostJSON(target, prepare).AssertOK().AssertJSONPath("result.schema.0.props.state.alt", "Forest").
		AssertJSONPath("result.schema.0.schema.0.props.label", "النص البديل")
}

func TestRichEditorImageActionChecksPixelWidthInTheParentFieldContext(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("layout"),
		forms.NewRichEditor("body").Upload(richImageUpload()).ResizableImages(func(ctx *filament.Context) (bool, error) {
			return ctx.String("layout") == "flexible", nil
		}),
	}))
	state := map[string]any{"body": nil, "layout": "flexible"}
	prepare := call("form.body", "prepareSurface", map[string]any{"surface": "attachFiles", "mount": map[string]any{"alt": "Oak", "width": 315}}, state)
	client.PostJSON(methodsURL, prepare).AssertOK().AssertJSONPath("result.schema.0.props.state", map[string]any{"alt": "Oak", "width": 315}).
		AssertJSONPath("result.schema.0.schema.1.props.label", "Width (pixels)")
	arabic := client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })
	arabic.PostJSON(methodsURL, prepare).AssertOK().AssertJSONPath("result.schema.0.schema.1.props.label", "العرض بالبكسل")
	draft := map[string]any{"alt": "Tree"}
	apply := call("form.body", "applySurface", map[string]any{"surface": "attachFiles", "key": "attachFiles", "request": call("attachFiles", "submit", map[string]any{}, draft)}, state)
	for _, width := range []any{1, 10000, nil} {
		draft["width"] = width
		client.PostJSON(methodsURL, apply).AssertOK().AssertJSONPath("result.result", draft)
	}
	for _, width := range []any{0, 10001, 1.5} {
		draft["width"] = width
		client.PostJSON(methodsURL, apply).AssertOK().AssertJSONPathWhere("result.errors.width", func(message string) bool { return message != "" })
	}
	state["layout"] = "fixed"
	client.PostJSON(methodsURL, prepare).AssertOK().AssertJSONPath("result.schema.0.schema.1.hidden", true).AssertJSONMissingPath("result.schema.0.props.state.width")
	client.PostJSON(methodsURL, apply).AssertOK().AssertJSONPath("result.result", map[string]any{"alt": "Tree"})
}

func TestRichEditorResolvesOnlyDistinctPermanentImagePreviewsInModalDrafts(t *testing.T) {
	var reads []string
	policy := richImageUpload().ResolveExistingUsing(func(ctx *filament.Context, reference string) (string, error) {
		reads = append(reads, reference)
		if ctx.UploadScope() == "1" && reference == "7" {
			return "images/photo.png", nil
		}

		return "", nil
	})
	content := forms.NewRichContent().MergeTags([]forms.MergeTagValue{
		forms.NewMergeTagValue("name", func() string { panic("a modal draft must not render merge tags") }),
	})
	client := newPage(t, actions.NewAction("draft").Schema([]filament.Component{
		forms.NewRichEditor("body").RichContent(content).Upload(policy).
			Default(`<span data-type="mergeTag" data-id="name"></span><img data-id="7"><blockquote><img data-id="7"></blockquote><img data-id="8"><img data-id="8"><img data-id="tmp:expired">`).
			SaveUploadedFileAttachmentUsing(func(*filament.Context, string) (string, error) { return "7", nil }).
			FileAttachments(func(*filament.Context) (bool, error) { return false, errors.New("a modal cannot upload") }),
	}).Action(filament.NewWriteMethod(func(_ *filament.Context, data map[string]string) (string, error) {
		return data["body"], nil
	})))
	if err := client.Disk("local").Put(client.Context(), "images/photo.png", webtest.FakeImage("file", "photo.png", 8, 8).Content); err != nil {
		t.Fatal(err)
	}
	const previews = "result.schema.0.schema.0.props.fileAttachments.previews"
	prepare := call("draft", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.PostJSON(methodsURL+"?member=1", prepare).AssertOK().AssertJSONPath(previews, map[string]string{"7": "/preview/7"}).
		AssertJSONPath("result.schema.0.schema.0.props.fileAttachments.enabled", false).
		AssertJSONPath("result.schema.0.schema.0.props.toolbarButtons.4", []string{"table", "attachFiles", "mergeTags"})
	assertJSONEqual(t, reads, []string{"7", "8"})
	client.PostJSON(methodsURL+"?member=2", prepare).AssertOK().AssertJSONMissingPath(previews)
	const image = `<p><img data-id="7" alt="Updated"></p>`
	state := map[string]any{"body": richEditorState(t, image)}
	apply := call("draft", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state)}, nil)
	client.PostJSON(methodsURL+"?member=1", apply).AssertOK().AssertJSONPath("result.result", image)
	client.PostJSON(methodsURL+"?member=2", apply).AssertOK().AssertJSONStructure(map[string]any{"result": map[string]any{"errors": []any{"body"}}})
	state["body"] = richEditorState(t, `<img data-id="tmp:expired">`)
	client.PostJSON(methodsURL+"?member=1", apply).AssertOK().AssertJSONStructure(map[string]any{"result": map[string]any{"errors": []any{"body"}}})
}

func TestRichContentKeepsOnlyValidInlineImagesAndEscapesAlternativeText(t *testing.T) {
	const input = `<div><img data-id="0" src="/untrusted" style="width: 90px"><blockquote><img data-id="a&amp;b" alt="&lt;Map&gt; &amp; &quot;key&quot;" width="640" height="480" onerror="attack()"></blockquote></div>`
	const stored = `<p><img data-id="0" alt=""></p><blockquote><p><img data-id="a&amp;b" alt="&lt;Map&gt; &amp; &quot;key&quot;" width="640"></p></blockquote>`
	renderer := forms.NewRichContentRenderer(input)
	document := renderer.ToArray()
	assertJSONEqual(t, document, map[string]any{"type": "doc", "content": []any{
		map[string]any{"type": "paragraph", "content": []any{map[string]any{"type": "image", "attrs": map[string]any{"id": "0", "alt": ""}}}},
		map[string]any{"type": "blockquote", "content": []any{map[string]any{"type": "paragraph", "content": []any{
			map[string]any{"type": "image", "attrs": map[string]any{"id": "a&b", "alt": `<Map> & "key"`, "width": 640}},
		}}}},
	}})
	first := document["content"].([]any)[0].(map[string]any)["content"].([]any)[0].(map[string]any)
	first["content"] = []any{map[string]any{"type": "text", "text": "hidden"}}
	first["attrs"] = map[string]any{"id": "0", "src": "/fake", "path": "stored.png", "style": "width: 90px"}
	editor := forms.NewRichEditor("body")
	for _, value := range []any{input, stored, document, richEditorState(t, input)} {
		got, err := editor.SubmittedState(nil, value)
		if err != nil {
			t.Fatal(err)
		}
		assertJSONEqual(t, got, stored)
		assertJSONEqual(t, renderer.Content(value).ToText(), "\n<Map> & \"key\"")
		assertJSONEqual(t, string(renderer.ToHTML()), `<p></p><blockquote><p>&lt;Map&gt; &amp; &quot;key&quot;</p></blockquote>`)
	}
	for _, id := range []any{nil, 1, false, []string{}, "", " ", " photo", "photo\u00a0", "photo\n", "ph\x00oto", "ph\xffoto", "ph\ufeffoto"} {
		first["attrs"] = map[string]any{"id": id, "alt": "untrusted"}
		assertJSONEqual(t, renderer.Content(map[string]any{"type": "doc", "content": []any{first}}).ToArray()["content"], []any{})
	}
	assertJSONEqual(t, string(renderer.Content(`A<img src="/photo">B<ul><img data-id=""></ul><img data-id="ph&#0;oto"><img data-id="a&#10;">`).ToHTML()), "<p>AB</p>")
	const marked = `<p>Oak <a href="/trees"><img data-id="7" alt="Tree"></a> forest</p>`
	assertJSONEqual(t, renderer.Content(marked).ToText(), "Oak Tree forest")
	assertJSONEqual(t, string(renderer.ToHTML()), `<p>Oak <a href="/trees">Tree</a> forest</p>`)
	inline, err := editor.SubmittedState(nil, renderer.ToArray())
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, inline, marked)
	assertJSONEqual(t, string(renderer.Content(`<p><a href="javascript:attack()"><img data-id="7" alt="Tree"></a></p><pre><img data-id="7" alt="Tree">code</pre>`).ToHTML()), `<p>Tree</p><pre><code>code</code></pre>`)
	alt := strings.Repeat("🌼", 1000)
	assertJSONEqual(t, renderer.Content(`<img data-id="a" alt="`+alt+`extra" width="1"><img data-id="b" width="10000"><img data-id="c" width="10px">`).ToText(), alt)
	for _, width := range []any{0, -1, 10001, 1.5, "20", []string{"100"}, "100;position:fixed"} {
		first["attrs"] = map[string]any{"id": "a", "alt": []string{"bad"}, "width": width}
		got := renderer.Content(map[string]any{"type": "doc", "content": []any{first}}).ToArray()["content"].([]any)[0]
		assertJSONEqual(t, got, map[string]any{"type": "paragraph", "content": []any{map[string]any{"type": "image", "attrs": map[string]any{"id": "a", "alt": ""}}}})
	}
}

func TestRichContentResolvesOnlySafePreviewsAfterNodeProcessorsAndPropagatesStorageErrors(t *testing.T) {
	var preview string
	var failure error
	policy := richImageUpload().PreviewURLUsing(func(*filament.Context, filament.UploadFile) (string, error) {
		return preview, failure
	})
	content := forms.NewRichContent().Upload(policy).LinkProtocols([]string{"mailto"}).Plugins([]forms.RichContentPlugin{citationPlugin{}})
	renderer := content.Renderer(map[string]any{"type": "doc", "content": []any{
		map[string]any{"type": "raw"},
		map[string]any{"type": "image", "attrs": map[string]any{"id": "original"}},
	}}).ProcessNodesUsing(func(node map[string]any) {
		if node["type"] == "image" {
			node["attrs"] = map[string]any{"id": "7", "alt": "<photo>", "src": "/forged", "width": 40}
		}
	})
	const fallback = `Keep<p>&lt;photo&gt;</p>`
	assertJSONEqual(t, string(renderer.ToHTML()), fallback)
	client := newPage(t, schemas.NewText(func(ctx *filament.Context) (string, error) {
		markup, err := renderer.ToHTMLWithContext(ctx)

		return string(markup), err
	}))
	if err := client.Disk("local").Put(client.Context(), "images/photo.png", webtest.FakeImage("file", "photo.png", 8, 8).Content); err != nil {
		t.Fatal(err)
	}
	const target = editPage + "?member=1"
	const output = "page.schema.0.props.content"
	for _, url := range []string{"", "//example.test", `/\example.test`, "javascript:attack()", "java\tscript:x", "data:image/png;base64,A", "mailto:me", "https:///bad"} {
		preview = url
		client.Get(target).AssertOK().AssertProp(output, fallback)
	}
	for _, url := range []string{"/private?x=1&y=2", "photos/1", "https://example.test/photo", "http://example.test/photo"} {
		preview = url
		client.Get(target).AssertOK().AssertProp(output, `Keep<p><img src="`+strings.ReplaceAll(url, "&", "&amp;")+`" alt="&lt;photo&gt;" width="40"></p>`)
	}
	failure = errors.New("storage is unavailable")
	client.Get(target).AssertInternalServerError()
}
