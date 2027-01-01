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
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/model"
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

func TestRichEditorAllowsMovingAndRemovingUnavailableBlocksButRejectsChangesAndExtraCopies(t *testing.T) {
	const stored = `<div data-type="customBlock" data-id="hero" data-config='{"options":{"colors":["red","blue"],"size":2.0}}'></div>`
	const block = `{"type":"customBlock","attrs":{"id":"hero","config":{"options":{"size":2,"colors":["red","blue"]}}}}`
	const moved = `{"type":"blockquote","content":[` + block + `]}`
	changed := strings.Replace(block, `"red","blue"`, `"blue","red"`, 1)
	for _, format := range []string{"html", "json"} {
		t.Run(format, func(t *testing.T) {
			editor := forms.NewRichEditor("body").CustomBlocks(func(ctx *filament.Context) ([]forms.RichContentCustomBlock, error) {
				if ctx.String("format") == "essay" {
					return []forms.RichContentCustomBlock{}, nil
				}

				return []forms.RichContentCustomBlock{restrictedHeroBlock{}}, nil
			})
			if format == "json" {
				editor.JSON(true).Default(forms.NewRichContentRenderer(stored).ToArray())
			} else {
				editor.Default(stored)
			}
			var received map[string]any
			client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(forms.NewTextInput("format"), editor)))
			state := func(format, nodes string) map[string]any {
				return map[string]any{"format": format, "body": map[string]any{"document": `{"type":"doc","content":[` + nodes + `]}`}}
			}
			for _, mode := range []string{"restricted", "private", "locked", "essay"} {
				assertErrors(t, submit(client, state(mode, changed)), "body")
			}
			assertErrors(t, submit(client, state("restricted", moved+","+block)), "body")
			assertErrors(t, submit(client, state("restricted", strings.Replace(block, "hero", "other", 1))), "body")
			if received != nil {
				t.Fatal("invalid blocks reached the submit handler")
			}
			assertSubmitted(t, submit(client, state("restricted", moved)))
			assertSubmitted(t, submit(client, state("essay", moved)))
			assertSubmitted(t, submit(client, state("restricted", "")))
			assertSubmitted(t, submit(client, state("landing", changed)))
		})
	}
}

func TestRichEditorComparesArchivedBlockNumbersWithoutRounding(t *testing.T) {
	const stored = `<div data-type="customBlock" data-id="archived" data-config='{"size":2.0,"items":[{"id":9007199254740993}]}'></div>`
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(forms.NewRichEditor("body").Default(stored))))
	for _, test := range []struct {
		size, id string
		valid    bool
	}{
		{"2", "9007199254740993", true},
		{"20e-1", "9007199254740993.0", true},
		{"3", "9007199254740993", false},
		{"2.0", "9007199254740992", false},
	} {
		t.Run(test.size+"-"+test.id, func(t *testing.T) {
			document := `{"type":"doc","content":[{"type":"customBlock","attrs":{"id":"archived","config":{"size":` + test.size + `,"items":[{"id":` + test.id + `}]}}}]}`
			response := submit(client, map[string]any{"body": map[string]any{"document": document}})
			if test.valid {
				assertSubmitted(t, response)
			} else {
				assertErrors(t, response, "body")
			}
		})
	}
}

type quoteBlock struct{ checks int }

func (*quoteBlock) ID() string { return "quote_block" }

func (b *quoteBlock) ConfigureEditorAction(action *actions.Action) *actions.Action {
	return action.AuthorizeUsing(func(*filament.Context) error {
		b.checks++

		return nil
	})
}

func TestRichEditorChecksBlockAccessOncePerIDDuringValidation(t *testing.T) {
	block := &quoteBlock{}
	checks := 0
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRichEditor("body").CustomBlocks([]forms.RichContentCustomBlock{block}),
	)).SubmitUsing(func(*filament.Context, map[string]any) error {
		checks = block.checks

		return nil
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.customBlocks.0.blocks.0.label", "Quote Block")
	block.checks = 0
	state := richEditorState(t, strings.Repeat(`<div data-type="customBlock" data-id="quote_block"></div>`, 20))
	assertSubmitted(t, submit(client, map[string]any{"body": state}))
	if checks != 1 {
		t.Fatalf("got %d access checks before saving, want 1", checks)
	}
}

func TestRichEditorMatchesUnavailableBlocksToTheFilledRecordNotBrowserItemKeysOrOldValues(t *testing.T) {
	const block = `<div data-type="customBlock" data-id="hero"></div>`
	var received map[string]any
	client := newPage(t, recordingForm(&received).FillUsing(func(*filament.Context) (map[string]any, error) {
		return map[string]any{"posts": []any{
			map[string]any{"_record": "a", "body": block},
			map[string]any{"_record": "b", "body": nil},
		}}, nil
	}).Schema(filament.NewSchema(forms.NewRepeater("posts").RecordIdentity(true).Schema([]filament.Component{
		forms.NewRichEditor("body").Default(block).Live(true),
	}))))
	state := map[string]any{"posts": []string{"1"}, "posts.1._record": "a", "posts.1.body": richEditorState(t, block)}
	assertSubmitted(t, submit(client, state))
	state["posts.1._record"] = "b"
	request := call("form", "afterStateUpdated", nil, state)
	request["updated"] = []string{"posts.1.body"}
	request["old"] = map[string]any{"posts.1.body": state["posts.1.body"]}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONMissingPath("errors")
	request["method"] = "submit"
	arabic := client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })
	assertJSONEqual(t, assertErrors(t, arabic.PostJSON(methodsURL, request), "posts.1.body")["posts.1.body"], "لا يمكنك إضافة هذه الكتلة أو تعديلها.")
	delete(state, "posts.1._record")
	assertSubmitted(t, submit(client, state))
}

func TestRichEditorOnlyAcceptsFixedDefaultsForUnavailableBlocksInNewRepeaterItems(t *testing.T) {
	const stored = `<div data-type="customBlock" data-id="archived" data-config='{"size":2.0}'></div>`
	items := forms.NewRepeater("items").DefaultItems(0).Schema([]filament.Component{
		forms.NewTextInput("mode"),
		forms.NewRichEditor("fixed").Default(stored),
		forms.NewRichEditor("dynamic").Default(filament.When(filament.State("mode").Is("legacy"), stored, "")),
		schemas.NewSection("Template").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			editor := forms.NewRichEditor("template")
			if ctx.String("mode") == "legacy" {
				editor.Default(stored)
			}

			return []filament.Component{editor}, nil
		}),
	})
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(items)))
	value := richEditorState(t, stored)
	state := map[string]any{
		"items": []string{"new"}, "items.new.mode": "legacy",
		"items.new.fixed": value, "items.new.dynamic": value, "items.new.template": value,
	}
	assertErrors(t, submit(client, state), "items.new.dynamic", "items.new.template")
}

func TestRichEditorTrustsServerActionFillsButNotOpeningArguments(t *testing.T) {
	const block = `<div data-type="customBlock" data-id="hero"></div>`
	action := func(name string) *actions.Action {
		return actions.NewAction(name).Schema([]filament.Component{forms.NewRichEditor("body")}).
			Action(filament.NewWriteMethod(func(*filament.Context, map[string]any) (bool, error) { return true, nil }))
	}
	client := newPage(t, action("edit").FillFormFromArgument("config"), action("server").FillForm(func(*filament.Context) (map[string]any, error) {
		return map[string]any{"body": block}, nil
	}))
	document := richEditorState(t, block)
	arguments := map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{"config": map[string]any{"body": block}},
		"request": call("form", "submit", map[string]any{}, map[string]any{"body": document}),
	}
	client.PostJSON(methodsURL, call("edit", "applySurface", arguments, nil)).AssertOK().AssertJSONPath("result.errors.body", "You can't add or change this block.")
	client.PostJSON(methodsURL, call("server", "applySurface", arguments, nil)).AssertOK().AssertJSONPath("result.result", true)
}

func TestRichEditorDoesNotCountActionDefaultsSelectedByOpeningArgumentsAsExistingContent(t *testing.T) {
	const stored = `<div data-type="customBlock" data-id="archived" data-config="{}"></div>`
	const mention = `<p><span data-type="mention" data-id="42" data-char="@"></span></p>`
	selected := func(ctx *filament.Context) (string, error) {
		if ctx.MountArguments()["mode"] == "legacy" {
			return stored, nil
		}

		return "", nil
	}
	schema := func(value string) []filament.Component {
		return []filament.Component{
			forms.NewRichEditor("body").Default(value),
			forms.NewRepeater("items").DefaultItems(0).Schema([]filament.Component{forms.NewRichEditor("body").Default(value)}),
		}
	}
	dynamic := func(ctx *filament.Context) ([]filament.Component, error) {
		value, err := selected(ctx)

		return schema(value), err
	}
	save := filament.NewWriteMethod(func(_ *filament.Context, data map[string]any) (map[string]any, error) { return data, nil })
	client := newPage(t,
		actions.NewAction("fixed").Schema(schema(stored)).Action(save),
		actions.NewAction("dynamic").Schema(dynamic).Action(save),
		actions.NewAction("empty").Schema([]filament.Component{
			forms.NewRepeater("items").Default(func(*filament.Context) (any, error) { return []any{}, nil }).
				Schema([]filament.Component{forms.NewRichEditor("body").Default(stored)}),
		}).Action(save),
		actions.NewAction("filled").Schema(dynamic).FillForm(func(*filament.Context) (map[string]any, error) {
			return map[string]any{"body": stored}, nil
		}).Action(save),
		actions.NewAction("transformed").Schema([]filament.Component{
			forms.NewRichEditor("body").FillUsing(func(ctx *filament.Context, _ any) (string, error) { return selected(ctx) }),
		}).FillForm(func(*filament.Context) (map[string]any, error) {
			return map[string]any{"body": nil}, nil
		}).Action(save),
		actions.NewAction("nested").Schema([]filament.Component{
			forms.NewRepeater("items").Default(func(*filament.Context) (any, error) {
				return []map[string]any{{}}, nil
			}).Schema([]filament.Component{forms.NewRichEditor("body")}),
		}).FillForm(func(*filament.Context) (map[string]any, error) {
			return map[string]any{"items": []map[string]any{{"body": stored}}}, nil
		}).Action(save),
		actions.NewAction("callbacks").Schema([]filament.Component{
			forms.NewRichEditor("body").Default(selected),
			forms.NewRichEditor("author").Default(filament.When(filament.State("body").IsNot(nil), mention, "")),
			forms.NewRepeater("items").Default(func(ctx *filament.Context) (any, error) {
				value, err := selected(ctx)

				return []map[string]any{{"body": value}}, err
			}).Schema([]filament.Component{forms.NewRichEditor("body")}),
			forms.NewRepeater("saved").Default([]map[string]any{{"body": stored}}).Schema([]filament.Component{forms.NewRichEditor("body")}),
		}).Action(save),
	)
	value := richEditorState(t, stored)
	arguments := map[string]any{"surface": "modal", "key": "modal", "mount": map[string]any{"mode": "legacy"}}
	client.PostJSON(methodsURL, call("dynamic", "prepareSurface", arguments, nil)).AssertOK().AssertJSONPath("result.schema.0.props.state.body", value)
	apply := func(action, key string) *webtest.Response {
		arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{
			"body": value, "items": []string{key}, "items." + key + ".body": value,
			"author": richEditorState(t, mention), "saved": []string{"0"}, "saved.0.body": value,
		})

		return client.PostJSON(methodsURL, call(action, "applySurface", arguments, nil)).AssertOK()
	}
	const unavailable = "You can't add or change this block."
	apply("fixed", "new").AssertJSONPath("result.result.body", stored).AssertJSONPath("result.result.items.0.body", stored)
	apply("dynamic", "new").AssertJSONPath("result.errors", map[string]string{"body": unavailable, "items.new.body": unavailable})
	apply("empty", "new").AssertJSONPath("result.result.items.0.body", stored)
	apply("filled", "new").AssertJSONPath("result.errors", map[string]string{"items.new.body": unavailable})
	apply("transformed", "new").AssertJSONPath("result.errors.body", unavailable)
	apply("nested", "0").AssertJSONPath("result.result.items.0.body", stored)
	apply("callbacks", "0").AssertJSONPath("result.errors", map[string]string{"body": unavailable, "author": "You can't add this mention.", "items.0.body": unavailable})
}

func TestRichEditorDoesNotInheritAnOpeningArgumentWhenADialogRevealsANestedEditor(t *testing.T) {
	const block = `<div data-type="customBlock" data-id="archived"></div>`
	client := newPage(t, actions.NewAction("edit").Schema([]filament.Component{
		forms.NewTextInput("mode"),
		schemas.NewSection("Content").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") == "edit" {
				return []filament.Component{schemas.NewSection("Details").StatePath("meta").Schema([]filament.Component{forms.NewRichEditor("body")})}, nil
			}

			return []filament.Component{forms.NewHidden("meta").Default(func(ctx *filament.Context) (any, error) {
				return map[string]any{"body": ctx.MountArguments()["body"]}, nil
			})}, nil
		}),
	}).Action(filament.NewWriteMethod(func(*filament.Context, map[string]any) (bool, error) { return true, nil })))
	arguments := map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{"body": block},
		"request": call("form", "submit", map[string]any{}, map[string]any{"mode": "edit", "meta.body": richEditorState(t, block)}),
	}
	client.PostJSON(methodsURL, call("edit", "applySurface", arguments, nil)).AssertOK().AssertJSONPath("result.errors", map[string]string{"meta.body": "You can't add or change this block."})
}

func TestRichEditorChecksDefaultsFromDynamicDialogFormsAndTheirNestedActions(t *testing.T) {
	const block = `<div data-type="customBlock" data-id="archived"></div>`
	form := func(ctx *filament.Context) ([]filament.Component, error) {
		value, _ := ctx.MountArguments()["body"].(string)
		editor := forms.NewForm("editor").Schema([]filament.Component{
			forms.NewRichEditor("body").Default(value),
			actions.NewAction("inner").Schema([]filament.Component{forms.NewRichEditor("body").Default(value)}).
				Action(filament.NewWriteMethod(func(*filament.Context, map[string]any) (bool, error) { return true, nil })),
		})

		return []filament.Component{editor}, nil
	}
	client := newPage(t, actions.NewAction("open").Modal(schemas.NewModal().Schema([]filament.Component{schemas.NewSection("Details").Schema(form)})))
	state := map[string]any{"body": richEditorState(t, block)}
	arguments := map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{"body": block},
		"request": call("editor", "submit", map[string]any{}, state),
	}
	client.PostJSON(methodsURL, call("open", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.errors.body", "You can't add or change this block.")
	arguments["request"] = call("editor.inner", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state),
	}, state)
	client.PostJSON(methodsURL, call("open", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.result.errors.body", "You can't add or change this block.")
}

func TestRichEditorUsesADottedCreateActionFillInsteadOfTheDynamicRowDefault(t *testing.T) {
	const stored = `<div data-type="customBlock" data-id="archived"></div>`
	items := forms.NewRepeater("items").Default(func(*filament.Context) (any, error) {
		return []map[string]any{{"body": stored}, {"body": stored}}, nil
	}).Schema([]filament.Component{forms.NewRichEditor("body")})
	create := actions.NewCreateAction().FillForm(map[string]any{"items.0.body": stored})
	projects := filament.NewResource[project]().Actions(create).Form(filament.NewSchema(items))
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	client := newPage(t, button).ActingAs(&projectUser{ID: 7})
	value := richEditorState(t, stored)
	arguments := map[string]any{
		"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{
			"items": []string{"0", "1"}, "items.0.body": value, "items.1.body": value,
		}),
	}
	client.PostJSON(methodsURL, call("create", "applySurface", arguments, nil)).AssertOK().AssertJSONPath("result.errors", map[string]string{"items.1.body": "You can't add or change this block."})
}

func TestRichEditorEditActionChecksStoredContentInsteadOfTheOwnerBinding(t *testing.T) {
	const stored = `<div data-type="customBlock" data-id="archived" data-config="{}"></div>`
	const draft = `<div data-type="customBlock" data-id="other"></div>`
	edit := actions.NewEditAction().FillForm(map[string]any{"name": filament.State("draft")})
	projects := filament.NewResource[project]().Actions(edit).Form(filament.NewSchema(
		schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("status") == "" {
				return nil, nil
			}

			return []filament.Component{forms.NewRichEditor("name")}, nil
		}),
		forms.NewTextInput("status"),
	))
	button, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) { return &project{ID: 1}, nil }))
	client := newPage(t, forms.NewForm("owner").Schema([]filament.Component{forms.NewTextInput("draft"), button})).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: stored, Status: "draft"}); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"draft": draft}
	open := call("owner.edit", "prepareSurface", map[string]any{"surface": "modal"}, state)
	baseline := editActionBaseline(t, client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.fill.form.name.state", "draft"))
	apply := func(value string) *webtest.Response {
		request := saveEditAction("owner.edit", baseline, map[string]any{"name": richEditorState(t, value), "status": "published"})
		request["state"] = state

		return client.PostJSON(methodsURL, request).AssertOK()
	}
	apply(draft).AssertJSONPath("result.errors.name", "You can't add or change this block.")
	apply(stored).AssertJSONPath("result.completion.close", true)
}

func TestRichEditorDefersBuilderDraftBlockChecksUntilTheParentSubmits(t *testing.T) {
	const block = `<div data-type="customBlock" data-id="hero"></div>`
	sections := forms.NewBuilder("sections").BlockPreviews(true).Blocks([]*forms.BuilderBlock{
		forms.NewBuilderBlock("post").Preview("post").Schema(filament.NewSchema(forms.NewRichEditor("body"))),
	}).Default([]map[string]any{{"type": "post", "data": map[string]any{"body": block}}})
	var received map[string]any
	client := newPage(t, recordingForm(&received).Schema(filament.NewSchema(sections)))
	state := map[string]any{"sections": []string{"0"}, "sections.0.type": "post", "sections.0.data.body": richEditorState(t, block)}
	for _, content := range []string{block, block + block} {
		draft := map[string]any{"body": richEditorState(t, content)}
		arguments := map[string]any{
			"surface": "modal", "key": "modal", "mount": map[string]any{"identity": "post"},
			"request": call("form", "submit", map[string]any{}, draft),
		}
		client.PostJSON(methodsURL, call("form.sections.0.@editButton.button", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.result", true)
		state["sections.0.data.body"] = draft["body"]
		if content == block {
			assertSubmitted(t, submit(client, state))
		} else {
			assertErrors(t, submit(client, state), "sections.0.data.body")
		}
	}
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
		map[string]any{"id": "hero", "key": "wrong"},
		nil,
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
