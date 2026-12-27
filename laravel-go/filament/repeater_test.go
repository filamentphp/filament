package filament_test

import (
	"cmp"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"strconv"
	"strings"
	"sync/atomic"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/webtest"
)

func members() *forms.Repeater {
	return forms.NewRepeater("members").DefaultItems(0).Cloneable(true).Schema([]filament.Component{
		forms.NewTextInput("name").Required(true),
		// Reads the discount beside the repeater from inside an item.
		forms.NewTextInput("role").Placeholder(func(ctx *filament.Context) (string, error) {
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
		Schema([]filament.Component{forms.NewTextInput("discount"), members()}))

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

func TestARepeaterReportsInvalidGridCallbackResultsAsErrors(t *testing.T) {
	for _, columns := range []filament.Columns{{"md": 0}, {"unknown": 2}} {
		repeater := members().Grid(func(*filament.Context) (filament.Columns, error) { return columns, nil })
		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{repeater}))
		client.Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
			return strings.Contains(err.Error(), `repeater "members" grid:`)
		})
	}
}

func TestRepeaterTablesKeepHiddenCellsAndSeparateRequiredHeadingsFromValidation(t *testing.T) {
	columns := []schemas.TableColumn{
		schemas.NewTableColumn("Member").MarkAsRequired(true).Width("12rem"),
		schemas.NewTableColumn("Role").MarkAsRequired(true).MarkAsRequired(false).WrapHeader(true),
	}
	repeater := forms.NewRepeater("members").DefaultItems(0).Table(columns).Schema([]filament.Component{
		forms.NewTextInput("name"), forms.NewTextInput("role").Hidden(true),
	})
	columns[0] = schemas.NewTableColumn("Replaced")
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []map[string]any{{"name": "Ada"}}}, nil
	}).Schema([]filament.Component{repeater}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.table", []map[string]any{
			{"label": "Member", "required": true, "hiddenHeaderLabel": false, "wrapHeader": false, "alignment": "start", "verticalAlignment": "start", "width": "12rem"},
			{"label": "Role", "hiddenHeaderLabel": false, "wrapHeader": true, "alignment": "start", "verticalAlignment": "start", "width": nil},
		}).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.required", false).
		AssertProp("page.schema.0.schema.0.schema.0.schema.1.hidden", true)
}

func TestTableColumnAlignmentShortcutsSetTheAlignmentAndTheLastAlignmentWins(t *testing.T) {
	columns := []schemas.TableColumn{
		schemas.NewTableColumn("A").AlignRight().Width(200),
		schemas.NewTableColumn("B").AlignCenter().VerticallyAlignEnd(),
		schemas.NewTableColumn("C").AlignCenter().VerticallyAlignCenter().AlignStart().VerticallyAlignStart(),
		schemas.NewTableColumn("D").AlignBetween().Alignment(filament.AlignmentEnd).VerticalAlignment(filament.VerticalAlignmentCenter),
		schemas.NewTableColumn("E").AlignEnd().AlignLeft().VerticallyAlignCenter().Width("12rem").Width(0),
	}
	fields := make([]filament.Component, len(columns))
	for index, name := range []string{"a", "b", "c", "d", "e"} {
		fields[index] = forms.NewTextInput(name)
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).Table(columns).Schema(fields),
	}))

	table := client.Get(editPage).AssertOK().Prop[[]any]("page.schema.0.schema.0.props.table")
	var got [][3]any
	for _, column := range table {
		column := column.(map[string]any)
		got = append(got, [3]any{column["alignment"], column["verticalAlignment"], column["width"]})
	}
	assertJSONEqual(t, got, [][3]any{
		{"right", "start", "200px"},
		{"center", "end", nil},
		{"start", "start", nil},
		{"end", "center", nil},
		{"left", "center", nil},
	})
}

func TestRepeaterTablesAndSimpleItemsReplaceEachOtherInBothOrders(t *testing.T) {
	columns := []schemas.TableColumn{schemas.NewTableColumn("Address")}
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewRepeater("contacts").DefaultItems(0).Simple(forms.NewTextInput("email")).Table(columns),
		forms.NewRepeater("invitations").DefaultItems(0).Table(columns).Simple(forms.NewTextInput("email")),
		members().Table(columns).Table(nil),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.table.0.label", "Address").
		AssertProp("page.schema.0.schema.0.props.simple", false).
		AssertPropMissing("page.schema.0.schema.1.props.table").
		AssertProp("page.schema.0.schema.1.props.simple", true).
		AssertPropMissing("page.schema.0.schema.2.props.table")
	assertSubmitted(t, submit(client, map[string]any{
		"contacts": []string{"a"}, "contacts.a.email": "ada@example.com",
		"invitations": []string{"b"}, "invitations.b.email": "grace@example.com",
	}))
	assertJSONEqual(t, submitted["contacts"], []any{map[string]any{"email": "ada@example.com"}})
	assertJSONEqual(t, submitted["invitations"], []any{"grace@example.com"})
}

func TestRepeaterTableFromSchemaBuildsHeadingsFromFixedFieldsWithoutItemsUntilReplaced(t *testing.T) {
	fields := func(name string) *forms.Repeater {
		return forms.NewRepeater(name).DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("name").Label("Full name").Required(true),
			forms.NewTextInput("email_address").MarkAsRequired(true),
			forms.NewTextInput("role").Required(true).MarkAsRequired(false),
			forms.NewTextInput("secret").Hidden(true),
		})
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		fields("members").TableFromSchema(),
		fields("explicit").TableFromSchema().Table([]schemas.TableColumn{
			schemas.NewTableColumn("Member"), schemas.NewTableColumn("Email"), schemas.NewTableColumn("Role"), schemas.NewTableColumn("Secret"),
		}),
		fields("cleared").TableFromSchema().Table(nil),
		fields("simple").TableFromSchema().Simple(forms.NewTextInput("email")),
	}))
	response := client.Get(editPage).AssertOK()
	headings := func(index int) [][2]any {
		var got [][2]any
		for _, column := range response.Prop[[]any](fmt.Sprintf("page.schema.0.schema.%d.props.table", index)) {
			column := column.(map[string]any)
			got = append(got, [2]any{column["label"], column["required"]})
		}

		return got
	}
	assertJSONEqual(t, headings(0), [][2]any{{"Full name", true}, {"Email address", true}, {"Role", nil}, {"Secret", nil}})
	assertJSONEqual(t, headings(1), [][2]any{{"Member", nil}, {"Email", nil}, {"Role", nil}, {"Secret", nil}})
	response.AssertPropMissing("page.schema.0.schema.0.schema.0").
		AssertPropMissing("page.schema.0.schema.2.props.table").
		AssertPropMissing("page.schema.0.schema.3.props.table").
		AssertProp("page.schema.0.schema.3.props.simple", true)
}

func TestCustomizedRepeaterItemButtonsStartFromTheBuiltInLookAndTheCustomizationCanReplaceIt(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []map[string]any{{"name": "Ada"}}}, nil
	}).Schema([]filament.Component{
		forms.NewRepeater("members").Cloneable(true).ReorderableWithButtons(true).
			ReorderAction(func(action *actions.Action) *actions.Action { return action.Label("Drag") }).
			MoveUpAction(func(action *actions.Action) *actions.Action { return action.Label("Raise") }).
			CloneAction(func(action *actions.Action) *actions.Action { return action.Link().Color(filament.ColorPrimary) }).
			DeleteAction(func(action *actions.Action) *actions.Action { return action.Label("Remove") }).
			Schema([]filament.Component{forms.NewTextInput("name")}),
	}))
	buttons := map[string]map[string]any{}
	var collect func(node map[string]any)
	collect = func(node map[string]any) {
		key, _ := node["key"].(string)
		if name, found := strings.CutSuffix(key, "Button.button"); found {
			props, _ := node["props"].(map[string]any)
			look := map[string]any{}
			for _, prop := range []string{"label", "color", "trigger", "outlined", "hiddenLabel"} {
				if value, ok := props[prop]; ok {
					look[prop] = value
				}
			}
			buttons[name[strings.LastIndex(name, "@")+1:]] = look
		}
		children, _ := node["schema"].([]any)
		for _, child := range children {
			collect(child.(map[string]any))
		}
	}
	collect(client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0"))
	assertJSONEqual(t, buttons, map[string]map[string]any{
		"reorder": {"label": "Drag", "color": "gray", "trigger": "button", "outlined": false, "hiddenLabel": true},
		"moveUp":  {"label": "Raise", "color": "gray", "trigger": "button", "outlined": true, "hiddenLabel": true},
		"clone":   {"label": "Clone", "color": "primary", "trigger": "link"},
		"delete":  {"label": "Remove", "color": "danger", "trigger": "button", "outlined": true, "hiddenLabel": true},
	})
}

func TestRepeaterTableFromSchemaRejectsSchemasItCannotBuildHeadingsFromAtStartup(t *testing.T) {
	for problem, repeater := range map[string]*forms.Repeater{
		"a schema callback": forms.NewRepeater("members").Schema(func(*filament.Context) ([]filament.Component, error) {
			return nil, errors.New("schema evaluated")
		}),
		"an empty schema": forms.NewRepeater("members"),
		`a "section" component`: forms.NewRepeater("members").Schema([]filament.Component{
			schemas.NewSection("Member").Schema([]filament.Component{forms.NewTextInput("name")}),
		}),
		`field "name", whose label or required mark is a callback or expression`: forms.NewRepeater("members").Schema([]filament.Component{
			forms.NewTextInput("name").Label(func(*filament.Context) (string, error) { return "", errors.New("label evaluated") }),
		}),
		`field "role", whose label or required mark is a callback or expression`: forms.NewRepeater("members").Schema([]filament.Component{
			forms.NewTextInput("name"),
			forms.NewTextInput("role").Required(filament.State("name").IsFilled()),
		}),
		`field "email", whose label or required mark is a callback or expression`: forms.NewRepeater("members").Schema([]filament.Component{
			forms.NewTextInput("email").Required(true).MarkAsRequired(func(*filament.Context) (bool, error) { return false, nil }),
		}),
	} {
		form := forms.NewForm("form").Schema([]filament.Component{repeater.TableFromSchema()})
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{form})))
		if err == nil || !strings.Contains(err.Error(), "can't build a column from "+problem+": pass a schemas.TableColumn per component to Table instead") {
			t.Errorf("got %v, want an error about %s", err, problem)
		}
	}
}

func TestRepeaterTablesRejectMismatchedFixedAndDynamicItemSchemas(t *testing.T) {
	repeater := members().Table([]schemas.TableColumn{schemas.NewTableColumn("Member")})
	form := forms.NewForm("form").Schema([]filament.Component{repeater})
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{form})))
	if err == nil || !strings.Contains(err.Error(), "columns") {
		t.Fatalf("got %v, want an error about columns", err)
	}
	repeater.Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		if ctx.ItemIndex() == 0 {
			return []filament.Component{forms.NewTextInput("name")}, nil
		}

		return nil, nil
	})
	client := newPage(t, form)
	client.PostJSON(methodsURL, update("members.a.name", map[string]any{"members": []string{"a"}, "members.a.name": "Ada"})).AssertOK()
	client.PostJSON(methodsURL, update("members.a.name", map[string]any{"members": []string{"a", "b"}, "members.a.name": "Ada"})).AssertInternalServerError()
}

func TestRepeaterTablesCheckDynamicRowsAfterFillingLoadedValuesAndNewDefaults(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []map[string]any{{"name": "Ada"}}}, nil
	}).Schema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).Table([]schemas.TableColumn{
			schemas.NewTableColumn("Member"), schemas.NewTableColumn("Role"),
		}).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			fields := []filament.Component{forms.NewTextInput("name").Default("Grace")}
			if name := ctx.String("name"); name != "" {
				fields = append(fields, forms.NewTextInput("role").Label("Role for "+name))
			}

			return fields, nil
		}),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.schema.0.schema.1.props.label", "Role for Ada")
	response := client.PostJSON(methodsURL, call("form.members", "add", map[string]any{}, map[string]any{"members": []string{}})).AssertOK()
	rows := renderedNodes(t, response)["form.members"].(map[string]any)["schema"].([]any)
	fields := rows[0].(map[string]any)["schema"].([]any)
	assertJSONEqual(t, fields[1].(map[string]any)["props"].(map[string]any)["label"], "Role for Grace")
}

func TestRepeaterTablesCheckFixedFieldsFromADynamicSectionAfterFillingEvenWithoutRows(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Default("full"),
		schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			fields := []filament.Component{forms.NewTextInput("name")}
			if ctx.String("mode") == "full" {
				fields = append(fields, forms.NewTextInput("role"))
			}

			return []filament.Component{forms.NewRepeater("members").DefaultItems(0).Schema(fields).Table([]schemas.TableColumn{
				schemas.NewTableColumn("Member"), schemas.NewTableColumn("Role"),
			})}, nil
		}),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.schema.0.props.table.1.label", "Role")
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "short", "members": []string{}})).AssertInternalServerError()
}

func TestRepeaterTablesRenderTheHeadingsAndCheckEveryRowWhenTargetingOneItem(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("target").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"members.a"}),
		forms.NewRepeater("members").DefaultItems(0).Table([]schemas.TableColumn{schemas.NewTableColumn("Member")}).
			Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.ItemKey() == "a" {
					return []filament.Component{forms.NewTextInput("name")}, nil
				}

				return nil, nil
			}),
	}))
	state := map[string]any{"target": "a", "members": []string{"a"}, "members.a.name": "Ada"}
	response := client.PostJSON(methodsURL, update("target", state)).AssertOK()
	nodes := renderedNodes(t, response)
	assertKeys(t, nodes, "form.members")
	props := nodes["form.members"].(map[string]any)["props"].(map[string]any)
	assertJSONEqual(t, props["table"].([]any)[0].(map[string]any)["label"], "Member")
	state["members"] = []string{"a", "b"}
	client.PostJSON(methodsURL, update("target", state)).AssertInternalServerError()
}

func TestARepeaterFromADynamicAncestorRendersWithItsItemsEvenWhenSwitchingToCards(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Live(true).PartiallyRenderComponentsAfterStateUpdated(func(ctx *filament.Context) ([]string, error) {
			if ctx.String("mode") == "leaf" {
				return []string{"details::section.members.a.name"}, nil
			}

			return []string{"details::section.members.a", "details::section.members.b", "details::section.afterHeader.teams.b"}, nil
		}),
		schemas.NewSection("Details").AfterHeader([]filament.Component{forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")})}).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			repeater := members()
			if ctx.String("mode") != "cards" {
				repeater.Table([]schemas.TableColumn{schemas.NewTableColumn("Member"), schemas.NewTableColumn("Role")})
			}

			return []filament.Component{schemas.NewSection("Team").Schema([]filament.Component{repeater})}, nil
		}),
	}))
	state := map[string]any{"mode": "table", "members": []string{"a", "b"}, "afterHeader.teams": []string{"b"}, "afterHeader.teams.b.name": "Design"}
	for _, mode := range []string{"table", "cards"} {
		state["mode"] = mode
		nodes := renderedNodes(t, client.PostJSON(methodsURL, update("mode", state)).AssertOK())
		assertKeys(t, nodes, "form.details::section.members", "form.details::section.afterHeader.teams.b")
		_, table := nodes["form.details::section.members"].(map[string]any)["props"].(map[string]any)["table"]
		assertJSONEqual(t, table, mode == "table")
	}
	state["mode"] = "leaf"
	assertKeys(t, renderedNodes(t, client.PostJSON(methodsURL, update("mode", state)).AssertOK()), "form.details::section.members.a.name")
}

func TestARepeaterRejectsAnInvalidAddActionAlignmentInAnInactiveBranch(t *testing.T) {
	alignment := filament.When(filament.State("mode").IsFilled(), "middle", filament.AlignmentEnd)
	form := forms.NewForm("form").Schema([]filament.Component{members().AddActionAlignment(alignment)})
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

	duplicated := client.PostJSON(methodsURL, call("form.members", "clone", map[string]any{"item": "a"}, state)).AssertOK().JSON[map[string]any]()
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
		{"clone", map[string]any{"item": "z"}},
		{"reorder", map[string]any{"items": []string{"a", "a"}}},
	} {
		client.PostJSON(methodsURL, call("form.members", test.method, test.arguments, state)).AssertOK().AssertJSONMissingPath("state")
	}

	// An item's fields are found at their keys.
	client.PostJSON(methodsURL, call("form.members.a", "add", map[string]any{}, state)).AssertNotFound()
}

func TestCloningARepeaterClearsOnlyDeclaredSelectorsAndKeepsPlainDataKeys(t *testing.T) {
	for _, identified := range []bool{false, true} {
		t.Run(fmt.Sprintf("identified=%t", identified), func(t *testing.T) {
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
				forms.NewRepeater("teams").RecordIdentity(identified).Cloneable(true).Schema([]filament.Component{
					forms.NewRepeater("members").RecordIdentity(identified).Schema([]filament.Component{
						forms.NewTextInput("name"),
					}),
				}),
			}))
			state := map[string]any{
				"teams": []string{"a"}, "teams.a.members": []string{"b"}, "teams.a.members.b.name": "Ada",
			}
			arguments := map[string]any{"item": "a"}
			if identified {
				state["teams.a._record"], state["teams.a.members.b._record"] = 1, 2
				arguments["identity"] = 3
				client.PostJSON(methodsURL, call("form.teams", "clone", arguments, state)).AssertUnprocessable().AssertInvalid("arguments")
				arguments["identity"] = 1
			}
			response := client.PostJSON(methodsURL, call("form.teams", "clone", arguments, state)).AssertOK()
			changes := response.JSON[map[string]any]()["state"].(map[string]any)
			copyPath := "teams." + changes["teams"].([]any)[1].(string)
			member := changes[copyPath+".members"].([]any)[0].(string)
			if (member == "b") == identified || changes[copyPath+"._record"] != nil || changes[copyPath+".members."+member+"._record"] != nil {
				t.Fatalf("unexpected copy keys or selectors: %v", changes)
			}
			assertJSONEqual(t, changes[copyPath+".members."+member+".name"], "Ada")
		})
	}
}

func TestADisabledRepeaterCantChangeAndAHiddenOneCantBeCalled(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Ada"}}}, nil
	}).Schema([]filament.Component{
		forms.NewSelect("mode").Options([]forms.SelectOption{forms.NewSelectOption("open", "Open"), forms.NewSelectOption("locked", "Locked"), forms.NewSelectOption("gone", "Gone")}),
		forms.NewTextInput("next").AfterStateUpdated(func(ctx *filament.Context) error {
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
		repeaters = append(repeaters, forms.NewRepeater(name).MaxItemsForProcessing(250).Schema([]filament.Component{
			forms.NewTextInput("a").Default("D").Disabled(true).SubmittedWhenDisabled(true).
				FillUsing(func(_ *filament.Context, value any) (any, error) { return "filled:" + value.(string), nil }),
			forms.NewTextInput("b"),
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
	client := newPage(t, forms.NewForm("form").
		SubmitUsing(func(_ *filament.Context, data map[string][]map[string]any) error {
			submitted = data

			return nil
		}).
		Schema([]filament.Component{
			schemas.NewSection("Collections").Schema(func(*filament.Context) ([]filament.Component, error) {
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
			forms.NewTextInput("discount"),
			forms.NewRepeater("team.members").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("name").
					Placeholder(func(ctx *filament.Context) (string, error) { return ctx.String("../../discount"), nil }).
					Live(true).
					PartiallyRenderComponentsAfterStateUpdated([]string{"../../discount", "/discount"}),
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
			forms.NewTextInput("lock"),
			forms.NewRepeater("team.members").DefaultItems(0).
				Deletable(func(ctx *filament.Context) (bool, error) { return ctx.String("../../lock") != "yes", nil }).
				Schema([]filament.Component{forms.NewTextInput("name")}),
		}))
	state := map[string]any{"lock": "yes", "team.members": []string{"0"}, "team.members.0.name": "Ada"}

	client.Get(editPage).AssertProp("page.schema.0.schema.1.schema.0.props.deletable", false)
	client.PostJSON(methodsURL, call("form.team.members", "delete", map[string]any{"item": "0"}, state)).AssertOK().AssertJSONMissingPath("state")
}

func TestAHookCanSetARepeatersItemsAsAListOrAnObjectOfTheirValues(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewSelect("seed").Options([]forms.SelectOption{forms.NewSelectOption("list", "List"), forms.NewSelectOption("object", "Object")}).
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
		schemas.NewSection("Summary").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if _, keyed := ctx.Get("members").(filament.Items); keyed {
				return []filament.Component{forms.NewTextInput("notice").Default("has members")}, nil
			}

			return nil, nil
		}),
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("role").Default("member")}),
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{forms.NewRepeater("tags").DefaultItems(0)}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", []any{})
	assertSubmitted(t, submit(client, map[string]any{"tags": []string{"a"}}))
	assertJSONEqual(t, submitted, map[string]any{"tags": []any{map[string]any{}}})
}

func TestAHookThatSetsARepeatersItemKeysThenAnItemsValueKeepsTheOthers(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("seed").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("members", []any{"a", "b"})
			ctx.Set("members.a.name", "Ada")

			return nil
		}),
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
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
		forms.NewTextInput("seed"),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("name"),
			forms.NewTextInput("locked").Disabled(true).Default("L"),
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
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
			// Items that aren't objects are empty.
			forms.NewRepeater("tags").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("label")}),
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

func TestComponentsInsideItemsCanReadTheirNearestParentRepeaterAndItem(t *testing.T) {
	var teams, members *forms.Repeater
	describe := func(ctx *filament.Context) (string, error) {
		name := "-"
		switch ctx.ParentRepeater() {
		case filament.Field(teams):
			name = "teams"
		case filament.Field(members):
			name = "members"
		}
		index := "-"
		if ctx.ParentRepeaterItemIndex() >= 0 {
			index = strconv.Itoa(ctx.ParentRepeaterItemIndex())
		}

		return strings.Join([]string{name, cmp.Or(ctx.ParentRepeaterStatePath(), "-"), cmp.Or(ctx.ParentRepeaterItemKey(), "-"), index}, "|"), nil
	}
	members = forms.NewRepeater("members").DefaultItems(0).HelperText(describe).Schema([]filament.Component{
		schemas.NewSection("Member").Schema([]filament.Component{forms.NewTextInput("name").HelperText(describe)}),
	})
	teams = forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("title").HelperText(describe), members})
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"teams": []any{
			map[string]any{"members": []any{map[string]any{"name": "Ada"}}},
			map[string]any{"members": []any{map[string]any{"name": "Grace"}, map[string]any{"name": "Alan"}}},
		}}, nil
	}).Schema([]filament.Component{forms.NewTextInput("title").HelperText(describe), teams}))

	var got []string
	var collect func(nodes []any)
	collect = func(nodes []any) {
		for _, node := range nodes {
			node, _ := node.(map[string]any)
			props, _ := node["props"].(map[string]any)
			if helperText, ok := props["helperText"].(string); ok {
				got = append(got, helperText)
			}
			children, _ := node["schema"].([]any)
			collect(children)
		}
	}
	collect(client.Get(editPage).AssertOK().Prop[[]any]("page.schema"))

	want := []string{
		"-|-|-|-",
		"teams|teams|0|0",
		"teams|teams|0|0",
		"members|teams.0.members|0|0",
		"teams|teams|1|1",
		"teams|teams|1|1",
		"members|teams.1.members|0|0",
		"members|teams.1.members|1|1",
	}
	if diff := gocmp.Diff(want, got); diff != "" {
		t.Fatalf("the helper texts differ (-want +got):\n%s", diff)
	}
}

func TestARepeaterStartsWithItsDefaultItemsOrItsDefaultOnlyWhenTheFormHasNoValue(t *testing.T) {
	schema := func() []filament.Component {
		return []filament.Component{forms.NewTextInput("name"), forms.NewTextInput("role").Default("member")}
	}
	form := func(page string, fill map[string]any) *filament.Page {
		return filament.NewPage(page).Content([]filament.Component{forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) { return fill, nil }).Schema([]filament.Component{
			forms.NewRepeater("members").Schema(schema()),
			forms.NewRepeater("guests").DefaultItems(2).Schema(schema()),
			forms.NewRepeater("owners").DefaultItems(2).Default([]any{map[string]any{"name": "Ada"}, map[string]any{"name": "Grace", "role": "owner"}}).Schema(schema()),
			forms.NewRepeater("admins").Default([]any{map[string]any{"name": "Ada"}}).DefaultItems(0).Schema(schema()),
		})})
	}
	client := newClient(t, filament.NewPanel("admin").Pages(
		form("new", map[string]any{}),
		form("edit", map[string]any{"members": []any{}, "guests": []any{map[string]any{"name": "Alan"}}, "owners": []any{}, "admins": []any{}}),
	))

	client.Get("/admin/new").AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"members": []any{"0"}, "members.0.name": "", "members.0.role": "member",
		"guests": []any{"0", "1"}, "guests.0.name": "", "guests.0.role": "member", "guests.1.name": "", "guests.1.role": "member",
		"owners": []any{"0", "1"}, "owners.0.name": "Ada", "owners.0.role": "member", "owners.1.name": "Grace", "owners.1.role": "owner",
		"admins": []any{},
	})
	client.Get("/admin/edit").AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"members": []any{}, "guests": []any{"0"}, "guests.0.name": "Alan", "guests.0.role": "member", "owners": []any{}, "admins": []any{},
	})
}

func TestARepeatersNegativeDefaultItemsStopsTheApp(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
		forms.NewForm("settings").Schema([]filament.Component{forms.NewRepeater("members").DefaultItems(-1)}),
	})))

	want := wantStartupError(`panel "admin", page "settings", form "settings", field "members": its DefaultItems is negative`)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
}

func TestTrueRestoresARepeatersDefaultButtonAndFalseOrANilCallbackStopsTheApp(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).
			AddAction(func(action *actions.Action) *actions.Action { return action.Label("Invite") }).
			AddAction(true),
	}))
	// The default button is the browser's own, so items stay local.
	client.Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.schema.0.schema").
		AssertProp("page.schema.0.props.localItems.fields.members.mode", "create")

	var nilCallback func(*filament.Context, *actions.Action) (filament.Component, error)
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
		forms.NewForm("settings").Schema([]filament.Component{
			forms.NewRepeater("members").DeleteAction(false).CloneAction(nilCallback).CollapseAction(false).CollapseAction(true),
		}),
	})))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "members": its CloneAction callback is nil: pass true to restore the default button`,
		`panel "admin", page "settings", form "settings", field "members": its DeleteAction is false: pass true to restore the default button, or hide it with a setting such as Deletable(false)`,
	)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
}

func TestARepeaterSendsItsSettingsAndRefusesToAddOrClonePastMaxItems(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).Label("API keys").Cloneable(true).MinItems(1).MaxItems(2).
			ValidationMessages(map[string]string{"min": "Add at least :min key."}).Collapsed(true).ItemNumbers(true).Compact(true).Grid(2).LabelBetweenItems("or").
			ItemLabel(func(ctx *filament.Context) (string, error) { return ctx.String("name"), nil }).
			Schema([]filament.Component{forms.NewTextInput("name")}),
		forms.NewRepeater("notes").DefaultItems(0).AddActionLabel(" ").AddBetweenActionLabel("Insert a note"),
	}))

	const members = "page.schema.0.schema.0."
	client.Get(editPage).AssertOK().
		AssertProp(members+"props.addActionLabel", "Add to API keys").
		AssertProp(members+"props.addBetweenActionLabel", "Insert between").
		AssertProp(members+"props.addActionAlignment", "center").
		AssertProp(members+"props.cloneable", true).
		AssertProp(members+"props.minItems", 1).
		AssertProp(members+"props.maxItems", 2).
		AssertProp(members+"props.collapsible", true).
		AssertProp(members+"props.collapsed", true).
		AssertProp(members+"props.itemNumbers", true).
		AssertProp(members+"props.compact", true).
		AssertProp(members+"props.grid", map[string]any{"lg": 2}).
		AssertProp(members+"props.labelBetweenItems", "or").
		AssertProp("page.schema.0.schema.1.props.addActionLabel", "Add to notes").
		AssertProp("page.schema.0.schema.1.props.addBetweenActionLabel", "Insert a note").
		AssertProp("page.schema.0.schema.1.props.labelBetweenItems", nil).
		AssertPropMissing("page.schema.0.schema.1.props.grid")

	state := map[string]any{"members": []string{"a", "b"}, "members.a.name": "Ada", "members.b.name": "", "notes": []string{}}
	for method, arguments := range map[string]map[string]any{"add": {}, "clone": {"item": "a"}} {
		client.PostJSON(methodsURL, call("form.members", method, arguments, state)).AssertOK().AssertJSONMissingPath("state")
	}

	page := client.PostJSON(methodsURL, call("form.members", "clone", map[string]any{"item": "a"}, map[string]any{"members": []string{"a"}, "members.a.name": "Ada", "notes": []string{}})).AssertOK()
	if keys, _ := page.JSON[map[string]any]()["state"].(map[string]any)["members"].([]any); len(keys) != 2 {
		t.Fatalf("got %v after clone, want two members", keys)
	}

	errors := assertErrors(t, submit(client, map[string]any{"members": []string{}, "notes": []string{}}), "members")
	assertJSONEqual(t, errors["members"], "Add at least 1 key.")
}

func TestCollapsedMakesARepeaterCollapsibleUnlessCollapsibleIsSet(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("a").DefaultItems(0).Collapsible(false).Collapsed(true),
		forms.NewRepeater("b").DefaultItems(0).Collapsed(true).Collapsible(false),
		forms.NewRepeater("c").DefaultItems(0).Collapsed(true),
		forms.NewRepeater("d").DefaultItems(0).Collapsed(false),
		forms.NewRepeater("e").DefaultItems(0),
	}))

	page := client.Get(editPage).AssertOK()
	for index, want := range [][2]bool{{false, true}, {false, true}, {true, true}, {true, false}, {false, false}} {
		component := fmt.Sprintf("page.schema.0.schema.%d.props.", index)
		page.AssertProp(component+"collapsible", want[0]).AssertProp(component+"collapsed", want[1])
	}
}

func TestARepeaterLabelsEachItemAndCloneableOnlyWhenItsSettingDependsOnTheItem(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Ada"}, map[string]any{"name": ""}}}, nil
	}).Schema([]filament.Component{
		forms.NewRepeater("members").ItemLabel(func(ctx *filament.Context) (string, error) { return ctx.String("name"), nil }).
			Cloneable(filament.State("name").IsFilled()).Schema([]filament.Component{forms.NewTextInput("name")}),
		forms.NewRepeater("fixed").DefaultItems(1).Cloneable(true),
		forms.NewRepeater("off").DefaultItems(1),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.cloneable", true).
		AssertProp("page.schema.0.schema.0.schema.0.props.label", "Ada").
		AssertProp("page.schema.0.schema.0.schema.0.props.cloneable", true).
		AssertProp("page.schema.0.schema.0.schema.1.props.label", nil).
		AssertProp("page.schema.0.schema.0.schema.1.props.cloneable", false).
		AssertPropMissing("page.schema.0.schema.1.schema.0.props.cloneable").
		AssertProp("page.schema.0.schema.2.props.cloneable", false).
		AssertPropMissing("page.schema.0.schema.2.schema.0.props.cloneable").
		AssertPropMissing("page.schema.0.schema.2.schema.0.props.label")
}

type uppercaseMemberCode struct{ *conformanceBag }

var _ filament.Field = (*uppercaseMemberCode)(nil)

func (*uppercaseMemberCode) SubmittedState(_ *filament.Context, value any) (any, error) {
	text, _ := value.(string)

	return strings.ToUpper(text), nil
}

func TestParentRepeaterItemStateValidatesOnlyTheActionsItemAndItsSnapshotSkipsValidation(t *testing.T) {
	var captured []map[string]any
	var cleanedNames, cleanedEmails, submittedNames []string
	capture := func(validate bool) filament.Method {
		return filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			read := ctx.ParentRepeaterItemStateSnapshot
			if validate {
				read = ctx.ParentRepeaterItemState
			}
			state, err := read()
			if err != nil {
				return nil, err
			}
			captured = append(captured, state)

			return nil, nil
		})
	}
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": map[string]any{
			"ada":   map[string]any{"name": "Ada", "email": "", "code": "A-1"},
			"grace": map[string]any{"name": "Grace", "email": "grace@example.com", "code": "b-2"},
		}}, nil
	}).Schema([]filament.Component{
		forms.NewTextInput("team").Required(true),
		forms.NewRepeater("members").
			ExtraItemActions([]*actions.Action{actions.NewAction("validated").Action(capture(true)), actions.NewAction("snapshot").Action(capture(false))}).
			Schema([]filament.Component{
				&uppercaseMemberCode{newConformanceBag("code").StripCharacters("-").Distinct()},
				forms.NewTextInput("rank").Integer().Trim(true).Distinct(),
				forms.NewTextInput("name").StripCharacters(func(ctx *filament.Context) (string, error) {
					cleanedNames = append(cleanedNames, ctx.ParentRepeaterItemKey())
					if ctx.String("email") == "" {
						return "#", nil
					}

					return "-", nil
				}).Trim(true).Distinct().SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
					submittedNames = append(submittedNames, ctx.ParentRepeaterItemKey())

					return strings.ToUpper(value.(string)), nil
				}),
				forms.NewTextInput("email").Required(true).Trim(func(ctx *filament.Context) (bool, error) {
					cleanedEmails = append(cleanedEmails, ctx.ParentRepeaterItemKey())

					return true, nil
				}),
			}),
	}))

	state := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")
	run := func(item, action string) *webtest.Response {
		return client.PostJSON(methodsURL, call("form.members."+item+".@extraItemActions."+action, "action", map[string]any{}, state))
	}

	state["members.ada.rank"], state["members.grace.rank"] = "1.5", "1"
	run("grace", "validated").AssertOK()
	assertErrors(t, run("ada", "validated"), "members.ada.email", "members.ada.rank")
	run("ada", "snapshot").AssertOK()

	if len(captured) != 2 {
		t.Fatalf("got %d captured states, want 2", len(captured))
	}
	assertJSONEqual(t, captured[0], map[string]any{"name": "GRACE", "email": "grace@example.com", "code": "B2", "rank": 1})
	assertJSONEqual(t, captured[1]["name"], "ADA")
	assertJSONEqual(t, captured[1]["rank"], "1.5")

	cleanedNames, cleanedEmails, submittedNames = nil, nil, nil
	state["members.ada.rank"] = "2"
	state["members.ada.name"], state["members.grace.name"] = "# Grace #", "Gra-ce"
	state["members.grace.code"] = "a-1"
	assertErrors(t, run("ada", "validated"), "members.ada.name", "members.ada.email", "members.ada.code")
	run("ada", "snapshot").AssertOK()
	assertJSONEqual(t, captured[2]["name"], "GRACE")
	assertJSONEqual(t, cleanedNames, []string{"ada", "grace", "ada"})
	assertJSONEqual(t, cleanedEmails, nil)
	assertJSONEqual(t, submittedNames, []string{"ada"})
	assertErrors(t, submit(client, state), "team", "members.ada.email", "members.ada.name", "members.grace.name", "members.ada.code", "members.grace.code")
}

func TestAHookSetsTypedRowsWithoutReorderingNestedItems(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("source").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("members", []map[string]any{{"links": ctx.Get("links")}})

			return nil
		}),
		forms.NewRepeater("links").Schema([]filament.Component{forms.NewTextInput("url")}),
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
			forms.NewRepeater("links").Schema([]filament.Component{forms.NewTextInput("url")}),
		}),
	}))
	response := client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "afterStateUpdated", "updated": []string{"source"},
		"state": map[string]any{"source": "a", "links": []string{"z", "a"}, "links.z.url": "first", "links.a.url": "second", "members": []string{}},
	}).AssertOK().JSON[map[string]any]()

	expected := map[string]any{
		"members": []any{"0"}, "members.0.links": []any{"z", "a"},
		"members.0.links.z.url": "first", "members.0.links.a.url": "second",
	}
	if state := response["state"]; !reflect.DeepEqual(state, expected) {
		t.Fatalf("got %#v, expected %#v", state, expected)
	}
}
