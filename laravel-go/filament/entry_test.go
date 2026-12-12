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

func TestEntriesSelectOnlyTheRequestedScalarAndSkipOverriddenData(t *testing.T) {
	page := filament.NewPage("edit").Schema(filament.NewSchema([]filament.Component{
		filament.NewTextEntry("contacts.0.name"),
		filament.NewTextEntry("contacts.0.name").Value("Grace"),
		filament.NewTextEntry("contacts.1.name").Default("Unassigned"),
		filament.NewTextEntry("name").Value("Replaced").Value(nil).Default("Public"),
		filament.NewTextEntry("name").Value("").Default("Replaced").Label(" "),
	}).Data(map[string]any{"contacts": []any{map[string]any{"name": "Ada"}}, "name": make(chan int)}))
	newClient(t, filament.NewPanel("admin").Pages(page)).Get(editPage).AssertOK().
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
			filament.NewSchema(nil).DataPath(path)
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
	client := newPage(t, filament.NewSection("Contacts").Schema(filament.NewSchema(components).Data(data)))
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

func TestEntriesRejectRecordsAndContainersInsteadOfSerializingThem(t *testing.T) {
	for _, component := range []filament.Component{
		filament.NewTextEntry("owner").Value([]any{}).Default("Not a list"),
		filament.NewSection("Owner").Schema(filament.NewSchema([]filament.Component{
			filament.NewTextEntry("owner"),
		}).Data(map[string]any{"owner": map[string]any{"secret": true}})),
		filament.NewTextEntry("owner").Value(func(*filament.Context) (any, error) { return &subjectPost{Secret: "private"}, nil }),
		filament.NewTextEntry("owner").Default([]any{"private"}),
		filament.NewTextEntry("owner").Value(filament.When[any](filament.State("mode").IsFilled(), map[string]any{"secret": true}, "Public")),
		filament.NewTextEntry("owner").Value(filament.State("mode").IsFilled()).Default(
			filament.Switch[any](filament.State("mode"), "Public", filament.Case[any]("private", []any{"secret"}))),
	} {
		newPage(t, component).Get(editPage).AssertInternalServerError()
	}
}

func TestAnEntrySendsValueAndPresentationRulesButKeepsTypedResultsForCallbacks(t *testing.T) {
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
			"value": map[string]any{"entryValue": []any{
				map[string]any{"if": []any{condition, map[string]any{"value": nil}, map[string]any{"value": false}}},
				map[string]any{"if": []any{condition, map[string]any{"value": 42}, map[string]any{"value": 0}}},
			}},
			"inlineLabel": condition,
			"alignment":   map[string]any{"if": []any{condition, map[string]any{"value": "end"}, map[string]any{"value": "start"}}},
		})
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "off"})).AssertOK().
		AssertJSONPath("schema.1.props.value", false).
		AssertJSONPath("schema.2.props.tooltip", "int: 0")
}

func TestEntryExpressionsNormalizeOnlyResultLiteralsAndScopeBothRules(t *testing.T) {
	city := filament.State("city")
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewSection("Address").StatePath("address").Schema([]filament.Component{
			filament.NewTextInput("city").Default("Bath"),
			filament.NewTextEntry("identifier").
				Value(filament.When[any](city.Is(""), -9007199254740993, "\u2003")).
				Default(filament.Switch[any](city, " ", filament.Case[any]("", ""), filament.Case[any]("Bath", uint64(18446744073709551615)))),
		}),
	}))
	path := map[string]any{"state": "address.city"}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.1.props.value", "18446744073709551615").
		AssertProp("page.schema.0.schema.0.schema.1.expressions.value.entryValue", []any{
			map[string]any{"if": []any{
				map[string]any{"eq": []any{path, map[string]any{"value": ""}}},
				map[string]any{"value": "-9007199254740993"}, map[string]any{"value": nil},
			}},
			map[string]any{
				"switch": path,
				"cases": []any{
					[]any{"", map[string]any{"value": nil}},
					[]any{"Bath", map[string]any{"value": "18446744073709551615"}},
				},
				"otherwise": map[string]any{"value": nil},
			},
		})
}

func TestEntriesSendAnExpressionDefaultOnlyWhenTheServerSourceIsBlank(t *testing.T) {
	calls := 0
	fallback := filament.State("city").IsFilled()
	client := newPage(t, filament.NewForm("form").Schema(filament.NewSchema([]filament.Component{
		filament.NewTextInput("city").Default("Bath"),
		filament.NewTextEntry("plan").Default(fallback),
		filament.NewTextEntry("plan").Value(nil).Default(fallback),
		filament.NewTextEntry("plan").Value(func(*filament.Context) (any, error) {
			calls++

			return "\t", nil
		}).Default(fallback),
		filament.NewTextEntry("plan").Value(false).Default(fallback),
		filament.NewTextEntry("owner").Default(fallback),
	}).Data(map[string]any{"plan": "\u2003", "owner": "Ada"})))
	response := client.Get(editPage).AssertOK()
	for _, index := range []int{1, 2, 3} {
		path := fmt.Sprintf("page.schema.0.schema.%d", index)
		response.AssertProp(path+".props.value", true).
			AssertProp(path+".expressions.value.entryValue", []any{
				map[string]any{"value": nil}, map[string]any{"filled": map[string]any{"state": "city"}},
			})
	}
	response.AssertPropMissing("page.schema.0.schema.4.expressions").
		AssertPropMissing("page.schema.0.schema.5.expressions")
	if calls != 1 {
		t.Fatalf("got %d value calls, want 1", calls)
	}
}

type entryCustomerID uint64

func (entryCustomerID) String() string { return "formatted identifier" }

type entryStatus string

func (entryStatus) MarshalJSON() ([]byte, error) {
	return nil, errors.New("unexpected custom serialization")
}

type membershipStatus int

func (s membershipStatus) MarshalJSON() ([]byte, error) {
	return json.Marshal([]string{"Inactive", "Active"}[s])
}

func (s *membershipStatus) UnmarshalJSON(data []byte) error {
	switch string(data) {
	case `"Inactive"`:
		*s = 0
	case `"Active"`:
		*s = 1
	default:
		return errors.New("invalid membership status")
	}

	return nil
}

func TestEntryExpressionsDecodeNamedResultsWithoutChangingComparisons(t *testing.T) {
	status := filament.State("status")
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewTextInput("status").Default("Active"),
		filament.NewTextEntry("current").Value(filament.When(status.Is(membershipStatus(1)), membershipStatus(1), membershipStatus(0))),
		filament.NewTextEntry("fallback").Default(filament.Switch(status, membershipStatus(0), filament.Case(membershipStatus(1), membershipStatus(1)))),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.value", 1).
		AssertProp("page.schema.0.schema.1.expressions.value.entryValue.0.if", []any{
			map[string]any{"eq": []any{map[string]any{"state": "status"}, map[string]any{"value": "Active"}}},
			map[string]any{"value": 1}, map[string]any{"value": 0},
		}).
		AssertProp("page.schema.0.schema.2.props.value", 1).
		AssertProp("page.schema.0.schema.2.expressions.value.entryValue.1.cases", []any{[]any{"Active", map[string]any{"value": 1}}}).
		AssertProp("page.schema.0.schema.2.expressions.value.entryValue.1.otherwise.value", 0)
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
		AssertProp("page.schema.0.schema.1.expressions.value.entryValue.0.if.1.value", "9007199254740993").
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
	}).Data(nil).Data(data).DataPath("old").DataPath("contacts.0").InlineLabel(false).InlineLabel(true)
	page := filament.NewPage("edit").Schema(schema)
	schema.Data(nil).DataPath("other").InlineLabel(false)
	contact["id"] = 1
	newClient(t, filament.NewPanel("admin").Pages(page)).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.value", "9007199254740993").
		AssertProp("page.schema.0.props.inlineLabel", true).
		AssertProp("page.schema.1.props.value", "Active").
		AssertProp("page.schema.2.props.value", nil)
	newPage(t, filament.NewSection("Contact").Schema(filament.NewSchema([]filament.Component{
		filament.NewTextEntry("record"),
	}).Data(contact))).Get(editPage).AssertInternalServerError()
}

func TestEntriesInSlotsBodiesAndFormsKeepIndependentScopes(t *testing.T) {
	name := filament.NewTextEntry("name")
	card := newConformanceSlotCard().
		Slot("header", func(ctx *filament.Context) (*filament.Schema, error) {
			value, err := name.ResolveValue(ctx)

			return filament.NewSchema([]filament.Component{filament.NewText(fmt.Sprint(value)), name}).DataPath("header"), err
		}).
		Slot("footer", []filament.Component{name}).
		Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			value, err := name.ResolveValue(ctx)

			return filament.NewSchema([]filament.Component{
				filament.NewText(fmt.Sprint(value)),
				filament.NewSection("Contact").Schema([]filament.Component{name}),
				filament.NewSection("Other").Schema(filament.NewSchema([]filament.Component{name}).Data(map[string]any{"name": "Other"})),
				filament.NewSection("Missing").Schema(filament.NewSchema([]filament.Component{name}).DataPath("missing.contact")),
				filament.NewSection("Cleared").Schema(filament.NewSchema([]filament.Component{name}).Data(nil)),
				filament.NewTextEntry("name").Value(nil),
				filament.NewSection("Subject").Schema(filament.NewSchema([]filament.Component{name}).FromState(false)),
			}).DataPath("body").InlineLabel(false), err
		})
	page := filament.NewPage("edit").Schema(filament.NewSchema([]filament.Component{
		card,
		newScore("name").InlineLabel(true).InlineLabel(false),
		filament.NewForm("form").Schema([]filament.Component{filament.NewTextInput("name").Default("Field"), name}),
		name,
	}).Data(map[string]any{"account": map[string]any{
		"name": "Root", "header": map[string]any{"name": "Header"}, "body": map[string]any{"name": "Body"},
	}}).DataPath("account").InlineLabel(true))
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
		AssertProp("page.schema.0.schema.8.schema.0.props.value", nil).
		AssertProp("page.schema.1.props.inlineLabel", false).
		AssertProp("page.schema.2.schema.1.props.value", nil).
		AssertProp("page.schema.2.schema.1.props.inlineLabel", false).
		AssertProp("page.schema.3.props.value", "Root").
		AssertProp("page.schema.3.props.inlineLabel", true)
}

func stateEntryRule(path string, fallback any) map[string]any {
	return map[string]any{"entryValue": []any{map[string]any{"state": path}, map[string]any{"value": fallback}}}
}

func TestEntriesReplaceTheInheritedSourceAndPrefixButKeepLocalPathsAndInlineLabels(t *testing.T) {
	name := filament.NewTextEntry("name")
	data := map[string]any{"name": "Root", "contact": map[string]any{"name": "Stored"}}
	client := newPage(t, filament.NewForm("form").Schema(filament.NewSchema([]filament.Component{
		filament.NewTextInput("contact.name").Default("Draft"),
		filament.NewSection("Preview").Schema(filament.NewSchema([]filament.Component{
			name,
			filament.NewSection("Stored").Schema(filament.NewSchema([]filament.Component{name}).DataPath("contact").FromState(true).Data(data)),
			filament.NewSection("Subject").Schema(filament.NewSchema([]filament.Component{name}).Data(data).FromState(false)),
			filament.NewSection("Restart").Schema(filament.NewSchema([]filament.Component{name}).FromState(true).DataPath("contact")),
		}).DataPath("contact").Data(data).FromState(true)),
		name,
	}).Data(map[string]any{"account": map[string]any{"name": "Account"}}).DataPath("account").InlineLabel(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.schema.0.props.value", "Draft").
		AssertProp("page.schema.0.schema.1.schema.0.expressions.value", stateEntryRule("contact.name", nil)).
		AssertProp("page.schema.0.schema.1.schema.1.schema.0.props.value", "Stored").
		AssertProp("page.schema.0.schema.1.schema.1.schema.0.props.inlineLabel", true).
		AssertPropMissing("page.schema.0.schema.1.schema.1.schema.0.expressions").
		AssertProp("page.schema.0.schema.1.schema.2.schema.0.props.value", nil).
		AssertProp("page.schema.0.schema.1.schema.2.schema.0.props.inlineLabel", true).
		AssertPropMissing("page.schema.0.schema.1.schema.2.schema.0.expressions").
		AssertProp("page.schema.0.schema.1.schema.3.schema.0.props.value", "Draft").
		AssertProp("page.schema.0.schema.2.props.value", "Account")
}

func TestEntriesReadOnlyScalarFieldsAvailableToBrowserExpressions(t *testing.T) {
	client := newPage(t, filament.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"secret": "Private", "notes": []any{map[string]any{"body": "First"}}, "other": "Undeclared"}, nil
	}).Schema(filament.NewSchema([]filament.Component{
		filament.NewTextInput("secret").Hidden(func(*filament.Context) (bool, error) { return true, nil }),
		filament.NewRepeater("notes").Schema([]filament.Component{filament.NewTextInput("body")}),
		filament.NewTextInput("city").Default("York").Hidden(filament.State("other").IsBlank()),
		filament.NewTextEntry("secret").Default(false),
		filament.NewTextEntry("notes").Default(0),
		filament.NewTextEntry("city").Default("\u2003"),
		filament.NewTextEntry("other").Placeholder("Unknown"),
	}).Data(map[string]any{"secret": "Stored", "other": "Stored"}).FromState(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"notes": []string{"0"}, "notes.0.body": "First", "city": "York"}).
		AssertProp("page.schema.0.schema.3.props.value", false).
		AssertProp("page.schema.0.schema.3.expressions.value", stateEntryRule("secret", false)).
		AssertProp("page.schema.0.schema.4.props.value", 0).
		AssertPropMissing("page.schema.0.schema.4.expressions").
		AssertProp("page.schema.0.schema.5.props.value", "York").
		AssertProp("page.schema.0.schema.5.expressions.value", stateEntryRule("city", nil)).
		AssertProp("page.schema.0.schema.6.props.value", nil).
		AssertPropMissing("page.schema.0.schema.6.expressions")
}

func TestEntryExpressionsReadOnlyRenderedItemSelectorsAndDirectStateReadsStillRequireFields(t *testing.T) {
	client := newPage(t, filament.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"notes":  []any{map[string]any{"_record": 7, "private": "secret"}, map[string]any{}},
			"hidden": []any{map[string]any{"_record": 8}},
		}, nil
	}).Schema(filament.NewSchema([]filament.Component{
		filament.NewRepeater("notes").RecordIdentity(true).Schema([]filament.Component{
			filament.NewTextEntry("status").Value(filament.State("_record").IsFilled()),
			filament.NewTextEntry("_record").Default("Missing"),
			filament.NewTextEntry("private").Value(filament.State("private").IsFilled()),
		}),
		filament.NewRepeater("hidden").RecordIdentity(true).Hidden(true),
		filament.NewTextEntry("hidden").Value(filament.State("hidden.0._record").IsFilled()),
		filament.NewRepeater("hidden").Key("plain"),
		filament.NewTextInput("trigger").Live(true),
	}).FromState(true)))
	state := map[string]any{
		"notes": []string{"0", "1"}, "notes.0._record": 7, "notes.1._record": nil,
		"hidden": []string{"0"}, "trigger": "",
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", state).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.value", true).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.expressions.value.entryValue.0.filled.state", "notes.0._record").
		AssertProp("page.schema.0.schema.0.schema.0.schema.1.props.value", "Missing").
		AssertPropMissing("page.schema.0.schema.0.schema.0.schema.1.expressions").
		AssertProp("page.schema.0.schema.0.schema.0.schema.2.props.value", false).
		AssertProp("page.schema.0.schema.0.schema.1.schema.0.props.value", false).
		AssertProp("page.schema.0.schema.2.props.value", false)
	state["trigger"] = "edit"
	client.PostJSON(methodsURL, update("trigger", state)).AssertOK().
		AssertJSONMissingPath("state").
		AssertJSONPath("schema.2.props.value", false)
}

func TestStateEntriesDoNotReadRawValuesWhileResolvingSchemasOrVisibility(t *testing.T) {
	city := filament.NewTextEntry("city")
	details := func(ctx *filament.Context) ([]filament.Component, error) {
		value, err := city.ResolveValue(ctx)
		if err != nil {
			return nil, err
		}

		return []filament.Component{filament.NewTextEntry("summary").Value(value).Default("Pending")}, nil
	}
	showsCity := func(ctx *filament.Context) (bool, error) {
		value, err := city.ResolveValue(ctx)

		return value != nil, err
	}
	fallback := filament.NewTextEntry("city").Default(filament.When(filament.State("secret").IsFilled(), "Known", "Missing"))
	client := newPage(t, filament.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"city": "Bath", "secret": "Private"}, nil
	}).Schema(filament.NewSchema([]filament.Component{
		filament.NewSection("Before").Schema(details),
		filament.NewTextInput("city").Live(true).RendersOnly([]string{"district", "area", "region"}),
		filament.NewTextInput("secret").Hidden(true),
		filament.NewSection("After").Schema(details),
		filament.NewTextInput("district").Visible(showsCity),
		city,
		filament.NewSection("Other").Hidden(filament.State("city").IsFilled()).Schema([]filament.Component{
			filament.NewTextInput("area").Visible(showsCity),
		}),
		filament.NewTextInput("region").Visible(func(ctx *filament.Context) (bool, error) {
			value, err := fallback.ResolveValue(ctx)

			return value == "Known", err
		}),
	}).FromState(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.value", "Pending").
		AssertProp("page.schema.0.schema.3.schema.0.props.value", "Pending").
		AssertProp("page.schema.0.schema.4.hidden", true).
		AssertProp("page.schema.0.schema.5.props.value", "Bath").
		AssertProp("page.schema.0.schema.6.schema.0.hidden", true).
		AssertProp("page.schema.0.schema.7.props.name", "region")

	nodes := renderedNodes(t, client.PostJSON(methodsURL, update("city", map[string]any{"city": "York"})).AssertOK())
	assertJSONEqual(t, nodes["form.district"].(map[string]any)["hidden"], true)
	assertJSONEqual(t, nodes["form.area"].(map[string]any)["hidden"], true)
	assertJSONEqual(t, nodes["form.region"].(map[string]any)["props"].(map[string]any)["name"], "region")
}

func TestEntriesSendFixedAndExpressionDefaultsButResolveCallbackDefaultsLazilyOnTheServer(t *testing.T) {
	calls := 0
	tooltip := func(ctx *filament.Context) (string, error) { return fmt.Sprint(ctx.EntryValue()), nil }
	client := newRawInputPage(t, filament.NewForm("form").Schema(filament.NewSchema([]filament.Component{
		filament.NewTextInput("city").Default("York").Live(true),
		filament.NewTextEntry("city").Value(nil).Default("Explicit"),
		filament.NewTextEntry("city").Default(func(*filament.Context) (any, error) {
			calls++

			return "Calculated", nil
		}).Tooltip(tooltip),
		filament.NewTextEntry("city").Default(filament.When(filament.State("city").IsBlank(), "Blank", "Unused")),
		filament.NewTextEntry("city").Default(entryCustomerID(9007199254740993)).Tooltip(tooltip),
		filament.NewTextEntry("delivery").Value(filament.When(filament.State("city").IsFilled(), "Local", "")).
			Default(func(*filament.Context) (any, error) { calls++; return "Courier", nil }),
	}).FromState(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.value", "Explicit").
		AssertPropMissing("page.schema.0.schema.1.expressions").
		AssertProp("page.schema.0.schema.2.props.tooltip", "York").
		AssertPropMissing("page.schema.0.schema.2.expressions").
		AssertProp("page.schema.0.schema.3.props.value", "York").
		AssertProp("page.schema.0.schema.3.expressions.value.entryValue.0.state", "city").
		AssertProp("page.schema.0.schema.3.expressions.value.entryValue.1.if.1.value", "Blank").
		AssertProp("page.schema.0.schema.4.expressions.value", stateEntryRule("city", "9007199254740993")).
		AssertProp("page.schema.0.schema.5.props.value", "Local").
		AssertPropMissing("page.schema.0.schema.5.expressions")
	if calls != 0 {
		t.Fatalf("got %d default calls, want 0", calls)
	}
	client.PostJSON(methodsURL, update("city", map[string]any{"city": "\u2003\t"})).AssertOK().
		AssertJSONPath("schema.2.props.value", "Calculated").
		AssertJSONPath("schema.2.props.tooltip", "Calculated").
		AssertJSONMissingPath("schema.2.expressions").
		AssertJSONPath("schema.3.props.value", "Blank").
		AssertJSONPath("schema.3.expressions.value.entryValue.1.if.2.value", "Unused").
		AssertJSONPath("schema.4.props.value", "9007199254740993").
		AssertJSONPath("schema.4.props.tooltip", "formatted identifier").
		AssertJSONPath("schema.5.props.value", "Courier").
		AssertJSONMissingPath("schema.5.expressions")
	if calls != 2 {
		t.Fatalf("got %d default calls, want 2", calls)
	}
}

func TestEntriesResolveStatePathsWithinRepeaterItemsAndSlots(t *testing.T) {
	name := filament.NewTextEntry("name")
	client := newPage(t, filament.NewForm("form").Schema(filament.NewSchema([]filament.Component{
		filament.NewRepeater("people").Schema(func(*filament.Context) (*filament.Schema, error) {
			return filament.NewSchema([]filament.Component{
				filament.NewSection("Contact").StatePath("contact").
					Header([]filament.Component{filament.NewTextInput("profile.name"), name}).
					Schema(filament.NewSchema([]filament.Component{
						filament.NewTextInput("profile.office.name").Live(true), name,
						filament.NewTextEntry("copy").Value(name.ResolveValue),
					}).DataPath("office")),
			}).DataPath("profile"), nil
		}),
	}).FromState(true)))
	client.PostJSON(methodsURL, update("people.a.contact.profile.office.name", map[string]any{
		"people": []string{"a"}, "people.a.contact.header.profile.name": "Ada", "people.a.contact.profile.office.name": "York",
	})).AssertOK().
		AssertJSONPath("schema.0.schema.0.schema.0.schema.0.schema.1.props.value", "Ada").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.0.schema.1.expressions.value.entryValue.0.state", "people.a.contact.header.profile.name").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.2.props.value", "York").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.2.expressions.value.entryValue.0.state", "people.a.contact.profile.office.name").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.3.props.value", "York").
		AssertJSONMissingPath("schema.0.schema.0.schema.0.schema.3.expressions")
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
			}).DataPath("contacts." + ctx.ItemKey()).InlineLabel(ctx.ItemIndex() == 1), nil
		}),
	}).Data(map[string]any{"account": map[string]any{"name": "Account", "contacts": map[string]any{
		"a": map[string]any{"name": "Ada"}, "b": map[string]any{"name": "Grace"},
	}}}).DataPath("account")))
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
				return filament.NewSchema([]filament.Component{filament.NewTextInput("name")}).DataPath("member"), nil
			}),
	}).Data(map[string]any{"locked": false, "member": map[string]any{"locked": true}})))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.deletable", false).
		AssertProp("page.schema.0.schema.0.schema.0.props.duplicable", false)
	state := map[string]any{"members": []string{"0"}, "members.0.name": "Ada"}
	for _, method := range []string{"delete", "duplicate"} {
		client.PostJSON(methodsURL, call("form.members", method, map[string]any{"item": "0"}, state)).AssertOK().AssertJSONMissingPath("state")
	}
}

func TestEntriesDoNotEvaluateValuesBeforeRecordAuthorization(t *testing.T) {
	calls := 0
	client := newPage(t, filament.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		RecordUsing(func(*filament.Context) (*persistedArticle, error) { return &persistedArticle{Title: "Private"}, nil }).
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error {
			return web.Errorf(http.StatusForbidden, "Cannot read this article")
		})).Schema([]filament.Component{
		filament.NewTextInput("title").Live(true),
		filament.NewTextEntry("title").Value(func(*filament.Context) (any, error) {
			calls++
			return nil, nil
		}),
	}))
	client.Get(editPage).AssertForbidden()
	client.PostJSON(methodsURL, update("title", map[string]any{"title": "Public"})).AssertForbidden()
	if calls != 0 {
		t.Fatalf("got %d value calls, want 0", calls)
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
						}).DataPath("details"), nil
					}),
			}).DataPath("notes")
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
				Schema(filament.NewSchema([]filament.Component{notes}).Data(map[string]any{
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
				}).DataPath("missing.note")),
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
