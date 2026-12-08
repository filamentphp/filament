package filamentlaravel_test

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestASectionHoldsComponents(t *testing.T) {
	client := newPage(t,
		filamentlaravel.NewSection("Welcome").
			Description("Start here.").
			Schema([]filamentlaravel.Component{filamentlaravel.NewText("Hello.")}),
		filamentlaravel.NewSection("Empty"),
	)

	client.Get(editPage).AssertOK().AssertProp("page.schema", []map[string]any{
		{
			"type":   "section",
			"props":  map[string]any{"heading": "Welcome", "description": "Start here."},
			"schema": []map[string]any{{"type": "text", "props": map[string]any{"content": "Hello."}}},
		},
		// Without a description or components, both are left out.
		{"type": "section", "props": map[string]any{"heading": "Empty", "description": nil}},
	})
}

// badge is a custom component that renders the same way on every request.
type badge struct{ label string }

func (b badge) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "badge", Props: map[string]any{"label": b.label}}
}

// divider is a custom component without props.
type divider struct{}

func (divider) Node() filamentlaravel.Node { return filamentlaravel.Node{Type: "divider"} }

// card is a custom container, as an app might write.
type card struct {
	filamentlaravel.ComponentBase[*card]
}

func newCard() *card {
	component := &card{}
	component.ComponentBase = filamentlaravel.NewComponentBase(component)

	return component
}

func (*card) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "card", Props: map[string]any{}}
}

// greeting is a custom component that renders for each request, with the
// values of the form around it.
type greeting struct{}

func (greeting) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "greeting", Props: map[string]any{"name": nil}}
}

func (greeting) Render(ctx *filamentlaravel.Context) (filamentlaravel.Node, error) {
	state := ctx.State

	if ctx.Value(failKey{}) != nil {
		return filamentlaravel.Node{}, errors.New("the greeting failed")
	}

	return filamentlaravel.Node{Type: "greeting", Props: map[string]any{"name": state.String("name")}}, nil
}

type failKey struct{}

// greetingCard is a custom container that renders for each request.
type greetingCard struct {
	filamentlaravel.ComponentBase[*greetingCard]
}

func newGreetingCard() *greetingCard {
	component := &greetingCard{}
	component.ComponentBase = filamentlaravel.NewComponentBase(component)

	return component
}

func (*greetingCard) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "greeting-card", Props: map[string]any{"name": nil}}
}

func (*greetingCard) Render(ctx *filamentlaravel.Context) (filamentlaravel.Node, error) {
	state := ctx.State

	return filamentlaravel.Node{Type: "greeting-card", Props: map[string]any{"name": state.String("name")}}, nil
}

func TestAFormsOwnExpressionReadsARepeaterAsItsItemKeys(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"members": map[string]any{"k1": map[string]any{}}}, nil
		}).
		SubmitLabel(filamentlaravel.When(filamentlaravel.State("members").IsIn("k1"), "Save k1", "Save")).
		Schema([]filamentlaravel.Component{filamentlaravel.NewRepeater("members")}))

	client.Get(editPage).AssertProp("page.schema.0.props.submitLabel", "Save k1")
}

func TestLayoutAndButtonLabelsCanComeFromCallbacks(t *testing.T) {
	plan := func(ctx *filamentlaravel.Context) string { return ctx.String("plan") }
	client := newPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"plan": "pro", "members": []any{map[string]any{}}}, nil
		}).
		SubmitLabel(func(ctx *filamentlaravel.Context) (string, error) { return "Save " + plan(ctx), nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("plan").Live(true),
			filamentlaravel.NewSection("Plan").
				Heading(func(ctx *filamentlaravel.Context) (string, error) { return "The " + plan(ctx) + " plan", nil }).
				Description(func(*filamentlaravel.Context) (string, error) { return "", nil }).
				Schema([]filamentlaravel.Component{filamentlaravel.NewText("").Content(func(ctx *filamentlaravel.Context) (string, error) {
					return "You're on " + plan(ctx) + ".", nil
				})}),
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}).AddLabel(func(ctx *filamentlaravel.Context) (string, error) {
				items, _ := ctx.Get("members").(filamentlaravel.Items)

				return fmt.Sprintf("Add member %d", len(items)+1), nil
			}),
		}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.submitLabel", "Save pro").
		AssertProp("page.schema.0.schema.1.props", map[string]any{"heading": "The pro plan", "description": nil}).
		AssertProp("page.schema.0.schema.1.schema.0.props.content", "You're on pro.").
		AssertProp("page.schema.0.schema.2.props.addLabel", "Add member 2")

	client.PostJSON(methodsURL, update("plan", map[string]any{"plan": "team", "members": []any{"0"}})).
		AssertOK().
		AssertJSONPath("schema.1.props.heading", "The team plan").
		AssertJSONPath("schema.1.schema.0.props.content", "You're on team.")
}

func TestCustomComponentsRender(t *testing.T) {
	client := newPage(t,
		badge{label: "New"},
		newCard().Schema([]filamentlaravel.Component{badge{label: "Inside"}}),
		greeting{},
		filamentlaravel.NewForm("form").
			FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"name": "Dan"}, nil }).
			Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name"), greeting{}, newGreetingCard().Schema([]filamentlaravel.Component{greeting{}})}),
		divider{},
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
		}).
		// Props are always an object.
		AssertProp("page.schema.4", map[string]any{"type": "divider", "props": map[string]any{}})
}

func TestTheFormSetsACustomComponentsKeyAndWhetherItsHiddenAroundItsTypeAndProps(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		newCard().Key("shown").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name").Required(true)}),
		newCard().Key("gone").Hidden(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("secret").Required(true)}),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.key", "form.shown").
		AssertPropMissing("page.schema.0.schema.0.hidden").
		AssertProp("page.schema.0.schema.0.schema.0.key", "form.shown.name").
		AssertProp("page.schema.0.schema.1", map[string]any{"type": "card", "key": "form.gone", "hidden": true, "props": map[string]any{}})

	// The browser hides what the form doesn't validate or submit.
	assertErrors(t, submit(client, map[string]any{"name": "", "secret": ""}), "name")
	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "secret": "x"}))
	assertJSONEqual(t, submitted, map[string]any{"name": "Dan"})
}

func TestTextCanBeKeyedHiddenAndShownByAnExpression(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("show"),
		filamentlaravel.NewText("Shown").Key("note").Visible(filamentlaravel.State("show").IsFilled()),
		filamentlaravel.NewText("Gone").Hidden(true),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1", map[string]any{
			"type":       "text",
			"key":        "form.note",
			"hiddenWhen": map[string]any{"not": map[string]any{"filled": map[string]any{"state": "show"}}},
			"props":      map[string]any{"content": "Shown"},
		}).
		AssertProp("page.schema.0.schema.2", map[string]any{"type": "text", "hidden": true, "props": map[string]any{}})
}

func TestARendererErrorFailsThePage(t *testing.T) {
	client := newPage(t, greeting{})

	client.WithContext(func(ctx context.Context) context.Context {
		return context.WithValue(ctx, failKey{}, true)
	}).Get(editPage).AssertStatus(http.StatusInternalServerError)
}

func TestAFormInsideACustomContainerRendersAndSubmits(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newPage(t, newCard().Schema([]filamentlaravel.Component{
		filamentlaravel.NewForm("form").
			SubmitUsing(func(_ *filamentlaravel.Context, values filamentlaravel.FormState) error {
				state := values

				submitted = state

				return nil
			}).
			Schema([]filamentlaravel.Component{newCard().Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name").Required(true)})}),
	}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0.type", "form").
		AssertProp("page.methodsUrl", methodsURL).
		AssertProp("page.schema.0.schema.0.key", "form").
		AssertProp("page.schema.0.schema.0.props.state", map[string]any{"name": ""}).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.name", "name")

	assertErrors(t, submit(client, map[string]any{}), "name")
	assertSubmitted(t, submit(client, map[string]any{"name": "Dan"}))

	if submitted.String("name") != "Dan" {
		t.Fatalf("submitted %v", submitted)
	}
}

func TestASectionHidesOrDisablesEverythingInsideIt(t *testing.T) {
	var submitted filamentlaravel.FormState

	company := func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("type") == "company", nil }

	client := newRawInputPage(t,
		recordingForm(&submitted).
			FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"plan": "free"}, nil }).
			Schema([]filamentlaravel.Component{
				filamentlaravel.NewSelect("type").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("person", "Person"), filamentlaravel.NewSelectOption("company", "Company")}).Default("person"),
				filamentlaravel.NewSection("Company").Key("company").Visible(company).Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("vat").Required(true),
					filamentlaravel.NewRepeater("directors").Required(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
				}),
				filamentlaravel.NewSection("Billing").Disabled(true).Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("plan"),
					filamentlaravel.NewRepeater("seats").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("email")}),
				}),
			}),
		filamentlaravel.NewSection("Hidden").Hidden(true).Schema([]filamentlaravel.Component{newShown()}),
	)

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1", map[string]any{"type": "section", "key": "form.company", "hidden": true, "props": map[string]any{}}).
		AssertProp("page.schema.0.schema.2.schema.0.props.disabled", true).
		AssertProp("page.schema.0.schema.2.schema.1.props.disabled", true).
		AssertProp("page.schema.1.hidden", true)

	// Neither a hidden section's fields nor a disabled one's are validated or
	// submitted.
	assertSubmitted(t, submit(client, map[string]any{"type": "person", "vat": "", "directors": []string{}, "plan": "pro", "seats": []string{}}))
	assertJSONEqual(t, submitted, map[string]any{"type": "person"})

	assertErrors(t, submit(client, map[string]any{"type": "company", "vat": "", "directors": []string{}, "plan": "free", "seats": []string{}}), "vat", "directors")

	// Nothing inside a hidden component can be called, and a disabled one's
	// writing methods are refused.
	client.PostJSON(methodsURL, map[string]any{"component": "shown", "method": "show"}).AssertNotFound()
	client.PostJSON(methodsURL, map[string]any{"component": "form.company.directors", "method": "add", "state": map[string]any{"type": "person"}}).AssertNotFound()
	client.PostJSON(methodsURL, map[string]any{"component": "form.seats", "method": "add", "state": map[string]any{"type": "person"}}).AssertStatus(http.StatusForbidden)
}

func TestAFormInsideADisabledComponentIsDisabled(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, filamentlaravel.NewSection("Locked").Disabled(true).Schema([]filamentlaravel.Component{
		recordingForm(&submitted).
			FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"plan": "free"}, nil }).
			Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("plan"),
				filamentlaravel.NewRepeater("seats").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("email")}),
			}),
	}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.schema.0.props.disabled", true)

	// It can't save, which would pass its handler none of its fields, or send
	// changes.
	for _, method := range []string{"submit", "afterStateUpdated"} {
		client.PostJSON(methodsURL, map[string]any{"component": "form", "method": method, "state": map[string]any{"plan": "pro", "seats": []string{}}}).
			AssertStatus(http.StatusForbidden).
			AssertSee("This component is disabled.")
	}

	if submitted != nil {
		t.Errorf("got the submission %v, want none", submitted)
	}

	client.PostJSON(methodsURL, map[string]any{"component": "form.seats", "method": "add", "state": map[string]any{"plan": "free", "seats": []string{}}}).
		AssertStatus(http.StatusForbidden)
}

// shown is a custom component with a method.
type shown struct {
	filamentlaravel.ComponentBase[*shown]
}

func newShown() *shown {
	component := &shown{}
	component.ComponentBase = filamentlaravel.NewComponentBase(component)

	return component.Key("shown")
}

func (*shown) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "shown", Props: map[string]any{}}
}

func (*shown) Methods() map[string]filamentlaravel.Method {
	return map[string]filamentlaravel.Method{
		"show": filamentlaravel.NewMethod(func(*filamentlaravel.Context, struct{}) (string, error) { return "shown", nil }),
	}
}

func TestASectionsSchemaCallbackChangesTheFieldsWithTheFormsState(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"type": "person"}, nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("type").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("person", "Person"), filamentlaravel.NewSelectOption("company", "Company")}).Live(true),
			filamentlaravel.NewSection("Details").Key("details").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
				if ctx.String("type") == "company" {
					return []filamentlaravel.Component{
						filamentlaravel.NewTextInput("company_name").Required(true),
						filamentlaravel.NewTextInput("vat").Default("GB"),
					}, nil
				}

				return []filamentlaravel.Component{filamentlaravel.NewTextInput("first_name").Required(true)}, nil
			}),
		}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"type": "person", "first_name": ""}).
		AssertProp("page.schema.0.schema.1.schema.0.key", "form.details.first_name")

	// A live change renders the new fields, and the browser gets their
	// defaults.
	client.PostJSON(methodsURL, update("type", map[string]any{"type": "company", "first_name": "Ada"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"company_name": "", "vat": "GB"}).
		AssertJSONPath("schema.1.schema.0.key", "form.details.company_name").
		AssertJSONPath("schema.1.schema.1.props.name", "vat")

	// A field that left the schema isn't validated or submitted.
	assertSubmitted(t, submit(client, map[string]any{"type": "company", "first_name": "", "company_name": "Acme", "vat": "GB1"}))
	assertJSONEqual(t, submitted, map[string]any{"company_name": "Acme", "type": "company", "vat": "GB1"})
	assertErrors(t, submit(client, map[string]any{"type": "company"}), "company_name")
}

func TestTwoComponentsASchemaCallbackReturnsWithOneKeyFailTheRequest(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewSection("Group").Schema(func(*filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			return []filamentlaravel.Component{filamentlaravel.NewTextInput("name"), filamentlaravel.NewTextInput("name")}, nil
		}),
	}))

	submit(client, map[string]any{}).AssertInternalServerError()
}
