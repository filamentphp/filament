package filament_test

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"net/http"
	"testing"
	"testing/fstest"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

func TestEntryContentSlotsKeepTheirOrderWhenReplacedAndCanBeRemoved(t *testing.T) {
	const label = "<strong>Office</strong>"
	content := map[string]string{"html": label, "plain": "Office"}
	unused := func(*filament.Context) (string, error) { return "", errors.New("removed callback ran") }
	client := newPage(t, forms.NewForm("edit").Schema([]filament.Component{
		forms.NewTextInput("city").Default("York").BelowContent(filament.HTMLString(label)),
		infolists.NewTextEntry("address").Key("address").State("Main Street").
			BelowLabel(unused).
			AboveContent(unused).WithoutAboveContent().
			AfterLabel(func(ctx *filament.Context) (string, error) { return ctx.String("city"), nil }).
			BelowLabel(filament.HTMLString(label)).
			BeforeContent(func(*filament.Context) (filament.HTMLString, error) { return label, nil }).
			BelowContent(func(ctx *filament.Context) ([]string, error) { return []string{ctx.String("city"), "0"}, nil }).
			AboveLabel(filament.End([]string{label})),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.content", content).
		AssertProp("page.schema.0.schema.1.schema.0.key", "edit.address.belowLabel").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.content", content).
		AssertProp("page.schema.0.schema.1.schema.1.schema.0.props.content", "York").
		AssertProp("page.schema.0.schema.1.schema.2.schema.0.props.content", content).
		AssertProp("page.schema.0.schema.1.schema.3.schema.0.props.content", "York").
		AssertProp("page.schema.0.schema.1.schema.3.schema.1.props.content", "0").
		AssertProp("page.schema.0.schema.1.schema.4.schemaLayout.alignment", "end").
		AssertProp("page.schema.0.schema.1.schema.4.schema.0.props.content", label)
}

func TestOnlyCustomEntriesAcceptCustomSlotPositions(t *testing.T) {
	fields := []filament.Component{forms.NewTextInput("note").Required(true)}
	for name, configure := range map[string]func(){
		"text":       func() { infolists.NewTextEntry("name").Slot("header", fields) },
		"icon":       func() { infolists.NewIconEntry("active").Slot("prefixActions", fields) },
		"color":      func() { infolists.NewColorEntry("color").Slot("prefixActions", fields) },
		"repeatable": func() { infolists.NewRepeatableEntry("teams").Slot("prefixActions", fields) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Fatal("accepted a slot the renderer never displays")
				}
			}()
			configure()
		})
	}
	newScore("score").Slot("header", fields)
}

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

func TestACustomEntryResolvesItsStateOnceForCommonAndCustomPropsOnly(t *testing.T) {
	var calls, defaults int
	entry := newScore("rating").Key("result").
		State(func(ctx *filament.Context) (any, error) {
			calls++
			ctx.Set("name", "Changed")

			return nil, nil
		}).
		Default(func(*filament.Context) (any, error) { defaults++; return 4, nil }).
		Label(func(ctx *filament.Context) (string, error) {
			return fmt.Sprintf("%s: %v", ctx.String("name"), ctx.EntryState()), nil
		}).
		Alignment(func(ctx *filament.Context) (filament.Alignment, error) {
			if ctx.EntryState() != 4 {
				return "", errors.New("missing entry state")
			}

			return filament.AlignmentCenter, nil
		}).
		Maximum(func(ctx *filament.Context) (int, error) { return ctx.EntryState().(int) + 1, nil }).
		Schema([]filament.Component{schemas.NewText(func(ctx *filament.Context) (string, error) {
			if ctx.EntryState() != nil {
				return "", errors.New("child inherited the entry state")
			}

			return "Details", nil
		})}).
		Slot("afterContent", []filament.Component{forms.NewTextInput("note"), newConformanceSlotTool()})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("name").Default("Ada"), entry}))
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
		t.Fatalf("got %d state calls and %d default calls, want one of each", calls, defaults)
	}
}

func TestEntriesSelectOnlyTheRequestedScalarAndSkipOverriddenData(t *testing.T) {
	page := filament.NewPage("edit").Content(filament.NewSchema(
		infolists.NewTextEntry("contacts.0.name"),
		infolists.NewTextEntry("contacts.0.name").State("Grace"),
		infolists.NewTextEntry("contacts.1.name").Default("Unassigned"),
		infolists.NewTextEntry("name").State("Replaced").State(nil).Default("Public"),
		infolists.NewTextEntry("name").State("").Default("Replaced").Label(" "),
	).Subject(filament.NewMapSubject(map[string]any{"contacts": []any{map[string]any{"name": "Ada"}}, "name": make(chan int)})))
	newClient(t, filament.NewPanel("admin").Pages(page)).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", "Ada").
		AssertProp("page.schema.1.props.state", "Grace").
		AssertProp("page.schema.2.props.state", "Unassigned").
		AssertProp("page.schema.3.props.state", "Public").
		AssertProp("page.schema.4.props.state", "Replaced").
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
			infolists.NewTextEntry(path)
		})
	}
}

func TestEntriesOnlyAcceptCanonicalListIndicesButKeepMapKeysLiteral(t *testing.T) {
	data := map[string]any{"list": []any{"first", "second"}}
	components := []filament.Component{infolists.NewTextEntry("list.0"), infolists.NewTextEntry("list.1")}
	wants := []any{"first", "second"}
	for _, segment := range []string{"01", "+1", "-0", "-1", "18446744073709551616"} {
		data[segment] = "literal"
		components = append(components, infolists.NewTextEntry("list."+segment), infolists.NewTextEntry(segment))
		wants = append(wants, nil, "literal")
	}
	client := newPage(t, schemas.NewSection("Contacts").Subject(filament.NewMapSubject(data)).Schema(components))
	response := client.Get(editPage).AssertOK()
	for index, want := range wants {
		response.AssertProp(fmt.Sprintf("page.schema.0.schema.%d.props.state", index), want)
	}
}

func TestEntriesApplyDefaultsOnlyToBlankScalarsAndExposeTheEffectiveState(t *testing.T) {
	unused := func(*filament.Context) (any, error) { return nil, errors.New("unused default evaluated") }
	client := newPage(t,
		infolists.NewTextEntry("status").State(entryStatus("\u2003\t")).Default(unused).Default(" Active "),
		infolists.NewTextEntry("status").State("\u0085").Default(entryStatus("\u00a0")).Placeholder("Unknown").
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprint(ctx.EntryState()), nil }),
		infolists.NewTextEntry("status").State(" Active ").Default(unused),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", " Active ").
		AssertProp("page.schema.1.props.state", nil).
		AssertProp("page.schema.1.props.tooltip", "<nil>").
		AssertProp("page.schema.2.props.state", " Active ")
}

func TestEntriesRejectInvalidNumbersBeforeResolvingPresentation(t *testing.T) {
	for _, value := range []any{math.Inf(1), float32(math.NaN()), json.Number("1e999"), json.Number("01"), json.Number("")} {
		entry := infolists.NewTextEntry("amount").State(value).Tooltip(func(*filament.Context) (string, error) {
			t.Errorf("got a presentation callback for %v, want invalid state rejected first", value)

			return "Amount", nil
		})
		newPage(t, entry).Get(editPage).AssertInternalServerError()
	}
}

func TestEntriesRejectRecordsMapsAndNestedListsInsteadOfSerializingThem(t *testing.T) {
	for _, component := range []filament.Component{
		infolists.NewTextEntry("owner").State([]any{map[string]any{"secret": true}}).Default("Not a list"),
		schemas.NewSection("Owner").Schema(filament.NewSchema(
			infolists.NewTextEntry("owner"),
		).Subject(filament.NewMapSubject(map[string]any{"owner": map[string]any{"secret": true}}))),
		infolists.NewTextEntry("owner").State(func(*filament.Context) (any, error) { return &subjectPost{Secret: "private"}, nil }),
		infolists.NewTextEntry("owner").Default([]any{[]any{"private"}}),
		infolists.NewTextEntry("owner").State(filament.When[any](filament.State("mode").IsFilled(), map[string]any{"secret": true}, "Public")),
		infolists.NewTextEntry("owner").State(filament.State("mode").IsFilled()).Default(
			filament.Switch[any](filament.State("mode"), "Public", filament.Case[any]("private", []any{"secret"}))),
	} {
		newPage(t, component).Get(editPage).AssertInternalServerError()
	}
}

func TestEntriesRejectUnsupportedAlignmentInInactiveBranches(t *testing.T) {
	for _, alignment := range []filament.Expression[filament.Alignment]{
		filament.When(filament.State("mode").IsFilled(), "middle", filament.AlignmentEnd),
		filament.Switch(filament.State("mode"), filament.AlignmentEnd, filament.Case[filament.Alignment]("large", "middle")),
	} {
		newPage(t, infolists.NewTextEntry("owner").Alignment(alignment)).Get(editPage).AssertInternalServerError()
	}
}

func TestAnEntrySendsStateAndPresentationRulesButKeepsTypedResultsForCallbacks(t *testing.T) {
	on := filament.State("mode").Is("on")
	tooltip := func(ctx *filament.Context) (string, error) {
		return fmt.Sprintf("%T: %v", ctx.EntryState(), ctx.EntryState()), nil
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Default("on").Live(true),
		infolists.NewTextEntry("status").
			State(filament.When[any](on, nil, false)).Default(filament.When(on, 42, 0)).Tooltip(tooltip).
			InlineLabel(on).Alignment(filament.When(on, filament.AlignmentEnd, filament.AlignmentStart)),
		infolists.NewTextEntry("rating").State(filament.When(on, 4, 0)).Tooltip(tooltip),
	}))
	condition := map[string]any{"eq": []any{map[string]any{"state": "mode"}, map[string]any{"value": "on"}}}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.state", 42).
		AssertProp("page.schema.0.schema.1.props.tooltip", "int: 42").
		AssertProp("page.schema.0.schema.2.props.tooltip", "int: 4").
		AssertProp("page.schema.0.schema.1.expressions", map[string]any{
			"state": map[string]any{"entryState": []any{
				map[string]any{"if": []any{condition, map[string]any{"value": nil}, map[string]any{"value": false}}},
				map[string]any{"if": []any{condition, map[string]any{"value": 42}, map[string]any{"value": 0}}},
			}},
			"inlineLabel": condition,
			"alignment":   map[string]any{"if": []any{condition, map[string]any{"value": "end"}, map[string]any{"value": "start"}}},
		})
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "off"})).AssertOK().
		AssertJSONPath("schema.1.props.state", false).
		AssertJSONPath("schema.2.props.tooltip", "int: 0")
}

func TestEntryExpressionsNormalizeOnlyResultLiteralsAndScopeBothRules(t *testing.T) {
	city := filament.State("city")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewSection("Address").StatePath("address").Schema([]filament.Component{
			forms.NewTextInput("city").Default("Bath"),
			infolists.NewTextEntry("identifier").
				State(filament.When[any](city.Is(""), -9007199254740993, "\u2003")).
				Default(filament.Switch[any](city, " ", filament.Case[any]("", ""), filament.Case[any]("Bath", uint64(18446744073709551615)))),
		}),
	}))
	path := map[string]any{"state": "address.city"}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.1.props.state", "18446744073709551615").
		AssertProp("page.schema.0.schema.0.schema.1.expressions.state.entryState", []any{
			map[string]any{"if": []any{
				map[string]any{"eq": []any{path, map[string]any{"value": ""}}},
				map[string]any{"value": "-9007199254740993"},
				map[string]any{"value": nil},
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
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("city").Default("Bath"),
		infolists.NewTextEntry("plan").Default(fallback),
		infolists.NewTextEntry("plan").State(nil).Default(fallback),
		infolists.NewTextEntry("plan").State(func(*filament.Context) (any, error) {
			calls++

			return "\t", nil
		}).Default(fallback),
		infolists.NewTextEntry("plan").State(false).Default(fallback),
		infolists.NewTextEntry("owner").Default(fallback),
	).Subject(filament.NewMapSubject(map[string]any{"plan": "\u2003", "owner": "Ada"}))))
	response := client.Get(editPage).AssertOK()
	for _, index := range []int{1, 2, 3} {
		path := fmt.Sprintf("page.schema.0.schema.%d", index)
		response.AssertProp(path+".props.state", true).
			AssertProp(path+".expressions.state.entryState", []any{
				map[string]any{"value": nil}, map[string]any{"filled": map[string]any{"state": "city"}},
			})
	}
	response.AssertPropMissing("page.schema.0.schema.4.expressions").
		AssertPropMissing("page.schema.0.schema.5.expressions")
	if calls != 1 {
		t.Fatalf("got %d state calls, want 1", calls)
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
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("status").Default("Active"),
		infolists.NewTextEntry("current").State(filament.When(status.Is(membershipStatus(1)), membershipStatus(1), membershipStatus(0))),
		infolists.NewTextEntry("fallback").Default(filament.Switch(status, membershipStatus(0), filament.Case(membershipStatus(1), membershipStatus(1)))),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.state", 1).
		AssertProp("page.schema.0.schema.1.expressions.state.entryState.0.if", []any{
			map[string]any{"eq": []any{map[string]any{"state": "status"}, map[string]any{"value": "Active"}}},
			map[string]any{"value": 1},
			map[string]any{"value": 0},
		}).
		AssertProp("page.schema.0.schema.2.props.state", 1).
		AssertProp("page.schema.0.schema.2.expressions.state.entryState.1.cases", []any{[]any{"Active", map[string]any{"value": 1}}}).
		AssertProp("page.schema.0.schema.2.expressions.state.entryState.1.otherwise.value", 0)
}

func TestAnEntryKeepsNamedScalarsForCallbacksButSendsOnlyTheirUnderlyingValues(t *testing.T) {
	selected := filament.State("mode").Is("on")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Default("on").Live(true),
		infolists.NewTextEntry("customer_id").
			State(filament.When(selected, entryCustomerID(9007199254740993), entryCustomerID(0))).
			Default(1).
			Tooltip(func(ctx *filament.Context) (string, error) {
				identifier, ok := ctx.EntryState().(entryCustomerID)
				if !ok {
					return "", fmt.Errorf("got %T, want entryCustomerID", ctx.EntryState())
				}

				return fmt.Sprintf("Customer %d", uint64(identifier)), nil
			}),
		infolists.NewTextEntry("status").Default(entryStatus("Active")),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.state", "9007199254740993").
		AssertProp("page.schema.0.schema.1.expressions.state.entryState.0.if.1.value", "9007199254740993").
		AssertProp("page.schema.0.schema.1.props.tooltip", "Customer 9007199254740993").
		AssertProp("page.schema.0.schema.2.props.state", "Active")
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "off"})).AssertOK().
		AssertJSONPath("schema.1.props.state", 0).
		AssertJSONPath("schema.1.props.tooltip", "Customer 0")
}

func TestAnEntryKeepsLargeIntegersNativeForCallbacksAndSendsTheirExactDigits(t *testing.T) {
	for _, value := range []any{int64(-9007199254740992), uint(9007199254740992), uint64(18446744073709551615), json.Number("-9007199254740993"), json.Number("18446744073709551616")} {
		entry := infolists.NewTextEntry("identifier").State(value).Tooltip(func(ctx *filament.Context) (string, error) {
			if got := ctx.EntryState(); got != value {
				return "", fmt.Errorf("got %T(%v), want %T(%v)", got, got, value, value)
			}

			return "Identifier", nil
		})
		newPage(t, entry).Get(editPage).AssertOK().
			AssertProp("page.schema.0.props.state", fmt.Sprint(value)).
			AssertProp("page.schema.0.props.tooltip", "Identifier")
	}
}

type entryRecord struct{ secret []byte }

func (entryRecord) MarshalJSON() ([]byte, error) { return []byte(`"serialized record"`), nil }

func TestEntriesSnapshotMapSubjectsWithoutNormalizingNativeScalarsOrSerializingRecords(t *testing.T) {
	contact := map[string]any{"id": entryCustomerID(9007199254740993), "status": entryStatus("Active"), "record": &entryRecord{secret: []byte("private")}}
	data := map[string]any{"contacts": []any{contact}, "unused": make(chan int)}
	schema := filament.NewSchema(
		infolists.NewTextEntry("contacts.0.id").Tooltip(func(ctx *filament.Context) (string, error) {
			if ctx.EntryState() != entryCustomerID(9007199254740993) {
				return "", fmt.Errorf("got %T, want entryCustomerID", ctx.EntryState())
			}
			subject, err := ctx.Subject[map[string]any]()
			if err != nil || subject == nil {
				return "", err
			}
			(*subject)["contacts"].([]any)[0].(map[string]any)["status"] = "Changed"

			return "Customer", nil
		}),
		infolists.NewTextEntry("contacts.0.status"),
		infolists.NewTextEntry("contacts.0.record.secret"),
		infolists.NewTextEntry("contacts.0.record").Hidden(true),
	).WithoutSubject().Subject(filament.NewMapSubject(data)).InlineLabel(false).InlineLabel(true)
	page := filament.NewPage("edit").Content(schema)
	schema.WithoutSubject().InlineLabel(false)
	contact["id"] = 1
	newClient(t, filament.NewPanel("admin").Pages(page)).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", "9007199254740993").
		AssertProp("page.schema.0.props.tooltip", "Customer").
		AssertProp("page.schema.0.props.inlineLabel", true).
		AssertProp("page.schema.1.props.state", "Active").
		AssertProp("page.schema.2.props.state", nil)
	newPage(t, schemas.NewSection("Contact").Schema(filament.NewSchema(
		infolists.NewTextEntry("record"),
	).Subject(filament.NewMapSubject(contact)))).Get(editPage).AssertInternalServerError()
}

func TestEntriesReadResolvedMapSubjectsButLeaveStructsToTypedCallbacks(t *testing.T) {
	post := filament.NewSubject[subjectPost]().ResolveUsing(func(*filament.Context) (*subjectPost, error) {
		return &subjectPost{ID: "42", Title: "Original"}, nil
	})
	details := filament.NewSubject[map[string]any]().ResolveUsing(func(ctx *filament.Context) (*map[string]any, error) {
		record, err := ctx.Subject[subjectPost]()
		if err != nil || record == nil {
			return nil, err
		}

		return &map[string]any{"title": record.Title, "draft": ctx.String("title")}, nil
	})
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		infolists.NewTextEntry("Title").Tooltip(subjectDescription),
		schemas.NewSection("Details").StatePath("details").Schema(filament.NewSchema(
			forms.NewTextInput("title").Live(true).Label(func(ctx *filament.Context) (string, error) {
				parent, err := ctx.ParentSubject[subjectPost]()
				if err != nil || parent == nil {
					return "", err
				}

				return "Post " + parent.ID, nil
			}),
			infolists.NewTextEntry("title"), infolists.NewTextEntry("draft"),
		).Subject(details)),
	).Subject(post)))
	client.PostJSON(methodsURL, update("details.title", map[string]any{"details.title": "Edited"})).AssertOK().
		AssertJSONPath("schema.0.props.state", nil).
		AssertJSONPath("schema.0.props.tooltip", "42:Original").
		AssertJSONPath("schema.1.schema.0.props.label", "Post 42").
		AssertJSONPath("schema.1.schema.1.props.state", "Original").
		AssertJSONPath("schema.1.schema.2.props.state", "Edited")
}

func TestTypeOnlySubjectsFollowTheirDynamicParentAndContainer(t *testing.T) {
	for _, test := range []struct {
		change string
		parent string
		child  string
	}{
		{"parent", "After", "type-only"},
		{"container", "Before", "type-only"},
		{"neither", "Before", "written:Saved"},
	} {
		t.Run(test.change, func(t *testing.T) {
			parent := filament.NewMapSubject(map[string]any{"name": "Before"})
			child := filament.NewSchema(
				newConformanceNode("tool", "tool", map[string]filament.Method{
					"save": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Set("/name", "After")
						return nil, ctx.ReplaceSubject(&subjectPost{ID: "written", Title: "Saved"})
					}),
				}),
				infolists.NewTextEntry("name").State(func(ctx *filament.Context) (any, error) {
					values, err := ctx.ParentSubject[map[string]any]()
					if err != nil || values == nil {
						return nil, err
					}

					return (*values)["name"], nil
				}).Tooltip(subjectDescription),
			).Subject(filament.NewSubject[subjectPost]())
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
				forms.NewTextInput("name"),
				schemas.NewSection("Parent").Schema(func(ctx *filament.Context) (*filament.Schema, error) {
					subject := parent
					container := "details"
					switch test.change {
					case "parent":
						subject = filament.NewMapSubject(map[string]any{"name": ctx.String("name")})
					case "container":
						container = ctx.String("name")
					}

					return filament.NewSchema(
						schemas.NewSection("Child").StatePath(container).Schema(child),
					).Subject(subject), nil
				}),
			}))
			client.PostJSON(methodsURL, call("form.tool", "save", map[string]any{}, map[string]any{"name": "Before"})).AssertOK().
				AssertJSONPath("schema.1.schema.0.schema.1.props.state", test.parent).
				AssertJSONPath("schema.1.schema.0.schema.1.props.tooltip", test.child)
		})
	}
}

func TestEntriesInSlotsBodiesAndFormsKeepIndependentScopes(t *testing.T) {
	name := infolists.NewTextEntry("name")
	card := newConformanceSlotCard().StatePath("account").
		Slot("header", func(ctx *filament.Context) (*filament.Schema, error) {
			value, err := name.ResolveState(ctx)

			return filament.NewSchema(schemas.NewText(fmt.Sprint(value)), name), err
		}).
		Slot("footer", []filament.Component{name}).
		Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			value, err := name.ResolveState(ctx)

			return filament.NewSchema(
				schemas.NewText(fmt.Sprint(value)),
				schemas.NewSection("Contact").Schema([]filament.Component{name}),
				schemas.NewSection("Other").StatePath("other").Subject(filament.NewMapSubject(map[string]any{"name": "Other"})).Schema([]filament.Component{name}),
				schemas.NewSection("Missing").StatePath("missing.contact").Schema([]filament.Component{name}),
				schemas.NewSection("Cleared").Schema(filament.NewSchema(name).WithoutSubject()),
				infolists.NewTextEntry("name").State(nil),
				schemas.NewSection("Subject").StatePath("details").Schema(filament.NewSchema(name).FromState(false)),
			).Subject(filament.NewMapSubject(map[string]any{
				"name": "Body", "details": map[string]any{"name": "Details"},
			})).InlineLabel(false), err
		})
	page := filament.NewPage("edit").Content(filament.NewSchema(
		card,
		newScore("name").InlineLabel(true).InlineLabel(false),
		forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("name").Default("Field"), name}),
		name,
	).Subject(filament.NewMapSubject(map[string]any{
		"name": "Root", "account": map[string]any{
			"name": "Account", "header": map[string]any{"name": "Header"}, "footer": map[string]any{"name": "Footer"},
		},
	})).InlineLabel(true))
	newClient(t, filament.NewPanel("admin").Pages(page)).Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.content", "Account").
		AssertProp("page.schema.0.schema.0.schema.1.props.state", "Header").
		AssertProp("page.schema.0.schema.0.schema.1.props.inlineLabel", true).
		AssertProp("page.schema.0.schema.1.schema.0.props.state", "Footer").
		AssertProp("page.schema.0.schema.2.props.content", "Root").
		AssertProp("page.schema.0.schema.3.schema.0.props.state", "Body").
		AssertProp("page.schema.0.schema.3.schema.0.props.inlineLabel", false).
		AssertProp("page.schema.0.schema.4.schema.0.props.state", "Other").
		AssertProp("page.schema.0.schema.5.schema.0.props.state", nil).
		AssertProp("page.schema.0.schema.6.schema.0.props.state", nil).
		AssertProp("page.schema.0.schema.7.props.state", nil).
		AssertProp("page.schema.0.schema.8.schema.0.props.state", "Details").
		AssertProp("page.schema.1.props.inlineLabel", false).
		AssertProp("page.schema.2.schema.1.props.state", nil).
		AssertProp("page.schema.2.schema.1.props.inlineLabel", false).
		AssertProp("page.schema.3.props.state", "Root").
		AssertProp("page.schema.3.props.inlineLabel", true)
}

func stateEntryRule(path string, fallback any) map[string]any {
	return map[string]any{"entryState": []any{map[string]any{"state": path}, map[string]any{"value": fallback}}}
}

func TestEntriesPreviewFullFieldPathsIndependentlyOfTheirSubjectAndSetterOrder(t *testing.T) {
	name := infolists.NewTextEntry("name").Tooltip(func(ctx *filament.Context) (string, error) {
		subject, err := ctx.Subject[map[string]any]()
		if err != nil || subject == nil {
			return "", err
		}

		return fmt.Sprint((*subject)["name"]), nil
	})
	subject := filament.NewMapSubject(map[string]any{"name": "Stored"})
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("contact.name").Default("Draft"),
		schemas.NewSection("Preview").StatePath("contact").Schema(filament.NewSchema(
			name,
			schemas.NewSection("Stored").StatePath("other").Schema(filament.NewSchema(name).Subject(subject)),
			schemas.NewSection("Subject").Schema(filament.NewSchema(name).FromState(false)),
			schemas.NewSection("Restart").Schema(filament.NewSchema(name).FromState(true).Subject(subject)),
		).Subject(filament.NewMapSubject(map[string]any{"name": "Root"})).FromState(true)),
		name,
	).Subject(filament.NewMapSubject(map[string]any{"name": "Account"})).InlineLabel(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.schema.0.props.state", "Draft").
		AssertProp("page.schema.0.schema.1.schema.0.props.tooltip", "Root").
		AssertProp("page.schema.0.schema.1.schema.0.expressions.state", stateEntryRule("contact.name", nil)).
		AssertProp("page.schema.0.schema.1.schema.1.schema.0.props.state", "Stored").
		AssertProp("page.schema.0.schema.1.schema.1.schema.0.props.inlineLabel", true).
		AssertPropMissing("page.schema.0.schema.1.schema.1.schema.0.expressions").
		AssertProp("page.schema.0.schema.1.schema.2.schema.0.props.state", "Root").
		AssertProp("page.schema.0.schema.1.schema.2.schema.0.props.inlineLabel", true).
		AssertPropMissing("page.schema.0.schema.1.schema.2.schema.0.expressions").
		AssertProp("page.schema.0.schema.1.schema.3.schema.0.props.state", "Draft").
		AssertProp("page.schema.0.schema.1.schema.3.schema.0.props.tooltip", "Stored").
		AssertProp("page.schema.0.schema.2.props.state", "Account")
}

func TestEntriesReadOnlyScalarFieldsAvailableToBrowserExpressions(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"secret": "Private", "notes": []any{map[string]any{"body": "First"}}, "other": "Undeclared"}, nil
	}).Schema(filament.NewSchema(
		forms.NewTextInput("secret").Hidden(func(*filament.Context) (bool, error) { return true, nil }),
		forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("body")}),
		forms.NewTextInput("city").Default("York").Hidden(filament.State("other").IsBlank()),
		infolists.NewTextEntry("secret").Default(false),
		infolists.NewTextEntry("notes").Default(0),
		infolists.NewTextEntry("city").Default("\u2003"),
		infolists.NewTextEntry("other").Placeholder("Unknown"),
	).Subject(filament.NewMapSubject(map[string]any{"secret": "Stored", "other": "Stored"})).FromState(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"notes": []string{"0"}, "notes.0.body": "First", "city": "York"}).
		AssertProp("page.schema.0.schema.3.props.state", false).
		AssertProp("page.schema.0.schema.3.expressions.state", stateEntryRule("secret", false)).
		AssertProp("page.schema.0.schema.4.props.state", 0).
		AssertPropMissing("page.schema.0.schema.4.expressions").
		AssertProp("page.schema.0.schema.5.props.state", "York").
		AssertProp("page.schema.0.schema.5.expressions.state", stateEntryRule("city", nil)).
		AssertProp("page.schema.0.schema.6.props.state", nil).
		AssertPropMissing("page.schema.0.schema.6.expressions")
}

func TestEntryExpressionsReadOnlyRenderedItemSelectorsAndDirectStateReadsStillRequireFields(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"notes":  []any{map[string]any{"_record": 7, "private": "secret"}, map[string]any{}},
			"hidden": []any{map[string]any{"_record": 8}},
		}, nil
	}).Schema(filament.NewSchema(
		forms.NewRepeater("notes").DefaultItems(0).RecordIdentity(true).Schema([]filament.Component{
			infolists.NewTextEntry("status").State(filament.State("_record").IsFilled()),
			infolists.NewTextEntry("_record").Default("Missing"),
			infolists.NewTextEntry("private").State(filament.State("private").IsFilled()),
		}),
		forms.NewRepeater("hidden").DefaultItems(0).RecordIdentity(true).Hidden(true),
		infolists.NewTextEntry("hidden").State(filament.State("hidden.0._record").IsFilled()),
		forms.NewRepeater("hidden").DefaultItems(0).Key("plain"),
		forms.NewTextInput("trigger").Live(true),
	).FromState(true)))
	state := map[string]any{
		"notes": []string{"0", "1"}, "notes.0._record": 7, "notes.1._record": nil,
		"hidden": []string{"0"}, "trigger": "",
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", state).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.state", true).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.expressions.state.entryState.0.filled.state", "notes.0._record").
		AssertProp("page.schema.0.schema.0.schema.0.schema.1.props.state", "Missing").
		AssertPropMissing("page.schema.0.schema.0.schema.0.schema.1.expressions").
		AssertProp("page.schema.0.schema.0.schema.0.schema.2.props.state", false).
		AssertProp("page.schema.0.schema.0.schema.1.schema.0.props.state", false).
		AssertProp("page.schema.0.schema.2.props.state", false)
	state["trigger"] = "edit"
	client.PostJSON(methodsURL, update("trigger", state)).AssertOK().
		AssertJSONMissingPath("state").
		AssertJSONPath("schema.2.props.state", false)
}

func TestStateEntriesDoNotReadRawValuesWhileResolvingSchemasOrVisibility(t *testing.T) {
	city := infolists.NewTextEntry("city")
	details := func(ctx *filament.Context) ([]filament.Component, error) {
		value, err := city.ResolveState(ctx)
		if err != nil {
			return nil, err
		}

		return []filament.Component{infolists.NewTextEntry("summary").State(value).Default("Pending")}, nil
	}
	showsCity := func(ctx *filament.Context) (bool, error) {
		value, err := city.ResolveState(ctx)

		return value != nil, err
	}
	fallback := infolists.NewTextEntry("city").Default(filament.When(filament.State("secret").IsFilled(), "Known", "Missing"))
	flag := infolists.NewTextEntry("flag").State(filament.State("secret").IsFilled())
	var submitted map[string]any
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"city": "Bath", "secret": "Private"}, nil
	}).SubmitUsing(func(_ *filament.Context, values map[string]any) error {
		submitted = values

		return nil
	}).Schema(filament.NewSchema(
		schemas.NewSection("Before").Schema(details),
		forms.NewTextInput("city").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"district", "area", "region"}),
		forms.NewTextInput("secret").Hidden(true),
		schemas.NewSection("After").Schema(details),
		forms.NewTextInput("district").Visible(showsCity),
		city,
		schemas.NewSection("Other").Hidden(filament.State("city").IsFilled()).Schema([]filament.Component{
			forms.NewTextInput("area").Visible(showsCity),
		}),
		forms.NewTextInput("region").Visible(func(ctx *filament.Context) (bool, error) {
			value, err := fallback.ResolveState(ctx)

			return value == "Known", err
		}),
		schemas.NewSection("Location").Schema(filament.NewSchema(
			forms.NewTextInput("country").Visible(func(ctx *filament.Context) (bool, error) {
				value, err := flag.ResolveState(ctx)

				return value == true, err
			}),
			flag,
		).FromState(false)),
	).FromState(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.state", "Pending").
		AssertProp("page.schema.0.schema.3.schema.0.props.state", "Pending").
		AssertProp("page.schema.0.schema.4.hidden", true).
		AssertProp("page.schema.0.schema.5.props.state", "Bath").
		AssertProp("page.schema.0.schema.6.schema.0.hidden", true).
		AssertProp("page.schema.0.schema.7.props.name", "region").
		AssertProp("page.schema.0.schema.8.schema.0.props.name", "country").
		AssertProp("page.schema.0.schema.8.schema.1.props.state", false)

	nodes := renderedNodes(t, client.PostJSON(methodsURL, update("city", map[string]any{"city": "York"})).AssertOK())
	assertJSONEqual(t, nodes["form.district"].(map[string]any)["hidden"], true)
	assertJSONEqual(t, nodes["form.area"].(map[string]any)["hidden"], true)
	assertJSONEqual(t, nodes["form.region"].(map[string]any)["props"].(map[string]any)["name"], "region")

	assertSubmitted(t, submit(client, map[string]any{"city": "York", "region": "Yorkshire", "country": "England"}))
	assertJSONEqual(t, submitted, map[string]any{"city": "York", "region": "Yorkshire", "country": "England"})
}

func TestEntriesSendFixedAndExpressionDefaultsButResolveCallbackDefaultsLazilyOnTheServer(t *testing.T) {
	calls := 0
	tooltip := func(ctx *filament.Context) (string, error) { return fmt.Sprint(ctx.EntryState()), nil }
	client := newRawInputPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("city").Default("York").Live(true),
		infolists.NewTextEntry("city").State(nil).Default("Explicit"),
		infolists.NewTextEntry("city").Default(func(*filament.Context) (any, error) {
			calls++

			return "Calculated", nil
		}).Tooltip(tooltip),
		infolists.NewTextEntry("city").Default(filament.When(filament.State("city").IsBlank(), "Blank", "Unused")),
		infolists.NewTextEntry("city").Default(entryCustomerID(9007199254740993)).Tooltip(tooltip),
		infolists.NewTextEntry("delivery").State(filament.When(filament.State("city").IsFilled(), "Local", "")).
			Default(func(*filament.Context) (any, error) { calls++; return "Courier", nil }),
	).FromState(true)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.state", "Explicit").
		AssertPropMissing("page.schema.0.schema.1.expressions").
		AssertProp("page.schema.0.schema.2.props.tooltip", "York").
		AssertPropMissing("page.schema.0.schema.2.expressions").
		AssertProp("page.schema.0.schema.3.props.state", "York").
		AssertProp("page.schema.0.schema.3.expressions.state.entryState.0.state", "city").
		AssertProp("page.schema.0.schema.3.expressions.state.entryState.1.if.1.value", "Blank").
		AssertProp("page.schema.0.schema.4.expressions.state", stateEntryRule("city", "9007199254740993")).
		AssertProp("page.schema.0.schema.5.props.state", "Local").
		AssertPropMissing("page.schema.0.schema.5.expressions")
	if calls != 0 {
		t.Fatalf("got %d default calls, want 0", calls)
	}
	client.PostJSON(methodsURL, update("city", map[string]any{"city": "\u2003\t"})).AssertOK().
		AssertJSONPath("schema.2.props.state", "Calculated").
		AssertJSONPath("schema.2.props.tooltip", "Calculated").
		AssertJSONMissingPath("schema.2.expressions").
		AssertJSONPath("schema.3.props.state", "Blank").
		AssertJSONPath("schema.3.expressions.state.entryState.1.if.2.value", "Unused").
		AssertJSONPath("schema.4.props.state", "9007199254740993").
		AssertJSONPath("schema.4.props.tooltip", "formatted identifier").
		AssertJSONPath("schema.5.props.state", "Courier").
		AssertJSONMissingPath("schema.5.expressions")
	if calls != 2 {
		t.Fatalf("got %d default calls, want 2", calls)
	}
}

func TestEntriesResolveStatePathsWithinRepeaterItemsAndSlots(t *testing.T) {
	name := infolists.NewTextEntry("profile.office.name")
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRepeater("people").DefaultItems(0).Schema(func(*filament.Context) (*filament.Schema, error) {
			return filament.NewSchema(
				schemas.NewSection("Contact").StatePath("contact").
					AfterHeader([]filament.Component{forms.NewTextInput("profile.name"), infolists.NewTextEntry("profile.name")}).
					Schema([]filament.Component{
						forms.NewTextInput("profile.office.name").Live(true), name,
						infolists.NewTextEntry("copy").State(name.ResolveState),
					}),
			), nil
		}),
	).FromState(true)))
	client.PostJSON(methodsURL, update("people.a.contact.profile.office.name", map[string]any{
		"people": []string{"a"}, "people.a.contact.afterHeader.profile.name": "Ada", "people.a.contact.profile.office.name": "York",
	})).AssertOK().
		AssertJSONPath("schema.0.schema.0.schema.0.schema.0.schema.1.props.state", "Ada").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.0.schema.1.expressions.state.entryState.0.state", "people.a.contact.afterHeader.profile.name").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.2.props.state", "York").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.2.expressions.state.entryState.0.state", "people.a.contact.profile.office.name").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.3.props.state", "York").
		AssertJSONMissingPath("schema.0.schema.0.schema.0.schema.3.expressions")
}

func TestEntriesResolveExplicitReadsInTheCallerWithoutBindingOrCheckingTheOtherEntry(t *testing.T) {
	var calls, visibilityChecks int
	projection := infolists.NewTextEntry("name").
		Subject(filament.NewSubject[subjectPost]().ResolveUsing(func(*filament.Context) (*subjectPost, error) {
			return nil, errors.New("unexpected subject resolver")
		})).
		Hidden(func(*filament.Context) (bool, error) { return false, errors.New("unexpected visibility check") }).
		State(func(ctx *filament.Context) (any, error) {
			calls++
			if ctx.EntryState() != nil {
				return nil, errors.New("projection inherited the caller's entry state")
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
	client := newPage(t, forms.NewForm("form").
		Subject(filament.NewSubject[subjectPost]().ResolveUsing(func(*filament.Context) (*subjectPost, error) {
			return &subjectPost{Title: "Office"}, nil
		})).Schema([]filament.Component{
		forms.NewTextInput("city").Default("York"),
		infolists.NewTextEntry("office").State(projection.ResolveState).
			Visible(func(ctx *filament.Context) (bool, error) {
				visibilityChecks++
				value, err := projection.ResolveState(ctx)

				return value == "Office: York", err
			}).
			Slot("afterContent", func(ctx *filament.Context) ([]filament.Component, error) {
				value, err := projection.ResolveState(ctx)

				return []filament.Component{schemas.NewText(fmt.Sprint(value))}, err
			}),
		infolists.NewTextEntry("other").State(42).Tooltip(func(ctx *filament.Context) (string, error) {
			value, err := projection.ResolveState(ctx)
			return fmt.Sprintf("%v: %v", ctx.EntryState(), value), err
		}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.state", "Office: York").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.content", "Office: York").
		AssertProp("page.schema.0.schema.2.props.tooltip", "42: Office: York")
	// Visibility can run again as the form fills. The state, slot and sibling each read once.
	if want := visibilityChecks + 3; calls != want {
		t.Fatalf("got %d state calls, want %d explicit reads", calls, want)
	}
}

func TestEntriesInOrdinaryRepeaterItemsNeverUseItemKeysToSelectSubjectValues(t *testing.T) {
	name := infolists.NewTextEntry("name")
	client := newPage(t, forms.NewForm("form").Subject(filament.NewMapSubject(map[string]any{
		"account": map[string]any{
			"name": "Account", "contacts": map[string]any{"other": map[string]any{"name": "Private"}},
		},
	})).Schema([]filament.Component{
		schemas.NewSection("Account").StatePath("account").Schema([]filament.Component{
			forms.NewRepeater("contacts").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("name").Live(true), name,
				schemas.NewSection("Preview").Schema(filament.NewSchema(name).FromState(true)),
			}),
		}),
	}))
	client.PostJSON(methodsURL, update("account.contacts.other.name", map[string]any{
		"account.contacts": []string{"other"}, "account.contacts.other.name": "Draft",
	})).AssertOK().
		AssertJSONPath("schema.0.schema.0.schema.0.schema.1.props.state", "Account").
		AssertJSONPath("schema.0.schema.0.schema.0.schema.2.schema.0.props.state", "Draft")
}

func TestEntriesKeepDynamicItemScopesForMethodsAndPartialRenders(t *testing.T) {
	name := infolists.NewTextEntry("name").Key("summary")
	tool := newConformanceNode("tool", "tool", map[string]filament.Method{
		"peek": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) { return name.ResolveState(ctx) }),
	})
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRepeater("contacts").DefaultItems(0).Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			value, err := name.ResolveState(ctx)
			if err != nil {
				return nil, err
			}
			if value != "Account" {
				return nil, fmt.Errorf("got %v, want Account", value)
			}

			contact := fmt.Sprintf("Contact %d", ctx.ItemIndex()+1)

			return filament.NewSchema(
				forms.NewTextInput("name").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"summary"}), name, tool,
			).Subject(filament.NewMapSubject(map[string]any{"name": contact})).InlineLabel(ctx.ItemIndex() == 1), nil
		}),
	).Subject(filament.NewMapSubject(map[string]any{"name": "Account"}))))
	state := map[string]any{"contacts": []string{"a", "b"}, "contacts.a.name": "First", "contacts.b.name": "Second"}
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.contacts.a.tool", "method": "peek", "arguments": map[string]any{}, "state": state,
	}).AssertOK().AssertJSONPath("result", "Contact 1")
	nodes := renderedNodes(t, client.PostJSON(methodsURL, update("contacts.b.name", state)).AssertOK().AssertJSONMissingPath("schema"))
	assertKeys(t, nodes, "form.contacts.b.summary")
	props := nodes["form.contacts.b.summary"].(map[string]any)["props"].(map[string]any)
	assertJSONEqual(t, props["state"], "Contact 2")
	assertJSONEqual(t, props["inlineLabel"], true)
}

func TestItemSchemaSubjectResolversTrackKeysAndPositionsAcrossReordering(t *testing.T) {
	for _, dynamic := range []bool{false, true} {
		t.Run(fmt.Sprintf("dynamic=%t", dynamic), func(t *testing.T) {
			item := filament.NewSchema(
				forms.NewTextInput("name"), infolists.NewTextEntry("position"),
			).Subject(filament.NewSubject[map[string]any]().ResolveUsing(func(ctx *filament.Context) (*map[string]any, error) {
				return &map[string]any{
					"position": fmt.Sprintf("%s:%d:%s", ctx.ItemKey(), ctx.ItemIndex(), ctx.String("name")),
					"locked":   ctx.ItemIndex() == 0,
				}, nil
			}))
			members := forms.NewRepeater("members").DefaultItems(0).Schema(item).Deletable(func(ctx *filament.Context) (bool, error) {
				values, err := ctx.Subject[map[string]any]()
				return values != nil && (*values)["locked"] == false, err
			})
			if dynamic {
				members.Schema(func(*filament.Context) (*filament.Schema, error) { return item, nil })
			}
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{members}))
			state := map[string]any{"members": []string{"a", "b"}, "members.a.name": "Ada", "members.b.name": "Grace"}
			order := []string{"b", "a"}
			response := client.PostJSON(methodsURL, call("form.members", "reorder", map[string]any{"items": order}, state)).AssertOK()
			items := renderedNodes(t, response)["form.members"].(map[string]any)["schema"].([]any)
			for index, want := range []string{"b:0:Grace", "a:1:Ada"} {
				row := items[index].(map[string]any)
				entry := row["schema"].([]any)[1].(map[string]any)
				assertJSONEqual(t, entry["props"].(map[string]any)["state"], want)
				assertJSONEqual(t, row["props"].(map[string]any)["deletable"], index != 0)
			}
			state["members"] = order
			client.PostJSON(methodsURL, call("form.members", "delete", map[string]any{"item": "b"}, state)).AssertOK().AssertJSONMissingPath("state")
			client.PostJSON(methodsURL, call("form.members", "delete", map[string]any{"item": "a"}, state)).AssertOK().AssertJSONPath("state.members", []any{"b"})
		})
	}
}

func TestEntriesSupplyTheSameItemDefaultsWhenRenderingAndCallingRepeaterMethods(t *testing.T) {
	locked := infolists.NewTextEntry("locked")
	allowed := func(ctx *filament.Context) (bool, error) {
		value, err := locked.ResolveState(ctx)

		return value == false, err
	}
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Ada"}}}, nil
	}).Schema(filament.NewSchema(
		forms.NewRepeater("members").DefaultItems(0).Deletable(allowed).Cloneable(allowed).
			Schema(func(*filament.Context) (*filament.Schema, error) {
				return filament.NewSchema(forms.NewTextInput("name")).
					Subject(filament.NewMapSubject(map[string]any{"locked": true})), nil
			}),
	).Subject(filament.NewMapSubject(map[string]any{"locked": false}))))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.deletable", false).
		AssertProp("page.schema.0.schema.0.schema.0.props.cloneable", false)
	state := map[string]any{"members": []string{"0"}, "members.0.name": "Ada"}
	for _, method := range []string{"delete", "clone"} {
		client.PostJSON(methodsURL, call("form.members", method, map[string]any{"item": "0"}, state)).AssertOK().AssertJSONMissingPath("state")
	}
}

func TestEntriesDoNotEvaluateStateBeforeRecordAuthorization(t *testing.T) {
	calls := 0
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &persistedArticle{ID: 1, Title: "Private"}, nil
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error {
			return web.Errorf(http.StatusForbidden, "Cannot read this article")
		})).Schema([]filament.Component{
		forms.NewTextInput("title").Live(true),
		infolists.NewTextEntry("title").State(func(*filament.Context) (any, error) {
			calls++
			return nil, nil
		}),
	}))
	client.Get(editPage).AssertForbidden()
	client.PostJSON(methodsURL, update("title", map[string]any{"title": "Public"})).AssertForbidden()
	if calls != 0 {
		t.Fatalf("got %d state calls, want 0", calls)
	}
}

func TestEntriesKeepTheirScopeWhenPersistenceLoadsAndReconstructsRelatedItems(t *testing.T) {
	plan := infolists.NewTextEntry("plan")
	visible := func(want string) func(*filament.Context) (bool, error) {
		return func(ctx *filament.Context) (bool, error) {
			value, err := plan.ResolveState(ctx)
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
			item := filament.NewSchema(
				schemas.NewSection("Note").Visible(visible("Item")).
					AfterHeader([]filament.Component{plan.Visible(visible("Header"))}).
					Schema(func(ctx *filament.Context) (*filament.Schema, error) {
						if _, err := visible("Item")(ctx); err != nil {
							return nil, err
						}

						return filament.NewSchema(
							schemas.NewSection("Details").Visible(visible("Body")).Schema([]filament.Component{forms.NewTextInput("body")}),
						).Subject(filament.NewMapSubject(map[string]any{"plan": "Body"})), nil
					}),
			).Subject(filament.NewMapSubject(map[string]any{
				"plan": "Item", "afterHeader": map[string]any{"plan": "Header"},
			}))
			policy := filament.NewModelPersistence[persistedNote]().AuthorizeUsing(func(ctx *filament.Context, _ filament.PersistenceOperation) error {
				owner, err := ctx.ParentSubject[persistedArticle]()
				if err != nil {
					return err
				}
				if owner == nil || owner.ID != article.ID {
					return fmt.Errorf("got owner %v, want article %v", owner, article.ID)
				}

				_, err = ctx.Subject[persistedNote]()

				return err
			})
			notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(policy).Visible(visible("Root")).Schema(item).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{"body": "Added"}), nil
				})
			if dynamic {
				notes.Schema(func(ctx *filament.Context) (*filament.Schema, error) {
					_, err := ctx.Subject[persistedNote]()

					return item, err
				})
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, article.ID)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
				Schema(filament.NewSchema(notes).Subject(filament.NewMapSubject(map[string]any{"plan": "Root"}))))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			note := persistedNote{Body: "Original"}
			if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
				"notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.body": "Original",
			})
			assertSubmitted(t, submitEdit(client, map[string]any{"notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": "Added"})
		})
	}
}

func TestEntriesReadEachRelatedItemAndItsImmediateOwnerInsteadOfFormValues(t *testing.T) {
	article := persistedArticle{Title: "Article", Owner: "Owner"}
	entry := infolists.NewTextEntry("body").
		State(func(ctx *filament.Context) (any, error) {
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

			return fmt.Sprintf("%s: %v", owner.Title, ctx.EntryState()), nil
		})
	client := newPage(t, forms.NewForm("form").
		Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, article.ID)
			return &record, err
		})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
		Schema([]filament.Component{
			forms.NewTextInput("title").Live(true),
			forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").
				Schema([]filament.Component{
					forms.NewTextInput("body"), entry, infolists.NewTextEntry("body"),
					infolists.NewTextEntry("summary").State(entry.ResolveState),
				}),
		}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	notes := []persistedNote{{Body: "First"}, {Body: "Second"}}
	for index := range notes {
		if err := model.CreateRelated(client.Context(), &article, &notes[index], "notes"); err != nil {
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
		AssertJSONPath("schema.1.schema.0.schema.2.props.state", nil).
		AssertJSONPath("schema.1.schema.0.schema.3.props.state", "Second").
		AssertJSONPath("schema.1.schema.1.schema.1.props.tooltip", "Article: First").
		AssertJSONPath("schema.1.schema.1.schema.3.props.state", "First").
		AssertJSONPath("schema.1.schema.2.schema.1.props.state", nil).
		AssertJSONPath("schema.1.schema.2.schema.3.props.state", nil)
}

func TestTextEntriesLocalizeOnlyNamesInGoLayoutsResolvedByCallbacks(t *testing.T) {
	published := time.Date(2026, time.March, 2, 18, 4, 5, 123000000, time.UTC)
	page := filament.NewPage("edit").Content([]filament.Component{
		infolists.NewTextEntry("at").State(published).DateTime().
			DateTimeFormat(func(ctx *filament.Context) (string, error) {
				if ctx.EntryState() != published {
					return "", errors.New("layout did not receive the original time")
				}

				return "Janpm / Month: March / Mon 2 January 2006 15:04:05.000 MST -07:00", nil
			}).
			Timezone(func(*filament.Context) (string, error) { return "America/New_York", nil }).
			DateTooltip().DateTooltipFormat(func(*filament.Context) (string, error) { return "Monday 2 Jan", nil }),
		infolists.NewTextEntry("soon").State(published.Add(time.Hour)).Since(),
	})
	client := newClient(t, filament.NewPanel("admin").Middleware(web.MiddlewareFunc(requestLocale)).Pages(page)).TravelTo(published)

	for _, locale := range []string{"ar-EG", "ar-EG-u-ca-islamic"} {
		client.WithHeader("X-Locale", locale).Get(editPage).AssertOK().
			AssertProp("page.schema.0.props.items.0.text", "Janم / Month: March / الاثنين 2 مارس 2026 13:04:05.123 EST -05:00").
			AssertProp("page.schema.0.props.tooltip", "الاثنين 2 مارس").
			AssertProp("page.schema.1.props.items.0.text", "خلال ساعة واحدة")
	}
	client.WithHeader("X-Locale", "zz-ZZ").Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.tooltip", "Monday 2 Mar").
		AssertProp("page.schema.1.props.items.0.text", "1 hour from now")
}

func TestTextEntriesLocalizeBothGoDayPeriodTokensForEachItem(t *testing.T) {
	page := filament.NewPage("edit").Content([]filament.Component{
		infolists.NewTextEntry("at").State([]string{"2026-03-02 08:30:00", "2026-03-02 20:30:00"}).
			Time().TimeFormat("3:04 PM").TimeTooltip().TimeTooltipFormat("pm 03:04"),
	})
	client := newClient(t, filament.NewPanel("admin").Middleware(web.MiddlewareFunc(requestLocale)).Pages(page))
	client.WithHeader("X-Locale", "ar").Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.items.0.text", "8:30 ص").
		AssertProp("page.schema.0.props.items.0.tooltip", "ص 08:30").
		AssertProp("page.schema.0.props.items.1.text", "8:30 م").
		AssertProp("page.schema.0.props.items.1.tooltip", "م 08:30")
}

func TestTextEntriesUseRegionalDatesAndPluralFormsWithoutAPanel(t *testing.T) {
	now := time.Date(2026, time.March, 2, 18, 0, 0, 0, time.UTC)
	client := laraveltest.New(t, laravel.Options{
		Register: filament.RegisterTranslations,
		Translations: fstest.MapFS{"ru.json": {Data: []byte(`{
			"filament::dates.standalone_short_months.3": "март",
			"filament::dates.short_months.3": "мар."
		}`)}},
		Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
			filament.NewSchema(
				infolists.NewTextEntry("at").State(now.AddDate(0, 0, -2)).Since().DateTooltip().DateTooltipFormat("2 January PM"),
				infolists.NewTextEntry("month").State(now).Date().DateFormat("2006-01-02 | Jan 2006 | 02 Jan"),
			).Name("dates").Register(route.Middleware(web.MiddlewareFunc(requestLocale)))
		}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""})).TravelTo(now)

	client.WithHeader("X-Locale", "ar-EG").GetJSON("/_schemas/dates").AssertOK().
		AssertJSONPath("schema.0.props.tooltip", "28 فبراير م").
		AssertJSONPath("schema.0.props.items.0.text", "قبل يومين")
	client.WithHeader("X-Locale", "ru").GetJSON("/_schemas/dates").AssertOK().
		AssertJSONPath("schema.1.props.items.0.text", "2026-03-02 | март 2026 | 02 мар.")
}

func TestTextEntriesFormatNativeTimesTimestampsAndRelativeDatesOnTheServer(t *testing.T) {
	published := time.Date(2026, 3, 4, 5, 6, 7, 0, time.UTC)
	local := filament.When(filament.State("city").Is("York"), "Local", "Away")
	client := newPage(t,
		infolists.NewTextEntry("at").State(published).DateTime(),
		infolists.NewTextEntry("stamp").State(published.Unix()).Time().
			Timezone(func(*filament.Context) (string, error) { return "Asia/Tokyo", nil }),
		infolists.NewTextEntry("since").State("2026-03-04T05:06:07Z").Since().SinceTooltip(),
		infolists.NewTextEntry("unknown").State("soon").Date(),
		infolists.NewTextEntry("price").State(123456).Money("usd").MoneyDivideBy(100).MoneyDecimalPlaces(0),
		infolists.NewTextEntry("total").State(1234.5).Numeric(),
		infolists.NewTextEntry("ratio").State("2.25").Numeric().NumericMaxDecimalPlaces(1).NumericThousandsSeparator(""),
		infolists.NewTextEntry("city").State(local),
		infolists.NewTextEntry("city").State(local).Suffix(" (UK)"),
		infolists.NewTextEntry("odd").State(1.0015).Numeric().NumericDecimalPlaces(3),
		infolists.NewTextEntry("even").State(2.5).NumericDecimalPlaces(0).Numeric(),
		infolists.NewTextEntry("francs").State(-1234.5).Money("chf"),
		infolists.NewTextEntry("dinars").State(1.5).Money("kwd"),
		infolists.NewTextEntry("sum").State(0.1+0.2).Prefix("="),
		infolists.NewTextEntry("large").State(1e20).Prefix("="),
		infolists.NewTextEntry("decimal").State(json.Number("1.50")).Prefix("="),
		infolists.NewTextEntry("soon").State(published.Add(50*time.Hour)).Since(),
		infolists.NewTextEntry("now").State(published.Add(48*time.Hour)).Since(),
		infolists.NewTextEntry("key").State("secret").Copyable(true).CopyMessage(" "),
		infolists.NewTextEntry("maybe").State("secret").Copyable(filament.State("city").IsFilled()),
		infolists.NewTextEntry("plain").State("secret").CopyMessage("Unused"),
		infolists.NewTextEntry("negative").State(math.Copysign(0, -1)).Prefix("="),
	).TravelTo(published.Add(48 * time.Hour))

	page := client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", nil).
		AssertProp("page.schema.0.props.items.0.text", "Mar 4, 2026 05:06:07").
		AssertProp("page.schema.1.props.items.0.text", "14:06:07").
		AssertProp("page.schema.2.props.items.0.text", "2 days ago").
		AssertProp("page.schema.2.props.tooltip", "2 days ago").
		AssertProp("page.schema.3.props.items.0.text", "soon").
		AssertProp("page.schema.4.props.items.0.text", "$1,235").
		AssertProp("page.schema.5.props.items.0.text", "1,234.5").
		AssertProp("page.schema.6.props.items.0.text", "2.2").
		AssertProp("page.schema.8.props.state", nil).
		AssertProp("page.schema.8.props.items.0.suffix", " (UK)").
		AssertProp("page.schema.9.props.items.0.text", "1.002").
		AssertProp("page.schema.10.props.items.0.text", "2").
		AssertProp("page.schema.11.props.items.0.text", "-CHF\u00a01,234.50").
		AssertProp("page.schema.12.props.items.0.text", "KWD\u00a01.500").
		AssertProp("page.schema.13.props.items.0.text", "0.3").
		AssertProp("page.schema.14.props.items.0.text", "1.0E+20").
		AssertProp("page.schema.15.props.items.0.text", "1.5").
		AssertProp("page.schema.16.props.items.0.text", "2 hours from now").
		AssertProp("page.schema.17.props.items.0.text", "0 seconds ago").
		AssertProp("page.schema.18.props.copyMessage", "Copied").
		AssertProp("page.schema.19.props.copyMessage", "Copied")
	page.AssertProp("page.schema.21.props.items.0.text", "-0")
	if _, sent := page.Prop[map[string]any]("page.schema.20.props")["copyMessage"]; sent {
		t.Fatal("got a copy message for an entry that can't be copied, want it left out")
	}
	if _, follows := page.Prop[map[string]any]("page.schema.7.expressions.state")["entryState"]; !follows {
		t.Fatal("got no state expression for browser-displayed text, want one")
	}
	if expressions, sent := page.Prop[map[string]any]("page.schema.8")["expressions"]; sent {
		t.Fatalf("got expressions %v for server-formatted text, want none", expressions)
	}
}

func TestTextEntriesSummarizeOnlyTheSelectedRowsOnTheCurrentSubject(t *testing.T) {
	type order struct {
		Total *int
		Note  string
	}
	type account struct {
		Paid []order
	}
	var calls int
	paid := func(ctx *filament.Context) (any, error) {
		calls++
		subject, err := ctx.Subject[account]()
		if err != nil || subject == nil {
			return nil, err
		}

		return subject.Paid, nil
	}
	column := func(*filament.Context) (string, error) { return "Total", nil }
	schema := filament.NewSchema(
		infolists.NewTextEntry("pending").Counts("pending").Default(8),
		infolists.NewTextEntry("empty").Avg("returns", "total"),
		infolists.NewTextEntry("discount").Sum("orders", "discount"),
		infolists.NewTextEntry("replaced").Counts(paid).State(15),
		infolists.NewTextEntry("total").State(7).Sum("orders", "total").Numeric().NumericLocale("de-DE"),
		schemas.NewSection("Account").Schema(filament.NewSchema(
			infolists.NewTextEntry("orders_count").Counts("orders"),
			infolists.NewTextEntry("paid_total").Sum(paid, column).Money("EUR").MoneyDivideBy(100).MoneyLocale("de-DE"),
		).Subject(filament.NewSubject[account]().ResolveUsing(func(*filament.Context) (*account, error) {
			return &account{Paid: []order{{Total: new(123450), Note: "private"}, {Total: nil}}}, nil
		}))),
	).Subject(filament.NewMapSubject(map[string]any{
		"pending": []order(nil),
		"returns": []order{},
		"orders":  []map[string]any{{"total": 9007199254740991, "discount": nil}, {"total": "2", "discount": nil}},
	}))
	newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(schema))).Get(editPage).
		AssertOK().AssertDontSee("private").
		AssertProp("page.schema.0.props.state", 8).
		AssertProp("page.schema.1.props.state", nil).
		AssertProp("page.schema.2.props.state", nil).
		AssertProp("page.schema.3.props.state", 15).
		AssertProp("page.schema.4.props.items.0.text", "9007199254740993").
		AssertProp("page.schema.5.schema.0.props.state", nil).
		AssertProp("page.schema.5.schema.1.props.items.0.text", "1234.50").
		AssertProp("page.schema.5.schema.1.props.items.0.numberLocale", "de-DE").
		AssertProp("page.schema.5.schema.1.props.items.0.currency", "EUR")
	if calls != 1 {
		t.Fatalf("got %d calls to the paid orders source, want 1", calls)
	}
}

func TestTextEntriesKeepExactFractionalTotalsWithoutTurningOrdinarySummariesIntoStrings(t *testing.T) {
	schema := filament.NewSchema(
		infolists.NewTextEntry("total").Sum("orders", "total"),
		infolists.NewTextEntry("amount").Sum("orders", "total").Money("EUR").MoneyLocale("de-DE"),
		infolists.NewTextEntry("tax").Sum("orders", "tax"),
		infolists.NewTextEntry("average").Avg("orders", "quantity"),
	).Subject(filament.NewMapSubject(map[string]any{
		"orders": []map[string]any{
			{"total": "9007199254740992", "tax": "0.10", "quantity": 1},
			{"total": "0.25", "tax": "0.20", "quantity": 0},
			{"total": nil, "tax": nil, "quantity": 0},
		},
	}))
	newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(schema))).Get(editPage).
		AssertOK().AssertProp("page.schema.0.props.state", "9007199254740992.25").
		AssertProp("page.schema.1.props.items.0.text", "9007199254740992.25").
		AssertProp("page.schema.2.props.state", 0.3).
		AssertProp("page.schema.3.props.state", 1.0/3)
}

func TestTextEntriesRejectIncompleteOrNonnumericSummaryColumns(t *testing.T) {
	for _, row := range []map[string]any{{}, {"total": "unknown"}, {"total": false}, {"total": math.Inf(1)}, {"total": math.NaN()}} {
		entry := infolists.NewTextEntry("total").Sum(func(*filament.Context) (any, error) {
			return []map[string]any{{"total": 12}, row}, nil
		}, "total")
		newPage(t, entry).Get(editPage).AssertInternalServerError()
	}
}

func TestTextEntriesSendOnlyRoundedDecimalDigitsForLocalizedNumbersAndMoney(t *testing.T) {
	locale := func(ctx *filament.Context) (string, error) {
		switch ctx.EntryState() {
		case "1234.565", 123450:
			return "de-DE", nil
		case "9007199254740993":
			return "en-IN", nil
		}

		return "", errors.New("unexpected locale callback")
	}
	newPage(t,
		infolists.NewTextEntry("numbers").State([]string{"1234.565", "9007199254740993", "n/a"}).
			Numeric().NumericDecimalPlaces(2).NumericLocale(locale),
		infolists.NewTextEntry("amount").State(123450).Money("eur").MoneyDivideBy(100).MoneyDecimalPlaces(3).MoneyLocale(locale),
		infolists.NewTextEntry("large").State(9007199254740993).Money("USD").MoneyDivideBy(100).MoneyLocale("fr-FR"),
		infolists.NewTextEntry("partial").State(987654).Money("EUR").MoneyLocale("de-DE").Limit(2),
		infolists.NewTextEntry("whole").State(1234).NumericLocale("de-DE").Numeric().Limit(20),
		infolists.NewTextEntry("reset").State(1234.5).Numeric().NumericLocale("de-DE").
			NumericDecimalSeparator(locale).NumericThousandsSeparator("").
			WithoutNumericDecimalSeparator().WithoutNumericThousandsSeparator(),
	).Get(editPage).AssertOK().AssertDontSee("1234.565").AssertDontSee("987654").
		AssertProp("page.schema.0.props.state", nil).
		AssertProp("page.schema.0.props.items.0.text", "1234.56").
		AssertProp("page.schema.0.props.items.0.numberLocale", "de-DE").
		AssertPropMissing("page.schema.0.props.items.0.currency").
		AssertProp("page.schema.0.props.items.1.text", "9007199254740993.00").
		AssertProp("page.schema.0.props.items.1.numberLocale", "en-IN").
		AssertProp("page.schema.0.props.items.2.text", "n/a").
		AssertPropMissing("page.schema.0.props.items.2.numberLocale").
		AssertProp("page.schema.1.props.state", nil).
		AssertProp("page.schema.1.props.items.0.text", "1234.500").
		AssertProp("page.schema.1.props.items.0.numberLocale", "de-DE").
		AssertProp("page.schema.1.props.items.0.currency", "EUR").
		AssertProp("page.schema.2.props.items.0.text", "90071992547409.93").
		AssertProp("page.schema.3.props.items.0.text", "98...").
		AssertPropMissing("page.schema.3.props.items.0.numberLocale").
		AssertPropMissing("page.schema.3.props.items.0.currency").
		AssertProp("page.schema.4.props.items.0.numberLocale", "de-DE").
		AssertProp("page.schema.5.props.items.0.text", "1234.5").
		AssertProp("page.schema.5.props.items.0.numberLocale", "de-DE")
}

func TestTextEntriesSkipOverriddenLocaleCallbacksAndFormats(t *testing.T) {
	unused := func(*filament.Context) (string, error) { return "", errors.New("unused locale evaluated") }
	literal := filament.HTMLString("<b>Long text</b>")
	newPage(t,
		infolists.NewTextEntry("custom").State(1234.5).Numeric().NumericThousandsSeparator(" ").
			NumericDecimalSeparator(unused).WithoutNumericDecimalSeparator().NumericLocale(unused),
		infolists.NewTextEntry("number").State(1234.5).Numeric().NumericLocale(unused).WithoutNumericLocale(),
		infolists.NewTextEntry("price").State(1234.5).Money("EUR").MoneyLocale(unused).WithoutMoneyLocale(),
		infolists.NewTextEntry("plain").State(1234).Money("USD").MoneyLocale(unused).WithoutFormatStateUsing(),
		infolists.NewTextEntry("label").State("private").Numeric().NumericLocale(unused).
			FormatStateUsing(func(*filament.Context, any) (filament.HTMLString, error) {
				return "<strong>Paid &amp; settled</strong>", nil
			}).Limit(2).Words(1),
		infolists.NewTextEntry("raw").State(literal).Limit(7),
		infolists.NewTextEntry("amount").State(literal).Numeric().Words(1),
		infolists.NewTextEntry("date").State(literal).Date().Limit(7),
		infolists.NewTextEntry("decimal").State(1234.5).Numeric().NumericDecimalSeparator(":").
			NumericThousandsSeparator(unused).WithoutNumericThousandsSeparator().NumericLocale(unused),
	).Get(editPage).AssertOK().AssertDontSee("numberLocale").AssertDontSee("private").
		AssertProp("page.schema.0.props.items.0.text", "1 234.5").
		AssertProp("page.schema.1.props.items.0.text", "1,234.5").
		AssertProp("page.schema.2.props.items.0.text", "€1,234.50").
		AssertProp("page.schema.3.props.state", 1234).
		AssertProp("page.schema.4.props.state", nil).
		AssertProp("page.schema.4.props.items.0.text.html", "<strong>Paid &amp; settled</strong>").
		AssertProp("page.schema.4.props.items.0.text.plain", "Paid & settled").
		AssertProp("page.schema.5.props.items.0.text", "<b>Long...").
		AssertProp("page.schema.6.props.items.0.text", "<b>Long...").
		AssertProp("page.schema.7.props.items.0.text", "<b>Long...").
		AssertProp("page.schema.8.props.items.0.text", "1,234:5")
}

type subtotal struct{ *infolists.TextEntry }

var (
	_ filament.Component = (*subtotal)(nil)
	_ filament.Renderer  = (*subtotal)(nil)
)

func (s *subtotal) Node() filament.Node { return filament.Node{Type: "subtotal"} }

func (s *subtotal) Render(ctx *filament.Context) (filament.Node, error) {
	node, err := s.TextEntry.Render(ctx)
	node.Type = s.Node().Type

	return node, err
}

func TestACustomEntryCanReuseTextEntrySummariesAndFormatting(t *testing.T) {
	entry := &subtotal{infolists.NewTextEntry("subtotal").Sum("orders", "total").Money("EUR")}
	schema := filament.NewSchema(entry).Subject(filament.NewMapSubject(map[string]any{
		"orders": []map[string]any{{"total": 12}, {"total": "0.50"}},
	}))
	newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(schema))).Get(editPage).
		AssertOK().AssertProp("page.schema.0.type", "subtotal").
		AssertProp("page.schema.0.props.state", nil).
		AssertProp("page.schema.0.props.items.0.text", "€12.50")
}

func TestTextEntriesRejectMapsAndNestedListsAndOmitOptionalPropsThatFollowAnExpression(t *testing.T) {
	for _, state := range []any{map[string]any{"name": "Ada"}, []any{[]any{"Ada"}}} {
		newPage(t, infolists.NewTextEntry("profile").State(state)).Get(editPage).AssertInternalServerError()
	}

	page := newPage(t, infolists.NewTextEntry("name").State("Ada").AlignEnd().BelowLabel([]filament.Component{schemas.NewText("Primary")}).
		Badge(filament.When(filament.State("vip").IsFilled(), true, false)),
	).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.alignment", "end").
		AssertProp("page.schema.0.schema.0.key", "name.belowLabel")
	if _, follows := page.Prop[map[string]any]("page.schema.0.expressions")["badge"]; !follows {
		t.Fatal("got no badge expression, want one")
	}
	if _, sent := page.Prop[map[string]any]("page.schema.0.props")["badge"]; sent {
		t.Fatal("got a badge prop at its default, want it left out")
	}
}

func TestAKeyedEntryKeysItsActionsByItsKeyAndAPlainEntrySendsNoWrapperSettings(t *testing.T) {
	edit := actions.NewAction("edit").Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return "Edited", nil }))
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(
		infolists.NewTextEntry("name").Key("profile").HintAction(actions.NewAction("copy")).Action(edit),
		infolists.NewTextEntry("plain"),
	).Subject(filament.NewMapSubject(map[string]any{"name": "Ada"})))))

	response := client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.key", "profile.@hintActions.copy").
		AssertProp("page.schema.0.schema.1.schema.0.key", "profile.@action.edit").
		AssertPropMissing("page.schema.1.schema")
	for _, prop := range []string{"hint", "hintIcon", "hintIconTooltip", "hintColor", "helperText", "emptyTooltip", "extraAttributes", "extraEntryWrapperAttributes"} {
		response.AssertPropMissing("page.schema.1.props." + prop)
	}
	client.PostJSON(methodsURL, map[string]any{"component": "profile.@action.edit", "method": "action"}).AssertOK().AssertJSONPath("result", "Edited")
}
