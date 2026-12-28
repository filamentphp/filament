package filament_test

import (
	"maps"
	"reflect"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

const formState = "page.schema.0.props.state"

func TestKeyValueFieldsFillFromMapsListsAndLargeIntegers(t *testing.T) {
	type row struct {
		Key   string `json:"key"`
		Value any    `json:"value"`
	}
	page := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewKeyValue("typed"),
		forms.NewKeyValue("rows"),
		forms.NewKeyValue("letters"),
		forms.NewKeyValue("empty"),
		forms.NewKeyValue("defaulted").Default(map[string]string{"z": "Z", "a": "A"}),
	}).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"typed":   map[string]int{"b": 2, "a": 1},
			"rows":    []row{{"id", uint64(9007199254740993)}},
			"letters": []string{"A"},
			"empty":   map[string]any{},
		}, nil
	})).Get(editPage).AssertOK()
	state := page.Prop[map[string]any](formState)

	for path, expected := range map[string]any{
		"typed.0.key": "a", "typed.0.value": 1.0, "typed.1.key": "b",
		"rows.0.key": "id", "rows.0.value": "9007199254740993",
		"letters.0.key": "0", "letters.0.value": "A",
		"empty.0.key": "", "empty.0.value": nil,
		"defaulted.0.key": "a", "defaulted.1.key": "z",
	} {
		if actual, sent := state[path]; !sent || actual != expected {
			t.Errorf("%s is %#v, expected %#v", path, actual, expected)
		}
	}
}

func TestAKeyValueFieldRejectsStateThatIsNotNamedValues(t *testing.T) {
	newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewKeyValue("meta")}).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"meta": `{"a":1}`}, nil })).
		Get(editPage).AssertServerError()
}

func TestKeyValueRowSettingsResolveBesideTheFieldInsideARepeater(t *testing.T) {
	newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("products").Schema([]filament.Component{
			forms.NewTextInput("name"),
			forms.NewKeyValue("meta").ValuePlaceholder(func(ctx *filament.Context) (string, error) {
				return ctx.String("name") + " in " + ctx.ParentRepeaterStatePath(), nil
			}),
		}),
	}).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"products": []map[string]any{{"name": "Lamp"}}}, nil
	})).Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schema.1.schema.0.schema.1.props.placeholder", "Lamp in products")
}

func TestKeyValueButtonsCustomizeLikeOtherActions(t *testing.T) {
	confirm := func(action *actions.Action) *actions.Action {
		return action.Modal(schemas.NewModal().Heading("Confirm"))
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewKeyValue("meta").Reorderable(true).DeleteActionLabel("Remove").AddAction(confirm).DeleteAction(confirm).ReorderAction(confirm),
	}).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"meta": map[string]string{"a": "A", "b": "B"}}, nil
	}))
	state := client.Get(editPage).AssertOK().Prop[map[string]any](formState)

	for button, test := range map[string]struct {
		arguments map[string]any
		keys      []any
	}{
		"form.meta.@addButton.button":       {nil, []any{"a", "b", ""}},
		"form.meta.0.@deleteButton.button":  {nil, []any{"b"}},
		"form.meta.0.@reorderButton.button": {map[string]any{"items": []string{"1", "0"}}, []any{"b", "a"}},
	} {
		t.Run(button, func(t *testing.T) {
			body := client.PostJSON(methodsURL, call(button, "action", test.arguments, state)).AssertOK().JSON[map[string]any]()
			changed := maps.Clone(state)
			maps.Copy(changed, body["state"].(map[string]any))

			var keys []any
			for _, item := range changed["meta"].([]any) {
				keys = append(keys, changed["meta."+item.(string)+".key"])
			}
			if !reflect.DeepEqual(keys, test.keys) {
				t.Errorf("the keys are %v, expected %v", keys, test.keys)
			}
		})
	}
}

func TestHooksReadAKeyValueMapAndTheSubmitHandlerReadsTheSubmittedList(t *testing.T) {
	var read []any
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("source"),
		forms.NewKeyValue("meta").SubmitAsList(true),
	}).AfterStateUpdated(func(ctx *filament.Context) error {
		read = append(read, ctx.Get("meta"))
		ctx.Set("meta", []map[string]string{{"key": "b", "value": "B"}})
		read = append(read, ctx.Get("meta"))
		ctx.Set("meta", map[string]string{"c": "C"})
		read = append(read, ctx.Get("meta"))

		return nil
	}).SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
		read = append(read, ctx.Get("meta"))

		return nil
	}))
	state := map[string]any{
		"source": "a", "meta": []string{"x", "y"}, "meta.x.key": "a", "meta.x.value": "A", "meta.y.key": "", "meta.y.value": "",
	}
	hook := call("form", "afterStateUpdated", nil, state)
	hook["updated"] = []string{"source"}
	client.PostJSON(methodsURL, hook).AssertOK()
	client.PostJSON(methodsURL, call("form", "submit", nil, state)).AssertOK()

	expected := []any{
		map[string]any{"a": "A"},
		map[string]any{"b": "B"},
		map[string]any{"c": "C"},
		[]any{map[string]any{"key": "a", "value": "A"}},
	}
	if diff := gocmp.Diff(expected, read); diff != "" {
		t.Errorf("the callbacks read other values (-want +got):\n%s", diff)
	}
}
