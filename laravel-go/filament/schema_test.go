package filament_test

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestASectionHoldsComponents(t *testing.T) {
	client := newPage(t,
		schemas.NewSection("Welcome").
			Description("Start here.").
			Schema([]string{"Hello."}),
		schemas.NewSection("Empty"),
	)

	client.Get(editPage).AssertOK().AssertProp("page.schema", []map[string]any{
		{
			"type":   "section",
			"props":  map[string]any{"heading": "Welcome", "description": "Start here."},
			"schema": []map[string]any{{"type": "text", "props": map[string]any{"content": "Hello.", "color": "gray", "size": nil, "weight": nil, "badge": false}}},
		},
		// Without a description or components, both are left out.
		{"type": "section", "props": map[string]any{"heading": "Empty", "description": nil}},
	})
}

func TestSchemasAndUnorderedListsKeepLiteralTextSeparateFromHTML(t *testing.T) {
	const label = "<strong>A &amp; B</strong>"
	items := []string{label, "0"}
	formatted := []filament.HTMLString{label}
	content := map[string]string{"html": label, "plain": "A & B"}
	client := newPage(t,
		newCard().Schema(func(*filament.Context) ([]string, error) { return []string{"0", label}, nil }),
		schemas.NewUnorderedList(items),
		schemas.NewUnorderedList(func(*filament.Context) ([]filament.HTMLString, error) {
			return []filament.HTMLString{label}, nil
		}),
		schemas.NewSection("Details").Schema(filament.NewSchema().Components(formatted)).
			Footer(filament.End(filament.HTMLString(label))),
	)
	items[0], formatted[0] = "Changed", "Changed"

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.content", "0").
		AssertProp("page.schema.0.schema.1.props.content", label).
		AssertProp("page.schema.1.schema.0.props.content", label).
		AssertProp("page.schema.1.schema.1.props.content", "0").
		AssertProp("page.schema.2.schema.0.props.content", content).
		AssertProp("page.schema.3.schema.0.schemaLayout.alignment", "end").
		AssertProp("page.schema.3.schema.0.schema.0.props.content", content).
		AssertProp("page.schema.3.schema.1.props.content", content)
}

func TestDynamicSlotsDoNotRepeatAncestorVisibilityCallbacksPerItem(t *testing.T) {
	counts := []int{}
	for _, count := range []int{1, 100} {
		calls := 0
		rows := map[string]any{}
		for index := range count {
			rows[fmt.Sprintf("r%d", index)] = map[string]any{"label": "Row"}
		}
		client := newPage(t, forms.NewForm("form").
			FillUsing(func(*filament.Context) (any, error) { return map[string]any{"rows": rows}, nil }).
			Schema([]filament.Component{
				schemas.NewSection("Outer").
					Hidden(func(*filament.Context) (bool, error) { calls++; return false, nil }).
					Schema([]filament.Component{forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
						schemas.NewSection("Row").AfterHeader(func(*filament.Context) ([]filament.Component, error) {
							return []filament.Component{schemas.NewText("Summary")}, nil
						}).Schema([]filament.Component{forms.NewTextInput("label")}),
					})}),
			}))
		client.Get(editPage).AssertOK()
		counts = append(counts, calls)
	}
	if counts[1] != counts[0] {
		t.Fatalf("got %d visibility calls for 100 rows, want %d as for one row", counts[1], counts[0])
	}
}

// badge is a custom component that renders the same way on every request.
type badge struct{ label string }

func (b badge) Node() filament.Node {
	return filament.Node{Type: "badge", Props: map[string]any{"label": b.label}}
}

// divider is a custom component without props.
type divider struct{}

func (divider) Node() filament.Node { return filament.Node{Type: "divider"} }

// card is a custom container, as an app might write.
type card struct {
	filament.ComponentBase[*card]
}

func newCard() *card {
	component := &card{}
	component.ComponentBase = filament.NewComponentBase(component)

	return component
}

func (*card) Node() filament.Node {
	return filament.Node{Type: "card", Props: map[string]any{}}
}

// greeting is a custom component that renders for each request, with the
// values of the form around it.
type greeting struct{}

func (greeting) Node() filament.Node {
	return filament.Node{Type: "greeting", Props: map[string]any{"name": nil}}
}

func (greeting) Render(ctx *filament.Context) (filament.Node, error) {
	state := ctx.State

	if ctx.Value(failKey{}) != nil {
		return filament.Node{}, errors.New("the greeting failed")
	}

	return filament.Node{Type: "greeting", Props: map[string]any{"name": state.String("name")}}, nil
}

type failKey struct{}

// greetingCard is a custom container that renders for each request.
type greetingCard struct {
	filament.ComponentBase[*greetingCard]
}

func newGreetingCard() *greetingCard {
	component := &greetingCard{}
	component.ComponentBase = filament.NewComponentBase(component)

	return component
}

func (*greetingCard) Node() filament.Node {
	return filament.Node{Type: "greeting-card", Props: map[string]any{"name": nil}}
}

func (*greetingCard) Render(ctx *filament.Context) (filament.Node, error) {
	state := ctx.State

	return filament.Node{Type: "greeting-card", Props: map[string]any{"name": state.String("name")}}, nil
}

func TestAFormsOwnExpressionReadsARepeaterAsItsItemKeys(t *testing.T) {
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"members": map[string]any{"k1": map[string]any{}}}, nil
		}).
		SubmitActionLabel(filament.When(filament.State("members").IsIn("k1"), "Save k1", "Save")).
		Schema([]filament.Component{forms.NewRepeater("members").DefaultItems(0)}))

	client.Get(editPage).AssertProp("page.schema.0.props.submitActionLabel", "Save k1")
}

func TestLayoutAndButtonLabelsCanComeFromCallbacks(t *testing.T) {
	plan := func(ctx *filament.Context) string { return ctx.String("plan") }
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"plan": "pro", "members": []any{map[string]any{}}}, nil
		}).
		SubmitActionLabel(func(ctx *filament.Context) (string, error) { return "Save " + plan(ctx), nil }).
		Schema([]filament.Component{
			forms.NewTextInput("plan").Live(true),
			schemas.NewSection("Plan").
				Heading(func(ctx *filament.Context) (string, error) { return "The " + plan(ctx) + " plan", nil }).
				Description(func(*filament.Context) (string, error) { return "", nil }).
				Schema([]filament.Component{schemas.NewText(func(ctx *filament.Context) (string, error) {
					return "You're on " + plan(ctx) + ".", nil
				})}),
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}).AddActionLabel(func(ctx *filament.Context) (string, error) {
				items, _ := ctx.Get("members").(filament.Items)

				return fmt.Sprintf("Add member %d", len(items)+1), nil
			}),
		}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.submitActionLabel", "Save pro").
		AssertProp("page.schema.0.schema.1.props", map[string]any{"heading": "The pro plan", "description": nil}).
		AssertProp("page.schema.0.schema.1.schema.0.props.content", "You're on pro.").
		AssertProp("page.schema.0.schema.2.props.addActionLabel", "Add member 2")

	client.PostJSON(methodsURL, update("plan", map[string]any{"plan": "team", "members": []any{"0"}})).
		AssertOK().
		AssertJSONPath("schema.1.props.heading", "The team plan").
		AssertJSONPath("schema.1.schema.0.props.content", "You're on team.")
}

func TestCustomComponentsRender(t *testing.T) {
	client := newPage(t,
		badge{label: "New"},
		newCard().Schema([]filament.Component{badge{label: "Inside"}}),
		greeting{},
		forms.NewForm("form").
			FillUsing(func(*filament.Context) (any, error) { return map[string]any{"name": "Dan"}, nil }).
			Schema([]filament.Component{forms.NewTextInput("name"), greeting{}, newGreetingCard().Schema([]filament.Component{greeting{}})}),
		divider{},
	)

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0", map[string]any{"type": "badge", "props": map[string]any{"label": "New"}}).
		AssertProp("page.schema.1", map[string]any{
			"type":   "card",
			"props":  map[string]any{},
			"schema": []map[string]any{{"type": "badge", "props": map[string]any{"label": "Inside"}}},
		}).
		// Outside a form, the state is empty.
		AssertProp("page.schema.2", map[string]any{"type": "greeting", "props": map[string]any{"name": ""}}).
		AssertProp("page.schema.3.schema.1", map[string]any{"type": "greeting", "props": map[string]any{"name": "Dan"}}).
		AssertProp("page.schema.3.schema.2", map[string]any{
			"type":   "greeting-card",
			"props":  map[string]any{"name": "Dan"},
			"schema": []map[string]any{{"type": "greeting", "props": map[string]any{"name": "Dan"}}},
		}).
		// Props are always an object.
		AssertProp("page.schema.4", map[string]any{"type": "divider", "props": map[string]any{}})
}

func TestCustomComponentsKeepTheirOwnDisabledPropsAndExpressions(t *testing.T) {
	type customBadge struct {
		filament.ComponentBase[*customBadge]
		tagBadge
	}
	badge := func(disabled any) *customBadge {
		component := &customBadge{tagBadge: tagBadge{props: map[string]any{"disabled": disabled}}}
		component.ComponentBase = filament.NewComponentBase(component)

		return component
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("status"),
		badge(true),
		schemas.NewSection("Locked").Disabled(true).Schema([]filament.Component{
			badge(filament.NewProp[bool](filament.State("status").Is("archived"))),
		}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.disabled", true).
		AssertProp("page.schema.0.schema.2.schema.0.props.disabled", false).
		AssertProp("page.schema.0.schema.2.schema.0.expressions.disabled.eq.0.state", "status")
}

func TestTheFormSetsACustomComponentsKeyAndWhetherItsHiddenAroundItsTypeAndProps(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		newCard().Key("shown").Schema([]filament.Component{forms.NewTextInput("name").Required(true)}),
		newCard().Key("gone").Hidden(true).Schema([]filament.Component{forms.NewTextInput("secret").Required(true)}),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.key", "form.shown").
		AssertPropMissing("page.schema.0.schema.0.hidden").
		AssertProp("page.schema.0.schema.0.schema.0.key", "form.shown.name").
		AssertProp("page.schema.0.schema.1", map[string]any{"type": "card", "key": "form.gone", "hidden": true, "props": map[string]any{}})

	// The browser hides what the form doesn't validate or submit.
	assertErrors(t, submit(client, map[string]any{"name": "", "secret": ""}), "name")
	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "secret": "x"}))
	assertJSONEqual(t, submitted, map[string]any{"name": "Dan"})
}

func TestTextCanBeKeyedHiddenAndShownByAnExpression(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("show"),
		schemas.NewText("Shown").Key("note").Visible(filament.State("show").IsFilled()),
		schemas.NewText("Gone").Hidden(true),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1", map[string]any{
			"type":       "text",
			"key":        "form.note",
			"hiddenWhen": map[string]any{"not": map[string]any{"filled": map[string]any{"state": "show"}}},
			"props":      map[string]any{"content": "Shown", "color": "gray", "size": nil, "weight": nil, "badge": false},
		}).
		AssertProp("page.schema.0.schema.2", map[string]any{"type": "text", "hidden": true, "props": map[string]any{}})
}

func TestTextUsesOnlyTheLastContentSetting(t *testing.T) {
	formatted := func(ctx *filament.Context) (filament.HTMLString, error) {
		return filament.HTMLString("<strong>" + ctx.String("name") + "</strong>"), nil
	}
	expression := filament.When(filament.State("name").IsFilled(), "<b>Ready</b>", "Missing")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("name").Default("Ada"),
		schemas.NewText(expression).Content(formatted),
		schemas.NewText(formatted).Content(expression),
		schemas.NewText(formatted).Content(func(ctx *filament.Context) (string, error) {
			return "<strong>" + ctx.String("name") + "</strong>", nil
		}),
		schemas.NewText(func(*filament.Context) (filament.HTMLString, error) {
			panic("cleared callback ran")
		}).Content(""),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.content", map[string]any{"html": "<strong>Ada</strong>", "plain": "Ada"}).
		AssertPropMissing("page.schema.0.schema.1.expressions").
		AssertProp("page.schema.0.schema.2.props.content", "<b>Ready</b>").
		AssertProp("page.schema.0.schema.2.expressions.content.if.0.filled.state", "name").
		AssertProp("page.schema.0.schema.3.props.content", "<strong>Ada</strong>").
		AssertProp("page.schema.0.schema.4.props.content", "")
}

func TestTextRejectsUnsupportedStylingWithTheValueInTheError(t *testing.T) {
	ctx := &filament.Context{Context: context.Background(), State: filament.NewFormState(nil)}
	for _, test := range []struct {
		name  string
		want  string
		texts []*schemas.Text
	}{
		{
			name: "color", want: `filament: unsupported text color ["bad; color:red"]`,
			texts: []*schemas.Text{
				schemas.NewText("Invalid").Color(filament.Color("bad; color:red")),
				schemas.NewText("Invalid").Color(func(*filament.Context) (filament.Color, error) { return filament.Color("bad; color:red"), nil }),
				schemas.NewText("Invalid").Color(filament.When(filament.Value(true).Is(true), filament.Color("bad; color:red"), filament.ColorSuccess)),
			},
		},
		{
			name: "size", want: `filament: unsupported text size ["huge"]`,
			texts: []*schemas.Text{
				schemas.NewText("Invalid").Size(filament.TextSize("huge")),
				schemas.NewText("Invalid").Size(func(*filament.Context) (filament.TextSize, error) { return filament.TextSize("huge"), nil }),
				schemas.NewText("Invalid").Size(filament.When(filament.Value(true).Is(true), filament.TextSizeLarge, filament.TextSize("huge"))),
			},
		},
		{
			name: "weight", want: `filament: unsupported font weight ["heavy"]`,
			texts: []*schemas.Text{
				schemas.NewText("Invalid").Weight(filament.FontWeight("heavy")),
				schemas.NewText("Invalid").Weight(func(*filament.Context) (filament.FontWeight, error) { return filament.FontWeight("heavy"), nil }),
				schemas.NewText("Invalid").Weight(filament.When(filament.Value(true).Is(true), filament.FontWeightBold, filament.FontWeight("heavy"))),
			},
		},
	} {
		for index, text := range test.texts {
			t.Run(fmt.Sprintf("%s/%s", test.name, []string{"fixed", "callback", "expression"}[index]), func(t *testing.T) {
				if _, err := text.Render(ctx); err == nil || err.Error() != test.want {
					t.Fatalf("got %v, want %s", err, test.want)
				}
				newPage(t, text).Get(editPage).AssertInternalServerError()
			})
		}
	}
}

func TestIconSizeExpressionsSendEmptySizesAsNull(t *testing.T) {
	approved := filament.State("approved").IsTrue()
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewCheckbox("approved"),
		schemas.NewIcon(filament.HeroiconClock).Size(filament.When(approved, filament.IconSizeLarge, filament.IconSize(""))),
		schemas.NewSection("Review").Icon(filament.HeroiconClock).
			IconSize(filament.When(approved, filament.IconSize(""), filament.IconSizeSmall)),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.size", nil).
		AssertProp("page.schema.0.schema.1.expressions.size.if.1.value", "lg").
		AssertProp("page.schema.0.schema.1.expressions.size.if.2.value", nil).
		AssertProp("page.schema.0.schema.2.props.iconSize", "sm").
		AssertProp("page.schema.0.schema.2.expressions.iconSize.if.1.value", nil)
}

func TestIconsRejectUnsupportedSizesEvenInInactiveBranches(t *testing.T) {
	ctx := &filament.Context{Context: context.Background(), State: filament.NewFormState(nil)}
	const want = `filament: unsupported standalone icon size ["3xl"]`
	icon := schemas.NewIcon(filament.HeroiconStar).
		Size(filament.When(filament.Value(true).Is(true), filament.IconSizeTwoExtraLarge, filament.IconSize("3xl")))

	if _, err := icon.Render(ctx); err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
	newPage(t, icon).Get(editPage).AssertInternalServerError()
}

func TestSectionsRejectIconSizesTheIconCannotDraw(t *testing.T) {
	ctx := &filament.Context{Context: context.Background(), State: filament.NewFormState(nil)}
	const want = `filament: unsupported section icon size ["2xl"]`
	for index, section := range []*schemas.Section{
		schemas.NewSection("Billing").IconSize(filament.IconSizeTwoExtraLarge),
		schemas.NewSection("Billing").IconSize(func(*filament.Context) (filament.IconSize, error) { return filament.IconSizeTwoExtraLarge, nil }),
		schemas.NewSection("Billing").IconSize(filament.When(filament.Value(true).Is(true), filament.IconSizeLarge, filament.IconSizeTwoExtraLarge)),
	} {
		t.Run([]string{"fixed", "callback", "expression"}[index], func(t *testing.T) {
			if _, err := section.Icon(filament.HeroiconCreditCard).Render(ctx); err == nil || err.Error() != want {
				t.Fatalf("got %v, want %s", err, want)
			}
			newPage(t, section).Get(editPage).AssertInternalServerError()
		})
	}
}

func TestSectionsNeedAKeyOrAFixedHeadingToPersistWhetherTheyAreCollapsed(t *testing.T) {
	const want = "it persists its collapsed state, so it needs Key() or a fixed heading"
	for _, persist := range []*schemas.Section{
		schemas.NewSection(func(*filament.Context) (string, error) { return "Billing", nil }).Collapsible(true).PersistCollapsed(true),
		schemas.NewSection("").PersistCollapsed(func(*filament.Context) (bool, error) { panic("persistence ran at startup") }),
	} {
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{persist})))
		if err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("got %v, want error containing %q", err, want)
		}
	}

	for _, section := range []*schemas.Section{
		schemas.NewSection("Billing").Collapsible(true).PersistCollapsed(true),
		schemas.NewSection(func(*filament.Context) (string, error) { return "Billing", nil }).Key("billing").PersistCollapsed(true),
		schemas.NewSection("Billing").PersistCollapsed(true).PersistCollapsed(false),
	} {
		if err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{section}))); err != nil {
			t.Errorf("got %v, want no startup error", err)
		}
	}
}

func TestSectionsInferAKeyFromAFixedHeadingOnlyWhenTheyNeedOne(t *testing.T) {
	for _, test := range []struct {
		section *schemas.Section
		want    string
	}{
		{schemas.NewSection("Rate limiting").Schema([]filament.Component{schemas.NewText("Plain")}), ""},
		{schemas.NewSection("Rate limiting").PersistCollapsed(true), "rate-limiting::section"},
		{schemas.NewSection("Rate limiting").PersistCollapsed(true).PersistCollapsed(false), ""},
		{schemas.NewSection("Billing").StatePath("settings").Footer("Prices exclude tax."), "billing::settings::section"},
		{schemas.NewSection("Billing").Footer("Prices exclude tax.").WithoutFooter(), ""},
		{schemas.NewSection("Activity").LazyLoaded(true), "activity::section"},
		{schemas.NewSection("Activity").Schema(filament.NewSchema(schemas.NewText("Recent")).LazyLoaded(true)), "activity::section"},
		{schemas.NewSection("Sales").Poll(10 * time.Second), "sales::section"},
		{schemas.NewSection("Sales").Realtime(true), "sales::section"},
		{schemas.NewSection("Billing").Key("billing").PersistCollapsed(true), "billing"},
		{schemas.NewSection(func(*filament.Context) (string, error) { return "Billing", nil }).PersistCollapsed(true), ""},
		{schemas.NewSection(filament.When(filament.State("draft").IsFilled(), "Draft", "Billing")).PersistCollapsed(true), ""},
		{schemas.NewSection("!!!").PersistCollapsed(true), ""},
	} {
		if got := test.section.GetKey(); got != test.want {
			t.Errorf("got key %q, want %q", got, test.want)
		}
	}

	inertia := newPage(t,
		schemas.NewSection("Rate limiting").Schema([]filament.Component{schemas.NewText("Plain").Key("plain")}),
		schemas.NewSection("Billing").AfterHeader([]filament.Component{schemas.NewText("Summary").Key("summary")}).Schema([]filament.Component{schemas.NewText("Total").Key("total")}),
		schemas.NewSection("Shipping").AfterHeader([]filament.Component{schemas.NewText("Summary").Key("summary")}),
	).WithHeader("X-Inertia", "true")

	inertia.Get(editPage).AssertOK().
		AssertJSONMissingPath("props.page.schema.0.key").
		AssertJSONPath("props.page.schema.0.schema.0.key", "plain").
		AssertJSONPath("props.page.schema.1.key", "billing::section").
		AssertJSONPath("props.page.schema.1.schema.0.key", "billing::section.afterHeader").
		AssertJSONPath("props.page.schema.1.schema.0.schema.0.key", "billing::section.afterHeader.summary").
		AssertJSONPath("props.page.schema.1.schema.1.key", "billing::section.total").
		AssertJSONPath("props.page.schema.2.schema.0.schema.0.key", "shipping::section.afterHeader.summary")
}

func TestARendererErrorFailsThePage(t *testing.T) {
	client := newPage(t, greeting{})

	client.WithContext(func(ctx context.Context) context.Context {
		return context.WithValue(ctx, failKey{}, true)
	}).Get(editPage).AssertStatus(http.StatusInternalServerError)
}

func TestAFormInsideACustomContainerRendersAndSubmits(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, newCard().Schema([]filament.Component{
		forms.NewForm("form").
			SubmitUsing(func(_ *filament.Context, values map[string]any) error {
				state := values

				submitted = state

				return nil
			}).
			Schema([]filament.Component{newCard().Schema([]filament.Component{forms.NewTextInput("name").Required(true)})}),
	}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0.type", "form").
		AssertProp("page.methodsUrl", methodsURL).
		AssertProp("page.schema.0.schema.0.key", "form").
		AssertProp("page.schema.0.schema.0.props.state", map[string]any{"name": ""}).
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.name", "name")

	assertErrors(t, submit(client, map[string]any{}), "name")
	assertSubmitted(t, submit(client, map[string]any{"name": "Dan"}))

	if submitted["name"] != "Dan" {
		t.Fatalf("submitted %v", submitted)
	}
}

func TestASectionHidesOrDisablesEverythingInsideIt(t *testing.T) {
	var submitted map[string]any

	company := func(ctx *filament.Context) (bool, error) { return ctx.String("type") == "company", nil }

	client := newRawInputPage(t,
		recordingForm(&submitted).
			FillUsing(func(*filament.Context) (any, error) { return map[string]any{"plan": "free"}, nil }).
			Schema([]filament.Component{
				forms.NewSelect("type").Options([]forms.SelectOption{forms.NewSelectOption("person", "Person"), forms.NewSelectOption("company", "Company")}).Default("person"),
				schemas.NewSection("Company").Key("company").Visible(company).Schema([]filament.Component{
					forms.NewTextInput("vat").Required(true),
					forms.NewRepeater("directors").DefaultItems(0).Required(true).Schema([]filament.Component{forms.NewTextInput("name")}),
				}),
				schemas.NewSection("Billing").Disabled(true).Schema([]filament.Component{
					forms.NewTextInput("plan"),
					forms.NewRepeater("seats").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("email")}),
				}),
			}),
		schemas.NewSection("Hidden").Hidden(true).Schema([]filament.Component{newShown()}),
	)

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1", map[string]any{"type": "section", "key": "form.company", "hidden": true, "props": map[string]any{}}).
		AssertProp("page.schema.0.schema.2.schema.0.props.disabled", true).
		AssertProp("page.schema.0.schema.2.schema.1.props.disabled", true).
		AssertProp("page.schema.1.hidden", true)

	// Neither a hidden section's fields nor a disabled one's are validated or
	// submitted.
	assertSubmitted(t, submit(client, map[string]any{"type": "person", "vat": "", "directors": []string{}, "plan": "pro", "seats": []string{}}))
	assertJSONEqual(t, submitted, map[string]any{"type": "person"})

	assertErrors(t, submit(client, map[string]any{"type": "company", "vat": "", "directors": []string{}, "plan": "free", "seats": []string{}}), "vat", "directors")

	// Nothing inside a hidden component can be called, and a disabled one's
	// writing methods are refused.
	client.PostJSON(methodsURL, map[string]any{"component": "shown", "method": "show"}).AssertNotFound()
	client.PostJSON(methodsURL, map[string]any{"component": "form.company.directors", "method": "add", "state": map[string]any{"type": "person"}}).AssertNotFound()
	client.PostJSON(methodsURL, map[string]any{"component": "form.seats", "method": "add", "state": map[string]any{"type": "person"}}).AssertStatus(http.StatusForbidden)
}

func TestAFormInsideADisabledComponentIsDisabled(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, schemas.NewSection("Locked").Disabled(true).Schema([]filament.Component{
		recordingForm(&submitted).
			FillUsing(func(*filament.Context) (any, error) { return map[string]any{"plan": "free"}, nil }).
			Schema([]filament.Component{
				forms.NewTextInput("plan"),
				forms.NewRepeater("seats").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("email")}),
			}),
	}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.schema.0.props.disabled", true)

	// It can't save, which would pass its handler none of its fields, or send
	// changes.
	for _, method := range []string{"submit", "afterStateUpdated"} {
		client.PostJSON(methodsURL, map[string]any{"component": "form", "method": method, "state": map[string]any{"plan": "pro", "seats": []string{}}}).
			AssertStatus(http.StatusForbidden).
			AssertSee("This component is disabled.")
	}

	if submitted != nil {
		t.Errorf("got the submission %v, want none", submitted)
	}

	client.PostJSON(methodsURL, map[string]any{"component": "form.seats", "method": "add", "state": map[string]any{"plan": "free", "seats": []string{}}}).
		AssertStatus(http.StatusForbidden)
}

// shown is a custom component with a method.
type shown struct {
	filament.ComponentBase[*shown]
}

func newShown() *shown {
	component := &shown{}
	component.ComponentBase = filament.NewComponentBase(component)

	return component.Key("shown")
}

func (*shown) Node() filament.Node {
	return filament.Node{Type: "shown", Props: map[string]any{}}
}

func (*shown) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"show": filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "shown", nil }),
	}
}

func TestASectionsSchemaCallbackChangesTheFieldsWithTheFormsState(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"type": "person"}, nil }).
		Schema([]filament.Component{
			forms.NewSelect("type").Options([]forms.SelectOption{forms.NewSelectOption("person", "Person"), forms.NewSelectOption("company", "Company")}).Live(true),
			schemas.NewSection("Details").Key("details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("type") == "company" {
					return []filament.Component{
						forms.NewTextInput("company_name").Required(true),
						forms.NewTextInput("vat").Default("GB"),
					}, nil
				}

				return []filament.Component{forms.NewTextInput("first_name").Required(true)}, nil
			}),
		}))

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

func TestTwoComponentsASchemaCallbackReturnsWithOneKeyFailTheRequest(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		schemas.NewSection("Group").Schema(func(*filament.Context) ([]filament.Component, error) {
			return []filament.Component{forms.NewTextInput("name"), forms.NewTextInput("name")}, nil
		}),
	}))

	submit(client, map[string]any{}).AssertInternalServerError()
}

func TestVisibilityAndWriteGuardsUseTheirOwnSubject(t *testing.T) {
	for _, disabled := range []bool{false, true} {
		t.Run(fmt.Sprintf("disabled=%v", disabled), func(t *testing.T) {
			bound := filament.NewSubject[subjectPost]().ResolveUsing(func(*filament.Context) (*subjectPost, error) {
				return &subjectPost{ID: "private"}, nil
			})
			condition := func(ctx *filament.Context) (bool, error) {
				post, err := ctx.Subject[subjectPost]()
				return post != nil && post.ID == "private", err
			}
			section := schemas.NewSection("Private").Key("private").Subject(bound).Schema([]filament.Component{
				forms.NewTextInput("secret").Default("sensitive-value"),
				forms.NewRepeater("rows").DefaultItems(0),
			})
			if disabled {
				section.Disabled(condition)
			} else {
				section.Hidden(condition)
			}
			client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{section}))
			response := client.PostJSON(methodsURL, call("form.private.rows", "add", map[string]any{}, map[string]any{"secret": "forged", "rows": []string{}}))
			if disabled {
				response.AssertForbidden()
			} else {
				client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.state.secret")
				response.AssertNotFound()
			}
		})
	}
}

func TestSubjectScopesStayLocalToVisibilityAndDisabledCallbacks(t *testing.T) {
	bind := func(id string) *filament.Subject {
		return filament.NewSubject[subjectPost]().ResolveUsing(func(*filament.Context) (*subjectPost, error) {
			return &subjectPost{ID: id}, nil
		})
	}
	input := func(name, expected string) *forms.TextInput {
		check := func(ctx *filament.Context) (bool, error) {
			post, err := ctx.Subject[subjectPost]()
			if err != nil {
				return false, err
			}
			actual := "none"
			if post != nil {
				actual = post.ID
			}
			if actual != expected {
				t.Errorf("%s subject = %q, want %q", name, actual, expected)
			}

			return false, nil
		}

		return forms.NewTextInput(name).Hidden(check).Disabled(check)
	}
	client := newRawInputPage(t, forms.NewForm("form").Subject(bind("root")).Schema([]filament.Component{
		schemas.NewSection("Outer").Subject(bind("outer")).Schema([]filament.Component{
			schemas.NewSection("Inner").Subject(bind("inner")).Schema([]filament.Component{input("inner", "inner")}),
			input("outer", "outer"),
		}),
		schemas.NewSection("Sibling").Subject(bind("sibling")).Schema([]filament.Component{input("sibling", "sibling")}),
		schemas.NewSection("Cleared").WithoutSubject().Schema([]filament.Component{input("cleared", "none")}),
		input("root", "root"),
	}))
	client.Get(editPage).AssertOK()
	client.PostJSON(methodsURL, call("form", "afterStateUpdated", nil, nil)).AssertOK()
}
