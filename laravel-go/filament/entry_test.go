package filament_test

import (
	"encoding/json"
	"errors"
	"fmt"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"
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
		filament.NewEntry("contacts.0.name").Data(unused).Data(data),
		filament.NewEntry("contacts.0.name").Data(data).Data(func(*filament.Context) (map[string]any, error) {
			return map[string]any{"contacts": []any{map[string]any{"name": "Grace"}}}, nil
		}),
		filament.NewEntry("contacts.1.name").Data(data).Default("Unassigned"),
		filament.NewEntry("name").Value("Replaced").Value(nil).Data(unused).Default("Public"),
		filament.NewEntry("name").Data(unused).Value("").Default("Replaced").Label(" "),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.value", "Ada").
		AssertProp("page.schema.1.props.value", "Grace").
		AssertProp("page.schema.2.props.value", "Unassigned").
		AssertProp("page.schema.3.props.value", "Public").
		AssertProp("page.schema.4.props.value", "").
		AssertProp("page.schema.4.props.label", "Name")
}

func TestAnEntryRejectsRecordsAndContainersInsteadOfSerializingThem(t *testing.T) {
	for _, entry := range []*filament.Entry{
		filament.NewEntry("owner").Data(map[string]any{"owner": map[string]any{"secret": true}}),
		filament.NewEntry("owner").Value(func(*filament.Context) (any, error) { return &subjectPost{Secret: "private"}, nil }),
		filament.NewEntry("owner").Default([]any{"private"}),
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
		filament.NewEntry("status").
			Value(filament.When[any](on, nil, false)).Default(filament.When(on, 42, 0)).Tooltip(tooltip).
			InlineLabel(on).Alignment(filament.When(on, filament.AlignmentEnd, filament.AlignmentStart)),
		filament.NewEntry("rating").Value(filament.When(on, 4, 0)).Tooltip(tooltip),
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
		filament.NewEntry("customer_id").
			Value(filament.When(selected, entryCustomerID(9007199254740993), entryCustomerID(0))).
			Default(1).
			Tooltip(func(ctx *filament.Context) (string, error) {
				identifier, ok := ctx.EntryValue().(entryCustomerID)
				if !ok {
					return "", fmt.Errorf("got %T, want entryCustomerID", ctx.EntryValue())
				}

				return fmt.Sprintf("Customer %d", uint64(identifier)), nil
			}),
		filament.NewEntry("status").Default(entryStatus("Active")),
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
		entry := filament.NewEntry("identifier").Value(value).Tooltip(func(ctx *filament.Context) (string, error) {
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

func TestEntriesReadEachRelatedItemAndItsImmediateOwnerInsteadOfFormValues(t *testing.T) {
	article := persistedArticle{Title: "Article", Owner: "Owner"}
	entry := filament.NewEntry("body").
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
				Schema([]filament.Component{filament.NewTextInput("body"), entry}),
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
		AssertJSONPath("schema.1.schema.1.schema.1.props.tooltip", "Article: First").
		AssertJSONPath("schema.1.schema.2.schema.1.props.value", nil)
}
