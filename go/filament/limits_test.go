package filament_test

import (
	"fmt"
	"net/http"
	"testing"

	"github.com/filamentphp/filament-go"
)

func TestARepeaterHoldsAtMostItsMaxItemsAndTheBrowsersItemKeysAsAList(t *testing.T) {
	var submitted filament.FormState

	hooks := 0
	client := newRawInputPage(t, recordingForm(&submitted).Schema(
		filament.NewTextInput("title").AfterStateUpdated(func(*filament.Context) error {
			hooks++

			return nil
		}),
		filament.NewRepeater("members").MaxItems(2).Schema(filament.NewTextInput("name")),
		filament.NewRepeater("notes").Schema(filament.NewTextInput("text")),
	))
	state := func(keys any) map[string]any { return map[string]any{"title": "", "members": keys, "notes": []any{}} }

	// More items than the repeater holds fail the request, whichever method
	// it calls.
	for _, method := range []string{"afterStateUpdated", "submit"} {
		client.PostJSON(methodsURL, map[string]any{"component": "form", "method": method, "state": state([]string{"a", "b", "c"})}).
			AssertUnprocessable().
			AssertInvalid("members")
	}

	keys := make([]string, filament.DefaultMaxItems+1)
	for index := range keys {
		keys[index] = fmt.Sprintf("k%d", index)
	}

	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "afterStateUpdated", "state": map[string]any{"title": "", "members": []any{}, "notes": keys}}).
		AssertUnprocessable().
		AssertInvalid("notes")

	// Adding or duplicating at the most changes nothing.
	for method, arguments := range map[string]map[string]any{"add": {}, "duplicate": {"item": "a"}} {
		client.PostJSON(methodsURL, call("form.members", method, arguments, holding(state([]string{"a", "b"}), map[string]any{"members.a.name": "", "members.b.name": ""}))).
			AssertOK().
			AssertJSONMissingPath("state")
	}

	// The browser sends item keys as a list, so anything else holds no items.
	client.PostJSON(methodsURL, update("members", state(map[string]any{"x": map[string]any{}}))).
		AssertOK().
		AssertJSONPath("state.members", []any{})

	// Changes to the same field run its hook once, and paths that aren't
	// fields run nothing.
	updated := make([]string, 0, 800)
	for index := range 400 {
		updated = append(updated, "title", fmt.Sprintf("nope.%d", index))
	}

	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "afterStateUpdated", "state": state([]any{}), "updated": updated}).AssertOK()

	if hooks != 1 {
		t.Fatalf("the hook ran %d times, want 1", hooks)
	}
}

func TestAFieldsAndAFormsMaxItemsCallbacksDontReadTheFormsState(t *testing.T) {
	var submitted filament.FormState

	// A limit read from the state the browser sent would let the user raise
	// it.
	limit := func(raised int) func(ctx *filament.Context) (int, error) {
		return func(ctx *filament.Context) (int, error) {
			if ctx.State.String("limit") != "" {
				return raised, nil
			}

			return 2, nil
		}
	}

	client := newRawInputPage(t, recordingForm(&submitted).MaxItems(limit(100)).Schema(
		filament.NewTextInput("limit"),
		filament.NewRepeater("members").MaxItems(limit(100)),
		filament.NewRepeater("notes"),
	))

	state := func(members, notes []string) map[string]any {
		return map[string]any{"limit": "raise", "members": members, "notes": notes}
	}

	client.PostJSON(methodsURL, update("members", state([]string{"a", "b", "c"}, []string{}))).
		AssertUnprocessable().
		AssertInvalid("members")

	client.PostJSON(methodsURL, update("notes", state([]string{}, []string{"a", "b", "c"}))).
		AssertUnprocessable().
		AssertInvalid("state")

	// Adding at the most changes nothing.
	client.PostJSON(methodsURL, call("form.members", "add", map[string]any{}, state([]string{"a", "b"}, []string{}))).
		AssertOK().
		AssertJSONMissingPath("state")
}

func TestAMethodRequestWithMoreValuesThanTheFrameworkAllowsFailsWithA413(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).Schema(filament.NewTextInput("title")))

	// Laravel Go counts each JSON object member and list element against its
	// input limit, 1,000 by default, so a request's state can't make the form
	// resolve without end.
	state := map[string]any{}
	for index := range 1000 {
		state[fmt.Sprintf("extra%d", index)] = ""
	}

	client.PostJSON(methodsURL, update("title", state)).AssertStatus(http.StatusRequestEntityTooLarge)
}

func TestARequestFillsTheFormOnceHoweverManyTimesItNeedsTheInitialValues(t *testing.T) {
	var submitted filament.FormState

	fills := 0
	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			fills++

			return map[string]any{"locked": "kept"}, nil
		}).
		Schema(
			filament.NewTextInput("title").Live(true).AfterStateUpdated(func(*filament.Context) error { return nil }),
			filament.NewTextInput("locked").Disabled(true),
		))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hi", "locked": "changed"},
		"updated":   []string{"title"},
	}).AssertOK()

	if fills != 1 {
		t.Fatalf("the form filled %d times", fills)
	}
}

func TestARequestRunsARepeatersCallbacksOnceForEachSetOfValuesHoweverManyItemsItHas(t *testing.T) {
	runs := func(count int) int {
		var submitted filament.FormState

		runs := 0
		client := newRawInputPage(t, recordingForm(&submitted).Schema(
			filament.NewTextInput("title").Live(true),
			filament.NewRepeater("members").
				Disabled(func(*filament.Context) (bool, error) {
					runs++

					return false, nil
				}).
				Schema(filament.NewTextInput("name"), filament.NewTextInput("role")),
		))

		state := map[string]any{"title": "Hi"}
		keys := []string{}

		for index := range count {
			key := fmt.Sprint(index)
			keys = append(keys, key)
			state["members."+key+".name"] = key
			state["members."+key+".role"] = ""
		}

		state["members"] = keys

		client.PostJSON(methodsURL, update("title", state)).AssertOK()

		return runs
	}

	if one, ten := runs(1), runs(10); one != ten {
		t.Fatalf("the callback ran %d times with one item and %d with ten", one, ten)
	}
}

func TestAFormsFieldsWithItemsHoldAtMostItsMaxItemsTogether(t *testing.T) {
	var submitted filament.FormState

	nested := func() *filament.Repeater {
		return filament.NewRepeater("outer").Schema(filament.NewRepeater("inner").Schema(filament.NewTextInput("b")))
	}
	client := newRawInputPage(t, recordingForm(&submitted).MaxItems(12).Schema(nested()))

	// Each repeater holds few enough, and every item counts, the outer ones
	// too, so 3 and 3 × 3 fit, but not 2 more.
	state := map[string]any{"outer": []string{"o1", "o2", "o3"}}
	for _, outer := range []string{"o1", "o2", "o3"} {
		state["outer."+outer+".inner"] = []string{"a", "b", "c"}
	}

	client.PostJSON(methodsURL, update("outer", state)).AssertOK()

	state["outer.o3.inner"] = []string{"a", "b", "c", "d", "e"}
	client.PostJSON(methodsURL, update("outer", state)).AssertUnprocessable().AssertInvalid("state")

	// The items count across the passes that reset a disabled repeater to the
	// server's items, which then get the browser's values for the fields that
	// appear in them for the browser's values.
	inner := filament.NewSection("Tags").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
		if ctx.String("/mode") != "tags" {
			return nil, nil
		}

		return []filament.Component{filament.NewRepeater("inner")}, nil
	})
	client = newRawInputPage(t, recordingForm(&submitted).MaxItems(5).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"outer": []any{map[string]any{}}}, nil }).
		Schema(filament.NewTextInput("mode"), filament.NewRepeater("notes"), filament.NewRepeater("outer").Disabled(true).Schema(inner)))

	state = map[string]any{"mode": "tags", "notes": []string{"n1", "n2"}, "outer": []string{}, "outer.0.inner": []string{"a", "b"}}
	client.PostJSON(methodsURL, update("notes", state)).AssertOK()

	state["notes"] = []string{"n1", "n2", "n3", "n4"}
	client.PostJSON(methodsURL, update("notes", state)).AssertUnprocessable().AssertInvalid("state")
}

func TestTooManyItemsFromTheServerFailWithAnErrorNamingTheField(t *testing.T) {
	var submitted filament.FormState

	three := []any{map[string]any{}, map[string]any{}, map[string]any{}}

	// A fill with more items than the repeater holds is the app's mistake.
	newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"members": three}, nil }).
		Schema(filament.NewRepeater("members").MaxItems(2))).
		Get(editPage).AssertStatus(http.StatusInternalServerError)

	// So is a hook that sets them.
	client := newRawInputPage(t, recordingForm(&submitted).Schema(
		filament.NewTextInput("seed").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("members", three)

			return nil
		}),
		filament.NewRepeater("members").MaxItems(2),
	))

	client.PostJSON(methodsURL, update("seed", map[string]any{"seed": "x", "members": []any{}})).
		AssertStatus(http.StatusInternalServerError)
}
