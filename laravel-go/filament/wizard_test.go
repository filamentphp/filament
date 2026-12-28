package filament_test

import (
	"context"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
)

type schemaValidator struct {
	filament.ComponentBase[*schemaValidator]
}

func (*schemaValidator) Node() filament.Node { return filament.Node{Type: "validator"} }

func (*schemaValidator) Methods() map[string]filament.Method {
	check := filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		if err := ctx.ValidateSchema("."); err != nil {
			return false, err
		}

		return true, ctx.ValidateSchema("./confirmation")
	})

	return map[string]filament.Method{
		"check":    check.SettleUpdates(true),
		"ordinary": check,
		"reset":    check.SettleUpdates(true).SettleUpdates(false),
	}
}

func TestCustomWritingMethodsCanSettlePendingContainerUpdatesBeforeValidation(t *testing.T) {
	validator := &schemaValidator{}
	validator.ComponentBase = filament.NewComponentBase(validator)
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		validator.Key("validator").Schema(filament.NewSchema(
			schemas.NewSection("Confirmation").Key("confirmation").Schema(filament.NewSchema(
				forms.NewTextInput("country"), forms.NewTextInput("city").Required(true),
			)).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("city", "")
				return nil
			}),
		)),
	)))
	request := call("form.validator", "check", nil, map[string]any{"country": "Italy", "city": "London"})
	request["updated"] = []string{"country"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("state.city", "").
		AssertJSONPathWhere("errors.city", func(message string) bool { return message != "" })
	for _, method := range []string{"ordinary", "reset"} {
		request["method"] = method
		client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", true).AssertJSONPath("state.city", "").AssertJSONMissingPath("errors")
	}
}

func TestCustomWritingMethodsValidateOnlyDescendantsWithNormalizedSiblingValues(t *testing.T) {
	validator := &schemaValidator{}
	validator.ComponentBase = filament.NewComponentBase(validator)
	var transforms, otherRules int
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		validator.Key("validator").Schema(filament.NewSchema(
			schemas.NewSection("Confirmation").Key("confirmation").Schema(filament.NewSchema(
				forms.NewTextInput("confirm").Required(true).Same("code").SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					transforms++
					return value, nil
				}),
			)),
			forms.NewTextInput("secret").Hidden(true).Required(true),
		)),
		forms.NewTextInput("code").StripCharacters("-").Rules(func(*filament.Context) ([]validation.Rule, error) {
			otherRules++
			return nil, nil
		}),
	)))
	state := map[string]any{"code": "A-B", "confirm": "C"}
	request := call("form.validator", "check", map[string]any{"scope": "form.code"}, state)
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("validatedPaths", []string{"confirm"}).
		AssertJSONPathWhere("errors.confirm", func(message string) bool { return message != "" }).AssertJSONMissingPath("errors.code")
	state["confirm"] = "AB"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", true).
		AssertJSONPath("validatedPaths", []string{"confirm"}).AssertJSONMissingPath("errors")
	if transforms != 0 || otherRules != 0 || submitted != nil {
		t.Fatalf("unexpected submit transforms, sibling rules or submission: %d, %d, %v", transforms, otherRules, submitted)
	}
	client.PostJSON(methodsURL, call("form", "submit", nil, state)).AssertOK().AssertJSONMissingPath("errors").AssertJSONMissingPath("validatedPaths")
	if transforms != 1 || otherRules != 1 || submitted["confirm"] != "AB" {
		t.Fatalf("got %d transforms, %d sibling rules and %v, want one each and a full submission", transforms, otherRules, submitted)
	}
}

func TestCustomWritingMethodsResolveValidationKeysWithinTheirRepeaterItem(t *testing.T) {
	validator := &schemaValidator{}
	validator.ComponentBase = filament.NewComponentBase(validator)
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRepeater("members").DefaultItems(0).Schema(filament.NewSchema(
			validator.Key("validator").StatePath("contact").Schema(filament.NewSchema(
				schemas.NewSection("Confirmation").Key("confirmation").Schema(filament.NewSchema(forms.NewTextInput("email").Required(true))),
			)),
		)),
	)))
	state := map[string]any{"members": []string{"a", "b"}, "members.b.contact.email": "ada@example.org"}
	client.PostJSON(methodsURL, call("form.members.b.validator", "check", nil, state)).AssertOK().AssertJSONPath("result", true).
		AssertJSONPath("validatedPaths", []string{"members.b.contact.email"}).AssertJSONMissingPath("errors")
}

func TestCustomWritingMethodsRejectUnknownValidationScopes(t *testing.T) {
	validator := &schemaValidator{}
	validator.ComponentBase = filament.NewComponentBase(validator)
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(validator.Key("validator"))))
	client.PostJSON(methodsURL, call("form.validator", "check", nil, nil)).AssertNotFound()
}

func TestCustomWritingMethodsKeepTheDraftAtValidationNotLaterWrites(t *testing.T) {
	var observed any
	check := actions.NewAction("check").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		ctx.Set("mode", 7)
		err := ctx.ValidateSchema("form.details")
		observed = ctx.Get("mode")
		ctx.Set("mode", "finished")

		return err == nil, err
	}))
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		check, forms.NewTextInput("mode"),
		schemas.NewSection("Details").Key("details").Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))),
	)))
	client.PostJSON(methodsURL, call("form.check", "action", nil, map[string]any{"mode": "draft"})).AssertOK().
		AssertJSONPathWhere("errors.name", func(message string) bool { return message != "" }).AssertJSONPath("state.mode", "7")
	assertJSONEqual(t, observed, "7")
}

func TestWizardNavigationUsesVisibleStepsInTheTargetRepeaterItem(t *testing.T) {
	var visited []string
	steps := func(*filament.Context) ([]*schemas.Step, error) {
		return []*schemas.Step{
			schemas.NewStep("Optional").Hidden(filament.State("kind").Is("basic")),
			schemas.NewStep("Name").Key("name").Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
				BeforeValidation(func(ctx *filament.Context) error {
					visited = append(visited, ctx.ParentRepeaterItemKey())
					return nil
				}).AfterValidation(func(ctx *filament.Context) error {
				ctx.Set("kind", "extended")
				return nil
			}),
			schemas.NewStep("Review").Key("review"),
		}, nil
	}
	wizard := schemas.NewWizard(steps).Label("Members").Label(filament.HTMLString("<b>Members</b>")).Skippable(true).Skippable(false).
		NextAction(func(ctx *filament.Context, action *actions.Action) (*actions.Action, error) {
			return action.Disabled(ctx.Get("kind") == "locked"), nil
		})
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRepeater("members").DefaultItems(0).Schema(filament.NewSchema(wizard, forms.NewTextInput("kind"))),
	)))
	state := map[string]any{"members": []string{"a", "b"}, "members.a.kind": "locked", "members.b.kind": "basic"}
	const key = "form.members.b.wizard"
	client.PostJSON(methodsURL, call("form.members.a.wizard.nextAction.next", "action", nil, state)).AssertForbidden()
	for _, test := range []struct {
		step  string
		index any
	}{
		{"form.members.a.wizard.name", 0},
		{key + ".review", 1},
		{key + ".name", -1},
		{key + ".name", 1},
		{key + ".name", "0"},
		{key + ".name", 0.5},
		{key + ".name", nil},
	} {
		arguments := map[string]any{"currentStepIndex": test.index, "currentStepKey": test.step}
		client.PostJSON(methodsURL, call(key+".nextAction.next", "action", arguments, state)).AssertOK().
			AssertJSONPath("result", false).AssertJSONMissingPath("validatedPaths")
	}
	request := call(key+".nextAction.next", "action", map[string]any{"currentStepIndex": 0, "currentStepKey": key + ".name"}, state)
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("validatedPaths", []string{"members.b.name"}).
		AssertJSONPathWhere("errors", func(messages map[string]any) bool { return len(messages) == 1 && messages["members.b.name"] != nil })
	state["members.b.name"] = "Ada"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", true).
		AssertJSONPathWhere("state", func(state map[string]any) bool {
			return state["members.b.kind"] == "extended" && state["members.a.kind"] == nil
		})
	assertJSONEqual(t, visited, []string{"b", "b"})
}

func TestWizardSettlesPendingAncestorHooksBeforeValidatingNext(t *testing.T) {
	var events []string
	wizard := schemas.NewWizard([]*schemas.Step{
		schemas.NewStep("Project").Key("project").Schema(filament.NewSchema(
			forms.NewTextInput("type"),
			forms.NewTextInput("name").Required(true),
		)).BeforeValidation(func(*filament.Context) error {
			events = append(events, "validate")
			return nil
		}),
		schemas.NewStep("Review").Schema(filament.NewSchema(forms.NewTextInput("owner").Required(true))),
	}).AfterStateUpdated(func(ctx *filament.Context) error {
		events = append(events, "reset")
		ctx.Set("name", "")

		return nil
	}).NextAction(func(ctx *filament.Context, action *actions.Action) (*actions.Action, error) {
		return action.Disabled(ctx.String("type") == "locked" && ctx.String("name") == ""), nil
	})
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(wizard)))
	state := map[string]any{"type": "project", "name": "Atlas"}
	request := call("form.wizard.nextAction.next", "action", map[string]any{"currentStepIndex": 0, "currentStepKey": "form.wizard.project"}, state)
	request["updated"] = []string{"type"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("validatedPaths", []string{"type", "name"}).
		AssertJSONPathWhere("errors.name", func(message string) bool { return message != "" }).AssertJSONMissingPath("errors.owner")
	assertJSONEqual(t, events, []string{"reset", "validate"})
	state["type"] = "locked"
	client.PostJSON(methodsURL, request).AssertForbidden()
	assertJSONEqual(t, events, []string{"reset", "validate", "reset"})
}

func TestWizardSettlesBeforeHookWritesForValidationAndTheAfterHook(t *testing.T) {
	var observed []any
	project := schemas.NewStep("Project").Key("project").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		fields := []filament.Component{forms.NewTextInput("owner").Default("Original").Disabled(filament.State("mode").Is("7")).SubmittedWhenDisabled(true)}
		if ctx.Get("mode") == "7" {
			fields = append(fields, forms.NewTextInput("region").Required(true).Default("West"))
		}

		return fields, nil
	}).BeforeValidation(func(ctx *filament.Context) error {
		ctx.Set("mode", 7)
		return nil
	}).AfterValidation(func(ctx *filament.Context) error {
		observed = []any{ctx.Get("mode"), ctx.Get("region"), ctx.Get("owner")}
		return nil
	})
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		schemas.NewWizard([]*schemas.Step{project, schemas.NewStep("Review")}), forms.NewTextInput("mode"),
	)))
	state := map[string]any{"mode": "draft", "owner": "Edited"}
	request := call("form.wizard.nextAction.next", "action", map[string]any{"currentStepIndex": 0, "currentStepKey": "form.wizard.project"}, state)
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", true).AssertJSONPath("validatedPaths", []string{"owner", "region"}).
		AssertJSONPath("state.mode", "7").AssertJSONPath("state.region", "West").AssertJSONMissingPath("state.owner")
	assertJSONEqual(t, observed, []any{"7", "West", "Original"})
}

func TestWizardValidatesTheAcceptedStepWhenItsBeforeHookRemovesIt(t *testing.T) {
	var transforms, completed int
	var observed []any
	project := schemas.NewStep("Project").Key("project").Schema(filament.NewSchema(
		forms.NewTextInput("name").Required(true).Same("expected").SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			transforms++
			return value, nil
		}),
		forms.NewTextInput("amount").Type(func(ctx *filament.Context) (forms.InputType, error) {
			if ctx.Get("mode") == "7" {
				return forms.InputTypeNumeric, nil
			}

			return forms.InputTypeText, nil
		}),
		forms.NewTextInput("mode"),
		forms.NewRepeater("lines").DefaultItems(0).Schema(filament.NewSchema(
			forms.NewTextInput("reference"),
			forms.NewTextInput("quantity").Numeric().Submitted(false).Validated(false),
		)),
	)).BeforeValidation(func(ctx *filament.Context) error {
		ctx.Set("amount", 42)
		ctx.Set("mode", 7)
		ctx.Set("lines.a.reference", 8)
		ctx.Set("expected", "Atlas")

		return nil
	}).AfterValidation(func(ctx *filament.Context) error {
		completed++
		observed = []any{ctx.Get("owner"), ctx.Get("notes"), ctx.Get("amount"), ctx.Get("mode"), ctx.Get("lines.a.reference"), ctx.Get("lines.a.quantity")}
		ctx.Set("confirmed", ctx.Get("name"))

		return nil
	})
	wizard := schemas.NewWizard(func(ctx *filament.Context) ([]*schemas.Step, error) {
		review := schemas.NewStep("Review").Key("review").Schema(filament.NewSchema(forms.NewTextInput("confirmed")))
		if ctx.Get("expected") == "Atlas" {
			return []*schemas.Step{review}, nil
		}

		notes := schemas.NewStep("Notes").Schema(filament.NewSchema(forms.NewTextInput("notes")))

		return []*schemas.Step{project, notes, review}, nil
	}).Skippable(func(ctx *filament.Context) (bool, error) {
		ctx.Set("name", "Atlas")
		return false, nil
	})
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		wizard, forms.NewTextInput("expected"),
		forms.NewTextInput("owner").Default("Original").Disabled(filament.State("expected").Is("Atlas")),
	)))
	state := map[string]any{
		"name": "Other", "expected": "Other", "owner": "Edited", "notes": "Draft",
		"lines": []string{"a"}, "lines.a.quantity": "003",
	}
	paths := []string{"name", "amount", "mode", "lines", "lines.a.reference", "lines.a.quantity"}
	request := call("form.wizard.nextAction.next", "action", map[string]any{"currentStepIndex": 0, "currentStepKey": "form.wizard.project"}, state)
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("validatedPaths", paths).
		AssertJSONPathWhere("errors.name", func(message string) bool { return message != "" }).AssertJSONMissingPath("state.expected")
	state["name"] = "Atlas"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", true).AssertJSONMissingPath("errors").
		AssertJSONPath("state.confirmed", "Atlas").
		AssertJSONPath("validatedPaths", paths).AssertJSONPath("state.expected", "Atlas").AssertJSONPath("schema.0.schema.2.key", "form.wizard.review")
	assertJSONEqual(t, observed, []any{"Original", nil, 42, "7", "8", "003"})
	if completed != 1 || transforms != 0 {
		t.Fatalf("got %d completed steps and %d submit transforms, want 1 and 0", completed, transforms)
	}
}

func TestWizardKeepsOnlyAnEditableDraftOnScopedValidationFailure(t *testing.T) {
	var observed []any
	project := schemas.NewStep("Project").Key("project").Hidden(filament.State("mode").Is("hidden")).
		Schema(filament.NewSchema(forms.NewTextInput("name").Required(true).SubmittedWhenHidden(true))).
		BeforeValidation(func(ctx *filament.Context) error {
			mode := ctx.String("mode")
			ctx.Set("mode", "checking")
			switch mode {
			case "hide":
				ctx.Set("mode", "hidden")
			case "overflow":
				ctx.Set("rows", []any{"a", "b"})
			case "halt":
				return filament.ErrHalt
			}

			return ctx.ReplaceSubject(&map[string]any{"title": "Replacement"})
		}).AfterValidation(func(ctx *filament.Context) error {
		observed = []any{ctx.Get("mode"), ctx.Get("rows")}
		return nil
	})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewMapSubject(map[string]any{"title": "Original"})).Schema(filament.NewSchema(
		schemas.NewWizard([]*schemas.Step{project, schemas.NewStep("Review").Schema(filament.NewSchema(forms.NewTextInput("name")))}),
		forms.NewTextInput("mode").Label(func(ctx *filament.Context) (string, error) {
			subject, err := ctx.Subject[map[string]any]()
			if err != nil || subject == nil {
				return "", err
			}

			return (*subject)["title"].(string), nil
		}),
		forms.NewRepeater("rows").DefaultItems(0).MaxItemsForProcessing(1),
	)))
	state := map[string]any{"name": "", "mode": "edit", "rows": []string{}}
	request := call("form.wizard.nextAction.next", "action", map[string]any{"currentStepIndex": 0, "currentStepKey": "form.wizard.project"}, state)
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPathWhere("errors.name", func(message string) bool { return message != "" }).
		AssertJSONPath("state.mode", "checking").AssertJSONPath("schema.1.props.label", "Original")
	for _, mode := range []string{"hide", "overflow"} {
		state["mode"] = mode
		client.PostJSON(methodsURL, request).AssertOK().AssertJSONPathWhere("errors.name", func(message string) bool { return message != "" }).
			AssertJSONMissingPath("state.mode").AssertJSONMissingPath("state.rows")
	}
	state["mode"] = "halt"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("outcome", "halt").AssertJSONMissingPath("state.mode")
	state["mode"], state["name"] = "overflow", "Atlas"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", true).AssertJSONMissingPath("state.rows")
	assertJSONEqual(t, observed, []any{"overflow", filament.Items{}})
}

func TestWizardSettingsRestoreDefaultsAndAnEmptyStepStillClearsItsValidationScope(t *testing.T) {
	stop := func(*filament.Context) error { return filament.ErrHalt }
	step := schemas.NewStep("Your order").Label(filament.HTMLString("<b>Order</b>")).StatePath("cart").
		BeforeValidation(stop).WithoutBeforeValidation().AfterValidation(stop).WithoutAfterValidation().HiddenLabel(true).HiddenLabel(false)
	wizard := schemas.NewWizard([]*schemas.Step{step, schemas.NewStep("Confirm")}).Label("Online store").StatePath("order").
		PersistStepInQueryString().WithoutStepInQueryString().StartOnStep(2).StartOnStep(1).
		NextAction(func(action *actions.Action) { action.Disabled(true) }).WithoutNextAction().
		PreviousAction(func(action *actions.Action) { action.Label("Back") }).WithoutPreviousAction().
		CancelAction("Discard").WithoutCancelAction().SubmitAction(actions.NewAction("place").Submit())
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(wizard)).SubmitAction(false))
	const key = "form.online-store::order::wizard"
	const first = key + ".your-order::cart::wizard-step"
	const path = "page.schema.0.schema.0"
	client.Get(editPage).AssertOK().AssertProp(path+".key", key).
		AssertPropMissing(path+".props.stepQueryStringKey").AssertPropMissing(path+".props.startStep").
		AssertProp(path+".schema.0.props.slot", "submitAction").AssertProp(path+".schema.1.schema.0.props.label", "Previous").
		AssertProp(path+".schema.3.key", first).AssertProp(path+".schema.3.props.label", "Order").AssertPropMissing(path + ".schema.3.props.hiddenLabel")
	client.PostJSON(methodsURL, call(key+".nextAction.next", "action", map[string]any{"currentStepIndex": 0, "currentStepKey": first}, nil)).
		AssertOK().AssertJSONPath("result", true).AssertJSONPath("validatedPaths", []string{})
}

func TestWizardActionSettingsReadTheDialogDraftAndCanClearTheModifier(t *testing.T) {
	invite := actions.NewAction("invite").Steps([]*schemas.Step{
		schemas.NewStep("Contact").Schema(filament.NewSchema(forms.NewTextInput("email"))),
		schemas.NewStep("Access"),
	}).StartOnStep(filament.When(filament.State("email").Is("ada@example.org"), 2, 1)).
		SkippableSteps(func(ctx *filament.Context) (bool, error) {
			return ctx.String("email") != "", nil
		}).ModifyWizardUsing(func(wizard *schemas.Wizard) { wizard.Contained(true) }).WithoutModifyWizardUsing().
		FillForm(func(*filament.Context) (map[string]any, error) {
			return map[string]any{"email": "ada@example.org"}, nil
		}).
		Action(filament.NewWriteMethod(func(*filament.Context, map[string]any) (any, error) { return nil, nil }))
	client := newPage(t, invite)
	client.PostJSON(methodsURL, call("invite", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.startStep", 2).AssertJSONPath("result.schema.0.schema.0.props.skippable", true).
		AssertJSONPath("result.schema.0.schema.0.props.contained", false)
}

func TestWizardCreateActionPlacementsCanReplaceTheStepsOrRestoreTheResourceSchema(t *testing.T) {
	create := actions.NewCreateAction().Steps([]*schemas.Step{schemas.NewStep("Project"), schemas.NewStep("Status")}).
		StartOnStep(2).SkippableSteps(true)
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(create)
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	button.Schema(filament.NewSchema(forms.NewTextInput("status")))
	client := newPage(t, button.GetForm()).ActingAs(&projectUser{ID: 7})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.key", "create.status")
	button.WithoutSchema()
	client = newPage(t, button.GetForm()).ActingAs(&projectUser{ID: 7})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.key", "create.name")
	other, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	client = newPage(t, other.GetForm()).ActingAs(&projectUser{ID: 7})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.startStep", 2).
		AssertProp("page.schema.0.schema.0.props.skippable", true)
}

func TestWizardCreateActionStartsFromFixedValuesAndOnlyBindsOwnerExpressionsInTheBrowser(t *testing.T) {
	create := actions.NewCreateAction().Steps([]*schemas.Step{
		schemas.NewStep("Project").Schema(filament.NewSchema(forms.NewTextInput("name"))),
		schemas.NewStep("Status").Schema(filament.NewSchema(forms.NewTextInput("status").Default("draft"))),
	}).StartOnStep(func(ctx *filament.Context) (int, error) {
		if ctx.String("name") == "Atlas" {
			return 2, nil
		}

		return 1, nil
	}).FillForm(map[string]any{"name": "Atlas"})
	projects := filament.NewResource[project]().Actions(create)
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	mixed, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	mixed.Key("mixed").FillForm(map[string]any{"name": filament.Value("Atlas"), "status": filament.State("status")})
	owner := schemas.NewSection("Defaults").StatePath("defaults").Schema(filament.NewSchema(forms.NewTextInput("status"), mixed))
	client := newPage(t, button.GetForm(), forms.NewForm("settings").Schema(filament.NewSchema(button, owner))).ActingAs(&projectUser{ID: 7})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.startStep", 2)
	arguments := map[string]any{"surface": "modal"}
	client.PostJSON(methodsURL, call("settings.create", "prepareSurface", arguments, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.startStep", 2).AssertJSONPath("result.schema.0.props.state.name", "Atlas").
		AssertJSONMissingPath("result.fill")
	client.PostJSON(methodsURL, call("settings.mixed", "prepareSurface", arguments, map[string]any{"defaults.status": "published"})).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.startStep", 2).AssertJSONPath("result.schema.0.props.state.status", "draft").
		AssertJSONMissingPath("result.fill.form.name").AssertJSONPath("result.fill.form.status.state", "defaults.status")
}

func TestWizardCreateActionFillsIndividualFieldsWithoutReplacingDefaultRepeaterItems(t *testing.T) {
	members := forms.NewRepeater("members").DefaultItems(2).Schema(filament.NewSchema(forms.NewTextInput("name").Default("Guest")))
	create := actions.NewCreateAction().Steps([]*schemas.Step{
		schemas.NewStep("Members").Schema(filament.NewSchema(members)),
		schemas.NewStep("Review"),
	}).StartOnStep(func(ctx *filament.Context) (int, error) {
		if ctx.String("members.0.name") == "Atlas" {
			return 2, nil
		}

		return 1, nil
	}).FillForm(map[string]any{"members.0.name": "Atlas", "members.1.name": filament.State("owner")})
	projects := filament.NewResource[project]().Actions(create)
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	client := newPage(t, button.GetForm(), forms.NewForm("settings").Schema(filament.NewSchema(forms.NewTextInput("owner"), button))).ActingAs(&projectUser{ID: 7})
	state := map[string]any{"members": []string{"0", "1"}, "members.0.name": "Atlas", "members.1.name": "Guest"}
	open := call("settings.create", "prepareSurface", map[string]any{"surface": "modal"}, map[string]any{"owner": "Ada"})
	client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state", state).
		AssertJSONPath("result.schema.0.schema.0.props.startStep", 2).
		AssertJSONPath("result.fill.form", map[string]any{"members.1.name": map[string]any{"state": "owner"}})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state).AssertProp("page.schema.0.schema.0.props.startStep", 2)
}

func TestWizardCreateActionSharesDynamicStepsAndAuthorizationWithItsPage(t *testing.T) {
	create := actions.NewCreateAction().StartOnStep(func(ctx *filament.Context) (int, error) {
		if ctx.Get("name") == "Atlas" {
			return 2, nil
		}

		return 1, nil
	}).SkippableSteps(filament.State("name").Is("Atlas")).
		Steps(func(ctx *filament.Context) ([]*schemas.Step, error) {
			return []*schemas.Step{
				schemas.NewStep("Project").Key("project").Description(ctx.String("name")).Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))),
				schemas.NewStep("Status").Schema(filament.NewSchema(forms.NewTextInput("status").Required(true))),
			}, nil
		}).FillForm(func(*filament.Context) (map[string]any, error) { return map[string]any{"name": "Atlas"}, nil }).
		ModifyWizardUsing(func(wizard *schemas.Wizard) *schemas.Wizard { return wizard.HiddenHeader(true) })
	projects := filament.NewResource[project]().Actions(create)
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(
		filament.NewPage("projects").Content(filament.NewSchema(button)),
		filament.NewPage("new").Content(filament.NewSchema(button.GetForm())),
	)).ActingAs(&projectUser{ID: 7})
	const dialog = "/admin/projects"
	const page = "/admin/new"
	client.PostJSON(dialog, call("create", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.startStep", 2).AssertJSONPath("result.schema.0.schema.0.props.usesFormActions", true).
		AssertJSONPath("result.schema.0.schema.0.props.skippable", true).AssertJSONPath("result.schema.0.schema.0.props.hiddenHeader", true).
		AssertJSONPath("result.schema.0.schema.0.schema.2.props.description", "Atlas")
	client.Get(page).AssertOK().AssertProp("page.schema.0.schema.0.props.startStep", 2).
		AssertProp("page.schema.0.schema.0.props.skippable", true).AssertProp("page.schema.0.schema.0.props.usesFormActions", true).
		AssertProp("page.schema.0.schema.0.props.hiddenHeader", true).AssertProp("page.schema.0.schema.0.schema.2.props.description", "Atlas")
	state := map[string]any{"name": "Atlas"}
	submit := call("create", "submit", nil, state)
	apply := call("create", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state)}, nil)
	client.PostJSON(page, submit).AssertOK().AssertJSONPathWhere("errors.status", func(message string) bool { return message != "" })
	client.PostJSON(dialog, apply).AssertOK().AssertJSONPathWhere("result.errors.status", func(message string) bool { return message != "" })
	client.AssertDatabaseCount("projects", 0)
	state["status"] = "active"
	client.PostJSON(page, submit).AssertOK().AssertJSONMissingPath("errors")
	state["name"] = "Meridian"
	client.PostJSON(dialog, apply).AssertOK().AssertJSONMissingPath("result.errors")
	projects.AuthorizeCreateUsing(func(context.Context) error { return auth.DenyAsNotFound() })
	state["name"] = "Denied"
	client.PostJSON(page, submit).AssertNotFound()
	client.PostJSON(dialog, apply).AssertNotFound()
	client.AssertDatabaseCount("projects", 2).AssertDatabaseHas("projects", db.Values{"name": "Atlas", "status": "active"}).
		AssertDatabaseHas("projects", db.Values{"name": "Meridian", "status": "active"})
}

func TestWizardEditActionUsesItsConfiguredStepsForFillingAndSavingPagesAndDialogs(t *testing.T) {
	validations := 0
	edit := actions.NewEditAction().Steps([]*schemas.Step{schemas.NewStep("Placeholder")}).
		ModifyWizardUsing(func(wizard *schemas.Wizard) {
			wizard.Steps([]*schemas.Step{
				schemas.NewStep("Project").Key("project").Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))),
				schemas.NewStep("Status").Schema(filament.NewSchema(forms.NewTextInput("status").Required(true))),
			})
		}).BeforeFormValidated(func(*filament.Context) error {
		validations++
		return nil
	})
	projects := filament.NewResource[project]().Actions(edit)
	button, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) { return &project{ID: 1}, nil }))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(
		filament.NewPage("projects").Content(filament.NewSchema(button)),
		filament.NewPage("editor").Content(filament.NewSchema(button.GetForm())),
	)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "draft"}); err != nil {
		t.Fatal(err)
	}
	const page = "/admin/editor"
	const dialog = "/admin/projects"
	baseline := client.Get(page).AssertOK().AssertProp("page.schema.0.props.state.name", "Atlas").
		AssertProp("page.schema.0.schema.0.props.usesFormActions", true).Prop[string]("page.schema.0.props.editBaseline")
	state := map[string]any{"name": "Renamed", "status": ""}
	next := call("edit.wizard.nextAction.next", "action", map[string]any{"currentStepIndex": 0, "currentStepKey": "edit.wizard.project"}, state)
	next["editBaseline"] = baseline
	client.PostJSON(page, next).AssertOK().AssertJSONPath("result", true).AssertJSONPath("validatedPaths", []string{"name"})
	client.AssertDatabaseHas("projects", db.Values{"name": "Atlas", "status": "draft"})
	if validations != 0 {
		t.Fatalf("got %d form validations on Next, want 0", validations)
	}
	state["status"] = "active"
	submit := call("edit", "submit", nil, state)
	submit["editBaseline"] = baseline
	client.PostJSON(page, submit).AssertOK().AssertJSONPath("notifications.0.title", "Saved")
	open := call("edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	baseline = editActionBaseline(t, client.PostJSON(dialog, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Renamed").
		AssertJSONPath("result.schema.0.props.state.status", "active").AssertJSONPath("result.schema.0.schema.0.props.usesFormActions", true))
	state["status"] = "published"
	client.PostJSON(dialog, saveEditAction("edit", baseline, state)).AssertOK().AssertJSONPath("notifications.0.title", "Saved")
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Renamed", "status": "published"})
	if validations != 2 {
		t.Fatalf("got %d form validations, want 2", validations)
	}
}
