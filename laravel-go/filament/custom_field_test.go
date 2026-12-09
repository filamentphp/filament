package filamentlaravel_test

import (
	"encoding/json"
	"fmt"
	"math"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

// rating is a custom field built only from the package's public API, as an
// app's or a third-party module's would be: it holds a number of stars.
type rating struct {
	filamentlaravel.FieldBase[*rating]

	stars filamentlaravel.Prop[int]
}

var _ filamentlaravel.Field = (*rating)(nil)

func newRating(name string) *rating {
	field := &rating{stars: filamentlaravel.NewProp[int](5)}
	field.FieldBase = filamentlaravel.NewFieldBase(field, "rating", name)

	return field
}

func (r *rating) Stars[V int | func(ctx *filamentlaravel.Context) (int, error) | filamentlaravel.Expression[int]](stars V) *rating {
	r.stars = filamentlaravel.NewProp[int](stars)

	return r
}

func (r *rating) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{"stars": r.stars}, nil
}

func (r *rating) BrowserState(_ *filamentlaravel.Context, value any) (any, error) {
	if number, ok := wholeNumber(value); ok {
		return number, nil
	}

	return value, nil
}

func (r *rating) ValidateState(ctx *filamentlaravel.Context, value any, field filamentlaravel.ResolvedField) (string, error) {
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

func (r *rating) SubmittedState(_ *filamentlaravel.Context, value any) (any, error) {
	number, _ := wholeNumber(value)

	return number, nil
}

func (r *rating) Problems() []string {
	if stars, fixed := r.stars.Value(); fixed && stars < 1 {
		return []string{"it has Stars(0), which shows no stars"}
	}

	return nil
}

func (r *rating) Methods() map[string]filamentlaravel.Method {
	return map[string]filamentlaravel.Method{
		"describe": filamentlaravel.NewMethod(func(ctx *filamentlaravel.Context, arguments struct {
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

func ratingForm(submitted *map[string]any) *filamentlaravel.Form {
	return recordingForm(submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewSelect("scale").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("5", "Five"), filamentlaravel.NewSelectOption("10", "Ten")}).Default("5").Live(true),
		newRating("score").
			Required(true).
			Label("Score").
			LiveOnBlur().
			Stars(func(ctx *filamentlaravel.Context) (int, error) {
				if ctx.String("scale") == "10" {
					return 10, nil
				}

				return 5, nil
			}).
			AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.Set("summary", fmt.Sprintf("Rated %v", ctx.Get("score")))

				return nil
			}),
		filamentlaravel.NewTextInput("summary"),
		newRating("bonus").Hidden(func(ctx *filamentlaravel.Context) (bool, error) {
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
	err := startupError(filamentlaravel.NewPanel("admin").Pages(
		filamentlaravel.NewPage("settings").Schema([]filamentlaravel.Component{filamentlaravel.NewForm("settings").Schema([]filamentlaravel.Component{newRating("score").Stars(0)})}),
	))

	want := wantStartupError(`panel "admin", page "settings", form "settings", field "score": it has Stars(0), which shows no stars`)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
}

// tasks is a custom field whose value is a list of tasks, each holding a
// title and a done flag.
type tasks struct {
	filamentlaravel.FieldBase[*tasks]
}

var _ filamentlaravel.Field = (*tasks)(nil)

func (t *tasks) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (t *tasks) ItemSchema() []filamentlaravel.Component {
	return []filamentlaravel.Component{filamentlaravel.NewTextInput("title"), filamentlaravel.NewTextInput("done")}
}

func (t *tasks) ItemProps(ctx *filamentlaravel.Context) (map[string]any, error) {
	return map[string]any{"done": ctx.String("done") == "yes"}, nil
}

func TestACustomFieldWithItemsSendsPropsForEachItemReadInsideIt(t *testing.T) {
	field := &tasks{}
	field.FieldBase = filamentlaravel.NewFieldBase(field, "tasks", "tasks")

	client := newPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"tasks": []any{
				map[string]any{"title": "Write", "done": "yes"},
				map[string]any{"title": "Ship", "done": "no"},
			}}, nil
		}).
		Schema([]filamentlaravel.Component{field}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props", map[string]any{"item": "0", "done": true}).
		AssertProp("page.schema.0.schema.0.schema.1.props", map[string]any{"item": "1", "done": false})
}
