package filament_test

import (
	"context"
	"errors"
	"net/http"
	"testing"

	"github.com/filamentphp/filament-go"
)

func TestASectionHoldsComponents(t *testing.T) {
	client := newPage(t,
		filament.NewSection("Welcome").
			WithDescription("Start here.").
			WithSchema(filament.NewText("Hello.")),
		filament.NewSection("Empty"),
	)

	client.Get(editPage).AssertOK().AssertProp("page.schema", []map[string]any{
		{
			"type":   "section",
			"props":  map[string]any{"heading": "Welcome", "description": "Start here."},
			"schema": []map[string]any{{"type": "text", "props": map[string]any{"content": "Hello."}}},
		},
		// Without a description or components, both are left out.
		{"type": "section", "props": map[string]any{"heading": "Empty"}},
	})
}

// badge is a custom component that renders the same way on every request.
type badge struct{ label string }

func (b badge) Node() filament.Node {
	return filament.Node{Type: "badge", Props: map[string]any{"label": b.label}}
}

// card is a custom container, as an app might write.
type card struct{ schema []filament.Component }

func (c card) Node() filament.Node {
	return filament.Node{Type: "card", Props: map[string]any{}}
}

func (c card) Components() []filament.Component { return c.schema }

// greeting is a custom component that renders for each request, with the
// values of the form around it.
type greeting struct{}

func (greeting) Node() filament.Node {
	return filament.Node{Type: "greeting", Props: map[string]any{"name": nil}}
}

func (greeting) Render(ctx *filament.Context) (filament.Node, error) {
	state := ctx.State

	if ctx.Value(failKey{}) != nil {
		return filament.Node{}, errors.New("the greeting failed")
	}

	return filament.Node{Type: "greeting", Props: map[string]any{"name": state.String("name")}}, nil
}

type failKey struct{}

// greetingCard is a custom container that renders for each request.
type greetingCard struct{ schema []filament.Component }

func (greetingCard) Node() filament.Node {
	return filament.Node{Type: "greeting-card", Props: map[string]any{"name": nil}}
}

func (greetingCard) Render(ctx *filament.Context) (filament.Node, error) {
	state := ctx.State

	return filament.Node{Type: "greeting-card", Props: map[string]any{"name": state.String("name")}}, nil
}

func (c greetingCard) Components() []filament.Component { return c.schema }

func TestCustomComponentsRender(t *testing.T) {
	client := newPage(t,
		badge{label: "New"},
		card{schema: []filament.Component{badge{label: "Inside"}}},
		greeting{},
		filament.NewForm("form").
			WithFill(func(*filament.Context) (any, error) { return map[string]any{"name": "Dan"}, nil }).
			WithSchema(filament.NewTextInput("name"), greeting{}, greetingCard{schema: []filament.Component{greeting{}}}),
	)

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0", map[string]any{"type": "badge", "props": map[string]any{"label": "New"}}).
		AssertProp("page.schema.1", map[string]any{
			"type":   "card",
			"props":  map[string]any{},
			"schema": []map[string]any{{"type": "badge", "props": map[string]any{"label": "Inside"}}},
		}).
		// Outside a form, the state is empty.
		AssertProp("page.schema.2", map[string]any{"type": "greeting", "props": map[string]any{"name": ""}}).
		AssertProp("page.schema.3.schema.1", map[string]any{"type": "greeting", "props": map[string]any{"name": "Dan"}}).
		AssertProp("page.schema.3.schema.2", map[string]any{
			"type":   "greeting-card",
			"props":  map[string]any{"name": "Dan"},
			"schema": []map[string]any{{"type": "greeting", "props": map[string]any{"name": "Dan"}}},
		})
}

func TestARendererErrorFailsThePage(t *testing.T) {
	client := newPage(t, greeting{})

	client.WithContext(func(ctx context.Context) context.Context {
		return context.WithValue(ctx, failKey{}, true)
	}).Get(editPage).AssertStatus(http.StatusInternalServerError)
}

func TestAFormInsideACustomContainerRendersAndSubmits(t *testing.T) {
	var submitted filament.FormState

	client := newPage(t, card{schema: []filament.Component{
		filament.NewForm("form").
			WithSubmit(func(ctx *filament.Context) error {
				state := ctx.State

				submitted = state

				return nil
			}).
			WithSchema(card{schema: []filament.Component{filament.NewTextInput("name").Required()}}),
	}})

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0.type", "form").
		AssertProp("page.schema.0.schema.0.props.action", formAction).
		AssertProp("page.methodsUrl", methodsURL).
		AssertProp("page.schema.0.schema.0.props.schemaKey", "form").
		AssertProp("page.schema.0.schema.0.props.state", map[string]any{"name": ""}).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.name", "name")

	client.From(editPage).PostJSON(formAction, map[string]any{}).AssertInvalid("name")
	client.From(editPage).PostJSON(formAction, map[string]any{"name": "Dan"}).AssertRedirectBack()

	if submitted.String("name") != "Dan" {
		t.Fatalf("submitted %v", submitted)
	}
}

func TestAFormNodeHasNoRoutesOrValues(t *testing.T) {
	node := filament.NewForm("form").WithSchema(filament.NewTextInput("name")).Node()

	client := newPage(t, nodeOnly{node})

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props", map[string]any{
		"action":      "",
		"schemaKey":   "form",
		"state":       map[string]any{},
		"submitLabel": "Save",
	})
}

// nodeOnly sends a node as it is.
type nodeOnly struct{ node filament.Node }

func (n nodeOnly) Node() filament.Node { return n.node }
