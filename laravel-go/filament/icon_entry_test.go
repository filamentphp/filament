package filament_test

import (
	"encoding/json"
	"errors"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/model"
)

func TestIconEntriesInferBooleansFromDeclaredColumnsNotValues(t *testing.T) {
	type member struct {
		Name   string
		Active bool `db:"is_active"`
		Status *bool
	}
	status := infolists.NewIconEntryFromAttribute(invoiceStatus).State(func(ctx *filament.Context) (any, error) {
		record, err := ctx.Subject[member]()
		if err != nil {
			return nil, err
		}

		return record.Status, nil
	})
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(
		infolists.NewRepeatableEntry("members").Schema([]filament.Component{
			infolists.NewIconEntry("is_active").State(func(ctx *filament.Context) (any, error) {
				record, err := ctx.Subject[member]()
				if err != nil {
					return nil, err
				}

				return record.Active, nil
			}).Tooltip(func(ctx *filament.Context) (string, error) {
				team, err := ctx.ParentSubject[map[string]any]()
				if err != nil {
					return "", err
				}
				record, err := ctx.Subject[member]()

				return (*team)["name"].(string) + ": " + record.Name, err
			}),
			status,
			infolists.NewIconEntry("is_active").State(false).Boolean(false),
			infolists.NewIconEntry("name").State(false),
		}),
		infolists.NewIconEntry("is_active"),
	).Subject(filament.NewMapSubject(map[string]any{
		"name": "Design", "is_active": false, "members": []member{{Name: "Ada", Status: new(false)}, {Name: "Grace"}},
	})))))
	const first = "page.schema.0.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp(first+"0.props.state", false).
		AssertProp(first+"0.props.boolean", true).
		AssertProp(first+"0.props.tooltip", "Design: Ada").
		AssertProp(first+"1.props.label", "Payment status").
		AssertProp(first+"1.props.state", false).
		AssertProp(first+"1.props.boolean", true).
		AssertProp(first+"2.props.boolean", false).
		AssertProp(first+"3.props.boolean", false).
		AssertProp("page.schema.0.schema.1.schema.1.props.state", nil).
		AssertProp("page.schema.0.schema.1.schema.1.props.boolean", true).
		AssertProp("page.schema.1.props.state", false).
		AssertProp("page.schema.1.props.boolean", false)
}

func TestIconEntriesKeepTheTypeOfAProjectedResourceColumnWithoutExposingTheModel(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("active")})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		infolists.NewIconEntry("active").Tooltip(func(ctx *filament.Context) (string, error) {
			values, err := ctx.Subject[map[string]any]()
			if err != nil || len(*values) != 1 || (*values)["active"] != false {
				return "", errors.New("expected only the readable active column")
			}

			return "Inactive", nil
		}),
	).Subject(projects.GetRecordSubject(1)))))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Private project"}); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertDontSee("Private project").
		AssertProp("page.schema.0.props.boolean", true).
		AssertProp("page.schema.0.props.state", false).
		AssertProp("page.schema.0.props.tooltip", "Inactive")
}

func TestIconEntriesResolveOnlyTheSelectedFallbacksAndKeepTheOriginalStateForCallbacks(t *testing.T) {
	unusedIcon := func(*filament.Context) (string, error) { return "", errors.New("unused icon") }
	unusedColor := func(*filament.Context) (filament.Color, error) { return "", errors.New("unused color") }
	client := newPage(t,
		infolists.NewIconEntry("flags").State([]any{" ", 0, "0", false, json.Number("0.0")}).
			TrueIcon(unusedIcon).TrueColor(unusedColor).Boolean(false).
			FalseIcon(unusedIcon).WithoutFalseIcon().FalseIcon(filament.HeroiconClock).
			FalseColor(unusedColor).WithoutFalseColor(),
		infolists.NewIconEntry("status").State(shipped).TrueIcon(unusedIcon).TrueColor(unusedColor).Icon(filament.HeroiconStar),
		infolists.NewIconEntryFromAttribute(shipmentAttribute("status")).State("sent").TrueIcon(unusedIcon).TrueColor(unusedColor).
			Color(func(ctx *filament.Context) (filament.Color, error) {
				if ctx.EntryState() != "sent" {
					return "", errors.New("expected the stored key")
				}

				return filament.ColorInfo, nil
			}),
		infolists.NewIconEntry("undone").State(true).TrueIcon(unusedIcon).TrueColor(unusedColor).Boolean(false),
		infolists.NewIconEntry("missing").State([]any{nil, " "}).Icon(unusedIcon).Color(unusedColor).Tooltip(unusedIcon),
		infolists.NewIconEntry("suppressed").State(shipped).WithoutIcon().WithoutColor().WithoutTrueIcon().TrueColor(filament.ColorWarning),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.items.0.boolean", true).
		AssertProp("page.schema.0.props.items.1.falseIcon", filament.HeroiconClock).
		AssertPropMissing("page.schema.0.props.items.2.falseColor").
		AssertProp("page.schema.0.props.items.3.falseIcon", filament.HeroiconClock).
		AssertProp("page.schema.1.props.icon", filament.HeroiconStar).
		AssertProp("page.schema.1.props.color", "success").
		AssertProp("page.schema.2.props.state", "Shipped").
		AssertProp("page.schema.2.props.icon", filament.HeroiconTruck).
		AssertProp("page.schema.2.props.color", "info").
		AssertProp("page.schema.3.props.boolean", false).
		AssertProp("page.schema.4.props.state", nil).
		AssertProp("page.schema.5.props.trueIcon", false).
		AssertProp("page.schema.5.props.trueColor", "warning")
}

func TestIconEntriesKeepBothBranchesForLiveScalarsAndResolveEnumAndListDefaultsOnTheServer(t *testing.T) {
	approved := filament.State("approved").IsTrue()
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewCheckbox("approved"),
		infolists.NewIconEntry("approved").Default([]bool{true}).Default(false).
			TrueIcon(filament.HeroiconCheckBadge).FalseIcon(filament.HeroiconClock).
			TrueColor(filament.When(approved, filament.ColorInfo, filament.ColorSuccess)).
			Size(filament.When(approved, filament.IconSizeTwoExtraLarge, filament.IconSizeExtraSmall)),
		infolists.NewIconEntry("conditional").State(true).WithoutTrueIcon().Boolean(approved),
		infolists.NewIconEntry("status").State(filament.When(approved, "sent", "")).Default(shipped).
			Icon(filament.When(approved, filament.HeroiconClock, "")),
		infolists.NewIconEntry("flags").State(filament.When(approved, "sent", "")).Default([]bool{true, false}).Boolean(true),
		infolists.NewIconEntryFromAttribute(shipmentAttribute("status")).State(filament.When(approved, "sent", "")),
	).FromState(true)))
	const schema = "page.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp(schema+"1.expressions.state", stateEntryRule("approved", false)).
		AssertProp(schema+"1.props.trueIcon", filament.HeroiconCheckBadge).
		AssertProp(schema+"1.props.falseIcon", filament.HeroiconClock).
		AssertProp(schema+"1.expressions.trueColor.if.1.value", "info").
		AssertProp(schema+"1.expressions.size.if.1.value", "2xl").
		AssertProp(schema+"2.props.boolean", false).
		AssertProp(schema+"2.props.trueIcon", false).
		AssertProp(schema+"2.expressions.boolean.eq.0.state", "approved").
		AssertProp(schema+"3.props.state", "Shipped").
		AssertProp(schema+"3.expressions.icon.if.2.value", filament.HeroiconTruck).
		AssertPropMissing(schema+"3.expressions.state").
		AssertProp(schema+"4.props.items.1.state", false).
		AssertPropMissing(schema + "4.expressions.state").
		AssertPropMissing(schema + "5.expressions.state")
}

func TestIconEntriesRestoreDefaultsForEmptyIconsAndColors(t *testing.T) {
	approved := filament.State("approved").IsTrue()
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewCheckbox("approved"),
		infolists.NewIconEntry("paid").State(true).TrueIcon("").TrueColor(filament.Color("")),
		infolists.NewIconEntry("shipped").State(true).
			TrueIcon(func(*filament.Context) (string, error) { return "", nil }).
			TrueColor(func(*filament.Context) (filament.Color, error) { return "", nil }),
		infolists.NewIconEntry("delivered").State(false).
			Icon(filament.When(approved, filament.HeroiconStar, "")).
			Color(filament.When(approved, filament.ColorInfo, "")).
			FalseIcon(filament.When(approved, filament.HeroiconClock, "")).
			FalseColor(filament.When(approved, "", filament.ColorWarning)),
	)))
	const schema = "page.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertPropMissing(schema+"1.props.trueIcon").
		AssertPropMissing(schema+"1.props.trueColor").
		AssertPropMissing(schema+"2.props.trueIcon").
		AssertPropMissing(schema+"2.props.trueColor").
		AssertPropMissing(schema+"3.props.falseIcon").
		AssertProp(schema+"3.props.falseColor", "warning").
		AssertProp(schema+"3.expressions.icon.if.2.value", nil).
		AssertProp(schema+"3.expressions.color.if.2.value", nil).
		AssertProp(schema+"3.expressions.falseIcon.if.2.value", nil).
		AssertProp(schema+"3.expressions.falseColor.if.1.value", nil).
		AssertProp(schema+"3.expressions.falseIcon.if.1.value", filament.HeroiconClock)
}

func TestIconEntriesPreserveNativeListItemsAndRejectInvalidStateAndSizes(t *testing.T) {
	client := newPage(t, infolists.NewIconEntry("codes").State([]any{entryCustomerID(9007199254740993), entryStatus("ready")}).
		Boolean(func(ctx *filament.Context) (bool, error) {
			_, isNumber := ctx.EntryState().(entryCustomerID)

			return isNumber, nil
		}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.items.0.state", "9007199254740993").
		AssertProp("page.schema.0.props.items.0.boolean", true).
		AssertProp("page.schema.0.props.items.1.state", "ready").
		AssertProp("page.schema.0.props.items.1.boolean", false)

	for _, entry := range []*infolists.IconEntry{
		infolists.NewIconEntry("invalid").State([]any{map[string]any{"private": true}}),
		infolists.NewIconEntry("invalid").State([]any{[]bool{true}}),
		infolists.NewIconEntry("invalid").State(true).TrueColor(filament.Color("not valid")),
		infolists.NewIconEntry("invalid").State(true).Size(filament.When(filament.State("large").IsTrue(), filament.IconSize("3xl"), filament.IconSizeSmall)),
	} {
		newPage(t, entry).Get(editPage).AssertInternalServerError()
	}
}
