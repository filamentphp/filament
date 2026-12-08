package filamentlaravel_test

import (
	"fmt"
	"net/http"
	"strings"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestARepeaterHoldsAtMostItsMaxItemsAndTheBrowsersItemKeysAsAList(t *testing.T) {
	var submitted filamentlaravel.FormState

	hooks := 0
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("title").AfterStateUpdated(func(*filamentlaravel.Context) error {
			hooks++

			return nil
		}),
		filamentlaravel.NewRepeater("members").MaxItems(2).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
		filamentlaravel.NewRepeater("notes").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("text")}),
	}))
	state := func(keys any) map[string]any { return map[string]any{"title": "", "members": keys, "notes": []any{}} }

	// More items than the repeater holds fail the request, whichever method
	// it calls.
	for _, method := range []string{"afterStateUpdated", "submit"} {
		client.PostJSON(methodsURL, map[string]any{"component": "form", "method": method, "state": state([]string{"a", "b", "c"})}).
			AssertUnprocessable().
			AssertInvalid("members")
	}

	keys := make([]string, filamentlaravel.DefaultMaxItems+1)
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

func TestARepeaterAtTheFormsMaxItemsAddsAndDuplicatesNothing(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).MaxItems(4).Schema([]filamentlaravel.Component{
		filamentlaravel.NewRepeater("a").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("x")}),
		filamentlaravel.NewRepeater("b").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("x")}),
	}))

	state := map[string]any{"a": []string{"a1", "a2"}, "a.a1.x": "", "a.a2.x": "", "b": []string{"b1", "b2"}, "b.b1.x": "", "b.b2.x": ""}

	// Each repeater holds fewer than its own limit, but the form holds its
	// most, as at a repeater's own limit.
	client.PostJSON(methodsURL, call("form.a", "add", map[string]any{}, state)).AssertOK().AssertJSONMissingPath("state")
	client.PostJSON(methodsURL, call("form.b", "duplicate", map[string]any{"item": "b1"}, state)).AssertOK().AssertJSONMissingPath("state")

	// Below it, they change the items.
	delete(state, "b.b2.x")
	state["b"] = []string{"b1"}

	added := client.PostJSON(methodsURL, call("form.a", "add", map[string]any{}, state)).AssertOK().JSON[map[string]any]()
	if keys, _ := added["state"].(map[string]any)["a"].([]any); len(keys) != 3 {
		t.Fatalf("got the items %v after adding one, want 3", added["state"])
	}
}

func TestAFieldsAndAFormsMaxItemsCallbacksDontReadTheFormsState(t *testing.T) {
	var submitted filamentlaravel.FormState

	// A limit read from the state the browser sent would let the user raise
	// it.
	limit := func(raised int) func(ctx *filamentlaravel.Context) (int, error) {
		return func(ctx *filamentlaravel.Context) (int, error) {
			if ctx.State.String("limit") != "" {
				return raised, nil
			}

			return 2, nil
		}
	}

	client := newRawInputPage(t, recordingForm(&submitted).MaxItems(limit(100)).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("limit"),
		filamentlaravel.NewRepeater("members").MaxItems(limit(100)),
		filamentlaravel.NewRepeater("notes"),
	}))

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
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("title")}))

	// Laravel Go counts each JSON object member and list element against its
	// input limit, 1,000 by default, so a request's state can't make the form
	// resolve without end.
	state := map[string]any{}
	for index := range 1000 {
		state[fmt.Sprintf("extra%d", index)] = ""
	}

	client.PostJSON(methodsURL, update("title", state)).AssertStatus(http.StatusRequestEntityTooLarge)
}

func TestAMethodRequestsBodyAndNamesAreLimited(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("title")}))

	// The body holds a form's state, so it's limited to 512 KB, whatever the
	// app allows other requests.
	client.PostJSON(methodsURL, update("title", map[string]any{"title": strings.Repeat("a", 500<<10)})).AssertOK()
	client.PostJSON(methodsURL, update("title", map[string]any{"title": strings.Repeat("a", 512<<10)})).
		AssertStatus(http.StatusRequestEntityTooLarge).
		AssertJSONPath("message", "The POST data is too large.")

	// A component's key or a method's name is at most 1,024 bytes.
	long := strings.Repeat("é", 513)
	client.PostJSON(methodsURL, map[string]any{"component": "form." + long, "method": "search"}).
		AssertUnprocessable().
		AssertInvalid("component")
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": long}).
		AssertUnprocessable().
		AssertInvalid("method")
	client.PostJSON(methodsURL, map[string]any{"component": "form.title", "method": strings.Repeat("m", 1024)}).AssertNotFound()
}

func TestARequestRunsTheHooksOfAtMostMaxHookedChangesFields(t *testing.T) {
	var submitted filamentlaravel.FormState

	hooks := 0
	hook := func(*filamentlaravel.Context) error {
		hooks++

		return nil
	}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewRepeater("members").MaxItems(200).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("name").AfterStateUpdated(hook),
			filamentlaravel.NewTextInput("role"),
		}),
	}))

	request := func(count int) map[string]any {
		keys := make([]string, count)
		updated := make([]string, 0, 2*count)

		for index := range keys {
			keys[index] = fmt.Sprintf("k%d", index)
			// Fields without hooks, and changes to the same field, don't
			// count.
			updated = append(updated, "members."+keys[index]+".name", "members."+keys[index]+".role")
		}

		updated = append(updated, "members.k0.name")

		return map[string]any{"component": "form", "method": "afterStateUpdated", "state": map[string]any{"members": keys}, "updated": updated}
	}

	client.PostJSON(methodsURL, request(filamentlaravel.MaxHookedChanges)).AssertOK()

	if hooks != filamentlaravel.MaxHookedChanges {
		t.Fatalf("%d hooks ran, want %d", hooks, filamentlaravel.MaxHookedChanges)
	}

	client.PostJSON(methodsURL, request(filamentlaravel.MaxHookedChanges+1)).
		AssertUnprocessable().
		AssertJSONPath("errors.updated.0", "Too many fields changed at once.")

	if hooks != filamentlaravel.MaxHookedChanges {
		t.Fatalf("%d hooks ran before the request failed, want none", hooks-filamentlaravel.MaxHookedChanges)
	}
}

func TestARequestFillsTheFormOnceHoweverManyTimesItNeedsTheInitialValues(t *testing.T) {
	var submitted filamentlaravel.FormState

	fills := 0
	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			fills++

			return map[string]any{"locked": "kept"}, nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("title").Live(true).AfterStateUpdated(func(*filamentlaravel.Context) error { return nil }),
			filamentlaravel.NewTextInput("locked").Disabled(true),
		}))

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

func TestARequestRunsARepeatersCallbacksOnceEachTimeTheValuesChangeNotOnceForEachItem(t *testing.T) {
	runs := func(count int) int {
		var submitted filamentlaravel.FormState

		runs := 0
		client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("title").Live(true),
			filamentlaravel.NewRepeater("members").
				Disabled(func(*filamentlaravel.Context) (bool, error) {
					runs++

					return false, nil
				}).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name"), filamentlaravel.NewTextInput("role")}),
		}))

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
	var submitted filamentlaravel.FormState

	nested := func() *filamentlaravel.Repeater {
		return filamentlaravel.NewRepeater("outer").Schema([]filamentlaravel.Component{filamentlaravel.NewRepeater("inner").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("b")})})
	}
	client := newRawInputPage(t, recordingForm(&submitted).MaxItems(12).Schema([]filamentlaravel.Component{nested()}))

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
	inner := filamentlaravel.NewSection("Tags").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
		if ctx.String("/mode") != "tags" {
			return nil, nil
		}

		return []filamentlaravel.Component{filamentlaravel.NewRepeater("inner")}, nil
	})
	client = newRawInputPage(t, recordingForm(&submitted).MaxItems(5).
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"outer": []any{map[string]any{}}}, nil
		}).
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("mode"), filamentlaravel.NewRepeater("notes"), filamentlaravel.NewRepeater("outer").Disabled(true).Schema([]filamentlaravel.Component{inner})}))

	state = map[string]any{"mode": "tags", "notes": []string{"n1", "n2"}, "outer": []string{}, "outer.0.inner": []string{"a", "b"}}
	client.PostJSON(methodsURL, update("notes", state)).AssertOK()

	state["notes"] = []string{"n1", "n2", "n3", "n4"}
	client.PostJSON(methodsURL, update("notes", state)).AssertUnprocessable().AssertInvalid("state")
}

func TestTooManyItemsFromTheServerFailWithAnErrorNamingTheField(t *testing.T) {
	var submitted filamentlaravel.FormState

	three := []any{map[string]any{}, map[string]any{}, map[string]any{}}

	// A fill with more items than the repeater holds is the app's mistake.
	newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"members": three}, nil }).
		Schema([]filamentlaravel.Component{filamentlaravel.NewRepeater("members").MaxItems(2)})).
		Get(editPage).AssertStatus(http.StatusInternalServerError)

	// So is a hook that sets them.
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("seed").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
			ctx.Set("members", three)

			return nil
		}),
		filamentlaravel.NewRepeater("members").MaxItems(2),
	}))

	client.PostJSON(methodsURL, update("seed", map[string]any{"seed": "x", "members": []any{}})).
		AssertStatus(http.StatusInternalServerError)
}
