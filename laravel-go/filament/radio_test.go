package filament_test

import (
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func TestRadioFillsStringChoicesAndConvertsTypedOptionsAfterValidation(t *testing.T) {
	var submitted map[string]any
	client := newRawInputPage(t, recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"notify": false, "optional": nil, "level": 1}, nil
	}).Schema([]filament.Component{
		forms.NewRadio("notify").Options(func(*filament.Context) ([]forms.SelectOption, error) {
			panic("replaced options ran")
		}).Boolean().BooleanTrueLabel("Send").BooleanFalseLabel("Skip").Required(true).In([]string{"0", "1"}),
		forms.NewRadio("archive").Boolean().Default(true).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			assertJSONEqual(t, value, true)

			return value, nil
		}),
		forms.NewRadio("optional").Boolean().Default(true),
		forms.NewRadio("level").Boolean().Options([]forms.SelectOption{forms.NewSelectOption(1, "High")}).In([]string{"1"}),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"notify": "0", "archive": "1", "optional": nil, "level": "1"}).
		AssertProp("page.schema.0.schema.0.props.options", []forms.SelectOption{forms.NewSelectOption("1", "Send"), forms.NewSelectOption("0", "Skip")})
	assertSubmitted(t, submit(client, map[string]any{"notify": "0", "archive": "1", "optional": "", "level": "1"}))
	assertJSONEqual(t, submitted, map[string]any{"notify": false, "archive": true, "optional": nil, "level": 1})
}

func TestRadioSubmitsTheEnabledOptionsNamedKeyWhenValuesShareText(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewRadio("status").Options([]forms.SelectOption{
			forms.NewSelectOption("pending", "Old"),
			forms.NewSelectOption(orderStatusPending, "Pending"),
		}).DisableOptionWhen(func(_ *filament.Context, _, label string) (bool, error) {
			return label == "Old", nil
		}),
	}))

	assertSubmitted(t, submit(client, map[string]any{"status": "pending"}))
	if submitted["status"] != orderStatusPending {
		t.Fatalf("got %T(%v), want orderStatus(pending)", submitted["status"], submitted["status"])
	}
}

func TestRadioResolvesLayoutAndDescriptionsWithoutAChildSchema(t *testing.T) {
	compact := filament.State("layout").Is("compact")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("layout").Default("full"),
		forms.NewRadio("priority").
			Options(filament.When(compact, nil, []forms.SelectOption{forms.NewSelectOption(0, "Low")})).
			Descriptions(filament.When(compact, nil, map[string]string{"0": "Not urgent"})).
			Inline(compact).Cards(func(ctx *filament.Context) (bool, error) { return ctx.String("layout") == "full", nil }).
			Columns(filament.Columns{"md": 2}).Columns(3).
			GridDirection(filament.When(compact, filament.GridDirectionColumn, filament.GridDirectionRow)),
		forms.NewRadio("empty").Inline(true).Inline(false).Cards(true).Cards(false).
			GridDirection(filament.GridDirectionRow).WithoutGridDirection(),
	}))

	const root = "page.schema.0.schema.1."
	client.Get(editPage).AssertOK().
		AssertPropMissing(root+"schema").
		AssertProp(root+"props.columns", map[string]int{"md": 2, "lg": 3}).
		AssertProp(root+"props.gridDirection", "row").
		AssertProp(root+"props.descriptions", map[string]string{"0": "Not urgent"}).
		AssertProp(root+"props.cards", true).
		AssertProp(root+"props.inline", false).
		AssertProp(root+"expressions.options.if.0.eq.0.state", "layout").
		AssertProp(root+"expressions.options.if.1.value", []any{}).
		AssertProp(root+"expressions.descriptions.if.0.eq.0.state", "layout").
		AssertProp(root+"expressions.descriptions.if.1.value", map[string]any{}).
		AssertProp(root+"expressions.gridDirection.if.0.eq.0.state", "layout").
		AssertProp(root+"expressions.inline.eq.0.state", "layout").
		AssertProp("page.schema.0.schema.2.props", map[string]any{
			"name": "empty", "label": "Empty", "live": nil, "helperText": nil, "required": false, "disabled": false,
			"options": []any{}, "descriptions": map[string]string{}, "inline": false, "cards": false,
		})
}

func TestRadioPreservesHTMLDescriptionsInFixedSettingsCallbacksAndExpressions(t *testing.T) {
	descriptions := map[string]filament.HTMLString{"1": "Only <b>editors</b>."}
	field := forms.NewRadio("notify").Boolean().Descriptions(filament.Switch(filament.State("mode"), nil, filament.Case("draft", descriptions)))
	field.HelperText(func(ctx *filament.Context) (string, error) {
		description, err := field.Description(ctx, "1")
		if err != nil || description != descriptions["1"] {
			t.Fatalf("got (%v, %v), want (%v, nil)", description, err, descriptions["1"])
		}

		return "", nil
	})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Default("draft"),
		field,
		forms.NewRadio("publish").Boolean().Descriptions(descriptions),
		forms.NewRadio("send").Boolean().Descriptions(func(*filament.Context) (map[string]filament.HTMLString, error) { return descriptions, nil }),
	}))
	want := map[string]any{"1": map[string]string{"html": "Only <b>editors</b>.", "plain": "Only editors."}}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.descriptions", want).
		AssertProp("page.schema.0.schema.1.expressions.descriptions.cases.0.1.value", want).
		AssertProp("page.schema.0.schema.1.expressions.descriptions.otherwise.value", map[string]any{}).
		AssertProp("page.schema.0.schema.2.props.descriptions", want).
		AssertProp("page.schema.0.schema.3.props.descriptions", want)
}

func TestRadioValidatesTheCurrentEnabledStringValues(t *testing.T) {
	delivery := forms.NewRadio("delivery").Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
		if ctx.String("region") == "local" {
			return []forms.SelectOption{forms.NewSelectOption("pickup", "Pickup")}, nil
		}

		return []forms.SelectOption{
			forms.NewSelectOption("01", filament.HTMLString("<b>Express</b>")),
			forms.NewSelectOption(1, "Standard"),
			{Value: "0", Label: "Unavailable", Disabled: true},
		}, nil
	}).DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
		return ctx.String("region") == "remote" && value == "01" && label == "Express", nil
	}).ValidationMessages(map[string]string{"in": "Choose another delivery method."})
	client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("region").Default("local"),
		delivery,
		forms.NewRadio("notify").Boolean().DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "1", nil }),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.options.0.value", "pickup")
	for _, invalid := range []any{"pickup", "01", "0", []string{"1"}, 1, true, " "} {
		messages := assertErrors(t, submit(client, map[string]any{"region": "remote", "delivery": invalid, "notify": "1"}), "delivery", "notify")
		assertJSONEqual(t, messages["delivery"], "Choose another delivery method.")
	}
	assertSubmitted(t, submit(client, map[string]any{"region": "remote", "delivery": "1", "notify": "0"}))
}

func TestRadioMergesIsolatedConditionsAndReadsEnabledOptionsByValue(t *testing.T) {
	options := []forms.SelectOption{forms.NewSelectOption("a", "A"), forms.NewSelectOption("b", "B"), forms.NewSelectOption("c", "C")}
	field := forms.NewRadio("status").Default("b").
		Options(filament.When(filament.State("status").IsFilled(), options, []forms.SelectOption{})).
		DisableOptionWhen(func(ctx *filament.Context, value, _ string) (bool, error) {
			ctx.Set("status", "c")

			return value == "a", nil
		}).
		MergeDisableOptionWhen(func(ctx *filament.Context, value, _ string) (bool, error) {
			return value == ctx.String("status"), nil
		})
	field.Descriptions(func(ctx *filament.Context) (map[string]string, error) {
		enabled, err := field.EnabledOptions(ctx)
		assertJSONEqual(t, enabled, map[string]string{"c": "C"})

		return map[string]string{ctx.String("status"): "Current"}, err
	})
	field.HelperText(func(ctx *filament.Context) (string, error) {
		if present, err := field.HasDescription(ctx, "a"); err != nil || present {
			t.Fatalf("got (%t, %v) for an absent description, want (false, nil)", present, err)
		}
		description, err := field.Description(ctx, "b")

		return description.(string), err
	})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		field,
		forms.NewRadio("all").Boolean().DisableOptionWhen(true),
		forms.NewRadio("none").Boolean().DisableOptionWhen(true).DisableOptionWhen(false),
	}))
	client.Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.schema.0.expressions.options").
		AssertProp("page.schema.0.schema.0.props.descriptions", map[string]string{"b": "Current"}).
		AssertProp("page.schema.0.schema.0.props.helperText", "Current").
		AssertProp("page.schema.0.schema.1.props.options.0.disabled", true).
		AssertPropMissing("page.schema.0.schema.2.props.options.0.disabled")
}

func TestRadioRejectsGroupsAndEmptyValuesWithoutRunningOptionCallbacksAtStartup(t *testing.T) {
	for _, test := range []struct {
		option  forms.SelectOption
		message string
	}{
		{forms.NewSelectOptionGroup("Status", forms.NewSelectOption("draft", "Draft")), "cannot contain groups"},
		{forms.NewSelectOption("", "Empty"), "cannot be empty"},
	} {
		options := []forms.SelectOption{test.option}
		for _, field := range []*forms.Radio{
			forms.NewRadio("status").Options(options),
			forms.NewRadio("status").Options(filament.When(filament.State("other").IsFilled(), options, nil)),
		} {
			page := filament.NewPage("edit").Content([]filament.Component{forms.NewForm("form").Schema([]filament.Component{
				forms.NewRadio("other").Options(func(*filament.Context) ([]forms.SelectOption, error) { panic("called at startup") }),
				field,
			})})
			if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), test.message) {
				t.Fatalf("got %v, want an error containing %q", err, test.message)
			}
		}

		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
			forms.NewRadio("status").Options(func(*filament.Context) ([]forms.SelectOption, error) { return options, nil }),
		}))
		client.Get(editPage).AssertInternalServerError()
	}
}

func TestRadioDisablesOrClearsChoicesAcrossRepeaterItemsIncludingZero(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("members").Schema([]filament.Component{
			forms.NewRadio("role").Options([][2]string{{"lead", "Lead"}, {"editor", "Editor"}}).DisableOptionsWhenSelectedInSiblingRepeaterItems(),
			forms.NewRadio("notify").Boolean().FixIndistinctState(func(*filament.Context) (bool, error) { panic("replaced condition ran") }).FixIndistinctState(true),
		}),
	}))
	state := map[string]any{
		"members": []string{"a", "b"}, "members.a.role": "lead", "members.b.role": "editor",
		"members.a.notify": "0", "members.b.notify": "0",
	}
	assertErrors(t, submit(client, state), "members.a.notify", "members.b.notify")
	client.PostJSON(methodsURL, update("members.a.notify", state)).AssertOK().
		AssertJSONPath("state", map[string]any{"members.b.notify": nil}).
		AssertJSONPath("schema.0.schema.0.schema.0.props.options.1.disabled", true).
		AssertJSONPath("schema.0.schema.1.schema.0.props.options.0.disabled", true)

	request := update("members.a.notify", state)
	request["updated"] = []string{"members.a.notify", "members.b.notify"}
	client.PostJSON(methodsURL, request).AssertOK().
		AssertJSONPath("state", map[string]any{"members.a.notify": nil})
}

func TestRadioAndSelectReplaceTheConditionForFixingIndistinctChoices(t *testing.T) {
	options := [][2]string{{"0", "Member"}, {"1", "Lead"}}
	replaced := func(*filament.Context) (bool, error) { panic("replaced condition ran") }
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("members").Schema([]filament.Component{
			forms.NewRadio("role").Options(options).FixIndistinctState(true).FixIndistinctState(false),
			forms.NewSelect("team").Options(options).FixIndistinctState(replaced).FixIndistinctState(true),
		}),
	}))
	state := map[string]any{
		"members": []string{"a", "b"}, "members.a.role": "0", "members.b.role": "0",
		"members.a.team": "1", "members.b.team": "1",
	}
	assertErrors(t, submit(client, state), "members.a.team", "members.b.team")
	request := update("members.a.role", state)
	request["updated"] = []string{"members.a.role", "members.a.team", "members.b.team"}
	client.PostJSON(methodsURL, request).AssertOK().
		AssertJSONPath("state", map[string]any{"members.a.team": nil})
}
