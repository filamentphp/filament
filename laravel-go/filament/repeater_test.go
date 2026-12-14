package filament_test

import (
	"errors"
	"fmt"
	"net/http"
	"sync/atomic"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
)

func members() *filament.Repeater {
	return filament.NewRepeater("members").Schema([]filament.Component{
		filament.NewTextInput("name").Required(true),
		// Reads the discount beside the repeater from inside an item.
		filament.NewTextInput("role").Placeholder(func(ctx *filament.Context) (string, error) {
			return ctx.String("name") + " at " + ctx.String("../../discount"), nil
		}),
	})
}

func TestADataOnlyRepeaterStillDropsMalformedAndRepeatedKeys(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{members().RecordIdentity(true)}))
	assertSubmitted(t, submit(client, map[string]any{
		"members": []any{nil, "bad.key", "kept", "kept"}, "members.kept.name": "Ada", "members.kept._record": "existing",
	}))
	assertJSONEqual(t, submitted["members"], []any{map[string]any{"name": "Ada", "role": nil, "_record": "existing"}})
}

func TestARepeaterFillsFromAListAndNestsItsItemsKeysAndStatePaths(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"discount": "10%", "members": []any{
				map[string]any{"name": "Ada"},
				map[string]any{"name": "Grace", "role": "Admiral"},
			}}, nil
		}).
		Schema([]filament.Component{filament.NewTextInput("discount"), members()}))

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
		AssertProp("page.schema.0.schema.1.props.addActionLabel", "Add to members").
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

func TestARepeaterRejectsAnInvalidAddActionAlignmentInAnInactiveBranch(t *testing.T) {
	alignment := filament.When(filament.State("mode").IsFilled(), "left", filament.AlignmentEnd)
	form := filament.NewForm("form").Schema([]filament.Component{members().AddActionAlignment(alignment)})
	newPage(t, form).Get(editPage).AssertInternalServerError()
}

func TestARepeatersMethodsAddDeleteDuplicateAndReorderItsItems(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{members()}))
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

	// The repeater renders its items keyed by their keys.
	deleted := client.PostJSON(methodsURL, call("form.members", "delete", map[string]any{"item": "a"}, state)).AssertOK()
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

	// An order that names items that are gone, or names one twice, puts the
	// ones it names first and keeps the others after them.
	for _, order := range [][]string{{"z", "b"}, {"b", "b", "a"}} {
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
		{"duplicate", map[string]any{"item": "z"}},
		{"reorder", map[string]any{"items": []string{"a", "a"}}},
	} {
		client.PostJSON(methodsURL, call("form.members", test.method, test.arguments, state)).AssertOK().AssertJSONMissingPath("state")
	}

	// An item's fields are found at their keys.
	client.PostJSON(methodsURL, call("form.members.a", "add", map[string]any{}, state)).AssertNotFound()
}

func TestADisabledRepeaterCantChangeAndAHiddenOneCantBeCalled(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Ada"}}}, nil
	}).Schema([]filament.Component{
		filament.NewSelect("mode").Options([]filament.SelectOption{filament.NewSelectOption("open", "Open"), filament.NewSelectOption("locked", "Locked"), filament.NewSelectOption("gone", "Gone")}),
		filament.NewTextInput("next").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("mode", ctx.String("next"))

			return nil
		}),
		members().
			Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "locked", nil }).
			Hidden(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "gone", nil }),
	}))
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

func TestProtectedDefaultsInLargeNewCollectionsUseABoundedSchemaEvaluationBudget(t *testing.T) {
	var evaluations atomic.Uint64
	var submitted map[string][]map[string]any
	var repeaters []filament.Component
	state := map[string]any{}
	for _, name := range []string{"first", "second"} {
		repeaters = append(repeaters, filament.NewRepeater(name).ItemLimit(250).Schema([]filament.Component{
			filament.NewTextInput("a").Default("D").Disabled(true).SubmittedWhenDisabled(true).
				FillUsing(func(_ *filament.Context, value any) (any, error) { return "filled:" + value.(string), nil }),
			filament.NewTextInput("b"),
		}))
		keys := make([]string, 240)
		for index := range keys {
			keys[index] = fmt.Sprint(index)
			state[fmt.Sprintf("%s.%d.a", name, index)] = "forged"
			if index == 0 || index == len(keys)-1 {
				state[fmt.Sprintf("%s.%d.b", name, index)] = fmt.Sprintf("%s:%d", name, index)
			}
		}
		state[name] = keys
	}
	client := newPage(t, filament.NewForm("form").
		SubmitUsing(func(_ *filament.Context, data map[string][]map[string]any) error {
			submitted = data

			return nil
		}).
		Schema([]filament.Component{
			filament.NewSection("Collections").Schema(func(*filament.Context) ([]filament.Component, error) {
				if evaluations.Add(1) > 100 {
					return nil, errors.New("schema evaluation budget exhausted")
				}

				return repeaters, nil
			}),
		}))

	assertSubmitted(t, submit(client, state))
	for _, name := range []string{"first", "second"} {
		if len(submitted[name]) != 240 {
			t.Fatalf("expected 240 %s items, got %d", name, len(submitted[name]))
		}
		for index, item := range submitted[name] {
			var expected any
			if index == 0 || index == 239 {
				expected = fmt.Sprintf("%s:%d", name, index)
			}
			if item["a"] != "filled:D" || item["b"] != expected {
				t.Fatalf("incorrect %s item %d: %+v", name, index, item)
			}
		}
	}
}

func TestARelativePathLeavesOneLevelPerParentEvenWithDotsInNames(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"team": map[string]any{"members": []any{map[string]any{"name": "Ada"}}}}, nil
		}).
		Schema([]filament.Component{
			filament.NewTextInput("discount"),
			filament.NewRepeater("team.members").Schema([]filament.Component{
				filament.NewTextInput("name").
					Placeholder(func(ctx *filament.Context) (string, error) { return ctx.String("../../discount"), nil }).
					Live(true).
					RendersOnly([]string{"../../discount", "/discount"}),
			}),
		}))
	state := map[string]any{"discount": "10%", "team.members": []string{"0"}, "team.members.0.name": "Ada"}

	response := client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "afterStateUpdated", "state": state, "updated": []string{"team.members.0.name"}}).AssertOK()
	assertKeys(t, renderedNodes(t, response), "form.discount")

	client.Get(editPage).AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.placeholder", nil)
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "afterStateUpdated", "state": state, "updated": []string{"discount"}}).
		AssertOK().
		AssertJSONPath("schema.1.schema.0.schema.0.props.placeholder", "10%")
}

func TestARepeaterWithDotsInItsNameChecksDeletableInsideTheItemItRenders(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"lock": "yes", "team": map[string]any{"members": []any{map[string]any{"name": "Ada"}}}}, nil
		}).
		Schema([]filament.Component{
			filament.NewTextInput("lock"),
			filament.NewRepeater("team.members").
				Deletable(func(ctx *filament.Context) (bool, error) { return ctx.String("../../lock") != "yes", nil }).
				Schema([]filament.Component{filament.NewTextInput("name")}),
		}))
	state := map[string]any{"lock": "yes", "team.members": []string{"0"}, "team.members.0.name": "Ada"}

	client.Get(editPage).AssertProp("page.schema.0.schema.1.schema.0.props.deletable", false)
	client.PostJSON(methodsURL, call("form.team.members", "delete", map[string]any{"item": "0"}, state)).AssertOK().AssertJSONMissingPath("state")
}

func TestAHookCanSetARepeatersItemsAsAListOrAnObjectOfTheirValues(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		filament.NewSelect("seed").Options([]filament.SelectOption{filament.NewSelectOption("list", "List"), filament.NewSelectOption("object", "Object")}).
			AfterStateUpdated(func(ctx *filament.Context) error {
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
		filament.NewSection("Summary").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if _, keyed := ctx.Get("members").(filament.Items); keyed {
				return []filament.Component{filament.NewTextInput("notice").Default("has members")}, nil
			}

			return nil, nil
		}),
		filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name"), filament.NewTextInput("role").Default("member")}),
	}))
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

func TestARepeaterWithoutASchemaStillHoldsItems(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{filament.NewRepeater("tags")}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", []any{})
	assertSubmitted(t, submit(client, map[string]any{"tags": []string{"a"}}))
	assertJSONEqual(t, submitted, map[string]any{"tags": []any{map[string]any{}}})
}

func TestAHookThatSetsARepeatersItemKeysThenAnItemsValueKeepsTheOthers(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		filament.NewTextInput("seed").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("members", []any{"a", "b"})
			ctx.Set("members.a.name", "Ada")

			return nil
		}),
		filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name")}),
	}))

	client.PostJSON(methodsURL, update("seed", map[string]any{"seed": "x", "members": []any{}})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"members": []any{"a", "b"}, "members.a.name": "Ada", "members.b.name": ""})
}

func TestARepeaterKeepsTheOrderOfTheItemKeysTheBrowserSends(t *testing.T) {
	var submitted map[string]any

	// A disabled field inside the items holds its initial value, which
	// mustn't make the items' keys come back sorted.
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		filament.NewTextInput("seed"),
		filament.NewRepeater("rows").Schema([]filament.Component{
			filament.NewTextInput("name"),
			filament.NewTextInput("locked").Disabled(true).Default("L"),
		}),
	}))

	client.PostJSON(methodsURL, update("seed", map[string]any{
		"seed": "x", "rows": []any{"0", "n", "m"}, "rows.0.name": "a", "rows.n.name": "b", "rows.m.name": "c",
	})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"rows.0.locked": "L", "rows.n.locked": "L", "rows.m.locked": "L"}).
		AssertJSONPath("schema.1.schema.1.key", "form.rows.n").
		AssertJSONPath("schema.1.schema.2.key", "form.rows.m")

	assertSubmitted(t, submit(client, map[string]any{
		"seed": "", "rows": []any{"n", "m"}, "rows.n.name": "b", "rows.m.name": "c", "rows.n.locked": "L", "rows.m.locked": "L",
	}))
	assertJSONEqual(t, submitted, map[string]any{"seed": nil, "rows": []any{map[string]any{"name": "b"}, map[string]any{"name": "c"}}})
}

func TestARepeaterFilledWithKeysThatCantKeyItemsNumbersThem(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"members": map[string]any{
				"0":    map[string]any{"name": "Ada"},
				"a.b":  map[string]any{"name": "Grace"},
				"../x": map[string]any{"name": "Linus"},
			}, "tags": []any{"urgent", "billing"}}, nil
		}).
		Schema([]filament.Component{
			filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name")}),
			// Items that aren't objects are empty.
			filament.NewRepeater("tags").Schema([]filament.Component{filament.NewTextInput("label")}),
		}))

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
	var submitted map[string]any

	runs := 0
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		members().AfterStateUpdated(func(*filament.Context) error {
			runs++

			return nil
		}),
	}))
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
