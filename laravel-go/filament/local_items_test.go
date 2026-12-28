package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestLocalItemsRenderNestedPreviewsAndScopedExpressionsEvenWhenEmpty(t *testing.T) {
	columns := []schemas.TableColumn{schemas.NewTableColumn("Role")}
	client := newPage(t, forms.NewForm("form").MaxItemsForProcessing(30).Schema([]filament.Component{
		forms.NewRepeater("teams").DefaultItems(0).MaxItemsForProcessing(10).Schema([]filament.Component{
			forms.NewTextInput("name"),
			forms.NewRepeater("members").DefaultItems(0).MaxItemsForProcessing(20).Table(columns).Schema([]filament.Component{
				forms.NewSelect("role").Options([]forms.SelectOption{forms.NewSelectOption("member", "Member")}).
					Default("member").Required(filament.State("../../name").IsFilled()),
			}),
			forms.NewCheckbox("active").Default(true),
			forms.NewHidden("source").Default("directory"),
		}),
		schemas.NewSection("Directory").Schema(filament.NewSchema(
			infolists.NewRepeatableEntry("teams").Grid(2).Schema([]filament.Component{
				infolists.NewTextEntry("name"),
				infolists.NewRepeatableEntry("members").Table(columns).Schema([]filament.Component{
					infolists.NewTextEntry("role").State(filament.Switch(filament.State("role"), "", filament.Case("member", "Member"))),
				}),
			}),
		).FromState(true)),
	}))

	const local = "page.schema.0.props.localItems."
	const members = local + "schema.0.schema.0.schema.1."
	const preview = local + "schema.1.schema.0."
	const row = preview + "schema.0.schema.1."
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"teams": []string{}}).
		AssertPropMissing("page.schema.0.schema.1.schema.0.itemsFrom").
		AssertPropMissing("page.schema.0.schema.1.schema.0.schema").
		AssertProp(local+"limit", 30).
		AssertProp(local+"fields", map[string]any{
			"teams":                map[string]any{"limit": 10, "mode": "create"},
			"teams.__fi__.members": map[string]any{"limit": 20, "mode": "create"},
		}).
		AssertProp(local+"state", map[string]any{
			"teams.__fi__.name":                "",
			"teams.__fi__.active":              true,
			"teams.__fi__.source":              "directory",
			"teams.__fi__.members":             []string{"__fi__"},
			"teams.__fi__.members.__fi__.role": "member",
		}).
		AssertProp(members+"props.table.0.label", "Role").
		AssertProp(members+"schema.0.key", "form.teams.__fi__.members.__fi__").
		AssertProp(members+"schema.0.schema.0.expressions.required.filled.state", "teams.__fi__.name").
		AssertProp(preview+"itemsFrom", "teams").
		AssertProp(preview+"schema.0.schema.0.expressions.state", stateEntryRule("teams.__fi__.name", nil)).
		AssertProp(row+"itemsFrom", "teams.__fi__.members").
		AssertProp(row+"schema.0.schema.0.props.state", "Member").
		AssertProp(row+"schema.0.schema.0.expressions.state.entryState.0.switch.state", "teams.__fi__.members.__fi__.role")
}

func TestLocalItemsIncludeLiveCollectionsForNestedPathsAndCombinedLimits(t *testing.T) {
	for _, parentLive := range []bool{true, false} {
		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
			schemas.NewSection("Contacts").StatePath("account").Schema([]filament.Component{
				forms.NewRepeater("groups").DefaultItems(0).Live(parentLive).Simple(
					forms.NewRepeater("numbers").DefaultItems(0).Live(!parentLive).Simple(forms.NewTextInput("value").Integer().Default("42"))),
			}),
		}))
		client.Get(editPage).AssertOK().
			AssertProp("page.schema.0.props.localItems.limit", 500).
			AssertProp("page.schema.0.props.localItems.fields", map[string]any{
				"account.groups":                map[string]any{"limit": 100, "mode": "create"},
				"account.groups.__fi__.numbers": map[string]any{"limit": 100, "mode": "create"},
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
		forms.NewRepeater("teams").DefaultItems(0).AfterStateUpdated(func(ctx *filament.Context) error {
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

func TestLocalItemsKeepPositionsAndPreviewBindingsWithoutRenderingUnrelatedComponentsAgain(t *testing.T) {
	var subjects, labels, headings, paragraphs int
	subject := filament.NewSubject[map[string]any]().ResolveUsing(func(*filament.Context) (*map[string]any, error) {
		subjects++

		return &map[string]any{"name": "private"}, nil
	})
	client := newPage(t, forms.NewForm("form").Subject(subject).Schema([]filament.Component{
		forms.NewTextInput("owner").Disabled(true).Label(func(*filament.Context) (string, error) {
			labels++

			return "Owner", nil
		}),
		newRating("rating"),
		schemas.NewUnorderedList([]string{"Instructions"}),
		schemas.NewSection("Details").Key("details").StatePath("account").Heading(func(*filament.Context) (string, error) {
			headings++

			return "Teams", nil
		}).Schema(filament.NewSchema(
			schemas.NewText(func(*filament.Context) (string, error) {
				paragraphs++

				return "Content", nil
			}),
			forms.NewRepeater("teams").DefaultItems(0).Simple(forms.NewTextInput("name").Default("Team")),
			infolists.NewRepeatableEntry("teams").Schema([]filament.Component{infolists.NewTextEntry("/owner")}),
		).FromState(true)),
	}))
	const schema = "page.schema.0.props.localItems.schema."
	const body = schema + "3.schema."
	client.Get(editPage).AssertOK().AssertDontSee("private").
		AssertProp(schema+"0", map[string]any{"type": "text-input", "hidden": true, "props": map[string]any{}}).
		AssertProp(schema+"1.hidden", true).
		AssertProp(schema+"2", map[string]any{"type": "unordered-list", "hidden": true, "props": map[string]any{}}).
		AssertProp(body+"0", map[string]any{"type": "text", "hidden": true, "props": map[string]any{}}).
		AssertProp(body+"1.schema.0.key", "form.details.teams.__fi__").
		AssertProp(body+"2.itemsFrom", "account.teams").
		AssertProp(body+"2.schema.0.schema.0.expressions.state", stateEntryRule("owner", nil)).
		AssertProp("page.schema.0.props.localItems.state", map[string]any{"account.teams.__fi__.name": "Team"})
	if subjects != 1 || labels != 1 || headings != 1 || paragraphs != 1 {
		t.Fatalf("got %d subjects, %d labels, %d headings and %d paragraphs, want one each", subjects, labels, headings, paragraphs)
	}
}

func TestLocalItemsSkipServerDefaultsOnlyForTheCollectionAddingThatField(t *testing.T) {
	for _, field := range []filament.Field{
		forms.NewCheckbox("active").Default(func(*filament.Context) (bool, error) { panic("default") }),
		forms.NewTextInput("name").Default(func(*filament.Context) (string, error) { panic("default") }),
		forms.NewTextInput("name").FillUsing(func(*filament.Context, any) (any, error) { panic("fill") }),
		forms.NewSelect("roles").Default(func(*filament.Context) ([]string, error) { panic("default") }),
		forms.NewTextInput("name").Default(filament.When(filament.State("role").IsFilled(), "Ada", "Grace")),
	} {
		client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
			forms.NewRepeater("teams").DefaultItems(0).Simple(forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
				schemas.NewSection("Member").Schema([]filament.Component{field}),
				forms.NewTextInput("role").Default("staff"),
			})),
			infolists.NewRepeatableEntry("teams").Schema([]filament.Component{infolists.NewRepeatableEntry("members")}),
		).FromState(true)))
		const local = "page.schema.0.props.localItems."
		client.Get(editPage).AssertOK().
			AssertProp(local+"fields", map[string]any{
				"teams":                map[string]any{"limit": 100, "mode": "create"},
				"teams.__fi__.members": map[string]any{"limit": 100, "mode": "copy"},
			}).
			AssertProp(local+"state", map[string]any{
				"teams.__fi__.members":             []string{"__fi__"},
				"teams.__fi__.members.__fi__.role": "staff",
			}).
			AssertProp(local+"schema.0.schema.0.schema.0.schema.0.key", "form.teams.__fi__.members.__fi__").
			AssertProp(local+"schema.1.schema.0.schema.0.itemsFrom", "teams.__fi__.members")
	}
}

func TestLocalItemsKeepExistingRowsForIndependentBranchesWithoutProbingTheirChildren(t *testing.T) {
	type wrappedInput struct{ *forms.TextInput }
	guard := func(*filament.Context) (bool, error) { panic("guard") }
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("records").DefaultItems(0).RecordIdentity(true),
		forms.NewRepeater("custom").DefaultItems(0).Simple(newRating("rating")),
		forms.NewRepeater("wrapped").DefaultItems(0).Simple(&wrappedInput{forms.NewTextInput("name")}),
		forms.NewRepeater("options").DefaultItems(0).Simple(forms.NewSelect("role").Options(func(*filament.Context) ([]forms.SelectOption, error) { panic("options") })),
		forms.NewRepeater("search").DefaultItems(0).Simple(forms.NewSelect("city").
			Searchable(true).
			Options(func(*filament.Context, *string) ([]forms.SelectOption, error) { panic("search") }).
			GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) { panic("resolve") })),
		forms.NewRepeater("deleteGuard").DefaultItems(0).Deletable(guard),
		forms.NewRepeater("orderGuard").DefaultItems(0).Reorderable(func(*filament.Context) (bool, error) { return true, nil }),
		forms.NewRepeater("modified").DefaultItems(0).MoveUpAction(func(*actions.Action) *actions.Action { panic("button") }),
		forms.NewRepeater("ordinary").DefaultItems(0).Live(true).Simple(forms.NewTextInput("name").Default("New")),
		forms.NewRepeater("callbacks").DefaultItems(0).Simple(forms.NewTextInput("name").Copyable(guard)),
		forms.NewRepeater("nested").DefaultItems(0).Simple(forms.NewRepeater("teams").DefaultItems(0).FillUsing(func(*filament.Context, any) (any, error) { panic("fill") })),
	}))
	const local = "page.schema.0.props.localItems."
	existing := map[string]any{"limit": 100, "mode": "existing"}
	server := map[string]any{"limit": 100, "mode": "server"}
	client.Get(editPage).AssertOK().
		AssertProp(local+"fields", map[string]any{
			"records": existing, "custom": existing, "wrapped": existing, "options": existing, "search": existing,
			"callbacks": existing, "nested": existing, "nested.__fi__.teams": existing,
			"deleteGuard": server, "orderGuard": server, "modified": server,
			"ordinary": map[string]any{"limit": 100, "mode": "create"},
		}).
		AssertProp(local+"schema.0", map[string]any{"type": "repeater", "hidden": true, "props": map[string]any{}}).
		AssertProp(local+"schema.7.hidden", true).
		AssertProp(local+"schema.8.schema.0.key", "form.ordinary.__fi__").
		AssertProp(local+"state", map[string]any{"ordinary.__fi__.name": "New"})
}

func TestLocalItemsNeedNoExampleToReorderRelationshipRows(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{forms.NewTextInput("body")}),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.localItems", map[string]any{
		"limit": 500, "fields": map[string]any{"notes": map[string]any{"limit": 100, "mode": "existing"}},
	})
}

func TestLocalItemsDoNotProbeUnsafeSchemasOrExposeProtectedDefaults(t *testing.T) {
	guard := func(*filament.Context) (bool, error) { panic("guard") }
	for name, repeater := range map[string]*forms.Repeater{
		"item count": forms.NewRepeater("rows").DefaultItems(0).Addable(func(ctx *filament.Context) (bool, error) {
			rows, _ := ctx.Get("rows").(filament.Items)

			return len(rows) < 2, nil
		}),
		"item position": forms.NewRepeater("rows").DefaultItems(0).Deletable(func(ctx *filament.Context) (bool, error) { return ctx.ItemIndex() > 0, nil }),
		"insert":        forms.NewRepeater("rows").DefaultItems(0).AddBetween(func(*filament.Context) (bool, error) { return true, nil }),
		"copy":          forms.NewRepeater("rows").DefaultItems(0).Cloneable(guard),
		"hidden":        forms.NewRepeater("rows").DefaultItems(0).Simple(forms.NewTextInput("name").Hidden(true).Default("withheld")),
		"disabled":      forms.NewRepeater("rows").DefaultItems(0).Simple(forms.NewTextInput("name").Disabled(guard)),
		"schema":        forms.NewRepeater("rows").DefaultItems(0).Schema(func(*filament.Context) ([]filament.Component, error) { panic("schema") }),
		"reserved name": forms.NewRepeater("rows").DefaultItems(0).Simple(forms.NewTextInput("__fi__")),
		"duplicate":     forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("name").Key("other")}),
		"overlap":       forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("teams.count"), forms.NewRepeater("teams").DefaultItems(0)}),
		"slot":          forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{schemas.NewSection("Info").AfterHeader([]filament.Component{forms.NewTextInput("name")})}),
		"nested limit":  forms.NewRepeater("rows").DefaultItems(0).Simple(forms.NewRepeater("teams").DefaultItems(0).MaxItemsForProcessing(func(*filament.Context) (int, error) { panic("limit") })),
		"modified":      forms.NewRepeater("rows").DefaultItems(0).DeleteAction(func(*actions.Action) *actions.Action { panic("button") }),
		"surface":       forms.NewRepeater("rows").DefaultItems(0).Simple(forms.NewTextInput("name").Surface("edit", schemas.NewModal().Heading(func(*filament.Context) (string, error) { panic("surface") }))),
		"rich editor":   forms.NewRepeater("rows").DefaultItems(2).Schema([]filament.Component{forms.NewRichEditor("body")}),
	} {
		t.Run(name, func(t *testing.T) {
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{repeater}))
			client.Get(editPage).AssertOK().AssertDontSee("withheld").AssertPropMissing("page.schema.0.props.localItems")
		})
	}
}

func TestLocalItemsRejectSkippedOrMisalignedPreviewSourcesAndUncountedRows(t *testing.T) {
	for name, component := range map[string]filament.Component{
		"literal example key": infolists.NewRepeatableEntry("teams.__fi__.members"),
		"skipped preview": forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			newRating("score"), infolists.NewRepeatableEntry("/teams"),
		}),
		"skipped source": schemas.NewSection("Records").Schema([]filament.Component{
			forms.NewRepeater("rows").DefaultItems(0).RecordIdentity(true), infolists.NewRepeatableEntry("rows"),
		}),
		"hidden budget":  schemas.NewSection("Hidden").Hidden(true).Schema([]filament.Component{forms.NewRepeater("rows").DefaultItems(0)}),
		"shared path":    forms.NewRepeater("teams").DefaultItems(0).Key("other"),
		"dotted sibling": forms.NewTextInput("teams.count.summary"),
	} {
		t.Run(name, func(t *testing.T) {
			client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
				forms.NewRepeater("teams").DefaultItems(0).Simple(forms.NewRepeater("members").DefaultItems(0)), component,
			).FromState(true)))
			client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.localItems")
		})
	}
}

func TestLocalItemsRequireADirectPreviewWithoutServerCallbacks(t *testing.T) {
	for _, preview := range []*infolists.RepeatableEntry{
		infolists.NewRepeatableEntry("other"),
		infolists.NewRepeatableEntry("teams").MaxItemsForProcessing(1),
		infolists.NewRepeatableEntry("teams").State(nil),
		infolists.NewRepeatableEntry("teams").Default([]any{}),
		infolists.NewRepeatableEntry("teams").Table([]schemas.TableColumn{schemas.NewTableColumn("Name")}).Schema([]filament.Component{
			infolists.NewTextEntry("name").Default(func(*filament.Context) (any, error) { panic("preview") }),
		}),
		infolists.NewRepeatableEntry("teams").Schema([]filament.Component{
			infolists.NewRepeatableEntry("members").MaxItemsForProcessing(func(*filament.Context) (int, error) { panic("preview limit") }),
		}),
	} {
		client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
			forms.NewRepeater("teams").DefaultItems(0).Simple(forms.NewTextInput("name")), preview,
		).FromState(true)))
		client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.localItems")
	}
}

func TestLocalItemsStartNestedCollectionsWithTheirFixedDefaultItemsAndLeaveADynamicCountToTheServer(t *testing.T) {
	for _, test := range []struct {
		name  string
		inner *forms.Repeater
		want  map[string]any
	}{
		{"two", forms.NewRepeater("members").DefaultItems(2), map[string]any{
			"teams":                map[string]any{"limit": 100, "mode": "create"},
			"teams.__fi__.members": map[string]any{"limit": 100, "mode": "create", "defaultItems": 2},
		}},
		{"none", forms.NewRepeater("members").DefaultItems(0), map[string]any{
			"teams":                map[string]any{"limit": 100, "mode": "create"},
			"teams.__fi__.members": map[string]any{"limit": 100, "mode": "create"},
		}},
		{"dynamic", forms.NewRepeater("members").DefaultItems(func(*filament.Context) (int, error) { return 2, nil }), map[string]any{
			"teams":                map[string]any{"limit": 100, "mode": "existing"},
			"teams.__fi__.members": map[string]any{"limit": 100, "mode": "existing"},
		}},
		{"over the limit", forms.NewRepeater("members").MaxItemsForProcessing(1).DefaultItems(2), map[string]any{
			"teams":                map[string]any{"limit": 100, "mode": "copy"},
			"teams.__fi__.members": map[string]any{"limit": 1, "mode": "create"},
		}},
	} {
		t.Run(test.name, func(t *testing.T) {
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
				forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{test.inner.Schema([]filament.Component{forms.NewTextInput("name")})}),
			}))
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.localItems.fields", test.want)
		})
	}
}
