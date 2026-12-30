package filament_test

import (
	"maps"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type typedCollection struct {
	filament.CollectionBase[*typedCollection]
}

var _ filament.Field = (*typedCollection)(nil)

func newTypedCollection(name string) *typedCollection {
	field := &typedCollection{}
	field.CollectionBase = filament.NewCollectionBase(field, "typed", name)

	return field
}

func (c *typedCollection) ItemIdentity() string { return "type" }
func (c *typedCollection) ItemDataPath() string { return "data" }

func (c *typedCollection) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (c *typedCollection) ItemProps(ctx *filament.Context) (map[string]any, error) {
	return map[string]any{"label": ctx.String("type") + ": " + ctx.String("data.title")}, nil
}

func TestTypedCollectionScopesLazyFieldsWithoutMovingItemActionsOrSelectors(t *testing.T) {
	var submitted map[string]any
	body := newTypedCollection("body").Schema(func(ctx *filament.Context) (*filament.Schema, error) {
		if ctx.String("type") != "heading" {
			return filament.NewSchema(), nil
		}

		return filament.NewSchema(forms.NewTextInput("title").Required(true).Trim(true).Distinct()).LazyLoaded(func(ctx *filament.Context) (bool, error) {
			return ctx.String("title") == "First", nil
		}), nil
	}).ExtraItemActionsUsing(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{actions.NewAction("inspect").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) ([]any, error) {
			values, err := ctx.ParentRepeaterItemState()

			return []any{ctx.String("type"), values}, err
		}))}, nil
	})
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{body}).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"body": []map[string]any{
			{"type": "heading", "data": map[string]any{"title": "First", "extra": "ignored"}},
			{"type": "heading", "data": map[string]any{"title": "Second"}},
			{"type": "divider", "data": map[string]any{}},
		}}, nil
	}))
	state := map[string]any{
		"body": []string{"0", "1", "2"}, "body.0.type": "heading", "body.0.data.title": "First",
		"body.1.type": "heading", "body.1.data.title": "Second", "body.2.type": "divider",
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state).
		AssertProp("page.schema.0.schema.0.schema.0.props.label", "heading: First").
		AssertProp("page.schema.0.schema.0.schema.0.lazyLoaded.fields", []string{"body.0.data.title"}).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.type", "slot").
		AssertPropMissing("page.schema.0.schema.0.schema.0.schema.1")
	client.PostJSON(methodsURL, map[string]any{"component": "form.body.0", "form": "form", "method": "filament:load", "state": state}).
		AssertOK().AssertJSONPath("result.schema.1.key", "form.body.0.title").AssertJSONPath("result.schema.1.props.name", "body.0.data.title")
	client.PostJSON(methodsURL, call("form.body.0.@extraItemActions.inspect", "action", nil, state)).AssertOK().
		AssertJSONPath("result", []any{"heading", map[string]any{"title": "First"}})
	state["body.0.data.title"], state["body.1.data.title"] = "Ada", " Ada "
	assertErrors(t, client.PostJSON(methodsURL, call("form.body.0.@extraItemActions.inspect", "action", nil, state)), "body.0.data.title")
	assertErrors(t, submit(client, state), "body.0.data.title", "body.1.data.title")
	state["body.1.data.title"] = "Second"
	state["body"], state["body.0.data.title"], state["body.2.data.forged"] = []string{"1", "2", "0"}, "First", "ignored"
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted["body"], []map[string]any{
		{"type": "heading", "data": map[string]any{"title": "Second"}},
		{"type": "divider", "data": map[string]any{}},
		{"type": "heading", "data": map[string]any{"title": "First"}},
	})
}

func TestTypedCollectionRestoresProtectedFieldsOnlyForTheOriginalKeyAndType(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		newTypedCollection("body").Schema([]filament.Component{forms.NewTextInput("code").Disabled(true).SubmittedWhenDisabled(true).Default("new")}),
	}).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"body": []map[string]any{
			{"type": "heading", "data": map[string]any{"code": "one"}},
			{"type": "heading", "data": map[string]any{"code": "two"}},
			{"type": "paragraph", "data": map[string]any{"code": "three"}},
		}}, nil
	}))
	assertSubmitted(t, submit(client, map[string]any{
		"body": []string{"1", "0", "copy", "2"}, "body.0.type": "heading", "body.1.type": "heading",
		"body.copy.type": "heading", "body.2.type": "heading", "body.1.data.code": "forged",
	}))
	var want []map[string]any
	for _, code := range []string{"two", "one", "new", "new"} {
		want = append(want, map[string]any{"type": "heading", "data": map[string]any{"code": code}})
	}
	assertJSONEqual(t, submitted["body"], want)
}

func TestTypedCollectionRejectsInvalidKeysSelectorsAndWholeItemSubmissions(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{newTypedCollection("body")}))
	for _, patch := range []map[string]any{
		{"body": map[string]any{}},
		{"body": []map[string]any{{"type": "heading"}}},
		{"body": []string{"bad.key"}},
		{"body": []string{"a", "a"}},
		{"body.a.type": []string{"heading"}},
		{"body.a.data": map[string]any{"title": "raw"}},
		{"body.a": map[string]any{"type": "heading"}},
	} {
		state := map[string]any{"body": []string{"a"}, "body.a.type": "heading"}
		maps.Copy(state, patch)
		submit(client, state).AssertUnprocessable()
	}
}

func TestTypedCollectionClonesKeepNestedTypesButReplaceKeysAndClearRecordSelectors(t *testing.T) {
	children := newTypedCollection("children").Schema([]filament.Component{
		forms.NewRepeater("links").RecordIdentity(true).Schema([]filament.Component{forms.NewTextInput("url")}),
		forms.NewRepeater("notes").Schema([]filament.Component{forms.NewTextInput("text")}),
	})
	for _, typed := range []bool{true, false} {
		var parent filament.Field = forms.NewRepeater("body").Cloneable(true).Schema([]filament.Component{children})
		path := "children"
		if typed {
			parent = forms.NewBuilder("body").Cloneable(true).Blocks([]*forms.BuilderBlock{forms.NewBuilderBlock("group").Schema([]filament.Component{children})})
			path = "data.children"
		}
		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{parent}))
		source := "body.source." + path
		response := client.PostJSON(methodsURL, call("form.body", "clone", map[string]any{"item": "source"}, map[string]any{
			"body": []string{"source"}, "body.source.type": "group", source: []string{"child"}, source + ".child.type": "content",
			source + ".child.data.links": []string{"link"}, source + ".child.data.links.link._record": 17, source + ".child.data.links.link.url": "example.com",
			source + ".child.data.notes": []string{"note"}, source + ".child.data.notes.note.text": "Hello",
		})).AssertOK()
		changes := response.JSON[map[string]any]()["state"].(map[string]any)
		copyPath := "body." + changes["body"].([]any)[1].(string)
		child := changes[copyPath+"."+path].([]any)[0].(string)
		nested := copyPath + "." + path + "." + child
		link := changes[nested+".data.links"].([]any)[0].(string)
		note := changes[nested+".data.notes"].([]any)[0].(string)
		if child == "child" || link == "link" || note == "note" || typed && changes[copyPath+".type"] != "group" || changes[nested+".type"] != "content" ||
			changes[nested+".data.links."+link+"._record"] != nil || changes[nested+".data.links."+link+".url"] != "example.com" || changes[nested+".data.notes."+note+".text"] != "Hello" {
			t.Fatalf("got %v, want fresh keys with types and field values but no record selector", changes)
		}
	}
}
