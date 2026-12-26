package filament_test

import (
	"errors"
	"fmt"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/model"
)

func TestRepeatableEntriesScopeDynamicSchemasToSortedMapItemsWithoutPublishingTheirKeys(t *testing.T) {
	var calls []string
	grid := filament.Columns{"md": 2, "xl": 4}
	entry := infolists.NewRepeatableEntry("teams").Grid(3).Grid(grid).Dense(true).
		Label(" ").InlineLabel(true).HiddenLabel(true).Contained(false).
		Default(func(*filament.Context) (any, error) { return nil, errors.New("unexpected default") }).
		Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			calls = append(calls, fmt.Sprintf("%d:%s", ctx.ItemIndex(), ctx.ItemKey()))
			team, err := ctx.Subject[map[string]any]()
			if err != nil {
				return nil, err
			}
			(*team)["name"] = "Mutated"

			return filament.NewSchema(
				infolists.NewTextEntry("name").Key("name"),
			).Columns(ctx.ItemIndex() + 2), nil
		})
	grid["md"] = 3
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(
		schemas.NewSection("Directory").StatePath("account").Schema([]filament.Component{
			entry, infolists.NewRepeatableEntry("teams").Schema([]filament.Component{infolists.NewTextEntry("name").Key("name")}),
		}),
	).Subject(filament.NewMapSubject(map[string]any{"account": map[string]any{
		"teams": map[string]any{"secret.key": map[string]any{"name": "Design", "private": "secret"}, "secret/key": map[string]any{"name": "Sales"}},
	}})))))
	if len(calls) > 0 {
		t.Fatalf("unexpected item calls at startup: %v", calls)
	}
	page := client.Get(editPage).AssertOK().AssertDontSee("secret").
		AssertProp("page.schema.0.schema.0.props", map[string]any{
			"label": "Teams", "hiddenLabel": true, "inlineLabel": true, "contained": false, "table": nil, "placeholder": nil,
		}).
		AssertProp("page.schema.0.schema.0.schemaLayout.columns", map[string]int{"md": 2, "xl": 4}).
		AssertProp("page.schema.0.schema.0.schema.0.schemaLayout", map[string]any{"columns": map[string]int{"lg": 2}, "gap": "compact"}).
		AssertProp("page.schema.0.schema.0.schema.1.schemaLayout.columns.lg", 3).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.state", "Design").
		AssertProp("page.schema.0.schema.0.schema.1.schema.0.props.state", "Sales")
	assertJSONEqual(t, calls, []string{"0:secret.key", "1:secret/key"})
	second := client.Get(editPage).AssertOK()
	seen := map[string]bool{}
	for entryIndex := range 2 {
		for item := range 2 {
			path := fmt.Sprintf("page.schema.0.schema.%d.schema.%d", entryIndex, item)
			key := page.Prop[string](path + ".key")
			if key == "" || seen[key] {
				t.Fatalf("missing or duplicate key %q", key)
			}
			seen[key] = true
			second.AssertProp(path+".key", key).AssertProp(path+".schema.0.key", key+".name")
		}
	}
}

func TestRepeatableEntriesKeepNativeRelatedRecordsAndTheirOwnerInPersistentForms(t *testing.T) {
	article := persistedArticle{Title: "Launch", Owner: "private-owner"}
	var queries, schemas int
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
		Schema([]filament.Component{
			forms.NewTextInput("title"),
			infolists.NewRepeatableEntry("notes").State(func(ctx *filament.Context) (any, error) {
				queries++
				parent, err := ctx.Subject[persistedArticle]()
				if err != nil {
					return nil, err
				}

				return model.Related[persistedNote](parent, "notes").OrderBy("position").Get(ctx)
			}).Label(func(ctx *filament.Context) (string, error) {
				return fmt.Sprintf("%d notes", len(ctx.EntryState().([]persistedNote))), nil
			}).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				schemas++
				note, err := ctx.Subject[persistedNote]()
				if err != nil {
					return nil, err
				}
				if note.Position != int64(ctx.ItemIndex()) {
					return nil, errors.New("unexpected note position")
				}

				return []filament.Component{infolists.NewTextEntry("body").State(func(ctx *filament.Context) (any, error) {
					parent, err := ctx.ParentSubject[persistedArticle]()
					if err != nil {
						return nil, err
					}
					item, err := ctx.Subject[persistedNote]()
					if err != nil {
						return nil, err
					}

					return parent.Title + ": " + item.Body, nil
				})}, nil
			}),
		}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	for index, body := range []string{"First", "Second"} {
		if err := model.Create(client.Context(), &persistedNote{ArticleID: article.ID, Body: body, Position: int64(index)}); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertDontSee("private-owner").
		AssertProp("page.schema.0.props.state", map[string]string{"title": "Launch"}).
		AssertProp("page.schema.0.schema.1.props.label", "2 notes").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.state", "Launch: First").
		AssertProp("page.schema.0.schema.1.schema.1.schema.0.props.state", "Launch: Second")
	if queries != 1 || schemas != 2 {
		t.Fatalf("got %d queries and %d schemas, want 1 and 2", queries, schemas)
	}
}

func TestRepeatableEntriesPreviewOnlyShownCollectionFieldsByKeyAfterReordering(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		infolists.NewRepeatableEntry("teams").Schema([]filament.Component{
			infolists.NewRepeatableEntry("members").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				return []filament.Component{
					infolists.NewTextEntry("name").Label(fmt.Sprintf("%d:%s", ctx.ItemIndex(), ctx.ItemKey())),
					infolists.NewTextEntry("private").Default("Missing"),
					infolists.NewTextEntry("other"),
				}, nil
			}),
		}),
		forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("name"), forms.NewTextInput("private").Default("secret").Hidden(true),
			}),
		}),
		forms.NewRepeater("hidden").DefaultItems(0).Hidden(func(*filament.Context) (bool, error) { return true, nil }),
		infolists.NewRepeatableEntry("hidden"), infolists.NewRepeatableEntry("unknown"),
		infolists.NewRepeatableEntry("teams").State([]map[string]any{{"name": "Explicit"}}).
			Schema([]filament.Component{infolists.NewTextEntry("name")}),
	).FromState(true)))
	state := map[string]any{
		"teams": []string{"a"}, "teams.a.members": []string{"x", "y"},
		"teams.a.members.x.name": "Ada", "teams.a.members.y.name": "Grace",
		"teams.a.members.x.private": "secret", "teams.a.members.x.other": "secret",
		"unknown": []string{"x"}, "hidden": []string{"y"},
	}
	preview := "schema.0.schema.0.schema.0.schema."
	response := client.PostJSON(methodsURL, update("teams.a.members.x.name", state)).AssertOK().AssertDontSee("secret").
		AssertJSONPath(preview+"0.schema.0.props.state", "Ada").
		AssertJSONPath(preview+"0.schema.0.props.label", "0:x").
		AssertJSONPath(preview+"0.schema.0.expressions.state", stateEntryRule("teams.a.members.x.name", nil)).
		AssertJSONPath(preview+"0.schema.1.props.state", "Missing").
		AssertJSONPath(preview+"0.schema.2.props.state", nil).
		AssertJSONMissingPath("schema.3.schema").AssertJSONMissingPath("schema.4.schema").
		AssertJSONPath("schema.5.schema.0.schema.0.props.state", "Explicit").
		AssertJSONMissingPath("schema.5.schema.0.schema.0.expressions")
	var key string
	response.AssertJSONPathWhere(preview+"0.key", func(value string) bool {
		key = value

		return key != ""
	})
	client.PostJSON(methodsURL, call("form.teams.a.members", "reorder", map[string]any{"items": []string{"y", "x"}}, state)).AssertOK().
		AssertJSONPath(preview+"1.key", key).
		AssertJSONPath(preview+"1.schema.0.props.label", "1:x").
		AssertJSONPath(preview+"1.schema.0.expressions.state", stateEntryRule("teams.a.members.x.name", nil))
	client.PostJSON(methodsURL, call("form.teams.a.members", "add", map[string]any{}, state)).AssertOK().
		AssertJSONPath(preview+"2.type", "repeatable-item")
	client.PostJSON(methodsURL, call("form.teams.a.members", "delete", map[string]any{"item": "y"}, state)).AssertOK().
		AssertJSONMissingPath(preview+"1").AssertJSONPath(preview+"0.key", key)
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, map[string]any{"teams": []any{map[string]any{"members": []any{
		map[string]any{"name": "Ada"}, map[string]any{"name": "Grace"},
	}}}})
}

func TestRepeatableEntriesPreviewAbsoluteCollectionPathsFromNestedSections(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
		schemas.NewSection("Account").StatePath("account").Schema([]filament.Component{
			infolists.NewRepeatableEntry("/teams").Schema([]filament.Component{
				infolists.NewTextEntry("name").Label(func(ctx *filament.Context) (string, error) {
					return fmt.Sprintf("%d:%s:%s", ctx.ItemIndex(), ctx.ItemKey(), ctx.String("name")), nil
				}),
			}),
		}),
	).FromState(true)))
	client.PostJSON(methodsURL, update("teams.north.name", map[string]any{"teams": []string{"north"}, "teams.north.name": "Design"})).AssertOK().
		AssertJSONPath("schema.1.schema.0.schema.0.schema.0.props.label", "0:north:Design").
		AssertJSONPath("schema.1.schema.0.schema.0.schema.0.props.state", "Design").
		AssertJSONPath("schema.1.schema.0.schema.0.schema.0.expressions.state", stateEntryRule("teams.north.name", nil))
}

func TestRepeatableEntriesRenderNamedSlotsOnceAndInheritInlineLabelsForItemChildren(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		infolists.NewRepeatableEntry("teams").Key("directory").State(map[string]map[string]any{"": {"name": "Sales"}, "west": {"name": "Design"}}).
			Slot("aboveContent", []filament.Component{forms.NewTextInput("heading").Default("Directory")}).
			Schema([]filament.Component{infolists.NewTextEntry("name").Label(func(ctx *filament.Context) (string, error) {
				return fmt.Sprintf("%d:%s", ctx.ItemIndex(), ctx.ItemKey()), nil
			})}),
	).InlineLabel(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.inlineLabel", true).
		AssertProp("page.schema.0.schema.0.schema.0.key", "form.directory.aboveContent").
		AssertProp("page.schema.0.props.state", map[string]any{"aboveContent.heading": "Directory"}).
		AssertProp("page.schema.0.schema.0.schema.1.schema.0.props.inlineLabel", true).
		AssertProp("page.schema.0.schema.0.schema.1.schema.0.props.label", "0:").
		AssertProp("page.schema.0.schema.0.schema.2.schema.0.props.label", "1:west").
		AssertProp("page.schema.0.schema.0.schema.2.schema.0.props.state", "Design").
		AssertPropMissing("page.schema.0.schema.0.schema.3")
	assertSubmitted(t, submit(client, map[string]any{"aboveContent.heading": "Teams"}))
	assertJSONEqual(t, submitted, map[string]any{"aboveContent": map[string]any{"heading": "Teams"}})
}

func TestRepeatableEntriesApplyDefaultsAndTableSettingsWithoutRunningHiddenSources(t *testing.T) {
	unexpected := func(*filament.Context) (any, error) { return nil, errors.New("unexpected source") }
	client := newPage(t,
		infolists.NewRepeatableEntry("teams").State(unexpected).State(nil).Default(func(*filament.Context) (any, error) {
			return []map[string]any{{"name": "Fallback"}}, nil
		}).Table([]schemas.TableColumn{
			schemas.NewTableColumn("Private").HiddenHeaderLabel(true).Width("10rem").Width(""),
			schemas.NewTableColumn("Team").WrapHeader(true).Alignment(filament.AlignmentEnd).Width("30%"),
		}).Schema([]filament.Component{infolists.NewTextEntry("private").Hidden(true), infolists.NewTextEntry("name")}),
		infolists.NewRepeatableEntry("teams").State([]any{}).Default(unexpected).Default([]map[string]any{{"name": "Fixed"}}).
			Table([]schemas.TableColumn{schemas.NewTableColumn("Team")}).Table([]schemas.TableColumn(nil)).
			Schema([]filament.Component{infolists.NewTextEntry("name")}),
		infolists.NewRepeatableEntry("teams").Hidden(true).State(unexpected),
		schemas.NewSection("Hidden").Hidden(true).Schema([]filament.Component{infolists.NewRepeatableEntry("teams").Default(unexpected)}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.table", []map[string]any{
			{"label": "Private", "hiddenHeaderLabel": true, "wrapHeader": false, "alignment": "start", "verticalAlignment": "start", "width": nil},
			{"label": "Team", "hiddenHeaderLabel": false, "wrapHeader": true, "alignment": "end", "verticalAlignment": "start", "width": "30%"},
		}).AssertProp("page.schema.0.schema.0.schema.0.hidden", true).
		AssertProp("page.schema.0.schema.0.schema.1.props.state", "Fallback").
		AssertProp("page.schema.1.props.table", nil).
		AssertProp("page.schema.1.schema.0.schema.0.props.state", "Fixed").
		AssertProp("page.schema.2.hidden", true)
}

func TestRepeatableEntriesRejectZeroValueTableColumns(t *testing.T) {
	defer func() {
		if recover() == nil {
			t.Fatal("got no panic for a table column without a label")
		}
	}()
	infolists.NewRepeatableEntry("teams").Table([]schemas.TableColumn{{}})
}

func TestRepeatableEntriesEnforceTheirOwnLimitsBeforeResolvingAnyItemSchema(t *testing.T) {
	for _, entry := range []*infolists.RepeatableEntry{
		infolists.NewRepeatableEntry("items").State(make([]struct{}, filament.DefaultMaxItemsForProcessing+1)),
		infolists.NewRepeatableEntry("items").MaxItemsForProcessing(1).Default(map[string]struct{}{"x": {}, "y": {}}),
		infolists.NewRepeatableEntry("items").State("invalid"),
		infolists.NewRepeatableEntry("items").State([]string{"invalid"}),
	} {
		client := newPage(t, entry.Schema(func(*filament.Context) ([]filament.Component, error) {
			t.Error("unexpected schema resolution")

			return nil, nil
		}))
		client.Get(editPage).AssertInternalServerError()
	}
	client := newPage(t, forms.NewForm("form").MaxItemsForProcessing(1).Schema([]filament.Component{
		forms.NewRepeater("items").DefaultItems(0).MaxItemsForProcessing(1),
		infolists.NewRepeatableEntry("items").MaxItemsForProcessing(1).State([]struct{}{{}}),
		infolists.NewRepeatableEntry("items").MaxItemsForProcessing(2).State([]struct{}{{}, {}}),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.2.schema.1.type", "repeatable-item")
}

func TestRepeatableEntriesCheckFixedCellsFromADynamicSectionAfterFillingEvenWithoutRows(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Default("full"),
		schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			cells := []filament.Component{infolists.NewTextEntry("name")}
			if ctx.String("mode") == "full" {
				cells = append(cells, infolists.NewTextEntry("role"))
			}

			return []filament.Component{infolists.NewRepeatableEntry("members").Schema(cells).Table([]schemas.TableColumn{
				schemas.NewTableColumn("Member"), schemas.NewTableColumn("Role"),
			})}, nil
		}),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.schema.0.props.table.1.label", "Role")
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "short"})).AssertInternalServerError()
}

func TestRepeatableEntriesRejectInteractiveRowsAndMismatchedColumnsAtStartupOrResolution(t *testing.T) {
	for _, test := range []struct {
		child filament.Component
		error string
	}{
		{forms.NewForm("form"), "forms"},
		{schemas.NewSection("Nested").AfterHeader([]filament.Component{forms.NewTextInput("name")}), "fields"},
		{schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details"), "relationships"},
		{infolists.NewTextEntry("name"), "columns"},
	} {
		t.Run(test.error, func(t *testing.T) {
			entry := infolists.NewRepeatableEntry("rows").State([]struct{}{{}}).Schema([]filament.Component{test.child})
			if test.error == "columns" {
				entry.Table([]schemas.TableColumn{schemas.NewTableColumn("Name"), schemas.NewTableColumn("Role")})
			}
			err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{entry})))
			if err == nil || !strings.Contains(err.Error(), test.error) {
				t.Fatalf("got %v, want an error about %s", err, test.error)
			}
			newPage(t, entry.Schema(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{test.child}, nil
			})).Get(editPage).AssertInternalServerError()
		})
	}
}

func TestEmptyGridCallbacksClearFixedColumnsOnRepeatersAndRepeatableEntries(t *testing.T) {
	for _, columns := range []filament.Columns{nil, {}} {
		emptyGrid := func(*filament.Context) (filament.Columns, error) { return columns, nil }
		client := newPage(t,
			forms.NewForm("form").Schema([]filament.Component{members().Grid(2).Grid(emptyGrid)}),
			infolists.NewRepeatableEntry("teams").Grid(2).Grid(emptyGrid).
				State([]map[string]any{{"name": "Design"}}).
				Schema([]filament.Component{infolists.NewTextEntry("name")}),
		)
		client.Get(editPage).AssertOK().
			AssertPropMissing("page.schema.0.schema.0.props.grid").
			AssertPropMissing("page.schema.1.schemaLayout.columns")
	}
}

func TestRepeatableEntriesResolveGridAndTableCallbacksAndCheckTheirColumns(t *testing.T) {
	entry := func(columns ...schemas.TableColumn) *infolists.RepeatableEntry {
		return infolists.NewRepeatableEntry("teams").
			Grid(func(ctx *filament.Context) (filament.Columns, error) {
				teams, _ := ctx.EntryState().([]any)

				return filament.Columns{"md": len(teams) + 2}, nil
			}).
			Label(func(ctx *filament.Context) (string, error) {
				teams, _ := ctx.EntryState().([]any)

				return fmt.Sprintf("%d teams", len(teams)), nil
			}).
			AboveContent([]filament.Component{schemas.NewText("Directory")}).
			Table(func(ctx *filament.Context) ([]schemas.TableColumn, error) {
				if teams, _ := ctx.EntryState().([]any); len(teams) != 1 {
					return nil, fmt.Errorf("the table callback read %v instead of the collection", ctx.EntryState())
				}

				return columns, nil
			}).
			Schema([]filament.Component{infolists.NewTextEntry("name")})
	}
	subject := filament.NewMapSubject(map[string]any{"teams": []any{map[string]any{"name": "Design"}}})
	page := func(entry *infolists.RepeatableEntry) *filament.Page {
		return filament.NewPage("edit").Content(filament.NewSchema(entry).Subject(subject))
	}

	newClient(t, filament.NewPanel("admin").Pages(page(entry(schemas.NewTableColumn("Team"))))).Get(editPage).AssertOK().
		AssertProp("page.schema.0.schemaLayout.columns", map[string]int{"md": 3}).
		AssertProp("page.schema.0.props.table.0.label", "Team").
		AssertProp("page.schema.0.props.label", "1 teams").
		AssertProp("page.schema.0.key", "teams").
		AssertProp("page.schema.0.schema.0.key", "teams.aboveContent")
	zero := infolists.NewRepeatableEntry("teams").Schema([]filament.Component{infolists.NewTextEntry("name")}).
		Grid(func(*filament.Context) (filament.Columns, error) { return filament.Columns{"md": 0}, nil })
	newClient(t, filament.NewPanel("admin").Pages(page(zero))).Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), `repeatable entry "teams" grid:`)
	})
	newClient(t, filament.NewPanel("admin").Pages(page(entry(schemas.NewTableColumn("Team"), schemas.NewTableColumn("Role"))))).
		Get(editPage).AssertInternalServerError()
}
