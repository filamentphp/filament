package filament_test

import (
	"context"
	"errors"
	"fmt"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/lang"
)

func TestBuilderRejectsBlockSettingsOnGroupsWithoutCallingThem(t *testing.T) {
	for name, configure := range map[string]func(*forms.BuilderBlock){
		"denial": func(group *forms.BuilderBlock) { group.Authorize(false) },
		"schema": func(group *forms.BuilderBlock) {
			group.Schema(func(*filament.Context) (*filament.Schema, error) {
				t.Fatal("unexpected schema resolution")

				return nil, nil
			})
		},
		"presentation": func(group *forms.BuilderBlock) { group.HiddenLabel(true) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if problem := recover(); problem != "filament: configure individual builder blocks, not the picker group" {
					t.Fatalf("got %v, want a configuration error for the group", problem)
				}
			}()
			configure(forms.NewBuilderBlockGroup("Content", forms.NewBuilderBlock("heading")))
		})
	}
}

func TestBuilderTranslatesLabelsPerRequestAndAppliesLayoutToDynamicBlocksAndTheirEditors(t *testing.T) {
	const label = "filament-forms::components.builder.actions.edit.label"
	shared := filament.NewSchema(forms.NewTextInput("title").Default("Wide")).RootHeadingLevel(4).Columns(filament.Columns{"md": 3}).Gap(false).Dense(true)
	body := forms.NewBuilder("body").BlockIcons(true).BlockPreviews(true).MinItems(3).WithoutMinItems().MaxItems(1).WithoutMaxItems().
		Blocks([]*forms.BuilderBlock{
			forms.NewBuilderBlock("heading").Label(label).TranslateLabel(true).
				Columns(func(ctx *filament.Context) (int, error) { return len(ctx.String("title")), nil }).
				Gap(func(ctx *filament.Context) (bool, error) { return ctx.String("title") == "Wide", nil }).
				Dense(func(*filament.Context) (*bool, error) { return nil, nil }).
				Preview("heading").WithoutPreview().Icon("heroicon-o-h1").WithoutIcon().MaxItems(1).WithoutMaxItems().
				Schema(func(*filament.Context) (*filament.Schema, error) { return shared, nil }),
			forms.NewBuilderBlock("text").Label(label).TranslateLabel(true).TranslateLabel(false).
				Gap(true).WithoutGap().Dense(false).WithoutDense().Schema(shared),
		}).Default([]map[string]any{{"type": "heading", "data": map[string]any{}}, {"type": "text", "data": map[string]any{}}})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{body}))
	const root = "page.schema.0.schema.0."
	for locale, translated := range map[string]string{"en": "Edit", "ar": "تعديل"} {
		client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, locale) }).Get(editPage).AssertOK().
			AssertProp(root+"props.blocks.0.label", translated).AssertProp(root+"props.blocks.1.label", label).
			AssertProp(root+"props.minItems", nil).AssertProp(root+"props.maxItems", nil).
			AssertProp(root+"schema.1.props.label", translated).AssertProp(root+"schema.1.props.icon", nil).AssertProp(root+"schema.1.props.preview", nil).
			AssertProp(root+"schema.1.schemaLayout", map[string]any{"columns": filament.Columns{"lg": 4}, "gap": "compact", "rootHeadingLevel": 4}).
			AssertProp(root+"schema.2.schemaLayout", map[string]any{"columns": filament.Columns{"md": 3}, "gap": "none", "rootHeadingLevel": 4})
	}
	client.PostJSON(methodsURL, call("form.body.@addButton.button", "prepareSurface", map[string]any{
		"surface": "modal", "mount": map[string]any{"block": "heading"},
	}, map[string]any{"body": []string{}})).AssertOK().AssertJSONPath("result.schema.0.schemaLayout.columns.lg", 4).
		AssertJSONPath("result.schema.0.schemaLayout.gap", "compact").AssertJSONPath("result.schema.0.schemaLayout.rootHeadingLevel", 4)
}

func TestBuilderAccumulatesExtraActionsAndReplacesMatchingNamesInPlace(t *testing.T) {
	action := func(name, result string) *filament.Action {
		return filament.NewAction(name).Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return result, nil }))
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewBuilder("body").Blocks([]*forms.BuilderBlock{forms.NewBuilderBlock("heading")}).
			ExtraItemActions([]*filament.Action{action("inspect", "old"), action("keep", "kept")}).
			ExtraItemActions(func(ctx *filament.Context) ([]*filament.Action, error) {
				return []*filament.Action{action("inspect", ctx.String("type")), action("more", "added")}, nil
			}),
	}))
	for name, result := range map[string]string{"inspect": "heading", "keep": "kept", "more": "added"} {
		client.PostJSON(methodsURL, call("form.body.a.@extraItemActions."+name, "action", nil, map[string]any{
			"body": []string{"a"}, "body.a.type": "heading",
		})).AssertOK().AssertJSONPath("result", result)
	}
}

func TestBuilderResolvesThePickerBesideTheFieldAndLazySchemasInsideBlockData(t *testing.T) {
	body := forms.NewBuilder("body").BlockIcons(true).BlockPickerColumns(filament.Columns{"md": 2}).BlockPickerColumns(3).
		BlockPreviews(func(ctx *filament.Context) (bool, error) { return ctx.String("prefix") == "Preview", nil }).
		Blocks(func(ctx *filament.Context) ([]*forms.BuilderBlock, error) {
			return []*forms.BuilderBlock{
				forms.NewBuilderBlockGroup("Content", forms.NewBuilderBlock("heading").Icon("heroicon-o-h1").MaxItems(2).
					Columns(filament.When(filament.State("title").Is("us"), 2, 1)).
					Label(func(ctx *filament.Context) (string, error) {
						if ctx.ItemKey() == "" {
							return "Heading", nil
						}

						return fmt.Sprintf("%s:%d %s", ctx.ItemKey(), ctx.ItemIndex(), ctx.String("title")), nil
					}).Schema(func(ctx *filament.Context) (*filament.Schema, error) {
					return filament.NewSchema(
						forms.NewTextInput("title").Live(true),
						forms.NewTextInput("subtitle").Default(func(ctx *filament.Context) (string, error) {
							return ctx.String("../../../prefix") + ctx.String("title"), nil
						}),
						forms.NewBuilder("links").Blocks([]*forms.BuilderBlock{forms.NewBuilderBlock("link")}),
					).LazyLoaded(ctx.String("title") == "us"), nil
				})),
				forms.NewBuilderBlock("line_break"),
				forms.NewBuilderBlock("image").Hidden(ctx.String("prefix") == "About "),
				forms.NewBuilderBlock("secret").Authorize(false),
			}, nil
		})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("prefix").Default("About "), body}).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"body": map[string]any{"first": map[string]any{"type": "heading", "data": map[string]any{"title": "us"}}}}, nil
		}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{
			"prefix": "About ", "body": []string{"first"}, "body.first.type": "heading", "body.first.data.title": "us", "body.first.data.subtitle": "About us",
			"body.first.data.links": []string{},
		}).
		AssertProp("page.schema.0.schema.1.props.blocks", []any{
			map[string]any{"name": "line_break", "label": "Line break", "icon": nil, "group": nil},
			map[string]any{"name": "heading", "label": "Heading", "icon": "heroicon-o-h1", "group": "Content"},
		}).
		AssertProp("page.schema.0.schema.1.props.blockPickerWidth", "2xl").
		AssertProp("page.schema.0.schema.1.props.blockPickerColumns", map[string]any{"default": 1, "md": 2, "lg": 3}).
		AssertProp("page.schema.0.schema.1.schema.1.props.label", "first:0 us").
		AssertProp("page.schema.0.schema.1.schema.1.schemaLayout.columns.0.if.0.eq.0.state", "body.first.data.title").
		AssertProp("page.schema.0.schema.1.schema.1.lazyLoaded.fields", []string{"body.first.data.title", "body.first.data.subtitle", "body.first.data.links"}).
		AssertProp("page.schema.0.schema.1.schema.1.lazyLoaded.typedCollections", []string{"body.first.data.links"})
}

func TestBuilderChecksAccessLimitsAndIdentityAgainForActionsAndSubmission(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewBuilder("body").MaxItemsForProcessing(2).Blocks([]*forms.BuilderBlock{
			forms.NewBuilderBlock("heading").Schema([]filament.Component{forms.NewTextInput("title").Default("New")}).MaxItems(1),
			forms.NewBuilderBlock("secret").Authorize(func(*filament.Context) error { return auth.DenyAsNotFound() }),
			forms.NewBuilderBlock("hidden").Hidden(true),
			forms.NewBuilderBlock("divider"),
		}),
	}))
	for _, test := range []struct {
		block  string
		status int
	}{{"secret", 404}, {"missing", 422}, {"hidden", 403}} {
		client.PostJSON(methodsURL, call("form.body.@addButton.button", "action", map[string]any{"block": test.block}, map[string]any{"body": []string{}})).AssertStatus(test.status)
	}
	submit(client, map[string]any{"body": []string{"a"}, "body.a.type": "secret"}).AssertNotFound()
	state := map[string]any{"body": []string{"a"}, "body.a.type": "divider"}
	arguments := map[string]any{"block": "heading", "identity": "heading"}
	client.PostJSON(methodsURL, call("form.body.a.@addBetweenButton.button", "action", arguments, state)).AssertUnprocessable()
	arguments["identity"] = "divider"
	response := client.PostJSON(methodsURL, call("form.body.a.@addBetweenButton.button", "action", arguments, state)).AssertOK()
	changes := response.JSON[map[string]any]()["state"].(map[string]any)
	key := changes["body"].([]any)[1].(string)
	if changes["body."+key+".type"] != "heading" || changes["body."+key+".data.title"] != "New" {
		t.Fatalf("got %v, want a heading with its default title", changes)
	}
	client.PostJSON(methodsURL, call("form.body.@addButton.button", "action", map[string]any{"block": "divider"}, map[string]any{
		"body": []string{"a", "b"}, "body.a.type": "divider", "body.b.type": "divider",
	})).AssertUnprocessable()
}

func TestBuilderDoesNotTreatPolicyErrorsAsDenials(t *testing.T) {
	failure := errors.New("policy failed")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewBuilder("body").Blocks([]*forms.BuilderBlock{forms.NewBuilderBlock("private").Authorize(func(*filament.Context) error { return failure })}),
	}))
	client.Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool { return errors.Is(err, failure) })
}

func TestBuilderPreviewValidatesRawDraftsAndPreservesNestedKeysUntilParentSubmission(t *testing.T) {
	var submitted map[string]any
	var fills, saves int
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("language"),
		forms.NewBuilder("body").BlockPreviews(true).Blocks([]*forms.BuilderBlock{
			forms.NewBuilderBlock("heading").Preview("heading").Schema(filament.NewSchema(
				forms.NewTextInput("title").Required(true).
					FillUsing(func(_ *filament.Context, value any) (any, error) {
						if value == nil || value == "" {
							return value, nil
						}
						fills++

						return "Loaded " + value.(string), nil
					}).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					saves++

					return "Saved " + value.(string), nil
				}),
				forms.NewTextInput("helper").Submitted(false).Default(func(ctx *filament.Context) (string, error) {
					if drafts := ctx.AncestorDrafts(); len(drafts) > 0 {
						return drafts[0]["language"].(string), nil
					}

					return "", nil
				}),
				forms.NewRepeater("links").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("url")}),
			).LazyLoaded(true)),
		}),
	}))
	state := map[string]any{
		"language": "en", "body": []string{"b"}, "body.b.type": "heading", "body.b.data.title": "Two", "body.b.data.helper": "draft",
		"body.b.data.links": []string{"stable"}, "body.b.data.links.stable.url": "one",
	}
	const edit = "form.body.b.@editButton.button"
	mount := map[string]any{"identity": "heading"}
	arguments := map[string]any{"surface": "modal", "mount": mount}
	client.PostJSON(methodsURL, call(edit, "prepareSurface", arguments, state)).AssertOK().AssertJSONPath("result.schema.0.props.state", map[string]any{
		"title": "Two", "helper": "draft", "links": []string{"stable"}, "links.stable.url": "one",
	})
	client.PostJSON(methodsURL, call("form.body.@addButton.button", "prepareSurface", map[string]any{
		"surface": "modal", "mount": map[string]any{"block": "heading"},
	}, state)).AssertOK().AssertJSONPath("result.schema.0.props.state.helper", "en")
	draft := map[string]any{"title": "", "helper": "edited", "links": []string{"stable"}, "links.stable.url": "two", "forged": "ignore"}
	arguments["key"] = "modal"
	arguments["request"] = call("form", "submit", map[string]any{}, draft)
	client.PostJSON(methodsURL, call(edit, "applySurface", arguments, state)).AssertOK().AssertJSONStructure(map[string]any{"result": map[string]any{"errors": []any{"title"}}})
	draft["title"] = "Three"
	mount["identity"] = "image"
	client.PostJSON(methodsURL, call(edit, "applySurface", arguments, state)).AssertUnprocessable()
	mount["identity"] = "heading"
	client.PostJSON(methodsURL, call(edit, "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.result", true).
		AssertJSONPath("state", map[string]any{"body.b.data.title": "Three", "body.b.data.helper": "edited", "body.b.data.links.stable.url": "two"})
	if fills != 0 || saves != 0 {
		t.Fatalf("got %d fills and %d saves, want no conversions in the editor", fills, saves)
	}
	state["body.b.data.title"], state["body.b.data.links.stable.url"] = "Three", "two"
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted["body"], []any{map[string]any{"type": "heading", "data": map[string]any{
		"title": "Saved Three", "links": []any{map[string]any{"url": "two"}},
	}}})
	if saves != 1 {
		t.Fatalf("got %d saves, want one on parent submission", saves)
	}
}

func TestBuilderOpensANewEmptySchemaForBothAdditionActions(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewBuilder("body").BlockPreviews(true).BlockPreviewsAreInteractive(true).BlockPreviews(true).Blocks([]*forms.BuilderBlock{
			forms.NewBuilderBlock("heading").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				title := ctx.String("title")
				if title == "" && ctx.ItemKey() == "" && ctx.ItemIndex() == -1 {
					title = ctx.String("../../../prefix")
				}

				return []filament.Component{forms.NewTextInput("title").Default(title)}, nil
			}),
		}),
		forms.NewTextInput("prefix"),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.interactiveBlockPreviews", false)
	state := map[string]any{
		"prefix": "New", "body": []string{"a", "b"}, "body.a.type": "heading", "body.a.data.title": "One", "body.b.type": "heading", "body.b.data.title": "Two",
	}
	for _, button := range []string{"@addButton", "a.@addBetweenButton"} {
		client.PostJSON(methodsURL, call("form.body."+button+".button", "prepareSurface", map[string]any{
			"surface": "modal", "mount": map[string]any{"identity": "heading", "block": "heading"},
		}, state)).AssertOK().AssertJSONPath("result.schema.0.props.state.title", "New")
	}
}
