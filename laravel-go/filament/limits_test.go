package filament_test

import (
	"fmt"
	"net/http"
	"slices"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestARepeaterHoldsAtMostItsMaxItemsForProcessingAndTheBrowsersItemKeysAsAList(t *testing.T) {
	var submitted map[string]any

	hooks := 0
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("title").AfterStateUpdated(func(*filament.Context) error {
			hooks++

			return nil
		}),
		forms.NewRepeater("members").DefaultItems(0).MaxItemsForProcessing(2).Schema([]filament.Component{forms.NewTextInput("name")}),
		forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("text")}),
	}))
	state := func(keys any) map[string]any { return map[string]any{"title": "", "members": keys, "notes": []any{}} }

	// More items than the repeater holds fail the request, whichever method
	// it calls.
	for _, method := range []string{"afterStateUpdated", "submit"} {
		client.PostJSON(methodsURL, map[string]any{"component": "form", "method": method, "state": state([]string{"a", "b", "c"})}).
			AssertUnprocessable().
			AssertInvalid("members")
	}

	keys := make([]string, filament.DefaultMaxItemsForProcessing+1)
	for index := range keys {
		keys[index] = fmt.Sprintf("k%d", index)
	}

	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "afterStateUpdated", "state": map[string]any{"title": "", "members": []any{}, "notes": keys}}).
		AssertUnprocessable().
		AssertInvalid("notes")

	// Adding or duplicating at the most changes nothing.
	for method, arguments := range map[string]map[string]any{"add": {}, "clone": {"item": "a"}} {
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

func TestRepeatersSharingAPathRespectTheLowestMaxItemsForProcessingInEitherOrder(t *testing.T) {
	for _, strictFirst := range []bool{false, true} {
		t.Run(fmt.Sprintf("strictFirst=%t", strictFirst), func(t *testing.T) {
			var submitted map[string]any
			fields := []filament.Component{
				forms.NewRepeater("members").DefaultItems(0).Cloneable(true).Key("strict").MaxItemsForProcessing(2),
				forms.NewRepeater("members").DefaultItems(0).Cloneable(true).Key("wide").MaxItemsForProcessing(4),
			}
			if !strictFirst {
				slices.Reverse(fields)
			}

			client := newRawInputPage(t, recordingForm(&submitted).Schema(fields))
			state := map[string]any{"members": []string{"a", "b"}}
			for method, arguments := range map[string]map[string]any{"add": {}, "clone": {"item": "a"}} {
				client.PostJSON(methodsURL, call("form.wide", method, arguments, state)).AssertOK().AssertJSONMissingPath("state")

				response := client.PostJSON(methodsURL, call("form.wide", method, arguments, map[string]any{"members": []string{"a"}})).
					AssertOK().JSON[map[string]any]()
				changes, _ := response["state"].(map[string]any)
				if keys, _ := changes["members"].([]any); len(keys) != 2 {
					t.Fatalf("got %v after %s, want two members", changes, method)
				}
			}

			state["members"] = []string{"a", "b", "c"}
			client.PostJSON(methodsURL, update("members", state)).AssertUnprocessable().AssertInvalid("members")
			submit(client, state).AssertUnprocessable().AssertInvalid("members")
		})
	}
}

func TestARepeaterRevealedAfterFillingStillLimitsTheSharedList(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("mode"),
		forms.NewRepeater("members").DefaultItems(0).Cloneable(true).Key("wide").MaxItemsForProcessing(4),
		schemas.NewSection("Extra").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") != "strict" {
				return nil, nil
			}

			return []filament.Component{forms.NewRepeater("members").DefaultItems(0).Cloneable(true).Key("strict").MaxItemsForProcessing(2)}, nil
		}),
	}))

	state := map[string]any{"mode": "strict", "members": []string{"a", "b", "c"}}
	submit(client, state).AssertUnprocessable().AssertInvalid("members")

	state["mode"] = "wide"
	submit(client, state).AssertOK()
}

func TestARepeaterAtTheFormsMaxItemsForProcessingAddsAndDuplicatesNothing(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).MaxItemsForProcessing(4).Schema([]filament.Component{
		forms.NewRepeater("a").DefaultItems(0).Cloneable(true).Schema([]filament.Component{forms.NewTextInput("x")}),
		forms.NewRepeater("b").DefaultItems(0).Cloneable(true).Schema([]filament.Component{forms.NewTextInput("x")}),
	}))

	state := map[string]any{"a": []string{"a1", "a2"}, "a.a1.x": "", "a.a2.x": "", "b": []string{"b1", "b2"}, "b.b1.x": "", "b.b2.x": ""}

	// Each repeater holds fewer than its own limit, but the form holds its
	// most, as at a repeater's own limit.
	client.PostJSON(methodsURL, call("form.a", "add", map[string]any{}, state)).AssertOK().AssertJSONMissingPath("state")
	client.PostJSON(methodsURL, call("form.b", "clone", map[string]any{"item": "b1"}, state)).AssertOK().AssertJSONMissingPath("state")

	// Below it, they change the items.
	delete(state, "b.b2.x")
	state["b"] = []string{"b1"}

	added := client.PostJSON(methodsURL, call("form.a", "add", map[string]any{}, state)).AssertOK().JSON[map[string]any]()
	if keys, _ := added["state"].(map[string]any)["a"].([]any); len(keys) != 3 {
		t.Fatalf("got the items %v after adding one, want 3", added["state"])
	}
}

func TestAFieldsAndAFormsMaxItemsForProcessingCallbacksDontReadTheFormsState(t *testing.T) {
	var submitted map[string]any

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

	client := newRawInputPage(t, recordingForm(&submitted).MaxItemsForProcessing(limit(100)).Schema([]filament.Component{
		forms.NewTextInput("limit"),
		forms.NewRepeater("members").DefaultItems(0).MaxItemsForProcessing(limit(100)),
		forms.NewRepeater("notes").DefaultItems(0),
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

func TestMaxItemsForProcessingCallbacksCannotPreviewASiblingCollectionsItems(t *testing.T) {
	checked := map[string]any{}
	limit := func(owner string) func(*filament.Context) (int, error) {
		return func(ctx *filament.Context) (int, error) {
			checked[owner] = true
			items, err := ctx.DisplayItemsFromState("members")
			if items.Len() != 0 {
				t.Errorf("got %d members in the %s limit callback, want none", items.Len(), owner)
			}

			return 5, err
		}
	}
	client := newPage(t, forms.NewForm("form").MaxItemsForProcessing(limit("form")).Schema(filament.NewSchema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
		forms.NewRepeater("notes").DefaultItems(0).MaxItemsForProcessing(limit("field")),
		infolists.NewRepeatableEntry("members").MaxItemsForProcessing(limit("entry")).Schema([]filament.Component{infolists.NewTextEntry("name")}),
	}).FromState(true)))
	state := map[string]any{"members": []string{"a"}, "members.a.name": "Ada", "notes": []string{}}
	client.PostJSON(methodsURL, call("form.notes", "add", map[string]any{}, state)).AssertOK().
		AssertJSONPath("schema.2.schema.0.schema.0.props.state", "Ada")
	assertKeys(t, checked, "form", "field", "entry")
}

func TestAMethodRequestWithMoreValuesThanTheFrameworkAllowsFailsWithA413(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{forms.NewTextInput("title")}))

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
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{forms.NewTextInput("title")}))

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
	var submitted map[string]any

	hooks := 0
	hook := func(*filament.Context) error {
		hooks++

		return nil
	}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).MaxItemsForProcessing(200).Schema([]filament.Component{
			forms.NewTextInput("name").AfterStateUpdated(hook),
			forms.NewTextInput("role"),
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

	client.PostJSON(methodsURL, request(filament.MaxHookedChanges)).AssertOK()

	if hooks != filament.MaxHookedChanges {
		t.Fatalf("%d hooks ran, want %d", hooks, filament.MaxHookedChanges)
	}

	client.PostJSON(methodsURL, request(filament.MaxHookedChanges+1)).
		AssertUnprocessable().
		AssertJSONPath("errors.updated.0", "Too many fields changed at once.")

	if hooks != filament.MaxHookedChanges {
		t.Fatalf("%d hooks ran before the request failed, want none", hooks-filament.MaxHookedChanges)
	}
}

func TestARequestFillsTheFormOnceHoweverManyTimesItNeedsTheInitialValues(t *testing.T) {
	var submitted map[string]any

	fills := 0
	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			fills++

			return map[string]any{"locked": "kept"}, nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("title").Live(true).AfterStateUpdated(func(*filament.Context) error { return nil }),
			forms.NewTextInput("locked").Disabled(true),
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
		var submitted map[string]any

		runs := 0
		client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
			forms.NewTextInput("title").Live(true),
			forms.NewRepeater("members").DefaultItems(0).
				Disabled(func(*filament.Context) (bool, error) {
					runs++

					return false, nil
				}).
				Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("role")}),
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

func TestAFormsFieldsWithItemsHoldAtMostItsMaxItemsForProcessingTogether(t *testing.T) {
	var submitted map[string]any

	nested := func() *forms.Repeater {
		return forms.NewRepeater("outer").DefaultItems(0).Schema([]filament.Component{forms.NewRepeater("inner").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("b")})})
	}
	client := newRawInputPage(t, recordingForm(&submitted).MaxItemsForProcessing(12).Schema([]filament.Component{nested()}))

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
	inner := schemas.NewSection("Tags").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		if ctx.String("/mode") != "tags" {
			return nil, nil
		}

		return []filament.Component{forms.NewRepeater("inner").DefaultItems(0)}, nil
	})
	client = newRawInputPage(t, recordingForm(&submitted).MaxItemsForProcessing(5).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"outer": []any{map[string]any{}}}, nil
		}).
		Schema([]filament.Component{forms.NewTextInput("mode"), forms.NewRepeater("notes").DefaultItems(0), forms.NewRepeater("outer").DefaultItems(0).Disabled(true).Schema([]filament.Component{inner})}))

	state = map[string]any{"mode": "tags", "notes": []string{"n1", "n2"}, "outer": []string{}, "outer.0.inner": []string{"a", "b"}}
	client.PostJSON(methodsURL, update("notes", state)).AssertOK()

	state["notes"] = []string{"n1", "n2", "n3", "n4"}
	client.PostJSON(methodsURL, update("notes", state)).AssertUnprocessable().AssertInvalid("state")
}

func TestTooManyItemsFromTheServerFailWithAnErrorNamingTheField(t *testing.T) {
	var submitted map[string]any

	three := []any{map[string]any{}, map[string]any{}, map[string]any{}}

	// A fill with more items than the repeater holds is the app's mistake.
	newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"members": three}, nil }).
		Schema([]filament.Component{forms.NewRepeater("members").DefaultItems(0).MaxItemsForProcessing(2)})).
		Get(editPage).AssertStatus(http.StatusInternalServerError)

	// So is a hook that sets them.
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("seed").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("members", three)

			return nil
		}),
		forms.NewRepeater("members").DefaultItems(0).MaxItemsForProcessing(2),
	}))

	client.PostJSON(methodsURL, update("seed", map[string]any{"seed": "x", "members": []any{}})).
		AssertStatus(http.StatusInternalServerError)
}
