package filament_test

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// rating is a custom field built only from the package's public API, as an
// app's or a third-party module's would be: it holds a number of stars.
type rating struct {
	filament.FieldBase[*rating]

	stars filament.Prop[int]
}

var _ filament.Field = (*rating)(nil)

func newRating(name string) *rating {
	field := &rating{stars: filament.NewProp[int](5)}
	field.FieldBase = filament.NewFieldBase(field, "rating", name)

	return field
}

func (r *rating) Stars[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](stars V) *rating {
	r.stars = filament.NewProp[int](stars)

	return r
}

func (r *rating) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{"stars": r.stars}, nil
}

func (r *rating) BrowserState(_ *filament.Context, value any) (any, error) {
	if number, ok := wholeNumber(value); ok {
		return number, nil
	}

	return value, nil
}

func (r *rating) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if value == nil {
		return field.RequiredError(nil), nil
	}

	stars, err := r.stars.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if number, ok := wholeNumber(value); !ok || number < 1 || number > stars {
		return fmt.Sprintf("The %s field must be between 1 and %d stars.", field.ValidationLabel(), stars), nil
	}

	return "", nil
}

func (r *rating) SubmittedState(_ *filament.Context, value any) (any, error) {
	number, _ := wholeNumber(value)

	return number, nil
}

func (r *rating) Validate() error {
	if stars, fixed := r.stars.Value(); fixed && stars < 1 {
		return errors.New("it has Stars(0), which shows no stars")
	}

	return nil
}

func (r *rating) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"describe": filament.NewMethod(func(ctx *filament.Context, arguments struct {
			Value int `json:"value"`
		},
		) (map[string]string, error) {
			stars, err := r.stars.Resolve(ctx)

			return map[string]string{"text": fmt.Sprintf("%d of %d stars", arguments.Value, stars)}, err
		}),
	}
}

// wholeNumber returns value as an int when it's a whole number, however JSON
// decoded it.
func wholeNumber(value any) (int, bool) {
	switch value := value.(type) {
	case int:
		return value, true
	case float64:
		return int(value), value == math.Trunc(value)
	case json.Number:
		number, err := value.Int64()

		return int(number), err == nil
	}

	return 0, false
}

func ratingForm(submitted *map[string]any) *forms.Form {
	return recordingForm(submitted).Schema([]filament.Component{
		forms.NewSelect("scale").Options([]forms.SelectOption{forms.NewSelectOption("5", "Five"), forms.NewSelectOption("10", "Ten")}).Default("5").Live(true),
		newRating("score").
			Required(true).
			Label("Score").
			LiveOnBlur(true).
			Stars(func(ctx *filament.Context) (int, error) {
				if ctx.String("scale") == "10" {
					return 10, nil
				}

				return 5, nil
			}).
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("summary", fmt.Sprintf("Rated %v", ctx.Get("score")))

				return nil
			}),
		forms.NewTextInput("summary"),
		newRating("bonus").Hidden(func(ctx *filament.Context) (bool, error) {
			return ctx.String("scale") != "10", nil
		}),
	})
}

func TestACustomFieldRendersWithEveryFieldsPropsAndItsOwn(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, ratingForm(&submitted))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.type", "rating").
		AssertProp("page.schema.0.schema.1.key", "form.score").
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name":       "score",
			"label":      "Score",
			"helperText": nil,
			"required":   true,
			"disabled":   false,
			"live":       map[string]any{"onBlur": true, "debounce": nil},
			"stars":      5,
		}).
		// Hidden like any field: in its place, without props.
		AssertProp("page.schema.0.schema.3.hidden", true).
		AssertProp("page.schema.0.schema.3.props", map[string]any{})

	// Its own props follow the form's state, as Filament's fields' do.
	response := client.PostJSON(methodsURL, update("scale", map[string]any{"scale": "10", "score": nil, "summary": "", "bonus": nil})).AssertOK()
	assertJSONEqual(t, response.JSON[map[string]any]()["schema"].([]any)[1].(map[string]any)["props"].(map[string]any)["stars"], 10)
}

type ratingWithHelp struct{ *rating }

var _ filament.HasDefaultActions = (*ratingWithHelp)(nil)

func (*ratingWithHelp) DefaultActions(ctx *filament.Context) (map[string]filament.Surface, error) {
	if ctx == nil || ctx.String("scale") != "5" {
		return nil, nil
	}
	ctx.Set("scale", "10")

	return map[string]filament.Surface{"help": schemas.NewModal().Heading("Out of five")}, nil
}

func TestACustomFieldsDefaultModalsCannotChangeTheFormState(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("scale").Default("5"), &ratingWithHelp{newRating("score")},
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.surfaces.help.props.heading", "Out of five").
		AssertProp("page.schema.0.props.state.scale", "5")
}

func TestACustomFieldBuiltFromAnAttributeKeepsTheCaseAndGetsItsLabel(t *testing.T) {
	field := filament.FromAttribute(invoiceTotal, newRating)
	if got := field.AttributeCase(); got != invoiceTotal {
		t.Fatalf("got %v, want invoiceTotal", got)
	}
	newPage(t, forms.NewForm("form").Schema([]filament.Component{field})).
		Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.type", "rating").
		AssertProp("page.schema.0.schema.0.props.name", "total").
		AssertProp("page.schema.0.schema.0.props.label", "Invoice total")
}

func TestACustomFieldValidatesAndConvertsItsValue(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, ratingForm(&submitted))
	state := map[string]any{"scale": "5", "summary": "", "bonus": nil}

	errors := assertErrors(t, submit(client, holding(state, map[string]any{"score": nil})), "score")
	assertJSONEqual(t, errors["score"], "The score field is required.")

	errors = assertErrors(t, submit(client, holding(state, map[string]any{"score": 7})), "score")
	assertJSONEqual(t, errors["score"], "The score field must be between 1 and 5 stars.")

	// The shown rating follows the scale, and the hidden one isn't validated.
	assertSubmitted(t, submit(client, holding(state, map[string]any{"scale": "10", "score": 7, "bonus": 2})))
	assertSubmitted(t, submit(client, holding(state, map[string]any{"score": 3, "bonus": 99})))
	assertErrors(t, submit(client, holding(state, map[string]any{"score": 7.5})), "score")

	assertSubmitted(t, submit(client, holding(state, map[string]any{"score": 4.0})))

	if got := submitted["score"]; got != 4 {
		t.Fatalf("submitted the score %#v, want the int 4", got)
	}
}

func TestACustomFieldRunsItsHookAndItsMethods(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, ratingForm(&submitted))

	client.PostJSON(methodsURL, update("score", map[string]any{"scale": "5", "score": 3, "summary": "", "bonus": nil})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"summary": "Rated 3"})

	client.PostJSON(methodsURL, map[string]any{
		"component": "form.score", "method": "describe", "arguments": map[string]any{"value": 3},
		"state": map[string]any{"scale": "10", "score": 3, "summary": "", "bonus": nil},
	}).
		AssertOK().
		AssertJSONPath("result", map[string]any{"text": "3 of 10 stars"})
}

func TestACustomFieldsProblemsStopTheApp(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(
		filament.NewPage("settings").Content([]filament.Component{forms.NewForm("settings").Schema([]filament.Component{newRating("score").Stars(0)})}),
	))

	want := wantStartupError(`panel "admin", page "settings", form "settings", field "score": it has Stars(0), which shows no stars`)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
}

func TestACustomFieldStartsWithItsDefaultUnlessTheFormFillsIt(t *testing.T) {
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"filled": 1}, nil
		}).
		Schema([]filament.Component{
			forms.NewSelect("scale").Options([]forms.SelectOption{forms.NewSelectOption("5", "Five"), forms.NewSelectOption("10", "Ten")}).Default("10"),
			newRating("fixed").Default(4.0),
			newRating("callback").Default(func(ctx *filament.Context) (any, error) {
				if ctx.String("scale") == "10" {
					return 9, nil
				}

				return 3, nil
			}),
			newRating("expression").Default(filament.When(filament.State("scale").Is("10"), 8, 4)),
			// The last call replaces an earlier callback.
			newRating("replaced").Default(func(*filament.Context) (any, error) { return 2, nil }).Default(5),
			// Defaults are transformed like filled values.
			newRating("transformed").Default(2).FillUsing(func(_ *filament.Context, value any) (any, error) {
				stars, _ := wholeNumber(value)

				return stars + 1, nil
			}),
			newRating("filled").Default(5),
			newRating("none"),
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"scale": "10", "fixed": 4, "callback": 9, "expression": 8, "replaced": 5, "transformed": 3, "filled": 1, "none": nil,
	})
}

func TestACustomFieldWithItemsCannotHaveADefaultYet(t *testing.T) {
	field := &tasks{}
	field.FieldBase = filament.NewFieldBase(field, "tasks", "tasks")
	err := startupError(filament.NewPanel("admin").Pages(
		filament.NewPage("settings").Content([]filament.Component{forms.NewForm("settings").Schema([]filament.Component{field.Default([]any{})})}),
	))

	want := wantStartupError(`panel "admin", page "settings", form "settings", field "tasks": it has Default(), which a field with items doesn't support yet`)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
}

type checklist struct {
	filament.FieldBase[*checklist]
	count  filament.Prop[int]
	simple string
}

var _ filament.Field = (*checklist)(nil)

func (c *checklist) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (c *checklist) ItemSchema() *filament.Prop[*filament.Schema] {
	schema := filament.NewProp[*filament.Schema](filament.NewSchema(forms.NewTextInput("title")))

	return &schema
}

func (c *checklist) SimpleItem() string { return c.simple }

func (c *checklist) DefaultState(ctx *filament.Context) (any, error) {
	count, err := c.count.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if err := c.CheckDefaultItems(ctx, count); err != nil {
		return nil, err
	}

	return make([]any, count), nil
}

func (c *checklist) LocalItemSupport() filament.LocalItemSupport {
	return filament.LocalItemSupport{Component: c}
}

func (c *checklist) LocalDefaultItemCount() (int, bool) {
	count, fixed := c.count.Value()

	return count, fixed && (c.simple == "" || count == 0)
}

func TestACustomFieldWithItemsChecksTheRemainingBudgetBeforeAllocatingDefaults(t *testing.T) {
	field := &checklist{count: filament.NewProp[int](2)}
	field.FieldBase = filament.NewFieldBase(field, "checklist", "tasks")
	client := newPage(t, forms.NewForm("form").MaxItemsForProcessing(2).Schema([]filament.Component{
		field.FillUsing(func(_ *filament.Context, value any) (any, error) {
			t.Error("unexpected fill of over-budget defaults")

			return value, nil
		}),
		forms.NewRepeater("notes"),
	}))
	client.PostJSON(methodsURL, update("notes", map[string]any{"notes": []string{"a"}})).AssertUnprocessable().AssertInvalid("state")
}

func TestACustomFieldWithItemsDeclaresWhichDefaultsTheBrowserCanCreate(t *testing.T) {
	for _, test := range []struct {
		name  string
		field *checklist
		mode  string
		count int
	}{
		{"fixed", &checklist{count: filament.NewProp[int](2)}, "create", 2},
		{"negative", &checklist{count: filament.NewProp[int](-1)}, "copy", 0},
		{"empty simple", &checklist{count: filament.NewProp[int](0), simple: "title"}, "create", 0},
		{"positive simple", &checklist{count: filament.NewProp[int](1), simple: "title"}, "copy", 0},
		{"server only", &checklist{count: filament.NewProp[int](func(*filament.Context) (int, error) { return 1, nil })}, "copy", 0},
	} {
		t.Run(test.name, func(t *testing.T) {
			test.field.FieldBase = filament.NewFieldBase(test.field, "checklist", "tasks")
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
				forms.NewRepeater("projects").DefaultItems(0).Schema([]filament.Component{test.field}),
			}))
			inner := map[string]any{"mode": "create", "limit": 100}
			if test.count > 0 {
				inner["defaultItems"] = test.count
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.localItems.fields", map[string]any{
				"projects":              map[string]any{"mode": test.mode, "limit": 100},
				"projects.__fi__.tasks": inner,
			})
		})
	}
}

// tasks is a custom field whose value is a list of tasks, each holding a
// title and a done flag.
type tasks struct {
	filament.FieldBase[*tasks]
	identity string
}

var _ filament.Field = (*tasks)(nil)

func (t *tasks) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (t *tasks) ItemSchema() *filament.Prop[*filament.Schema] {
	schema := filament.NewProp[*filament.Schema](filament.NewSchema(forms.NewTextInput("title"), forms.NewTextInput("done")))
	return &schema
}

func (t *tasks) ItemIdentity() string {
	return t.identity
}

func (t *tasks) ItemProps(ctx *filament.Context) (map[string]any, error) {
	return map[string]any{
		"done": ctx.String("done") == "yes",
		"item": filament.NewProp[bool](filament.State("done").Is("yes")),
	}, nil
}

func TestACustomFieldWithItemsSendsPropsForEachItemReadInsideIt(t *testing.T) {
	field := &tasks{}
	field.FieldBase = filament.NewFieldBase(field, "tasks", "tasks")

	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"tasks": []any{
				map[string]any{"title": "Write", "done": "yes"},
				map[string]any{"title": "Ship", "done": "no"},
			}}, nil
		}).
		Schema([]filament.Component{field}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.type", "collection-item").
		AssertPropMissing("page.schema.0.schema.0.schema.0.expressions.item").
		AssertProp("page.schema.0.schema.0.schema.0.props", map[string]any{"item": "0", "done": true}).
		AssertProp("page.schema.0.schema.0.schema.1.props", map[string]any{"item": "1", "done": false})
}

func TestACustomIdentityIsALiteralItemKeyInEntryExpressions(t *testing.T) {
	field := &tasks{identity: "@odata.id"}
	field.FieldBase = filament.NewFieldBase(field, "tasks", "tasks")
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"tasks": []any{map[string]any{"@odata.id": "Tasks(7)"}}}, nil
		}).
		Schema([]filament.Component{
			field,
			infolists.NewTextEntry("saved").State(filament.State("tasks.0.@odata.id").Is("Tasks(7)")),
		}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.state", true)
}

// tags is a custom field whose value is a flat list of tags, each item
// holding one tag.
type tags struct {
	filament.FieldBase[*tags]
}

var _ filament.Field = (*tags)(nil)

func (t *tags) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (t *tags) ItemSchema() *filament.Prop[*filament.Schema] {
	schema := filament.NewProp[*filament.Schema](filament.NewSchema(forms.NewTextInput("tag")))

	return &schema
}

func (t *tags) SimpleItem() string { return "tag" }

func (t *tags) ItemType() string { return "tag-item" }

func TestACustomFieldWithSimpleItemsFillsAndSubmitsAFlatList(t *testing.T) {
	field := &tags{}
	field.FieldBase = filament.NewFieldBase(field, "tags", "tags")

	var submitted map[string]any

	client := newPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"tags": []any{"news", "go"}}, nil
		}).
		Schema([]filament.Component{field}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.type", "tag-item").
		AssertProp("page.schema.0.schema.0.schema.0.props", map[string]any{"item": "0"}).
		AssertProp("page.schema.0.props.state", map[string]any{"tags": []any{"0", "1"}, "tags.0.tag": "news", "tags.1.tag": "go"})

	assertSubmitted(t, submit(client, map[string]any{"tags": []string{"1", "0"}, "tags.0.tag": "news", "tags.1.tag": "rust"}))
	assertJSONEqual(t, submitted, map[string]any{"tags": []any{"rust", "news"}})
}

func TestSettersRejectANilCallback(t *testing.T) {
	for name, set := range map[string]func(){
		"built-in": func() { forms.NewTextInput("title").Label((func(*filament.Context) (string, error))(nil)) },
		"custom":   func() { newRating("stars").Stars((func(*filament.Context) (int, error))(nil)) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered == nil || !strings.Contains(fmt.Sprint(recovered), "not a nil func") {
					t.Fatalf("got %v, want a panic about the nil callback", recovered)
				}
			}()

			set()
		})
	}
}
