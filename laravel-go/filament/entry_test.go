package filament_test

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

type score struct {
	filament.EntryBase[*score]

	maximum filament.Prop[int]
}

var (
	_ filament.Component = (*score)(nil)
	_ filament.Renderer  = (*score)(nil)
)

func newScore(name string) *score {
	entry := &score{}
	entry.EntryBase = filament.NewEntryBase(entry, name)

	return entry
}

func (s *score) Maximum[V int | func(*filament.Context) (int, error) | filament.Expression[int]](maximum V) *score {
	s.maximum = filament.NewProp[int](maximum)

	return s
}

func (s *score) Node() filament.Node { return filament.Node{Type: "score"} }

func (s *score) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := s.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	props["maximum"] = s.maximum

	return filament.Node{Type: "score", Props: props}, nil
}

func TestACustomEntryResolvesItsValueOnceForCommonAndCustomPropsOnly(t *testing.T) {
	var calls, defaults int
	entry := newScore("rating").Key("result").
		Value(func(ctx *filament.Context) (any, error) {
			calls++
			ctx.Set("name", "Changed")

			return nil, nil
		}).
		Default(func(*filament.Context) (any, error) { defaults++; return 4, nil }).
		Label(func(ctx *filament.Context) (string, error) {
			return fmt.Sprintf("%s: %v", ctx.String("name"), ctx.EntryValue()), nil
		}).
		Alignment(func(ctx *filament.Context) (filament.Alignment, error) {
			if ctx.EntryValue() != 4 {
				return "", errors.New("missing entry value")
			}

			return filament.AlignmentCenter, nil
		}).
		Maximum(func(ctx *filament.Context) (int, error) { return ctx.EntryValue().(int) + 1, nil }).
		Schema([]filament.Component{filament.NewText("").Content(func(ctx *filament.Context) (string, error) {
			if ctx.EntryValue() != nil {
				return "", errors.New("child inherited the entry value")
			}

			return "Details", nil
		})}).
		Slot("afterContent", []filament.Component{filament.NewTextInput("note"), newConformanceSlotTool()})
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{filament.NewTextInput("name").Default("Ada"), entry}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.label", "Ada: 4").
		AssertProp("page.schema.0.schema.1.props.maximum", 5).
		AssertProp("page.schema.0.schema.1.props.alignment", "center").
		AssertProp("page.schema.0.schema.1.schema.1.props.content", "Details")
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.result.afterContent.tool", "method": "peek", "arguments": map[string]any{},
		"state": map[string]any{"afterContent.note": "Excellent"},
	}).AssertOK().AssertJSONPath("result", "Excellent")
	if calls != 1 || defaults != 1 {
		t.Fatalf("got %d value calls and %d default calls, want one of each", calls, defaults)
	}
}

func TestAnEntrySelectsOnlyTheRequestedScalarAndSkipsOverriddenData(t *testing.T) {
	unused := func(*filament.Context) (map[string]any, error) { return nil, errors.New("unused data evaluated") }
	data := map[string]any{"contacts": []any{map[string]any{"name": "Ada"}}, "other": make(chan int)}
	client := newPage(t,
		filament.NewTextEntry("contacts.0.name").Data(unused).Data(data),
		filament.NewTextEntry("contacts.0.name").Data(data).Data(func(*filament.Context) (map[string]any, error) {
			return map[string]any{"contacts": []any{map[string]any{"name": "Grace"}}}, nil
		}),
		filament.NewTextEntry("contacts.1.name").Data(data).Default("Unassigned"),
		filament.NewTextEntry("name").Value("Replaced").Value(nil).Data(unused).Default("Public"),
		filament.NewTextEntry("name").Data(unused).Value("").Default("Replaced").Label(" "),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.value", "Ada").
		AssertProp("page.schema.1.props.value", "Grace").
		AssertProp("page.schema.2.props.value", "Unassigned").
		AssertProp("page.schema.3.props.value", "Public").
		AssertProp("page.schema.4.props.value", "Replaced").
		AssertProp("page.schema.4.props.label", "Name")
}

func TestEntriesRejectBlankNameSegmentsAndGeneratedLabels(t *testing.T) {
	for _, path := range []string{"", "\u2003", ".name", "name.", "account..name", "account. \t.name", "account.___"} {
		t.Run("name/"+path, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Fatalf("got no panic for invalid entry name %q", path)
				}
			}()
			filament.NewTextEntry(path)
		})
		if path == "account.___" {
			continue
		}
		t.Run("prefix/"+path, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Fatalf("got no panic for invalid entry data path %q", path)
				}
			}()
			filament.NewSchema(nil).EntryDataPath(path)
		})
	}
}

func TestEntriesOnlyAcceptCanonicalListIndicesButKeepMapKeysLiteral(t *testing.T) {
	data := map[string]any{"list": []any{"first", "second"}}
	components := []filament.Component{filament.NewTextEntry("list.0"), filament.NewTextEntry("list.1")}
	wants := []any{"first", "second"}
	for _, segment := range []string{"01", "+1", "-0", "-1", "18446744073709551616"} {
		data[segment] = "literal"
		components = append(components, filament.NewTextEntry("list."+segment), filament.NewTextEntry(segment))
		wants = append(wants, nil, "literal")
	}
	client := newPage(t, filament.NewSection("Contacts").Schema(filament.NewSchema(components).EntryData(data)))
	response := client.Get(editPage).AssertOK()
	for index, want := range wants {
		response.AssertProp(fmt.Sprintf("page.schema.0.schema.%d.props.value", index), want)
	}
}

func TestEntriesApplyDefaultsOnlyToBlankScalarsAndExposeTheEffectiveValue(t *testing.T) {
	unused := func(*filament.Context) (any, error) { return nil, errors.New("unused default evaluated") }
	client := newPage(t,
		filament.NewTextEntry("status").Value(entryStatus("\u2003\t")).Default(unused).Default(" Active "),
		filament.NewTextEntry("status").Value("\u0085").Default(entryStatus("\u00a0")).Placeholder("Unknown").
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprint(ctx.EntryValue()), nil }),
		filament.NewTextEntry("status").Value(" Active ").Default(unused),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.value", " Active ").
		AssertProp("page.schema.1.props.value", nil).
		AssertProp("page.schema.1.props.tooltip", "<nil>").
		AssertProp("page.schema.2.props.value", " Active ")
}

func TestAnEntryRejectsRecordsAndContainersInsteadOfSerializingThem(t *testing.T) {
	for _, entry := range []*filament.TextEntry{
		filament.NewTextEntry("owner").Value([]any{}).Default("Not a list"),
		filament.NewTextEntry("owner").Data(map[string]any{"owner": map[string]any{"secret": true}}),
		filament.NewTextEntry("owner").Value(func(*filament.Context) (any, error) { return &subjectPost{Secret: "private"}, nil }),
		filament.NewTextEntry("owner").Default([]any{"private"}),
	} {
		newPage(t, entry).Get(editPage).AssertInternalServerError()
	}
}

func TestAnEntrySendsOnlyItsPresentationExpressionsToTheBrowser(t *testing.T) {
	on := filament.State("mode").Is("on")
	tooltip := func(ctx *filament.Context) (string, error) {
		return fmt.Sprintf("%T: %v", ctx.EntryValue(), ctx.EntryValue()), nil
	}
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewTextInput("mode").Default("on").Live(true),
		filament.NewTextEntry("status").
			Value(filament.When[any](on, nil, false)).Default(filament.When(on, 42, 0)).Tooltip(tooltip).
			InlineLabel(on).Alignment(filament.When(on, filament.AlignmentEnd, filament.AlignmentStart)),
		filament.NewTextEntry("rating").Value(filament.When(on, 4, 0)).Tooltip(tooltip),
	}))
	condition := map[string]any{"eq": []any{map[string]any{"state": "mode"}, map[string]any{"value": "on"}}}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.value", 42).
		AssertProp("page.schema.0.schema.1.props.tooltip", "int: 42").
		AssertProp("page.schema.0.schema.2.props.tooltip", "int: 4").
		AssertProp("page.schema.0.schema.1.expressions", map[string]any{
			"inlineLabel": condition,
			"alignment":   map[string]any{"if": []any{condition, map[string]any{"value": "end"}, map[string]any{"value": "start"}}},
		})
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "off"})).AssertOK().
		AssertJSONPath("schema.1.props.value", false).
		AssertJSONPath("schema.2.props.tooltip", "int: 0")
}

type entryCustomerID uint64

func (entryCustomerID) String() string { return "formatted identifier" }

type entryStatus string

func (entryStatus) MarshalJSON() ([]byte, error) {
	return nil, errors.New("unexpected custom serialization")
}

func TestAnEntryKeepsNamedScalarsForCallbacksButSendsOnlyTheirUnderlyingValues(t *testing.T) {
	selected := filament.State("mode").Is("on")
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewTextInput("mode").Default("on").Live(true),
		filament.NewTextEntry("customer_id").
			Value(filament.When(selected, entryCustomerID(9007199254740993), entryCustomerID(0))).
			Default(1).
			Tooltip(func(ctx *filament.Context) (string, error) {
				identifier, ok := ctx.EntryValue().(entryCustomerID)
				if !ok {
					return "", fmt.Errorf("got %T, want entryCustomerID", ctx.EntryValue())
				}

				return fmt.Sprintf("Customer %d", uint64(identifier)), nil
			}),
		filament.NewTextEntry("status").Default(entryStatus("Active")),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.value", "9007199254740993").
		AssertProp("page.schema.0.schema.1.props.tooltip", "Customer 9007199254740993").
		AssertProp("page.schema.0.schema.2.props.value", "Active")
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "off"})).AssertOK().
		AssertJSONPath("schema.1.props.value", 0).
		AssertJSONPath("schema.1.props.tooltip", "Customer 0")
}

func TestAnEntryKeepsLargeIntegersNativeForCallbacksAndSendsTheirExactDigits(t *testing.T) {
	for _, value := range []any{int64(-9007199254740992), uint(9007199254740992), uint64(18446744073709551615), json.Number("-9007199254740993"), json.Number("18446744073709551616")} {
		entry := filament.NewTextEntry("identifier").Value(value).Tooltip(func(ctx *filament.Context) (string, error) {
			if got := ctx.EntryValue(); got != value {
				return "", fmt.Errorf("got %T(%v), want %T(%v)", got, got, value, value)
			}

			return "Identifier", nil
		})
		newPage(t, entry).Get(editPage).AssertOK().
			AssertProp("page.schema.0.props.value", fmt.Sprint(value)).
			AssertProp("page.schema.0.props.tooltip", "Identifier")
	}
}

type entryRecord struct{ secret []byte }

func (entryRecord) MarshalJSON() ([]byte, error) { return []byte(`"serialized record"`), nil }

func TestEntriesSnapshotSchemaDataWithoutNormalizingNativeScalarsOrSerializingRecords(t *testing.T) {
	contact := map[string]any{"id": entryCustomerID(9007199254740993), "status": entryStatus("Active"), "record": &entryRecord{secret: []byte("private")}}
	data := map[string]any{"contacts": []any{contact}, "unused": make(chan int)}
	schema := filament.NewSchema([]filament.Component{
		filament.NewTextEntry("id").Tooltip(func(ctx *filament.Context) (string, error) {
			if ctx.EntryValue() != entryCustomerID(9007199254740993) {
				return "", fmt.Errorf("got %T, want entryCustomerID", ctx.EntryValue())
			}

			return "Customer", nil
		}),
		filament.NewTextEntry("status"),
		filament.NewTextEntry("record.secret"),
		filament.NewTextEntry("record").Hidden(true),
	}).EntryData(nil).EntryData(data).EntryDataPath("old").EntryDataPath("contacts.0").InlineLabel(false).InlineLabel(true)
	page := filament.NewPage("edit").Schema(schema)
	schema.EntryData(nil).EntryDataPath("other").InlineLabel(false)
	contact["id"] = 1
	newClient(t, filament.NewPanel("admin").Pages(page)).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.value", "9007199254740993").
		AssertProp("page.schema.0.props.inlineLabel", true).
		AssertProp("page.schema.1.props.value", "Active").
		AssertProp("page.schema.2.props.value", nil)
	newPage(t, filament.NewSection("Contact").Schema(filament.NewSchema([]filament.Component{
		filament.NewTextEntry("record"),
	}).EntryData(contact))).Get(editPage).AssertInternalServerError()
}

func TestEntriesInSlotsBodiesAndFormsKeepIndependentScopes(t *testing.T) {
	name := filament.NewTextEntry("name")
	card := newConformanceSlotCard().
		Slot("header", func(ctx *filament.Context) (*filament.Schema, error) {
			value, err := name.ResolveValue(ctx)

			return filament.NewSchema([]filament.Component{filament.NewText(fmt.Sprint(value)), name}).EntryDataPath("header"), err
		}).
		Slot("footer", []filament.Component{name}).
		Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			value, err := name.ResolveValue(ctx)

			return filament.NewSchema([]filament.Component{
				filament.NewText(fmt.Sprint(value)),
				filament.NewSection("Contact").Schema([]filament.Component{name}),
				filament.NewSection("Other").Schema(filament.NewSchema([]filament.Component{name}).EntryData(map[string]any{"name": "Other"})),
				filament.NewSection("Missing").Schema(filament.NewSchema([]filament.Component{name}).EntryDataPath("missing.contact")),
				filament.NewSection("Cleared").Schema(filament.NewSchema([]filament.Component{name}).EntryData(nil)),
				filament.NewTextEntry("name").Value(nil),
				filament.NewTextEntry("name").Data(map[string]any{}),
			}).EntryDataPath("body").InlineLabel(false), err
		})
	page := filament.NewPage("edit").Schema(filament.NewSchema([]filament.Component{
		card,
		newScore("name").InlineLabel(true).InlineLabel(false),
		filament.NewForm("form").Schema([]filament.Component{filament.NewTextInput("name").Default("Field"), name}),
		name,
	}).EntryData(map[string]any{"account": map[string]any{
		"name": "Root", "header": map[string]any{"name": "Header"}, "body": map[string]any{"name": "Body"},
	}}).EntryDataPath("account").InlineLabel(true))
	newClient(t, filament.NewPanel("admin").Pages(page)).Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.content", "Root").
		AssertProp("page.schema.0.schema.0.schema.1.props.value", "Header").
		AssertProp("page.schema.0.schema.0.schema.1.props.inlineLabel", true).
		AssertProp("page.schema.0.schema.1.schema.0.props.value", "Root").
		AssertProp("page.schema.0.schema.2.props.content", "Root").
		AssertProp("page.schema.0.schema.3.schema.0.props.value", "Body").
		AssertProp("page.schema.0.schema.3.schema.0.props.inlineLabel", false).
		AssertProp("page.schema.0.schema.4.schema.0.props.value", "Other").
		AssertProp("page.schema.0.schema.5.schema.0.props.value", nil).
		AssertProp("page.schema.0.schema.6.schema.0.props.value", nil).
		AssertProp("page.schema.0.schema.7.props.value", nil).
		AssertProp("page.schema.0.schema.8.props.value", nil).
		AssertProp("page.schema.1.props.inlineLabel", false).
		AssertProp("page.schema.2.schema.1.props.value", nil).
		AssertProp("page.schema.2.schema.1.props.inlineLabel", false).
		AssertProp("page.schema.3.props.value", "Root").
		AssertProp("page.schema.3.props.inlineLabel", true)
}

func TestEntriesResolveExplicitReadsInTheCallerWithoutBindingOrCheckingTheOtherEntry(t *testing.T) {
	var calls, visibilityChecks int
	projection := filament.NewTextEntry("name").
		Subject(filament.NewSubject[subjectPost]().ResolveUsing(func(*filament.Context) (*subjectPost, error) {
			return nil, errors.New("unexpected subject resolver")
		})).
		Hidden(func(*filament.Context) (bool, error) { return false, errors.New("unexpected visibility check") }).
		Value(func(ctx *filament.Context) (any, error) {
			calls++
			if ctx.EntryValue() != nil {
				return nil, errors.New("projection inherited the caller's displayed value")
			}
			ctx.Set("city", "Changed")

			return " ", nil
		}).
		Default(func(ctx *filament.Context) (any, error) {
			post, err := ctx.Subject[subjectPost]()
			if err != nil || post == nil {
				return nil, err
			}

			return post.Title + ": " + ctx.String("city"), nil
		})
	client := newPage(t, filament.NewForm("form").
		Subject(filament.NewSubject[subjectPost]().ResolveUsing(func(*filament.Context) (*subjectPost, error) {
			return &subjectPost{Title: "Office"}, nil
		})).Schema([]filament.Component{
		filament.NewTextInput("city").Default("York"),
		filament.NewTextEntry("office").Value(projection.ResolveValue).
			Visible(func(ctx *filament.Context) (bool, error) {
				visibilityChecks++
				value, err := projection.ResolveValue(ctx)

				return value == "Office: York", err
			}).
			Slot("afterContent", func(ctx *filament.Context) ([]filament.Component, error) {
				value, err := projection.ResolveValue(ctx)

				return []filament.Component{filament.NewText(fmt.Sprint(value))}, err
			}),
		filament.NewTextEntry("other").Value(42).Tooltip(func(ctx *filament.Context) (string, error) {
			value, err := projection.ResolveValue(ctx)
			return fmt.Sprintf("%v: %v", ctx.EntryValue(), value), err
		}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.value", "Office: York").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.content", "Office: York").
		AssertProp("page.schema.0.schema.2.props.tooltip", "42: Office: York")
	// Visibility can run again as the form fills. The value, slot and sibling each read once.
	if want := visibilityChecks + 3; calls != want {
		t.Fatalf("got %d value calls, want %d explicit reads", calls, want)
	}
}

func TestEntriesKeepDynamicItemScopesForMethodsAndPartialRenders(t *testing.T) {
	name := filament.NewTextEntry("name").Key("summary")
	tool := newConformanceNode("tool", "tool", map[string]filament.Method{
		"peek": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) { return name.ResolveValue(ctx) }),
	})
	client := newPage(t, filament.NewForm("form").Schema(filament.NewSchema([]filament.Component{
		filament.NewRepeater("contacts").Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			value, err := name.ResolveValue(ctx)
			if err != nil {
				return nil, err
			}
			if value != "Account" {
				return nil, fmt.Errorf("got %v, want Account", value)
			}

			return filament.NewSchema([]filament.Component{
				filament.NewTextInput("name").Live(true).RendersOnly([]string{"summary"}), name, tool,
			}).EntryDataPath("contacts." + ctx.ItemKey()).InlineLabel(ctx.ItemIndex() == 1), nil
		}),
	}).EntryData(map[string]any{"account": map[string]any{"name": "Account", "contacts": map[string]any{
		"a": map[string]any{"name": "Ada"}, "b": map[string]any{"name": "Grace"},
	}}}).EntryDataPath("account")))
	state := map[string]any{"contacts": []string{"a", "b"}, "contacts.a.name": "First", "contacts.b.name": "Second"}
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.contacts.a.tool", "method": "peek", "arguments": map[string]any{}, "state": state,
	}).AssertOK().AssertJSONPath("result", "Ada")
	nodes := renderedNodes(t, client.PostJSON(methodsURL, update("contacts.b.name", state)).AssertOK().AssertJSONMissingPath("schema"))
	assertKeys(t, nodes, "form.contacts.b.summary")
	props := nodes["form.contacts.b.summary"].(map[string]any)["props"].(map[string]any)
	assertJSONEqual(t, props["value"], "Grace")
	assertJSONEqual(t, props["inlineLabel"], true)
}

func TestEntriesSupplyTheSameItemDefaultsWhenRenderingAndCallingRepeaterMethods(t *testing.T) {
	locked := filament.NewTextEntry("locked")
	allowed := func(ctx *filament.Context) (bool, error) {
		value, err := locked.ResolveValue(ctx)

		return value == false, err
	}
	client := newPage(t, filament.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Ada"}}}, nil
	}).Schema(filament.NewSchema([]filament.Component{
		filament.NewRepeater("members").Deletable(allowed).Duplicable(allowed).
			Schema(func(*filament.Context) (*filament.Schema, error) {
				return filament.NewSchema([]filament.Component{filament.NewTextInput("name")}).EntryDataPath("member"), nil
			}),
	}).EntryData(map[string]any{"locked": false, "member": map[string]any{"locked": true}})))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.deletable", false).
		AssertProp("page.schema.0.schema.0.schema.0.props.duplicable", false)
	state := map[string]any{"members": []string{"0"}, "members.0.name": "Ada"}
	for _, method := range []string{"delete", "duplicate"} {
		client.PostJSON(methodsURL, call("form.members", method, map[string]any{"item": "0"}, state)).AssertOK().AssertJSONMissingPath("state")
	}
}

func TestEntriesDoNotEvaluateDataBeforeRecordAuthorization(t *testing.T) {
	calls := 0
	client := newPage(t, filament.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		RecordUsing(func(*filament.Context) (*persistedArticle, error) { return &persistedArticle{Title: "Private"}, nil }).
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error {
			return web.Errorf(http.StatusForbidden, "Cannot read this article")
		})).Schema([]filament.Component{
		filament.NewTextInput("title").Live(true),
		filament.NewTextEntry("title").Data(func(*filament.Context) (map[string]any, error) {
			calls++
			return nil, nil
		}),
	}))
	client.Get(editPage).AssertForbidden()
	client.PostJSON(methodsURL, update("title", map[string]any{"title": "Public"})).AssertForbidden()
	if calls != 0 {
		t.Fatalf("got %d data calls, want 0", calls)
	}
}

func TestEntriesKeepTheirScopeWhenPersistenceLoadsAndReconstructsRelatedItems(t *testing.T) {
	plan := filament.NewTextEntry("plan")
	visible := func(want string) func(*filament.Context) (bool, error) {
		return func(ctx *filament.Context) (bool, error) {
			value, err := plan.ResolveValue(ctx)
			if err != nil {
				return false, err
			}
			if value != want {
				return false, fmt.Errorf("got plan %v, want %s", value, want)
			}

			return true, nil
		}
	}
	for _, dynamic := range []bool{false, true} {
		t.Run(fmt.Sprintf("dynamic=%t", dynamic), func(t *testing.T) {
			article := persistedArticle{Title: "Article", Owner: "Owner"}
			item := filament.NewSchema([]filament.Component{
				filament.NewSection("Note").Visible(visible("Item")).
					Header([]filament.Component{plan.Visible(visible("Item"))}).
					Schema(func(ctx *filament.Context) (*filament.Schema, error) {
						if _, err := visible("Item")(ctx); err != nil {
							return nil, err
						}

						return filament.NewSchema([]filament.Component{
							filament.NewSection("Details").Visible(visible("Body")).Schema([]filament.Component{filament.NewTextInput("body")}),
						}).EntryDataPath("details"), nil
					}),
			}).EntryDataPath("notes")
			policy := filament.NewModelPersistence[persistedNote]().AuthorizeUsing(func(ctx *filament.Context, _ filament.PersistenceOperation) error {
				_, err := visible("Root")(ctx)

				return err
			})
			notes := filament.NewRepeater("notes").Relationship[persistedArticle]("Notes", policy).Schema(item).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{"body": "Added"}), nil
				})
			if dynamic {
				notes.Schema(func(ctx *filament.Context) (*filament.Schema, error) {
					_, err := visible("Root")(ctx)

					return item, err
				})
			}
			client := newPage(t, filament.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
				RecordUsing(func(ctx *filament.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, article.ID)
					return &record, err
				}).AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
				Schema(filament.NewSchema([]filament.Component{notes}).EntryData(map[string]any{
					"plan": "Root", "notes": map[string]any{"plan": "Item", "details": map[string]any{"plan": "Body"}},
				})))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			note := persistedNote{Body: "Original"}
			if err := model.CreateRelated(client.Context(), &article, "notes", &note); err != nil {
				t.Fatal(err)
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
				"notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.body": "Original",
			})
			assertSubmitted(t, submit(client, map[string]any{"notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": "Added"})
		})
	}
}

func TestEntriesReadEachRelatedItemAndItsImmediateOwnerInsteadOfFormValues(t *testing.T) {
	article := persistedArticle{Title: "Article", Owner: "Owner"}
	entry := filament.NewTextEntry("body").
		Value(func(ctx *filament.Context) (any, error) {
			note, err := ctx.Subject[persistedNote]()
			if err != nil || note == nil {
				return nil, err
			}

			return note.Body, nil
		}).
		Tooltip(func(ctx *filament.Context) (string, error) {
			owner, err := ctx.ParentSubject[persistedArticle]()
			if err != nil || owner == nil {
				return "", err
			}

			return fmt.Sprintf("%s: %v", owner.Title, ctx.EntryValue()), nil
		})
	client := newPage(t, filament.NewForm("form").
		Persistence(filament.NewModelPersistence[persistedArticle]().
			RecordUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, article.ID)
				return &record, err
			}).AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
		Schema([]filament.Component{
			filament.NewTextInput("title").Live(true),
			filament.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").
				Schema(filament.NewSchema([]filament.Component{
					filament.NewTextInput("body"), entry, filament.NewTextEntry("body"),
					filament.NewTextEntry("summary").Value(entry.ResolveValue),
				}).EntryDataPath("missing.note")),
		}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	notes := []persistedNote{{Body: "First"}, {Body: "Second"}}
	for index := range notes {
		if err := model.CreateRelated(client.Context(), &article, "notes", &notes[index]); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON(methodsURL, update("title", map[string]any{
		"title": "Draft", "notes": []string{"a", "b", "c"},
		"notes.a._record": notes[1].ID, "notes.a.body": "Edited",
		"notes.b._record": notes[0].ID, "notes.b.body": "Edited",
		"notes.c.body": "New",
	})).AssertOK().
		AssertJSONPath("schema.1.schema.0.schema.1.props.tooltip", "Article: Second").
		AssertJSONPath("schema.1.schema.0.schema.2.props.value", nil).
		AssertJSONPath("schema.1.schema.0.schema.3.props.value", "Second").
		AssertJSONPath("schema.1.schema.1.schema.1.props.tooltip", "Article: First").
		AssertJSONPath("schema.1.schema.1.schema.3.props.value", "First").
		AssertJSONPath("schema.1.schema.2.schema.1.props.value", nil).
		AssertJSONPath("schema.1.schema.2.schema.3.props.value", nil)
}
