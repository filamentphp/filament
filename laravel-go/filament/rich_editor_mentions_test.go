package filament_test

import (
	"context"
	"encoding/json"
	"slices"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/lang"
)

func richEditorMentionsPage() *filament.Page {
	people := []forms.MentionItem{{ID: "01", Label: "Ada"}, {ID: "0", Label: "Lin"}}
	content := forms.NewRichContent().JSON(true).
		MergeTags([]forms.MergeTagValue{forms.NewMergeTagValue("name", func() string { return "A & B" })}).
		MergeTagLabels([]forms.MergeTag{{ID: "name", Label: "Customer"}}).
		Mentions([]*forms.MentionProvider{
			forms.NewMentionProvider("@").
				GetSearchResultsUsing(func(_ *filament.Context, search string) ([]forms.MentionItem, error) {
					return slices.DeleteFunc(slices.Clone(people), func(item forms.MentionItem) bool {
						return !strings.Contains(item.Label, search)
					}), nil
				}).
				GetLabelsUsing(func(_ *filament.Context, ids []string) (map[string]string, error) {
					labels := map[string]string{}
					for _, item := range people {
						if slices.Contains(ids, item.ID) {
							labels[item.ID] = item.Label
						}
					}

					return labels, nil
				}).
				URL(func(_ *filament.Context, id, label string) (string, error) { return "/people/" + id, nil }),
			forms.NewMentionProvider("#").Items([]forms.MentionItem{{ID: "0", Label: "News"}}),
		})

	return filament.NewPage("rich-editor-mentions").Content([]filament.Component{
		recordingConformanceFormWithFill("post", map[string]any{}, forms.NewRichEditor("body").RichContent(content).ActivePanel("mergeTags")),
		infolists.NewTextEntry("preview").RichContent(content).State(`<p><span data-type="mergeTag" data-id="name">Fake</span> <a data-type="mention" data-id="01" data-char="@" href="/fake">Fake</a></p>`),
	})
}

func TestRichEditorSendsOrderedOptionsAndLocalizedMessagesButNotReplacements(t *testing.T) {
	people := forms.NewMentionProvider("@").Items(func(*filament.Context) ([]forms.MentionItem, error) {
		return []forms.MentionItem{{ID: "8", Label: "Ali"}, {ID: "0", Label: "Ada"}, {ID: "00", Label: "Salma"}}, nil
	}).ExtraAttributes(func(*filament.Context) (map[string]string, error) {
		return map[string]string{"data-provider": "people", "aria-label": "User", "data-id": "forged", "onclick": "alert(1)", "style": "display:none", "data-x onfocus": "attack"}, nil
	}).NoItemsMessage("No users").NoSearchResultsMessage("No matches").SearchPrompt("Find someone").SearchingMessage("Looking…")
	content := forms.NewRichContent().Mentions([]*forms.MentionProvider{people}).
		MergeTags([]forms.MergeTagValue{forms.NewMergeTagValue("name", "Private value")}).MergeTagLabels([]forms.MergeTag{{ID: "name", Label: "Customer"}})
	client := newPage(t, forms.NewForm("post").Schema(filament.NewSchema(
		forms.NewTextInput("format").Default("email"),
		forms.NewRichEditor("body").RichContent(content).Mentions([]*forms.MentionProvider{}).WithoutMentions().MergeTags([]forms.MergeTag{}).WithoutMergeTags().ActivePanel("mergeTags").StickyPanels(true),
		forms.NewRichEditor("local").RichContent(content).
			MergeTags(func(ctx *filament.Context) ([]forms.MergeTag, error) {
				return []forms.MergeTag{{ID: "today"}, {ID: "subject", Label: ctx.String("format")}}, nil
			}).NoMergeTagSearchResultsMessage(func(*filament.Context) (filament.HTMLString, error) { return "<b>No local tags</b>", nil }).
			Mentions([]*forms.MentionProvider{forms.NewMentionProvider("#").SearchPrompt("Search").WithoutSearchPrompt()}),
		forms.NewRichEditor("disabled").Mentions([]*forms.MentionProvider{}).MergeTags([]forms.MergeTag{}).RichContent(content),
	)))
	const path = "page.schema.0.schema."
	page := client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).Get(editPage).AssertOK()
	page.AssertProp(path+"1.props.mentions.0", map[string]any{
		"triggerCharacter": "@", "isSearchable": false,
		"items":            []any{map[string]any{"id": "8", "label": "Ali"}, map[string]any{"id": "0", "label": "Ada"}, map[string]any{"id": "00", "label": "Salma"}},
		"extraAttributes":  map[string]any{"data-provider": "people", "aria-label": "User"},
		"noOptionsMessage": "No users", "noSearchResultsMessage": "No matches", "searchPrompt": "Find someone", "searchingMessage": "Looking…",
	}).AssertProp(path+"1.props.mergeTags", []any{map[string]any{"id": "name", "label": "Customer"}}).
		AssertProp(path+"1.props.toolbarButtons.4", []any{"table", "mergeTags"}).AssertProp(path+"1.props.activePanel", "mergeTags").AssertProp(path+"1.props.stickyPanels", true).
		AssertProp(path+"1.props.noMergeTagSearchResultsMessage", "لا توجد حقول دمج تتطابق مع بحثك.").
		AssertProp(path+"2.props.mergeTags", []any{map[string]any{"id": "today", "label": "today"}, map[string]any{"id": "subject", "label": "email"}}).
		AssertProp(path+"2.props.noMergeTagSearchResultsMessage", map[string]any{"html": "<b>No local tags</b>", "plain": "No local tags"}).
		AssertProp(path+"2.props.mentions.0.triggerCharacter", "#").AssertProp(path+"2.props.mentions.0.searchPrompt", "ابدأ بالكتابة للبحث").
		AssertPropMissing(path+"3.props.mentions").AssertPropMissing(path+"3.props.mergeTags").AssertPropMissing(path+"3.props.activePanel").AssertProp(path+"3.props.toolbarButtons.4", []any{"table"})
	search := map[string]any{"triggerCharacter": "@", "search": "aLI"}
	client.PostJSON(methodsURL, call("post.disabled", "getMentionSearchResultsForJs", search, nil)).AssertNotFound()
	client.PostJSON(methodsURL, call("post.body", "getMentionSearchResultsForJs", search, nil)).AssertOK().AssertJSONPath("result", []any{map[string]any{"id": "8", "label": "Ali"}})
}

func TestRichEditorAdvertisesDynamicLabelsIndependentlyOfSearch(t *testing.T) {
	editor := forms.NewRichEditor("body").Mentions([]*forms.MentionProvider{
		forms.NewMentionProvider("@").GetLabelsUsing(func(*filament.Context, []string) (map[string]string, error) { panic("unexpected labels") }),
		forms.NewMentionProvider("#").GetSearchResultsUsing(func(*filament.Context, string) ([]forms.MentionItem, error) { panic("unexpected search") }),
	})
	client := newPage(t, forms.NewForm("post").Schema(filament.NewSchema(editor)))
	const path = "page.schema.0.schema.0.props.mentions."
	client.Get(editPage).AssertOK().AssertProp(path+"0.isSearchable", false).AssertProp(path+"0.hasDynamicLabels", true).
		AssertProp(path+"1.isSearchable", true).AssertPropMissing(path + "1.hasDynamicLabels")
}

func TestRichEditorRechecksExactTriggersAndReauthorizesMentionsOnSubmit(t *testing.T) {
	var reads [][]string
	allowed := true
	people := forms.NewMentionProvider("@@").GetSearchResultsUsing(func(_ *filament.Context, search string) ([]forms.MentionItem, error) {
		return []forms.MentionItem{{ID: "22", Label: search + " Smith"}, {ID: "1", Label: search + " Adams"}}, nil
	}).GetLabelsUsing(func(_ *filament.Context, ids []string) (map[string]string, error) {
		reads = append(reads, ids)
		if !allowed {
			return nil, nil
		}

		return map[string]string{"0": "Zero", "00": "Double zero", "22": "Other"}, nil
	})
	content := forms.NewRichContent().Mentions([]*forms.MentionProvider{people, forms.NewMentionProvider("#").Items([]forms.MentionItem{{ID: "0", Label: "Issue"}})})
	editor := forms.NewRichEditor("body").RichContent(content).Mentions(func(ctx *filament.Context) ([]*forms.MentionProvider, error) {
		if ctx.String("mode") == "public" {
			return nil, nil
		}

		return []*forms.MentionProvider{}, nil
	})
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(forms.NewTextInput("mode"), editor)))
	state := map[string]any{"mode": "public", "body": nil}
	search := map[string]any{"triggerCharacter": "@@", "search": "Ada"}
	client.PostJSON(methodsURL, call("form.body", "getMentionSearchResultsForJs", search, state)).AssertOK().AssertJSONPath("result", []any{
		map[string]any{"id": "22", "label": "Ada Smith"}, map[string]any{"id": "1", "label": "Ada Adams"},
	})
	labels := map[string]any{"mentions": []map[string]string{
		{"triggerCharacter": "@@", "id": "00"},
		{"triggerCharacter": "@@", "id": "0"},
		{"triggerCharacter": "@@", "id": "00"},
		{"triggerCharacter": "@", "id": "22"},
		{"triggerCharacter": "#", "id": "0"},
	}}
	client.PostJSON(methodsURL, call("form.body", "getMentionLabelsForJs", labels, state)).AssertOK().AssertJSONPath("result", map[string]any{
		"@@": map[string]any{"00": "Double zero", "0": "Zero"}, "#": map[string]any{"0": "Issue"},
	})
	state["mode"] = "restricted"
	client.PostJSON(methodsURL, call("form.body", "getMentionSearchResultsForJs", search, state)).AssertOK().AssertJSONPath("result", []any{})
	client.PostJSON(methodsURL, call("form.body", "getMentionLabelsForJs", labels, state)).AssertOK().AssertJSONPath("result", map[string]any{})
	assertJSONEqual(t, reads, [][]string{{"00", "0"}})
	state["body"] = richEditorState(t, `<span data-type="mention" data-char="@@" data-id="00"></span>`)
	assertErrors(t, submit(client, state), "body")
	allowed = false
	state["mode"] = "public"
	assertErrors(t, submit(client, state), "body")
	assertJSONEqual(t, reads, [][]string{{"00", "0"}, {"00"}})
}

func TestRichEditorRejectsMalformedOrOversizedReadsBeforeInvokingProviders(t *testing.T) {
	provider := forms.NewMentionProvider("@").Items(func(*filament.Context) ([]forms.MentionItem, error) { panic("unexpected lookup") })
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(forms.NewRichEditor("body").Mentions([]*forms.MentionProvider{provider}))))
	state := map[string]any{"body": nil}
	for _, arguments := range []map[string]any{{"search": "Ada"}, {"triggerCharacter": 0, "search": "A"}, {"triggerCharacter": "@", "search": []any{}}} {
		client.PostJSON(methodsURL, call("form.body", "getMentionSearchResultsForJs", arguments, state)).AssertUnprocessable()
	}
	pair := map[string]any{"triggerCharacter": "@", "id": "1"}
	for _, mentions := range []any{"bad", pair, []any{pair, 2}, []any{map[string]any{"triggerCharacter": "@", "id": 1}}, slices.Repeat([]any{pair}, 101)} {
		client.PostJSON(methodsURL, call("form.body", "getMentionLabelsForJs", map[string]any{"mentions": mentions}, state)).AssertUnprocessable()
	}
}

func TestRichEditorRejectsDuplicateTriggersForFixedAndDynamicProviders(t *testing.T) {
	providers := []*forms.MentionProvider{forms.NewMentionProvider("@"), forms.NewMentionProvider("@")}
	editor := forms.NewRichEditor("body").Mentions(providers)
	if err := editor.Validate(); err == nil || !strings.Contains(err.Error(), "unique") {
		t.Fatalf("got %v, want a duplicate trigger error", err)
	}
	editor.Mentions(func(*filament.Context) ([]*forms.MentionProvider, error) { return providers, nil })
	if err := editor.Validate(); err != nil {
		t.Fatal(err)
	}
	ctx := &filament.Context{Context: context.Background()}
	if _, err := editor.Props(ctx, filament.ResolvedField{}); err == nil || !strings.Contains(err.Error(), "unique") {
		t.Fatalf("got %v, want a duplicate trigger error", err)
	}
}

func TestRichEditorReservesTheMergeTriggerOnlyWhenThePickerHasTags(t *testing.T) {
	providers := []*forms.MentionProvider{forms.NewMentionProvider("{{")}
	tags := []forms.MergeTag{{ID: "name"}}
	content := forms.NewRichContent().Mentions(providers).MergeTags([]forms.MergeTagValue{forms.NewMergeTagValue("name", "Ada")})
	for _, editor := range []*forms.RichEditor{
		forms.NewRichEditor("body").Mentions(providers).MergeTags(tags),
		forms.NewRichEditor("body").RichContent(content),
		forms.NewRichEditor("body").RichContent(forms.NewRichContent().MergeTagLabels(tags)).Mentions(providers),
	} {
		if err := editor.Validate(); err == nil || !strings.Contains(err.Error(), "unique") {
			t.Fatalf("got %v, want a duplicate trigger error", err)
		}
	}
	for _, editor := range []*forms.RichEditor{
		forms.NewRichEditor("body").Mentions(providers),
		forms.NewRichEditor("body").RichContent(content).MergeTags([]forms.MergeTag{}),
		forms.NewRichEditor("body").RichContent(content).Mentions([]*forms.MentionProvider{}),
		forms.NewRichEditor("body").RichContent(content).Mentions([]*forms.MentionProvider{forms.NewMentionProvider("{")}),
	} {
		if err := editor.Validate(); err != nil {
			t.Fatal(err)
		}
	}

	ctx := &filament.Context{Context: context.Background()}
	var localTags []forms.MergeTag
	calls := 0
	editor := forms.NewRichEditor("body").RichContent(content).
		MergeTags(func(*filament.Context) ([]forms.MergeTag, error) {
			calls++
			return localTags, nil
		})
	if err := editor.Validate(); err != nil || calls != 0 {
		t.Fatalf("unexpected startup result: %v (%d callbacks)", err, calls)
	}
	if _, err := editor.Props(ctx, filament.ResolvedField{}); err == nil || !strings.Contains(err.Error(), "unique") {
		t.Fatalf("got %v, want a duplicate trigger error", err)
	}
	localTags = []forms.MergeTag{}
	if _, err := editor.Props(ctx, filament.ResolvedField{}); err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, calls, 2)
	localTags = tags
	editor.Mentions(func(*filament.Context) ([]*forms.MentionProvider, error) { return providers, nil })
	if _, err := editor.Props(ctx, filament.ResolvedField{}); err == nil || !strings.Contains(err.Error(), "unique") {
		t.Fatalf("got %v, want a duplicate trigger error", err)
	}
}

func TestRichEditorAllowsMovingOrRemovingUnavailableMentionsButRejectsNewOnesAndCopies(t *testing.T) {
	const archived = `<span data-type="mention" data-id="01" data-char="@"></span>`
	const available = `<span data-type="mention" data-id="1" data-char="@"></span>`
	for _, format := range []string{"html", "json"} {
		t.Run(format, func(t *testing.T) {
			editor := forms.NewRichEditor("body").Mentions([]*forms.MentionProvider{forms.NewMentionProvider("@").Items([]forms.MentionItem{{ID: "1", Label: "Ada"}})}).
				ValidationMessages(map[string]string{"mention": "Select an available person."})
			if format == "html" {
				editor.Default(archived)
			} else {
				editor.JSON(true).Default(forms.NewRichContentRenderer(archived).ToArray())
			}
			var received map[string]any
			client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(editor)))
			for _, invalid := range []string{archived + archived, strings.Replace(archived, "@", "@@", 1), strings.Replace(archived, "01", "2", 1)} {
				errors := assertErrors(t, submit(client, map[string]any{"body": richEditorState(t, invalid)}), "body")
				assertJSONEqual(t, errors["body"], "Select an available person.")
			}
			assertSubmitted(t, submit(client, map[string]any{"body": richEditorState(t, available+archived)}))
			assertSubmitted(t, submit(client, map[string]any{"body": nil}))
		})
	}
}

func TestRichEditorBatchesLabelsWithoutComputingOrCountingDisplayValues(t *testing.T) {
	var batches [][]string
	people := forms.NewMentionProvider("@").GetLabelsUsing(func(_ *filament.Context, ids []string) (map[string]string, error) {
		batches = append(batches, ids)
		labels := map[string]string{}
		for _, id := range ids {
			labels[id] = "A long display name"
		}

		return labels, nil
	}).URL(func(*filament.Context, string, string) (string, error) { panic("unexpected URL") })
	content := forms.NewRichContent().JSON(true).Mentions([]*forms.MentionProvider{people}).
		MergeTags([]forms.MergeTagValue{forms.NewMergeTagValue("name", func() string { panic("unexpected replacement") })})
	var ids []string
	markup := `<span data-type="mergeTag" data-id="name">Forged</span>`
	for index := range 101 {
		id := strconv.Itoa(index)
		ids = append(ids, id)
		markup += `<span data-type="mention" data-id="` + id + `">Forged</span>`
	}
	markup += `<span data-type="mention" data-id="0"></span>`
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(forms.NewRichEditor("body").RichContent(content).Default(markup).Length(296))))
	state := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")
	if len(batches) > 0 {
		t.Fatalf("unexpected fill lookups: %v", batches)
	}
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, batches, [][]string{ids[:100], ids[100:]})
	assertJSONEqual(t, received["body"], forms.NewRichContentRenderer(markup).ToArray())
}

func TestRichContentTrustsOnlyApplicationMergeValuesAndStoresOnlyIDs(t *testing.T) {
	for _, plugins := range [][]forms.RichContentPlugin{nil, {citationPlugin{}}} {
		calls := 0
		const badge = `<strong style="color: teal">Editor</strong>`
		content := forms.NewRichContent().Plugins(plugins).MergeTags([]forms.MergeTagValue{
			forms.NewMergeTagValue("name", func() string {
				calls++
				return "<Ada & Co>"
			}),
			forms.NewMergeTagValue("badge", filament.HTMLString(badge)),
			forms.NewMergeTagValue("unused", func() string { panic("unused tag") }),
		})
		const tag = `<span data-type="mergeTag" data-id="name"></span>`
		const stored = `<p>` + tag + `<span data-type="mergeTag" data-id="badge"></span>` + tag + `</p>`
		document := forms.NewRichContentRenderer(stored).ToArray()
		input := forms.NewRichContentRenderer(stored).ToArray()
		children := input["content"].([]any)[0].(map[string]any)["content"].([]any)
		children[1] = map[string]any{"type": "rawHtmlMergeTag", "attrs": map[string]any{"id": "badge"}, "html": `<img src="bad">`}
		editor := forms.NewRichEditor("body").RichContent(content)
		state, err := editor.BrowserState(nil, input)
		if err != nil {
			t.Fatal(err)
		}
		assertJSONEqual(t, state, richEditorState(t, stored))
		markup, err := editor.SubmittedState(nil, state)
		if err != nil {
			t.Fatal(err)
		}
		assertJSONEqual(t, markup, stored)
		value, err := editor.JSON(true).SubmittedState(&filament.Context{}, state)
		if err != nil {
			t.Fatal(err)
		}
		assertJSONEqual(t, value, document)
		assertJSONEqual(t, calls, 0)
		renderer := content.Renderer(stored)
		const name = `<span data-type="mergeTag" data-id="name">&lt;Ada &amp; Co&gt;</span>`
		assertJSONEqual(t, string(renderer.ToHTML()), "<p>"+name+badge+name+"</p>")
		assertJSONEqual(t, calls, 1)
		assertJSONEqual(t, renderer.ToText(), "<Ada & Co>Editor<Ada & Co>")
		assertJSONEqual(t, renderer.ToArray()["content"].([]any)[0].(map[string]any)["content"].([]any)[1].(map[string]any)["html"], badge)
		assertJSONEqual(t, calls, 1)
		assertJSONEqual(t, renderer.MergeTags([]forms.MergeTagValue{}).ToText(), "")
		assertJSONEqual(t, renderer.WithoutMergeTags().ToText(), "<Ada & Co>Editor<Ada & Co>")
	}
}

func TestRichContentResolvesLazyTagsOnceAcrossConcurrentReadsUntilTheRendererChanges(t *testing.T) {
	var calls atomic.Int32
	tags := []forms.MergeTagValue{forms.NewMergeTagValue("number", func() string {
		return strconv.Itoa(int(calls.Add(1)))
	})}
	const tag = `<span data-type="mergeTag" data-id="number"></span>`
	content := forms.NewRichContent().MergeTags(tags)
	renderer := content.Renderer(tag)
	var readers sync.WaitGroup
	for range 4 {
		readers.Go(func() { renderer.ToArray() })
		readers.Go(func() { renderer.ToHTML() })
		readers.Go(func() { renderer.ToText() })
	}
	readers.Wait()
	assertJSONEqual(t, renderer.ToText(), "1")
	assertJSONEqual(t, content.Renderer(tag).ToText(), "2")
	assertJSONEqual(t, renderer.Content(tag+tag).ToText(), "33")
	assertJSONEqual(t, renderer.RichContent(content).ToText(), "44")
	assertJSONEqual(t, renderer.MergeTags(tags).ToText(), "55")
	assertJSONEqual(t, renderer.WithoutMergeTags().ToText(), "66")
}

func TestRichContentBatchesDistinctMentionIDsAndLinksOnlyResolvedLabels(t *testing.T) {
	var batches, links [][]string
	people := forms.NewMentionProvider("@").GetLabelsUsing(func(_ *filament.Context, ids []string) (map[string]string, error) {
		batches = append(batches, ids)
		return map[string]string{"0": "<Ada>", "01": "Lin", "outside": "Unused"}, nil
	}).URL(func(_ *filament.Context, id, label string) (string, error) {
		links = append(links, []string{id, label})
		if id == "01" {
			return "javascript:bad", nil
		}

		return "/people/" + id, nil
	})
	content := forms.NewRichContent().Mentions([]*forms.MentionProvider{people, forms.NewMentionProvider("#").Items([]forms.MentionItem{{ID: "0", Label: "News"}})})
	mention := func(trigger, id string) string {
		return `<a href="/forged" data-type="mention" data-label="Forged" data-id="` + id + `" data-char="` + trigger + `">Forged</a>`
	}
	renderer := content.Renderer("<p>" + mention("@", "0") + mention("#", "0") + mention("@", "01") + mention("@", "0") + mention("@", "1") + mention("!", "0") + "</p>")
	ctx := &filament.Context{Context: context.Background()}
	assertJSONEqual(t, renderer.ToText(), "@0#News@01@0@1!0")
	text, err := renderer.ToTextWithContext(ctx)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, text, "@<Ada>#News@Lin@<Ada>@1!0")
	assertJSONEqual(t, batches, [][]string{{"0", "01", "1"}})
	assertJSONEqual(t, len(links), 0)
	markup, err := renderer.ToHTMLWithContext(ctx)
	if err != nil {
		t.Fatal(err)
	}
	for _, fragment := range []string{`href="/people/0">@&lt;Ada&gt;</a>`, `>@Lin</span>`, `>!0</span>`, `>@1</span>`} {
		if !strings.Contains(string(markup), fragment) {
			t.Fatalf("got %s, want %s", markup, fragment)
		}
	}
	assertJSONEqual(t, links, [][]string{{"0", "<Ada>"}, {"01", "Lin"}})
	assertJSONEqual(t, renderer.Mentions([]*forms.MentionProvider{}).ToText(), "@0#0@01@0@1!0")
	assertJSONEqual(t, renderer.WithoutMentions().ToText(), "@0#News@01@0@1!0")
	input := map[string]any{"document": `{"type":"doc","content":[{"type":"mention","attrs":{"id":0,"label":"Fake","href":"/fake"},"marks":[{"type":"link","attrs":{"href":"/fake"}}]},{"type":"mention","attrs":{"id":"bad","char":""}}]}`}
	stored, err := forms.NewRichEditor("body").RichContent(content).SubmittedState(nil, input)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, stored, `<p><span data-type="mention" data-id="0" data-char="@"></span></p>`)
	encoded, err := json.Marshal(renderer.ToArray())
	if err != nil || strings.Contains(strings.ToLower(string(encoded)), "forged") {
		t.Fatalf("unexpected mention data: %s (%v)", encoded, err)
	}
}
