package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestLocalItemsRenderNestedPreviewsAndScopedExpressionsEvenWhenEmpty(t *testing.T) {
	columns := []schemas.TableColumn{schemas.NewTableColumn("Role")}
	client := newPage(t, forms.NewForm("form").ItemLimit(30).Schema([]filament.Component{
		forms.NewRepeater("teams").ItemLimit(10).Schema([]filament.Component{
			forms.NewTextInput("name"),
			forms.NewRepeater("members").ItemLimit(20).Table(columns).Schema([]filament.Component{
				forms.NewSelect("role").Options([]forms.SelectOption{forms.NewSelectOption("member", "Member")}).
					Default("member").Required(filament.State("../../name").IsFilled()),
			}),
		}),
		schemas.NewSection("Directory").Schema(filament.NewSchema([]filament.Component{
			infolists.NewRepeatableEntry("teams").Grid(2).Schema([]filament.Component{
				infolists.NewTextEntry("name"),
				infolists.NewRepeatableEntry("members").Table(columns).Schema([]filament.Component{
					infolists.NewTextEntry("role").State(filament.Switch(filament.State("role"), "", filament.Case("member", "Member"))),
				}),
			}),
		}).FromState(true)),
	}))

	const local = "page.schema.0.props.localItems."
	const members = local + "schema.0.schema.0.schema.1."
	const preview = local + "schema.1.schema.0."
	const row = preview + "schema.0.schema.1."
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"teams": []string{}}).
		AssertPropMissing("page.schema.0.schema.1.schema.0.props.itemsFrom").
		AssertPropMissing("page.schema.0.schema.1.schema.0.schema").
		AssertProp(local+"limit", 30).
		AssertProp(local+"fields", map[string]any{
			"teams":                map[string]any{"limit": 10, "add": true},
			"teams.__fi__.members": map[string]any{"limit": 20, "add": true},
		}).
		AssertProp(local+"state", map[string]any{
			"teams.__fi__.name":                "",
			"teams.__fi__.members":             []string{"__fi__"},
			"teams.__fi__.members.__fi__.role": "member",
		}).
		AssertProp(members+"props.table.0.label", "Role").
		AssertProp(members+"schema.0.key", "form.teams.__fi__.members.__fi__").
		AssertProp(members+"schema.0.schema.0.expressions.required.filled.state", "teams.__fi__.name").
		AssertProp(preview+"props.itemsFrom", "teams").
		AssertProp(preview+"schema.0.schema.0.expressions.state", stateEntryRule("teams.__fi__.name", nil)).
		AssertProp(row+"props.itemsFrom", "teams.__fi__.members").
		AssertProp(row+"schema.0.schema.0.props.state", "Member").
		AssertProp(row+"schema.0.schema.0.expressions.state.entryState.0.switch.state", "teams.__fi__.members.__fi__.role")
}

func TestLocalItemsIncludeLiveCollectionsForNestedPathsAndCombinedLimits(t *testing.T) {
	for _, parentLive := range []bool{true, false} {
		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
			schemas.NewSection("Contacts").StatePath("account").Schema([]filament.Component{
				forms.NewRepeater("groups").Live(parentLive).Simple(
					forms.NewRepeater("numbers").Live(!parentLive).Simple(forms.NewTextInput("value").Integer().Default("42"))),
			}),
		}))
		client.Get(editPage).AssertOK().
			AssertProp("page.schema.0.props.localItems.limit", 500).
			AssertProp("page.schema.0.props.localItems.fields", map[string]any{
				"account.groups":                map[string]any{"limit": 100, "add": true},
				"account.groups.__fi__.numbers": map[string]any{"limit": 100, "add": true},
			}).
			AssertProp("page.schema.0.props.localItems.state", map[string]any{
				"account.groups.__fi__.numbers":              []string{"__fi__"},
				"account.groups.__fi__.numbers.__fi__.value": 42,
			})
	}
}

func TestLocalItemsUseOnlyFixedDefaultsAndDeferHooksToTheNextWrite(t *testing.T) {
	fills, changes := 0, 0
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		fills++

		return map[string]any{"owner": "Ada", "teams": []any{map[string]any{"roles": []string{"lead"}}}}, nil
	}).Schema([]filament.Component{
		forms.NewTextInput("owner"),
		forms.NewRepeater("teams").AfterStateUpdated(func(ctx *filament.Context) error {
			changes++
			assertJSONEqual(t, ctx.Get("teams.new.roles"), []string{"member"})

			return nil
		}).Simple(forms.NewSelect("roles").Multiple(true).Options([]forms.SelectOption{
			forms.NewSelectOption("member", "Member"), forms.NewSelectOption("lead", "Lead"),
		}).Default(func(*filament.Context) (string, error) {
			panic("replaced default")
		}).Default([]string{"member", "member"})),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.localItems.state", map[string]any{"teams.__fi__.roles": []string{"member"}})
	if fills != 1 || changes != 0 {
		t.Fatalf("got %d fills and %d changes, want one fill and no changes", fills, changes)
	}
	request := update("teams", map[string]any{"teams": []string{"new"}, "teams.new.roles": []string{"member"}})
	request["method"] = "submit"
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	if changes != 1 {
		t.Fatalf("got %d changes, want one", changes)
	}
}

func TestLocalItemsAllowOnlyRemovalAndReorderingWhenDefaultsNeedTheServer(t *testing.T) {
	for _, field := range []filament.Field{
		forms.NewTextInput("name").Default(func(*filament.Context) (string, error) { panic("default") }),
		forms.NewTextInput("name").FillUsing(func(*filament.Context, any) (any, error) { panic("fill") }),
		forms.NewSelect("roles").Default(func(*filament.Context) ([]string, error) { panic("default") }),
		forms.NewTextInput("name").Default(filament.When(filament.State("role").IsFilled(), "Ada", "Grace")),
	} {
		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewRepeater("members").Simple(field)}))
		client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.localItems", map[string]any{
			"limit": 500, "fields": map[string]any{"members": map[string]any{"limit": 100, "add": false}},
		})
	}
}

func TestLocalItemsDoNotProbeUnsupportedComponentsOrExposeProtectedDefaults(t *testing.T) {
	type wrappedInput struct{ *forms.TextInput }
	guard := func(*filament.Context) (bool, error) { panic("guard") }
	for name, repeater := range map[string]*forms.Repeater{
		"live only":     forms.NewRepeater("rows").Live(true),
		"identity":      forms.NewRepeater("rows").RecordIdentity(true),
		"custom":        forms.NewRepeater("rows").Simple(newRating("rating")),
		"wrapper":       forms.NewRepeater("rows").Simple(&wrappedInput{forms.NewTextInput("name")}),
		"guard":         forms.NewRepeater("rows").Deletable(guard),
		"hidden":        forms.NewRepeater("rows").Simple(forms.NewTextInput("name").Hidden(true).Default("withheld")),
		"disabled":      forms.NewRepeater("rows").Simple(forms.NewTextInput("name").Disabled(guard)),
		"prop":          forms.NewRepeater("rows").Simple(forms.NewTextInput("name").Copyable(guard)),
		"schema":        forms.NewRepeater("rows").Schema(func(*filament.Context) ([]filament.Component, error) { panic("schema") }),
		"options":       forms.NewRepeater("rows").Simple(forms.NewSelect("role").Options(func(*filament.Context) ([]forms.SelectOption, error) { panic("options") })),
		"reserved name": forms.NewRepeater("rows").Simple(forms.NewTextInput("__fi__")),
		"duplicate":     forms.NewRepeater("rows").Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("name").Key("other")}),
		"overlap":       forms.NewRepeater("rows").Schema([]filament.Component{forms.NewTextInput("teams.count"), forms.NewRepeater("teams")}),
		"slot":          forms.NewRepeater("rows").Schema([]filament.Component{schemas.NewSection("Info").Header([]filament.Component{forms.NewTextInput("name")})}),
		"nested limit":  forms.NewRepeater("rows").Simple(forms.NewRepeater("teams").ItemLimit(func(*filament.Context) (int, error) { panic("limit") })),
		"nested fill":   forms.NewRepeater("rows").Simple(forms.NewRepeater("teams").FillUsing(func(*filament.Context, any) (any, error) { panic("fill") })),
	} {
		t.Run(name, func(t *testing.T) {
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{repeater}))
			client.Get(editPage).AssertOK().AssertDontSee("withheld").AssertPropMissing("page.schema.0.props.localItems")
		})
	}
}

func TestLocalItemsRequireADirectPreviewWithoutServerCallbacks(t *testing.T) {
	for _, preview := range []*infolists.RepeatableEntry{
		infolists.NewRepeatableEntry("other"),
		infolists.NewRepeatableEntry("teams").ItemLimit(1),
		infolists.NewRepeatableEntry("teams").State(nil),
		infolists.NewRepeatableEntry("teams").Default([]any{}),
		infolists.NewRepeatableEntry("teams").Table([]schemas.TableColumn{schemas.NewTableColumn("Name")}).Schema([]filament.Component{
			infolists.NewTextEntry("name").Default(func(*filament.Context) (any, error) { panic("preview") }),
		}),
		infolists.NewRepeatableEntry("teams").Schema([]filament.Component{
			infolists.NewRepeatableEntry("members").ItemLimit(func(*filament.Context) (int, error) { panic("preview limit") }),
		}),
	} {
		client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema([]filament.Component{
			forms.NewRepeater("teams").Simple(forms.NewTextInput("name")), preview,
		}).FromState(true)))
		client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.localItems")
	}
}
