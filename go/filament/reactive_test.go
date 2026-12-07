package filament_test

import (
	"fmt"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-go"
)

// call returns the body of a request that calls method on the component at
// component with state as the form's state.
func call(component, method string, arguments, state map[string]any) map[string]any {
	return map[string]any{"component": component, "method": method, "arguments": arguments, "state": state}
}

func members() *filament.Repeater {
	return filament.NewRepeater("members").WithSchema(
		filament.NewTextInput("name").Required(true),
		// Reads the discount beside the repeater from inside an item.
		filament.NewTextInput("role").Placeholder(func(ctx *filament.Context) (string, error) {
			return ctx.String("name") + " at " + ctx.String("../../discount"), nil
		}),
	)
}

// recordingForm returns the form "form", which keeps each valid submission's
// values in submitted, as ctx.State holds them, without decoding them.
func recordingForm(submitted *filament.FormState) *filament.Form {
	return filament.NewForm("form").Submit(func(ctx *filament.Context, _ filament.FormState) error {
		*submitted = ctx.State

		return nil
	})
}

func TestARepeaterFillsFromAListAndNestsItsItemsKeysAndStatePaths(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"discount": "10%", "members": []any{
				map[string]any{"name": "Ada"},
				map[string]any{"name": "Grace", "role": "Admiral"},
			}}, nil
		}).
		WithSchema(filament.NewTextInput("discount"), members()))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{
			"discount":       "10%",
			"members":        []any{"0", "1"},
			"members.0.name": "Ada",
			"members.0.role": "",
			"members.1.name": "Grace",
			"members.1.role": "Admiral",
		}).
		AssertProp("page.schema.0.schema.1.type", "repeater").
		AssertProp("page.schema.0.schema.1.key", "form.members").
		AssertProp("page.schema.0.schema.1.props.addLabel", "Add to members").
		AssertProp("page.schema.0.schema.1.schema.1.type", "repeater-item").
		AssertProp("page.schema.0.schema.1.schema.1.key", "form.members.1").
		AssertProp("page.schema.0.schema.1.schema.1.props.item", "1").
		AssertProp("page.schema.0.schema.1.schema.1.schema.0.key", "form.members.1.name").
		AssertProp("page.schema.0.schema.1.schema.1.schema.0.props.name", "members.1.name").
		// ctx.Get reads the item's own fields, and `../../` the fields
		// beside the repeater.
		AssertProp("page.schema.0.schema.1.schema.1.schema.1.props.placeholder", "Grace at 10%")

	// The submit handler receives the items as a list, in the order the
	// browser holds them.
	assertSubmitted(t, submit(client, map[string]any{
		"discount":       "5%",
		"members":        []string{"1", "0"},
		"members.0.name": "Ada",
		"members.0.role": "",
		"members.1.name": "Grace",
		"members.1.role": "Admiral",
	}))
	assertJSONEqual(t, submitted, map[string]any{
		"discount": "5%",
		"members":  []any{map[string]any{"name": "Grace", "role": "Admiral"}, map[string]any{"name": "Ada", "role": nil}},
	})

	// Each item's fields validate at their own state paths, and keys that
	// can't be items' are dropped.
	assertErrors(t, submit(client, map[string]any{
		"members":          []string{"0", "a.b"},
		"members.0.name":   "",
		"members.a.b.name": "Nope",
	}), "members.0.name")
}

func TestARepeatersMethodsAddDeleteDuplicateAndReorderItsItems(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(members()))
	state := map[string]any{
		"members":        []string{"a", "b"},
		"members.a.name": "Ada",
		"members.a.role": "",
		"members.b.name": "Grace",
		"members.b.role": "",
	}

	response := client.PostJSON(methodsURL, call("form.members", "add", map[string]any{}, state)).AssertOK().JSON[map[string]any]()
	changes, _ := response["state"].(map[string]any)
	keys, _ := changes["members"].([]any)

	if len(keys) != 3 || keys[0] != "a" || keys[1] != "b" {
		t.Fatalf("added %v", changes)
	}

	added, _ := keys[2].(string)
	if len(added) != 8 {
		t.Fatalf("the new key %q isn't 8 characters", added)
	}

	// The new item's fields start with their defaults, and only the
	// repeater renders again.
	assertKeys(t, changes, "members", "members."+added+".name", "members."+added+".role")

	if _, rendered := response["schema"]; rendered {
		t.Fatalf("the whole form rendered again")
	}

	nodes := response["nodes"].(map[string]any)
	assertJSONEqual(t, nodes["form.members"].(map[string]any)["schema"].([]any)[2].(map[string]any)["schema"].([]any)[0].(map[string]any)["props"].(map[string]any)["name"], "members."+added+".name")

	deleted := client.PostJSON(methodsURL, call("form.members", "delete", map[string]any{"item": "a"}, state)).
		AssertOK().
		AssertJSONPath("state", map[string]any{"members": []any{"b"}})
	assertJSONEqual(t, renderedNodes(t, deleted)["form.members"].(map[string]any)["schema"].([]any)[0].(map[string]any)["key"], "form.members.b")

	duplicated := client.PostJSON(methodsURL, call("form.members", "duplicate", map[string]any{"item": "a"}, state)).AssertOK().JSON[map[string]any]()
	changes = duplicated["state"].(map[string]any)
	keys = changes["members"].([]any)

	if len(keys) != 3 || keys[0] != "a" || keys[2] != "b" {
		t.Fatalf("duplicated %v", changes)
	}

	assertJSONEqual(t, changes["members."+keys[1].(string)+".name"], "Ada")

	reordered := client.PostJSON(methodsURL, call("form.members", "reorder", map[string]any{"items": []string{"b", "a"}}, state)).
		AssertOK().
		AssertJSONPath("state", map[string]any{"members": []any{"b", "a"}})

	// The repeater renders in its new order.
	repeater, _ := renderedNodes(t, reordered)["form.members"].(map[string]any)
	items, _ := repeater["schema"].([]any)
	order := []any{}

	for _, item := range items {
		order = append(order, item.(map[string]any)["props"].(map[string]any)["item"])
	}

	assertJSONEqual(t, order, []any{"b", "a"})

	// An order that names only some items, or items that are gone, puts
	// the ones it names first and keeps the others after them.
	for _, order := range [][]string{{"b"}, {"z", "b"}, {"b", "b", "a"}} {
		client.PostJSON(methodsURL, call("form.members", "reorder", map[string]any{"items": order}, state)).
			AssertOK().
			AssertJSONPath("state", map[string]any{"members": []any{"b", "a"}})
	}

	// An item that's gone, such as one another request deleted, changes
	// nothing.
	for _, test := range []struct {
		method    string
		arguments map[string]any
	}{
		{"delete", map[string]any{"item": "z"}},
		{"duplicate", map[string]any{"item": "z"}},
		{"reorder", map[string]any{"items": []string{"a", "a"}}},
	} {
		client.PostJSON(methodsURL, call("form.members", test.method, test.arguments, state)).AssertOK().AssertJSONMissingPath("state")
	}

	// An item's fields are found at their keys.
	client.PostJSON(methodsURL, call("form.members.a", "add", map[string]any{}, state)).AssertNotFound()
}

func TestARepeaterHoldsAtMostItsMaxItemsAndTheBrowsersItemKeysAsAList(t *testing.T) {
	var submitted filament.FormState

	hooks := 0
	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewTextInput("title").WithAfterStateUpdated(func(*filament.Context) error {
			hooks++

			return nil
		}),
		filament.NewRepeater("members").WithMaxItems(2).WithSchema(filament.NewTextInput("name")),
		filament.NewRepeater("notes").WithSchema(filament.NewTextInput("text")),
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

func TestADisabledRepeaterCantChangeAndAHiddenOneCantBeCalled(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Ada"}}}, nil
	}).WithSchema(
		filament.NewSelect("mode").Options([]filament.SelectOption{filament.NewSelectOption("open", "Open"), filament.NewSelectOption("locked", "Locked"), filament.NewSelectOption("gone", "Gone")}),
		filament.NewTextInput("next").WithAfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("mode", ctx.String("next"))

			return nil
		}),
		members().
			Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "locked", nil }).
			Hidden(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "gone", nil }),
	))
	state := func(mode string) map[string]any {
		return map[string]any{"mode": mode, "next": "", "members": []string{"0"}, "members.0.name": "Ada", "members.0.role": ""}
	}

	client.PostJSON(methodsURL, call("form.members", "add", map[string]any{}, state("locked"))).AssertForbidden()
	client.PostJSON(methodsURL, call("form.members", "add", map[string]any{}, state("gone"))).AssertNotFound()

	// The same holds when a pending change's hook disables or hides it first.
	for next, status := range map[string]int{"locked": http.StatusForbidden, "gone": http.StatusNotFound} {
		body := call("form.members", "add", map[string]any{}, holding(state("open"), map[string]any{"next": next}))
		body["updated"] = []string{"next"}
		client.PostJSON(methodsURL, body).AssertStatus(status)
	}

	// The fields inside a disabled repeater are disabled, and inside a
	// hidden one hidden.
	client.PostJSON(methodsURL, update("mode", state("locked"))).
		AssertOK().
		AssertJSONPath("schema.2.schema.0.schema.0.props.disabled", true)
	client.PostJSON(methodsURL, update("mode", state("gone"))).
		AssertOK().
		AssertJSONPath("schema.2.hidden", true)
}

func TestHooksBubbleToEveryComponentAroundAFieldOnceInnermostFirst(t *testing.T) {
	var runs []string

	record := func(name string) func(ctx *filament.Context) error {
		return func(ctx *filament.Context) error {
			runs = append(runs, name)

			// A layout component's hook reads and sets values relative to
			// where it is.
			if name == "section" {
				items, _ := ctx.Get("members").(filament.Items)
				ctx.Set("summary", fmt.Sprintf("%d members", len(items)))
			}

			return nil
		}
	}

	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewSection("Team").
			WithSchema(filament.NewRepeater("members").
				WithSchema(
					filament.NewTextInput("name").WithAfterStateUpdated(record("name")),
					filament.NewTextInput("role"),
				).
				WithAfterStateUpdated(record("repeater"))).
			WithAfterStateUpdated(record("section")),
		filament.NewTextInput("summary"),
	))
	state := map[string]any{
		"members":        []string{"a", "b"},
		"members.a.name": "Ada",
		"members.a.role": "",
		"members.b.name": "Grace",
		"members.b.role": "",
		"summary":        "",
	}

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     state,
		"updated":   []string{"members.a.name", "members.b.role", "members.b.name"},
	}).AssertOK().AssertJSONPath("state", map[string]any{"summary": "2 members"})

	// Each field's own hook runs, then each component around them once.
	if want := []string{"name", "name", "repeater", "section"}; !slices.Equal(runs, want) {
		t.Fatalf("the hooks ran %v, want %v", runs, want)
	}

	runs = nil

	// A repeater's method runs its own hook and those around it, which may
	// change more than the repeater, so the whole form renders.
	client.PostJSON(methodsURL, call("form.members", "delete", map[string]any{"item": "a"}, state)).
		AssertOK().
		AssertJSONPath("state", map[string]any{"members": []any{"b"}, "summary": "1 members"}).
		AssertJSONPath("schema.0.type", "section")

	if want := []string{"repeater", "section"}; !slices.Equal(runs, want) {
		t.Fatalf("the hooks ran %v, want %v", runs, want)
	}
}

func TestASectionsSchemaUsingCallbackChangesTheFieldsWithTheFormsState(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"type": "person"}, nil }).
		WithSchema(
			filament.NewSelect("type").Options([]filament.SelectOption{filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")}).Live(true),
			filament.NewSection("Details").WithKey("details").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("type") == "company" {
					return []filament.Component{
						filament.NewTextInput("company_name").Required(true),
						filament.NewTextInput("vat").Default("GB"),
					}, nil
				}

				return []filament.Component{filament.NewTextInput("first_name").Required(true)}, nil
			}),
		))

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

func TestTwoComponentsASchemaUsingCallbackReturnsWithOneKeyFailTheRequest(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewSection("Group").SchemaUsing(func(*filament.Context) ([]filament.Component, error) {
			return []filament.Component{filament.NewTextInput("name"), filament.NewTextInput("name")}, nil
		}),
	))

	submit(client, map[string]any{}).AssertInternalServerError()
}

func TestFieldsCanHideWhatUsersTypeTransformTheirValueAndStayOutOfTheSubmission(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewTextInput("password").
			Password().
			SubmittedStateUsing(func(_ *filament.Context, value any) (any, error) {
				text, _ := value.(string)

				return "hashed:" + text, nil
			}).
			// An empty password keeps the current one.
			Submitted(func(ctx *filament.Context) (bool, error) { return strings.TrimSpace(ctx.String("password")) != "", nil }),
		filament.NewTextInput("confirmation").Password().Required(true).Submitted(false),
		filament.NewRepeater("drafts").Submitted(false).WithSchema(filament.NewTextInput("text")),
	))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.type", "password")

	drafts := map[string]any{"drafts": []string{"a"}, "drafts.a.text": "Draft"}

	assertSubmitted(t, submit(client, holding(drafts, map[string]any{"password": "secret", "confirmation": "secret"})))
	assertJSONEqual(t, submitted, map[string]any{"password": "hashed:secret"})

	assertSubmitted(t, submit(client, holding(drafts, map[string]any{"password": "", "confirmation": "x"})))
	assertJSONEqual(t, submitted, map[string]any{})

	// A field that isn't submitted still validates.
	assertErrors(t, submit(client, map[string]any{"password": "secret", "confirmation": ""}), "confirmation")
}

func TestDisabledFieldsStartWithTheirDefaultAndADisabledRepeaterKeepsItsItems(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"locked": []any{map[string]any{"name": "Ada"}}}, nil
		}).
		WithSchema(
			filament.NewRepeater("members").WithSchema(
				filament.NewTextInput("name"),
				filament.NewTextInput("role").Default("member").Disabled(true),
			),
			filament.NewRepeater("locked").Disabled(true).WithSchema(filament.NewTextInput("name")),
		))

	// A new item's disabled field reaches the browser with its default.
	changes := client.PostJSON(methodsURL, call("form.members", "add", map[string]any{},
		map[string]any{"members": []string{}, "locked": []string{"0"}, "locked.0.name": "Ada"})).
		AssertOK().JSON[map[string]any]()["state"].(map[string]any)
	added := changes["members"].([]any)[0].(string)
	assertJSONEqual(t, changes["members."+added+".role"], "member")

	// On the next request, it keeps its default whatever the browser sends,
	// and items sent for a disabled repeater don't appear.
	assertSubmitted(t, submit(client, map[string]any{
		"members":                    []string{added},
		"members." + added + ".name": "Grace",
		"members." + added + ".role": "admin",
		"locked":                     []string{"0", "x"},
		"locked.0.name":              "Changed",
		"locked.x.name":              "Forged",
	}))
	assertJSONEqual(t, submitted, map[string]any{"members": []any{map[string]any{"name": "Grace"}}})

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"members": []string{}, "locked": []string{"0", "x"}, "locked.0.name": "Changed", "locked.x.name": "Forged"},
		"updated":   []string{"members"},
	}).AssertOK().AssertJSONMissingPath("state")
}

func TestARelativePathLeavesOneLevelPerParentEvenWithDotsInNames(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"team": map[string]any{"members": []any{map[string]any{"name": "Ada"}}}}, nil
		}).
		WithSchema(
			filament.NewTextInput("discount"),
			filament.NewRepeater("team.members").WithSchema(
				filament.NewTextInput("name").
					Placeholder(func(ctx *filament.Context) (string, error) { return ctx.String("../../discount"), nil }).
					Live(true).
					RendersOnly([]string{"../../discount", "/discount"}),
			),
		))
	state := map[string]any{"discount": "10%", "team.members": []string{"0"}, "team.members.0.name": "Ada"}

	response := client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "afterStateUpdated", "state": state, "updated": []string{"team.members.0.name"}}).AssertOK()
	assertKeys(t, renderedNodes(t, response), "form.discount")

	client.Get(editPage).AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.placeholder", nil)
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "afterStateUpdated", "state": state, "updated": []string{"discount"}}).
		AssertOK().
		AssertJSONPath("schema.1.schema.0.schema.0.props.placeholder", "10%")
}

func TestABubbledHookRunsOnWhateverHoldsTheChangedValueAfterEarlierHooks(t *testing.T) {
	var (
		submitted filament.FormState
		runs      []string
	)

	record := func(name string) func(*filament.Context) error {
		return func(*filament.Context) error {
			runs = append(runs, name)

			return nil
		}
	}

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewSelect("type").Options([]filament.SelectOption{filament.NewSelectOption("company", "Company"), filament.NewSelectOption("person", "Person")}),
		filament.NewSection("Details").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("type") == "person" {
				return []filament.Component{filament.NewSection("Person").WithSchema(filament.NewTextInput("name")).WithAfterStateUpdated(record("person"))}, nil
			}

			return []filament.Component{filament.NewSection("Company").WithSchema(filament.NewTextInput("name")).WithAfterStateUpdated(record("company"))}, nil
		}),
		filament.NewTextInput("switch").WithAfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("type", "person")

			return nil
		}),
	))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"type": "company", "name": "Acme", "switch": "x"},
		"updated":   []string{"name", "switch"},
	}).AssertOK()

	// The switch replaced the company section with the person section, which
	// now holds the changed name.
	assertJSONEqual(t, runs, []string{"person"})

	// Nothing inside either section changed.
	runs = nil

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"type": "company", "name": "Acme", "switch": "x"},
		"updated":   []string{"switch"},
	}).AssertOK()

	if len(runs) > 0 {
		t.Fatalf("ran %v", runs)
	}
}

func TestARequestFillsTheFormOnceHoweverManyTimesItNeedsTheInitialValues(t *testing.T) {
	var submitted filament.FormState

	fills := 0
	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			fills++

			return map[string]any{"locked": "kept"}, nil
		}).
		WithSchema(
			filament.NewTextInput("title").Live(true).WithAfterStateUpdated(func(*filament.Context) error { return nil }),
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
		client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
			filament.NewTextInput("title").Live(true),
			filament.NewRepeater("members").
				Disabled(func(*filament.Context) (bool, error) {
					runs++

					return false, nil
				}).
				WithSchema(filament.NewTextInput("name"), filament.NewTextInput("role")),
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

// count returns the number in the form's count field.
func count(ctx *filament.Context) int {
	count, _ := strconv.Atoi(ctx.String("count"))

	return count
}

// increment adds one to the form's count field.
func increment(ctx *filament.Context) error {
	ctx.Set("count", strconv.Itoa(count(ctx)+1))

	return nil
}

func TestABubbledHookRunsOnceWhenHooksMoveItsComponent(t *testing.T) {
	var submitted filament.FormState

	runs := 0
	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewTextInput("count"),
		filament.NewSection("Log").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
			schema := []filament.Component{}
			for range count(ctx) {
				schema = append(schema, filament.NewSection("Entry"))
			}

			// Adds an entry above its own section each time it runs.
			return append(schema, filament.NewSection("Inner").
				WithSchema(filament.NewTextInput("name")).
				WithAfterStateUpdated(func(ctx *filament.Context) error {
					runs++

					return increment(ctx)
				})), nil
		}),
	))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"count": "0", "name": "Ada"},
		"updated":   []string{"name"},
	}).AssertOK().AssertJSONPath("state.count", "1")

	if runs != 1 {
		t.Fatalf("the hook ran %d times", runs)
	}
}

func TestBubbledHooksThatKeepAddingHookedComponentsFailTheRequest(t *testing.T) {
	var submitted filament.FormState

	// Each hook wraps the field in one more section with the same hook.
	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewTextInput("count"),
		filament.NewSection("Levels").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
			var component filament.Component = filament.NewTextInput("name")

			for range count(ctx) + 1 {
				component = filament.NewSection("Level").WithSchema(component).WithAfterStateUpdated(increment)
			}

			return []filament.Component{component}, nil
		}),
	))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"count": "0", "name": "Ada"},
		"updated":   []string{"name"},
	}).AssertInternalServerError()
}

func TestBubbledHooksAtOneDepthRunInTheOrderOfEachFieldsLastChange(t *testing.T) {
	var (
		submitted filament.FormState
		runs      []string
	)

	record := func(name string) func(*filament.Context) error {
		return func(*filament.Context) error {
			runs = append(runs, name)

			return nil
		}
	}

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewSection("A").WithSchema(filament.NewTextInput("a")).WithAfterStateUpdated(record("a")),
		filament.NewSection("B").WithSchema(filament.NewTextInput("b")).WithAfterStateUpdated(record("b")),
	))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"a": "1", "b": "2"},
		"updated":   []string{"a", "b", "a"},
	}).AssertOK()

	assertJSONEqual(t, runs, []string{"b", "a"})
}

func TestBubbledHooksRunOnceEachWhenAHookAddsOrRemovesAWrapperWithoutAHook(t *testing.T) {
	for _, test := range []struct{ from, to string }{{"no", "yes"}, {"yes", "no"}} {
		var (
			submitted filament.FormState
			runs      []string
		)

		client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
			filament.NewTextInput("wrap"),
			filament.NewSection("Outer").WithSchema(
				filament.NewSection("Inner").
					SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
						if ctx.String("wrap") == "yes" {
							return []filament.Component{filament.NewSection("Grid").WithSchema(filament.NewTextInput("name"))}, nil
						}

						return []filament.Component{filament.NewTextInput("name")}, nil
					}).
					WithAfterStateUpdated(func(ctx *filament.Context) error {
						runs = append(runs, "inner")
						ctx.Set("wrap", test.to)

						return nil
					}),
			).WithAfterStateUpdated(func(*filament.Context) error {
				runs = append(runs, "outer")

				return nil
			}),
		))

		client.PostJSON(methodsURL, map[string]any{
			"component": "form",
			"method":    "afterStateUpdated",
			"state":     map[string]any{"wrap": test.from, "name": "Ada"},
			"updated":   []string{"name"},
		}).AssertOK()

		assertJSONEqual(t, runs, []string{"inner", "outer"})
	}
}

func TestAHookThatReplacesItsOwnComponentWithOneWithoutAHookStillBubblesOutwards(t *testing.T) {
	var (
		submitted filament.FormState
		runs      []string
	)

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewSelect("type").Options([]filament.SelectOption{filament.NewSelectOption("company", "Company"), filament.NewSelectOption("person", "Person")}),
		filament.NewSection("Outer").WithSchema(
			filament.NewSection("Details").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("type") == "company" {
					return []filament.Component{filament.NewSection("Company").
						WithSchema(filament.NewTextInput("name")).
						WithAfterStateUpdated(func(ctx *filament.Context) error {
							runs = append(runs, "company")
							ctx.Set("type", "person")

							return nil
						})}, nil
				}

				return []filament.Component{filament.NewSection("Person").WithSchema(filament.NewTextInput("name"))}, nil
			}),
		).WithAfterStateUpdated(func(*filament.Context) error {
			runs = append(runs, "outer")

			return nil
		}),
	))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"type": "company", "name": "Acme"},
		"updated":   []string{"name"},
	}).AssertOK()

	assertJSONEqual(t, runs, []string{"company", "outer"})
}

func TestAHookCanSetARepeatersItemsAsAListOrAnObjectOfTheirValues(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewSelect("seed").Options([]filament.SelectOption{filament.NewSelectOption("list", "List"), filament.NewSelectOption("object", "Object")}).
			WithAfterStateUpdated(func(ctx *filament.Context) error {
				if ctx.String("seed") == "list" {
					ctx.Set("members", []any{map[string]any{"name": "Ada"}, map[string]any{"name": "Grace"}})
				} else {
					// A key that can't key an item gets the first unused
					// number.
					ctx.Set("members", map[string]any{"lead": map[string]any{"name": "Ada"}, "a.b": map[string]any{"name": "Grace"}})
				}

				return nil
			}),
		// Reads the items before the walk reaches the repeater, so it sees them
		// keyed.
		filament.NewSection("Summary").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
			if _, keyed := ctx.Get("members").(filament.Items); keyed {
				return []filament.Component{filament.NewTextInput("notice").Default("has members")}, nil
			}

			return nil, nil
		}),
		filament.NewRepeater("members").WithSchema(filament.NewTextInput("name"), filament.NewTextInput("role").Default("member")),
	))
	state := map[string]any{"members": []string{"k3f9"}, "members.k3f9.name": "Old", "members.k3f9.role": ""}

	client.PostJSON(methodsURL, update("seed", holding(state, map[string]any{"seed": "list"}))).
		AssertOK().
		AssertJSONPath("state", map[string]any{
			"notice":         "has members",
			"members":        []any{"0", "1"},
			"members.0.name": "Ada",
			"members.0.role": "member",
			"members.1.name": "Grace",
			"members.1.role": "member",
		})
	client.PostJSON(methodsURL, update("seed", holding(state, map[string]any{"seed": "object"}))).
		AssertOK().
		AssertJSONPath("state", map[string]any{
			"notice":            "has members",
			"members":           []any{"0", "lead"},
			"members.0.name":    "Grace",
			"members.0.role":    "member",
			"members.lead.name": "Ada",
			"members.lead.role": "member",
		})
}

func TestARepeaterFilledWithKeysThatCantKeyItemsNumbersThem(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"members": map[string]any{
				"0":    map[string]any{"name": "Ada"},
				"a.b":  map[string]any{"name": "Grace"},
				"../x": map[string]any{"name": "Linus"},
			}, "tags": []any{"urgent", "billing"}}, nil
		}).
		WithSchema(
			filament.NewRepeater("members").WithSchema(filament.NewTextInput("name")),
			// Items that aren't objects are empty.
			filament.NewRepeater("tags").WithSchema(filament.NewTextInput("label")),
		))

	client.Get(editPage).AssertProp("page.schema.0.props.state", map[string]any{
		"members":        []any{"1", "0", "2"},
		"members.0.name": "Ada",
		"members.1.name": "Linus",
		"members.2.name": "Grace",
		"tags":           []any{"0", "1"},
		"tags.0.label":   "",
		"tags.1.label":   "",
	})
}

func TestARepeaterMethodThatChangesNothingRunsNoHooks(t *testing.T) {
	var submitted filament.FormState

	runs := 0
	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		members().WithAfterStateUpdated(func(*filament.Context) error {
			runs++

			return nil
		}),
	))
	state := map[string]any{"members": []string{"a"}, "members.a.name": "Ada", "members.a.role": ""}

	client.PostJSON(methodsURL, call("form.members", "delete", map[string]any{"item": "gone"}, state)).AssertOK().AssertJSONMissingPath("state")

	if runs != 0 {
		t.Fatalf("the hook ran %d times for an item that's gone", runs)
	}

	client.PostJSON(methodsURL, call("form.members", "delete", map[string]any{"item": "a"}, state)).AssertOK()

	if runs != 1 {
		t.Fatalf("the hook ran %d times for a delete", runs)
	}
}

func TestASubmissionLeavesOutWhatIsntSubmittedWhereverItIs(t *testing.T) {
	for _, test := range []struct {
		name   string
		schema []filament.Component
		state  map[string]any
		want   map[string]any
	}{
		{
			// Fields may share a state path, and the value is submitted when any
			// of them submits it.
			name:   "a shared state path that one field submits",
			schema: []filament.Component{filament.NewTextInput("x").Submitted(false), filament.NewTextInput("x").WithKey("copy")},
			state:  map[string]any{"x": "kept"},
			want:   map[string]any{"x": "kept"},
		},
		{
			name: "dotted names that aren't submitted",
			schema: []filament.Component{
				filament.NewTextInput("title"),
				filament.NewTextInput("config.max").Disabled(true),
				filament.NewTextInput("config.moderated").Submitted(false),
			},
			state: map[string]any{"title": "Title", "config.max": "50", "config.moderated": "yes", "config": "forged"},
			want:  map[string]any{"title": "Title"},
		},
		{
			// A section's state path doesn't save an empty object.
			name: "a section whose fields aren't submitted",
			schema: []filament.Component{
				filament.NewTextInput("title"),
				filament.NewSection("Config").WithStatePath("config").WithSchema(
					filament.NewTextInput("max").Disabled(true),
					filament.NewTextInput("moderated").Hidden(true),
				),
			},
			state: map[string]any{"title": "Title", "config.max": "50", "config.moderated": "yes"},
			want:  map[string]any{"title": "Title"},
		},
		{
			// Inside an item, fields read relative to it and a field that
			// isn't submitted or is hidden is left out.
			name: "the fields of a repeater's items",
			schema: []filament.Component{
				filament.NewTextInput("title"),
				filament.NewRepeater("members").WithSchema(
					filament.NewTextInput("name").SubmittedStateUsing(func(ctx *filament.Context, value any) (any, error) {
						return ctx.String("name") + " at " + ctx.String("../../title"), nil
					}),
					filament.NewTextInput("secret").Submitted(false),
					filament.NewTextInput("gone").Hidden(true),
				),
			},
			state: map[string]any{"title": "Acme", "members": []string{"a"}, "members.a.name": "Ada", "members.a.secret": "s", "members.a.gone": "g"},
			want:  map[string]any{"title": "Acme", "members": []any{map[string]any{"name": "Ada at Acme"}}},
		},
	} {
		t.Run(test.name, func(t *testing.T) {
			var submitted filament.FormState

			client := newRawInputPage(t, recordingForm(&submitted).WithSchema(test.schema...))
			assertSubmitted(t, submit(client, test.state))
			assertJSONEqual(t, submitted, test.want)
		})
	}
}

func TestHiddenOrDisabledFieldsThatOptInAreSubmitted(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"locked": "server", "items": []any{map[string]any{"name": "Ada"}}}, nil
		}).
		WithSchema(
			// A disabled field submits the server's value, whatever the browser
			// sends.
			filament.NewTextInput("locked").Disabled(true).SubmittedWhenDisabled(true),
			// A hidden field submits the browser's value, validated.
			filament.NewTextInput("secret").Required(true).Hidden(true).SubmittedWhenHidden(true),
			// One that's both needs both.
			filament.NewTextInput("both").Hidden(true).Disabled(true).SubmittedWhenHidden(true),
			// A field with items that opts in covers the fields inside it.
			filament.NewRepeater("items").Disabled(true).SubmittedWhenDisabled(true).WithSchema(filament.NewTextInput("name")),
			filament.NewRepeater("notes").
				Hidden(true).
				SubmittedWhenHidden(func(ctx *filament.Context) (bool, error) { return ctx.String("secret") != "skip", nil }).
				WithSchema(filament.NewTextInput("text")),
		))

	state := func(secret string) map[string]any {
		return map[string]any{
			"locked":       "forged",
			"secret":       secret,
			"both":         "b",
			"items":        []any{"0"},
			"items.0.name": "Forged",
			"notes":        []any{"n"},
			"notes.n.text": "Note",
		}
	}

	assertSubmitted(t, submit(client, state("s")))
	assertJSONEqual(t, submitted, map[string]any{
		"locked": "server",
		"secret": "s",
		"items":  []any{map[string]any{"name": "Ada"}},
		"notes":  []any{map[string]any{"text": "Note"}},
	})

	assertSubmitted(t, submit(client, state("skip")))
	assertJSONEqual(t, submitted, map[string]any{"locked": "server", "secret": "skip", "items": []any{map[string]any{"name": "Ada"}}})

	assertErrors(t, submit(client, state("")), "secret")
}

func TestAnOptedInFieldFollowsItsRepeaterAndValidatesAValueAShownFieldShares(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"code": "abc"}, nil
		}).
		WithSchema(
			// A repeater that isn't submitted doesn't submit its items' fields,
			// even ones that opt in, nor validate them.
			filament.NewRepeater("items").Hidden(true).WithSchema(filament.NewTextInput("name").Required(true).SubmittedWhenHidden(true)),
			// The browser holds the value of a path a field that isn't disabled
			// shares, so a disabled field that opts in validates it.
			filament.NewTextInput("code").WithKey("a").Hidden(true).MaxLength(3),
			filament.NewTextInput("code").WithKey("b").Hidden(true).Disabled(true).MaxLength(3).SubmittedWhenHidden(true).SubmittedWhenDisabled(true),
		))

	assertSubmitted(t, submit(client, map[string]any{"items": []any{"k1"}, "items.k1.name": "", "code": "xyz"}))
	assertJSONEqual(t, submitted, map[string]any{"code": "xyz"})

	assertErrors(t, submit(client, map[string]any{"items": []any{}, "code": "too-long"}), "code")
}

func TestARepeaterWithoutASchemaStillHoldsItems(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(filament.NewRepeater("tags")))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", []any{})
	assertSubmitted(t, submit(client, map[string]any{"tags": []string{"a"}}))
	assertJSONEqual(t, submitted, map[string]any{"tags": []any{map[string]any{}}})
}

func TestAHookThatSetsARepeatersItemKeysThenAnItemsValueKeepsTheOthers(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewTextInput("seed").WithAfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("members", []any{"a", "b"})
			ctx.Set("members.a.name", "Ada")

			return nil
		}),
		filament.NewRepeater("members").WithSchema(filament.NewTextInput("name")),
	))

	client.PostJSON(methodsURL, update("seed", map[string]any{"seed": "x", "members": []any{}})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"members": []any{"a", "b"}, "members.a.name": "Ada", "members.b.name": ""})
}

func TestAFormsFieldsWithItemsHoldAtMostItsMaxItemsTogether(t *testing.T) {
	var submitted filament.FormState

	nested := func() *filament.Repeater {
		return filament.NewRepeater("outer").WithSchema(filament.NewRepeater("inner").WithSchema(filament.NewTextInput("b")))
	}
	client := newRawInputPage(t, recordingForm(&submitted).WithMaxItems(12).WithSchema(nested()))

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
	client = newRawInputPage(t, recordingForm(&submitted).WithMaxItems(5).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"outer": []any{map[string]any{}}}, nil }).
		WithSchema(filament.NewTextInput("mode"), filament.NewRepeater("notes"), filament.NewRepeater("outer").Disabled(true).WithSchema(inner)))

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
		WithSchema(filament.NewRepeater("members").WithMaxItems(2))).
		Get(editPage).AssertStatus(http.StatusInternalServerError)

	// So is a hook that sets them.
	client := newRawInputPage(t, recordingForm(&submitted).WithSchema(
		filament.NewTextInput("seed").WithAfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("members", three)

			return nil
		}),
		filament.NewRepeater("members").WithMaxItems(2),
	))

	client.PostJSON(methodsURL, update("seed", map[string]any{"seed": "x", "members": []any{}})).
		AssertStatus(http.StatusInternalServerError)
}
