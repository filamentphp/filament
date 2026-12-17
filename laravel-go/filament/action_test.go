package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"os"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/rate"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

func TestActionInputDefaultsAreIndependentAndDoNotRunCallbacks(t *testing.T) {
	fail := func(*filament.Context) (string, error) { panic("display callback ran") }
	action := actions.NewAction("rename").
		FillForm(func(*filament.Context) (any, error) { panic("fill callback ran") }).
		Schema([]filament.Component{
			schemas.NewText(fail),
			forms.NewTextInput("name").Key("projectName").Label(fail).Required(true).MinLength(2).MaxLength(80),
			forms.NewTextInput("reference").Length(6),
			forms.NewTextInput("notes").Required(true).Required(false).MaxLength(100).MaxLength(0).
				In(func(*filament.Context) ([]string, error) { panic("values ran") }).In([]string{}),
			forms.NewTextInput("owner").Disabled(true),
			forms.NewTextInput("internal").Hidden(true),
			forms.NewSelect("helper").Submitted(false),
		}).
		AuthorizeUsing(func(*filament.Context) error { panic("authorizer ran") }).
		Action(filament.NewWriteMethod(func(*filament.Context, map[string]string) (bool, error) { panic("action ran") }))

	fixture, err := os.ReadFile("../../conformance/action-inputs.json")
	if err != nil {
		t.Fatal(err)
	}
	var want map[string]any
	if err := json.Unmarshal(fixture, &want); err != nil {
		t.Fatal(err)
	}

	inputs, err := action.InputDefaults()
	if err != nil {
		t.Fatal(err)
	}
	encoded, err := json.Marshal(inputs)
	if err != nil {
		t.Fatal(err)
	}
	var got map[string]any
	if err := json.Unmarshal(encoded, &got); err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, got, want)

	name := inputs["name"]
	name.MaxLength = 60
	inputs["name"] = name
	original, err := action.InputDefaults()
	if err != nil || original["name"].MaxLength != 80 || inputs["name"].MaxLength != 60 {
		t.Fatalf("got original %v, copy %v, error %v, want independent limits of 80 and 60", original, inputs, err)
	}
}

func TestActionInputDefaultsUsePositiveLengthsAndIgnoreEmptyAffixActions(t *testing.T) {
	action := actions.NewAction("rename").Schema(filament.NewSchema(
		schemas.NewText("Instructions").Schema(filament.NewSchema()),
		forms.NewTextInput("_Project-2").Length(6).MinLength(2).MaxLength(80).
			PrefixActions([]filament.ActionGroupItem{}).SuffixActions([]filament.ActionGroupItem{}),
		forms.NewTextInput("notes").Length(-1).MaxLength(40).Rules([]validation.Rule{}).
			BelowContent("Help").WithoutBelowContent().HintAction(actions.NewAction("explain")),
	))
	inputs, err := action.InputDefaults()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, inputs, map[string]filament.ActionInput{
		"_Project-2": {Type: "string", MinLength: 6, MaxLength: 6},
		"notes":      {Type: "string", MaxLength: 40},
	})

	empty, err := action.Schema([]string{"Instructions"}).InputDefaults()
	if err != nil || empty == nil || len(empty) != 0 {
		t.Fatalf("got %v, %v, want an empty map", empty, err)
	}
}

func TestActionInputDefaultsRejectDuplicateNamesEvenWhenFieldsNeverSubmit(t *testing.T) {
	name := forms.NewTextInput("name")
	helper := forms.NewTextInput("name").Key("helper").Submitted(false).Required(true)
	for _, fields := range [][]filament.Component{
		{name, helper},
		{helper, name},
		{helper, forms.NewTextInput("name").Disabled(true)},
	} {
		inputs, err := actions.NewAction("rename").Schema(fields).InputDefaults()
		if inputs != nil || err == nil || !strings.Contains(err.Error(), "unique, flat name") {
			t.Errorf("got %v, %v, want a duplicate name error", inputs, err)
		}
	}
}

type projectNameInput struct{ *forms.TextInput }

var _ filament.Field = (*projectNameInput)(nil)

func (p *projectNameInput) ActionInputConstraints() (filament.Field, filament.ActionInput) {
	owner, input := p.TextInput.ActionInputConstraints()
	if owner == nil {
		return nil, input
	}

	return p, input
}

func TestCustomFieldsCanOptIntoActionInputDefaults(t *testing.T) {
	name := &projectNameInput{forms.NewTextInput("name").Required(true).MaxLength(80)}
	action := actions.NewAction("rename").Schema(filament.NewSchema(name))
	inputs, err := action.InputDefaults()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, inputs, map[string]filament.ActionInput{
		"name": {Type: "string", Required: true, MaxLength: 80},
	})

	name.Trim(true)
	if _, err := action.InputDefaults(); err == nil {
		t.Fatal("expected a custom field with state cleanup to require explicit input")
	}
}

type nonComparableInput struct {
	*forms.TextInput
	values []string
}

var _ filament.Field = nonComparableInput{}

func (n nonComparableInput) ActionInputConstraints() (filament.Field, filament.ActionInput) {
	return n, filament.ActionInput{Type: "string"}
}

func TestActionInputDefaultsRejectUnsupportedSchemasWithoutResolvingThem(t *testing.T) {
	fail := func(*filament.Context) (bool, error) { panic("condition ran") }
	dynamic := func(*filament.Context) ([]filament.Component, error) { panic("schema ran") }
	dynamicActions := func(*filament.Context) ([]filament.ActionGroupItem, error) { panic("actions ran") }
	for _, action := range []*actions.Action{actions.NewAction("rename"), actions.NewAction("rename").Schema(dynamic)} {
		if _, err := action.InputDefaults(); err == nil || !strings.Contains(err.Error(), "fixed schema") {
			t.Errorf("got %v, want a fixed schema error", err)
		}
	}

	type wrappedInput struct{ *forms.TextInput }
	for description, component := range map[string]filament.Component{
		"dynamic length":           forms.NewTextInput("name").MaxLength(func(*filament.Context) (int, error) { panic("length ran") }),
		"required expression":      forms.NewTextInput("name").Required(filament.State("draft").Is(false)),
		"hidden":                   forms.NewTextInput("name").Hidden(fail),
		"submitted while hidden":   forms.NewTextInput("name").Hidden(true).SubmittedWhenHidden(fail),
		"submitted while disabled": forms.NewTextInput("name").Disabled(true).SubmittedWhenDisabled(true),
		"submitted":                forms.NewTextInput("name").Submitted(fail),
		"read-only":                forms.NewTextInput("name").ReadOnly(true),
		"trim":                     forms.NewTextInput("name").Trim(true),
		"strip":                    forms.NewTextInput("name").StripCharacters(" "),
		"rules":                    forms.NewTextInput("name").Rules(func(*filament.Context) ([]validation.Rule, error) { panic("rules ran") }),
		"regex":                    forms.NewTextInput("name").Regex("[A-Z]"),
		"in":                       forms.NewTextInput("name").In([]string{}).In([]string{"one"}),
		"dynamic in":               forms.NewTextInput("name").In(func(*filament.Context) ([]string, error) { panic("values ran") }),
		"transformation":           forms.NewTextInput("name").SubmitUsing(func(*filament.Context, any) (any, error) { panic("transform ran") }),
		"email":                    forms.NewTextInput("name").Email(),
		"slot":                     forms.NewTextInput("name").BelowContent(dynamic),
		"excluded helper slot":     forms.NewSelect("helper").Submitted(false).BelowContent([]filament.Component{forms.NewTextInput("name")}),
		"hidden helper slot":       forms.NewTextInput("helper").Hidden(true).AboveContent(dynamic),
		"nonempty then empty":      forms.NewTextInput("name").SuffixAction(actions.NewAction("edit")).SuffixActions([]filament.ActionGroupItem{}),
		"dynamic then empty":       forms.NewTextInput("name").PrefixActions(dynamicActions).PrefixActions([]filament.ActionGroupItem{}),
		"built-in suffix":          forms.NewSelect("helper").Submitted(false).CreateOptionForm(dynamic).SuffixActions([]filament.ActionGroupItem{}),
		"dynamic hint actions":     forms.NewTextInput("name").HintActions(dynamicActions),
		"relationship":             forms.NewTextInput("name").Relationship[persistedArticle, persistedDetails]("Details"),
		"path":                     forms.NewTextInput("project.name"),
		"excluded helper path":     forms.NewTextInput("title.name").Submitted(false),
		"leading digit":            forms.NewTextInput("1name"),
		"trailing newline":         forms.NewTextInput("name\n"),
		"duplicate":                forms.NewTextInput("title").Key("other"),
		"select":                   forms.NewSelect("team"),
		"custom field":             newRating("score"),
		"embedded field":           &wrappedInput{forms.NewTextInput("name")},
		"noncomparable provider":   nonComparableInput{TextInput: forms.NewTextInput("name"), values: []string{"one"}},
		"section":                  schemas.NewSection("Project").Schema(dynamic),
		"text with children":       schemas.NewText("Details").Schema(filament.NewSchema(forms.NewTextInput("title").MaxLength(3))),
		"text with callback":       schemas.NewText("Details").Schema(dynamic),
		"text with slot":           schemas.NewText("Details").Slot("header", dynamic),
	} {
		inputs, err := actions.NewAction("rename").Schema([]filament.Component{forms.NewTextInput("title"), component}).InputDefaults()
		if inputs != nil || err == nil || !strings.Contains(err.Error(), "define input explicitly") {
			t.Errorf("%s: got %v, %v, want an error and no partial inputs", description, inputs, err)
		}
	}
}

func TestActionsCanRequireAnEnabledOwnerEvenForReads(t *testing.T) {
	read := filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "details", nil })
	client := newPage(t, schemas.NewSection("Project").Disabled(true).Schema(filament.NewSchema(
		actions.NewAction("locked").Action(read).RequiresEnabledOwner(true),
		actions.NewAction("preview").Action(read).RequiresEnabledOwner(true).RequiresEnabledOwner(false),
	)))
	client.PostJSON(methodsURL, call("locked", "action", nil, nil)).AssertNotFound()
	client.PostJSON(methodsURL, call("preview", "action", nil, nil)).AssertOK().AssertJSONPath("result", "details")
}

func TestActionsRejectConflictingConfigurationBeforeCallingDynamicSchemas(t *testing.T) {
	dynamic := func(*filament.Context) ([]filament.Component, error) {
		t.Error("startup evaluated a dynamic schema")
		return nil, nil
	}
	handler := filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })
	hook := func(*filament.Context) error { return nil }
	for _, test := range []struct {
		component filament.Component
		want      string
	}{
		{actions.NewAction(""), "needs a key"},
		{actions.NewActionGroup(""), "needs a key"},
		{actions.NewActionGroup("tools").Actions([]filament.Component{schemas.NewText("Other")}), "only actions"},
		{forms.NewTextInput("email").SuffixActions(func(*filament.Context) ([]filament.ActionGroupItem, error) {
			panic("startup evaluated dynamic affix actions")
		}).SuffixAction(actions.NewActionGroup("tools").Actions([]filament.Component{actions.NewAction("edit"), actions.NewAction("edit")})), `more than one component has the key "email.@suffixActions.tools.edit"`},
		{actions.NewAction("edit").ResetFormAfterSubmit(), "requires a submit"},
		{actions.NewAction("edit").Before(hook).Modal(schemas.NewModal().Schema(dynamic)), "require an action handler"},
		{actions.NewAction("edit").Action(handler).After(hook).URL("/admin"), "require an action handler"},
		{actions.NewAction("edit").Submit().Before(hook), "require an action handler"},
		{actions.NewAction("edit").After(hook).Close(), "require an action handler"},
		{actions.NewAction("check").ValidateParentForm(true).Action(handler), "requires a surrounding form"},
		{forms.NewForm("parent").Schema([]filament.Component{actions.NewAction("check").ValidateParentForm(true).Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil }))}), "requires a writing action"},
		{forms.NewForm("parent").Schema([]filament.Component{actions.NewAction("check").Submit().ValidateParentForm(true)}), "requires a writing action"},
		{actions.NewAction("edit").ComponentBase.Schema(dynamic), "child components"},
		{actions.NewAction("edit").Slot("footer", dynamic), "slots"},
		{actions.NewActionGroup("tools").Slot("footer", dynamic), "slots"},
		{actions.NewAction("edit").Columns(2), "Columns"},
		{actions.NewActionGroup("tools").Columns(2), "Columns"},
		{actions.NewAction("edit").Gap(true), "Gap"},
		{actions.NewActionGroup("tools").Gap(false), "Gap"},
		{actions.NewAction("edit").Dense(false), "Dense"},
		{actions.NewActionGroup("tools").Dense(true), "Dense"},
		{actions.NewAction("edit").StatePath(""), "StatePath"},
		{actions.NewActionGroup("tools").Actions(dynamic).StatePath("details"), "StatePath"},
		{actions.NewAction("edit").AfterStateUpdated(hook), "AfterStateUpdated"},
		{actions.NewActionGroup("tools").AfterStateUpdated(hook), "AfterStateUpdated"},
		{actions.NewAction("edit").ClearAfterStateUpdatedHooks(), "AfterStateUpdated"},
		{actions.NewActionGroup("tools").ClearAfterStateUpdatedHooks(), "AfterStateUpdated"},
		{actions.NewAction("edit").Relationship[persistedArticle, persistedDetails]("Details"), "cannot configure a Relationship"},
		{actions.NewActionGroup("tools").Relationship[persistedArticle, persistedDetails]("Details"), "cannot configure a Relationship"},
		{actions.NewAction("edit").RelationshipCondition(true), "cannot configure a Relationship"},
		{actions.NewActionGroup("tools").RelationshipCondition(func(*filament.Context) (bool, error) { panic("unused condition ran") }), "cannot configure a Relationship"},
		{actions.NewAction("edit").RelationshipPersistence(filament.NewModelPersistence[persistedDetails]()), "cannot configure a Relationship"},
		{actions.NewActionGroup("tools").RelationshipPersistence(filament.NewModelPersistence[persistedDetails]()), "cannot configure a Relationship"},
		{actions.NewAction("edit").Schema([]filament.Component{}).URL("/admin"), "writing action"},
		{actions.NewAction("edit").Submit().Schema([]filament.Component{}), "writing action"},
		{actions.NewAction("edit").Schema([]filament.Component{}).Close(), "writing action"},
		{actions.NewAction("edit").Schema([]filament.Component{}).Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })), "writing action"},
		{actions.NewAction("edit").Action(handler).FillForm(map[string]any{"title": "Old"}), "FillForm requires"},
		{actions.NewAction("edit").Schema([]filament.Component{}).FillForm(func(*filament.Context) (any, error) { panic("unused fill ran") }), "FillForm requires"},
		{actions.NewAction("edit").Modal(schemas.NewModal().Schema(dynamic)).Action(handler).Schema([]filament.Component{}), "not both"},
		{actions.NewAction("edit").Schema([]filament.Component{}).Action(handler).Modal(schemas.NewModal().Fill("form", map[string]any{})), "not both"},
		{actions.NewAction("edit").Schema([]filament.Component{}).Modal(schemas.NewModal().ApplyUsing("form", func(*filament.Context, struct{}, any) (any, error) { return nil, nil })), "not both"},
		{actions.NewAction("edit").Modal(schemas.NewModal().Schema([]filament.Component{actions.NewAction("view"), actions.NewAction("view")})), `more than one component has the key "view"`},
		{forms.NewForm("parent").Schema([]filament.Component{actions.NewAction("edit").Modal(schemas.NewModal().Schema([]filament.Component{actions.NewAction("footer")}))}), `more than one component has the key "footer"`},
		{actions.NewAction("edit").Modal(schemas.NewModal().Schema(dynamic).FooterActions([]filament.Component{actions.NewAction("done"), actions.NewAction("done")})), `more than one component has the key "footer.done"`},
		{actions.NewAction("edit").Modal(schemas.NewModal().Schema(dynamic).ExtraFooterActions(actions.NewAction("cancel"))), `more than one component has the key "footer.cancel"`},
		{actions.NewAction("edit").Modal(schemas.NewModal().ExtraFooterActions(actions.NewAction("review").ParentForm("missing"))), "ParentForm must address a local form"},
		{actions.NewAction("edit").Schema([]filament.Component{schemas.NewSection("Other").Key("other")}).Modal(schemas.NewModal().ExtraFooterActions(actions.NewActionGroup("tools").ParentForm("other"))), "ParentForm must address a local form"},
		{actions.NewAction("edit").Schema([]filament.Component{forms.NewTextInput("modalFooter")}).Action(handler).Modal(schemas.NewModal().ExtraFooterActions(actions.NewAction("review"))), `more than one component has the key "form.modalFooter"`},
		{actions.NewAction("edit").Schema([]filament.Component{}).Action(handler).Modal(schemas.NewModal().ExtraFooterActions(actions.NewAction("review").ParentForm(false).ValidateParentForm(true).Action(handler))), "requires a surrounding form"},
		{actions.NewAction("edit").Submit().Modal(schemas.NewModal().SubmitAction(false).ExtraFooterActions(actions.NewAction("submit").Submit())), "reserves the submit key"},
		{actions.NewAction("save").RequiresConfirmation(true).SubmitForm("editor").CancelParentActions(true), "only an independent action"},
		{schemas.NewSection("Details").Surface("details", schemas.NewModal()), "needs a key"},
		{actions.NewActionGroup("tools").Schema([]filament.Component{actions.NewAction("invite")}), "it sets its actions with Schema; use Actions"},
		{actions.NewActionGroup("tools").Actions([]filament.Component{actions.NewAction("invite")}).Schema([]filament.Component{actions.NewAction("remove")}), "it sets its actions with Schema; use Actions"},
		{actions.NewActionGroup("tools").Schema(dynamic), "it sets its actions with Schema; use Actions"},
	} {
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{test.component})))
		if err == nil || !strings.Contains(err.Error(), test.want) {
			t.Errorf("got %v, want error containing %q", err, test.want)
		}
	}
}

func TestActionGroupsNestKeysAndPreserveOptionalSettings(t *testing.T) {
	modal := schemas.NewModal().Width(filament.WidthLarge).StickyHeader(false).StickyFooter(true).CloseButton(true).
		Alignment(filament.AlignmentCenter).SlideOverPosition(filament.SlideOverPositionStart).CloseByClickingAway(false).
		CloseByEscaping(false).Autofocus(false).Icon("heroicon-plus").Eyebrow("Team access").
		ExtraFooterActions(actions.NewAction("another").Submit().ResetFormAfterSubmit().Arguments(map[string]any{"another": true}))
	client := newPage(t, actions.NewActionGroup("tools").Color(filament.ColorIndigo).Icon("heroicon-plus").Actions([]filament.Component{
		actions.NewActionGroup("more").ButtonGroup(true).Actions([]filament.Component{
			actions.NewAction("help").TriggerUsing(func(item *schemas.DropdownItem) *schemas.DropdownItem {
				return item.Badge(func(*filament.Context) (string, error) { return "New", nil }).Tooltip("View help")
			}).KeyBindings("alt+h").
				ExtraAttributes(map[string]string{"data-topic": "teams"}).OpenURLInNewTab(true).PostToURL(false).
				URL("/").Modal(modal).Modal(func(modal *schemas.Modal) { modal.SlideOver(true) }).OpenFromURL(true),
			actions.NewAction("view").Modal(modal),
		}),
	}))
	const root = "page.schema.0."
	const action = root + "schema.0.schema.0."
	const dialog = action + "surfaces.modal."
	client.Get(editPage).AssertOK().AssertProp(root+"type", "action-group").AssertProp(root+"props.label", "Tools").
		AssertProp(root+"props.color", "indigo").AssertPropMissing(root+"props.buttonGroup").AssertProp(root+"schema.0.props.buttonGroup", true).
		AssertProp(action+"key", "tools.more.help").AssertProp(action+"props.trigger", "dropdownItem").AssertProp(action+"props.badge", "New").AssertProp(action+"props.tooltip", "View help").
		AssertProp(action+"props.openFromUrl", true).AssertProp(action+"props.postToUrl", false).AssertProp(action+"props.extraAttributes.data-topic", "teams").
		AssertProp(dialog+"props.width", "lg").AssertProp(dialog+"props.slideOver", true).AssertProp(dialog+"props.closeByEscaping", false).
		AssertProp(dialog+"content.schema.0.schema.1.props.resetFormAfterSubmit", []string{}).AssertProp(dialog+"content.schema.0.schema.1.props.arguments.another", true).
		AssertPropMissing(root + "schema.0.schema.1.surfaces.modal.props.slideOver").AssertPropMissing(root + "schema.0.schema.1.props.badge")
}

func TestModalAlignmentPreservesExpressionsAndRejectsInvalidInactiveResults(t *testing.T) {
	selected := filament.State("mode").IsFilled()
	modal := schemas.NewModal().Alignment(filament.When(selected, filament.AlignmentEnd, filament.AlignmentStart))
	client := newPage(t, actions.NewAction("view").Modal(modal))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.surfaces.modal.props.alignment", "start").
		AssertProp("page.schema.0.surfaces.modal.expressions.alignment.if.1.value", "end")

	for _, alignment := range []filament.Expression[filament.Alignment]{
		filament.When(selected, "middle", filament.AlignmentEnd),
		filament.Switch(filament.State("mode"), filament.AlignmentEnd, filament.Case[filament.Alignment]("large", "middle")),
	} {
		newPage(t, actions.NewAction("view").Modal(schemas.NewModal().Alignment(alignment))).Get(editPage).AssertInternalServerError()
	}
}

func TestActionColorsResolveOnTheOpeningActionAndCanBeCleared(t *testing.T) {
	client := newPage(t,
		actions.NewAction("rename").Color(filament.ColorIndigo).
			Schema([]filament.Component{forms.NewTextInput("title")}).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })),
		actions.NewAction("view").Link().Color(func(*filament.Context) (filament.Color, error) { return "navy", nil }),
		actions.NewAction("publish").Color(filament.When(filament.State("status").Is("draft"), filament.ColorSuccess, filament.ColorWarning)),
		actions.NewAction("cancel").Color(func(*filament.Context) (filament.Color, error) { panic("replaced color ran") }).WithoutColor().Close(),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.color", "indigo").
		AssertProp("page.schema.1.props.color", "navy").
		AssertProp("page.schema.2.props.color", "warning").
		AssertProp("page.schema.2.expressions.color.if.1.value", "success").
		AssertPropMissing("page.schema.3.props.color")
}

func TestActionsRejectInvalidColorNames(t *testing.T) {
	ctx := &filament.Context{Context: context.Background(), State: filament.NewFormState(nil)}
	_, err := actions.NewAction("view").Color(filament.Color("bad name")).Render(ctx)
	if err == nil || !strings.Contains(err.Error(), "unsupported action color") {
		t.Errorf("got %v, want unsupported action color", err)
	}
}

func TestActionsRejectSizesAndBreakpointsTheUICannotDraw(t *testing.T) {
	for name, action := range map[string]*actions.Action{
		"icon size":             actions.NewAction("filter").Icon("heroicon-funnel").Trigger(schemas.NewButton().IconSize(filament.IconSizeExtraLarge)),
		"expression breakpoint": actions.NewAction("filter").Trigger(schemas.NewButton().LabeledFrom(filament.When(filament.State("compact").Is(true), "tablet", "md"))),
		"size":                  actions.NewAction("filter").Trigger(schemas.NewLink().Size(filament.Size("huge"))),
	} {
		t.Run(name, func(t *testing.T) {
			newPage(t, action).Get(editPage).AssertServerError()
		})
	}
}

func TestActionGroupsRejectDropdownSettingsTheUICannotDraw(t *testing.T) {
	for name, group := range map[string]*actions.ActionGroup{
		"max height": actions.NewActionGroup("tools").
			Dropdown(func(dropdown *schemas.Dropdown) *schemas.Dropdown {
				return dropdown.MaxHeight("1px; background: red")
			}),
		"placement": actions.NewActionGroup("tools").Dropdown(schemas.NewDropdown().Placement("middle")),
		"expression placement": actions.NewActionGroup("tools").
			Dropdown(schemas.NewDropdown().Placement(filament.When(filament.State("compact").Is(true), "center", "bottom-end"))),
	} {
		t.Run(name, func(t *testing.T) {
			newPage(t, group.Actions([]filament.Component{actions.NewAction("help").URL("/help")})).Get(editPage).AssertServerError()
		})
	}
}

func TestAnExplicitTriggerWinsOverADefaultRegardlessOfOrderThenCallbacksRunInOrder(t *testing.T) {
	action := func(key string) *actions.Action { return actions.NewAction(key).Icon("heroicon-pencil") }
	tooltip := func(text string) func(schemas.Trigger) schemas.Trigger {
		return func(trigger schemas.Trigger) schemas.Trigger { return trigger.Shared().Tooltip(text) }
	}
	// One action shared by a group's dropdown and the page keeps its own trigger outside the menu.
	shared := action("shared").Link().TriggerUsing(tooltip("Edit it"))
	var badge schemas.Trigger = schemas.NewBadge()
	client := newPage(t,
		action("plain"),
		action("explicit").Link().DefaultTrigger(schemas.NewIconButton().Size(filament.SizeSmall)),
		action("fallback").DefaultTrigger(schemas.NewLink().Size(filament.SizeSmall)),
		action("callbacks").TriggerUsing(tooltip("First")).DefaultTrigger(schemas.NewLink().Size(filament.SizeSmall)).
			TriggerUsing(func(link *schemas.Link) *schemas.Link { return link.Tooltip("Second").Size(filament.SizeLarge) }).
			TriggerUsing(func(schemas.Trigger) schemas.Trigger { return (*schemas.Button)(nil) }),
		action("dropped").TriggerUsing(tooltip("Dropped")).Badge().Trigger(badge),
		actions.NewActionGroup("more").Actions([]filament.Component{shared}),
		actions.NewActionGroup("row").ButtonGroup(true).Actions([]filament.Component{action("inRow").Link()}),
		shared,
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.trigger", "button").AssertPropMissing("page.schema.0.props.size").
		AssertProp("page.schema.1.props.trigger", "link").AssertPropMissing("page.schema.1.props.size").
		AssertProp("page.schema.2.props.trigger", "link").AssertProp("page.schema.2.props.size", "sm").
		AssertProp("page.schema.3.props.trigger", "link").AssertProp("page.schema.3.props.size", "lg").AssertProp("page.schema.3.props.tooltip", "Second").
		AssertProp("page.schema.4.props.trigger", "badge").AssertPropMissing("page.schema.4.props.tooltip").
		AssertProp("page.schema.5.props.trigger", "iconButton").
		AssertProp("page.schema.5.schema.0.props.trigger", "dropdownItem").AssertProp("page.schema.5.schema.0.props.tooltip", "Edit it").
		AssertProp("page.schema.6.schema.0.props.trigger", "link").
		AssertProp("page.schema.7.props.trigger", "link").AssertProp("page.schema.7.props.tooltip", "Edit it")

	newPage(t, action("item").Trigger(schemas.NewDropdownItem())).Get(editPage).AssertServerError()
	newPage(t, actions.NewActionGroup("more").Actions([]filament.Component{
		action("escaped").TriggerUsing(func(schemas.Trigger) schemas.Trigger { return schemas.NewButton() }),
	})).Get(editPage).AssertServerError()
}

func TestATriggerCallbackForOneKindRejectsAnotherKind(t *testing.T) {
	ctx := &filament.Context{Context: context.Background(), State: filament.NewFormState(nil)}
	_, err := actions.NewAction("view").Link().
		TriggerUsing(func(item *schemas.DropdownItem) *schemas.DropdownItem { return item.Tooltip("View") }).Render(ctx)
	if err == nil || !strings.Contains(err.Error(), "a trigger callback for a dropdown item got a link trigger") {
		t.Errorf("got %v, want an error naming both kinds", err)
	}
}

func TestTriggersRejectTypedNilWhenConfigured(t *testing.T) {
	var trigger schemas.Trigger = (*schemas.Button)(nil)
	for name, configure := range map[string]func(schemas.Trigger) *actions.Action{
		"explicit": actions.NewAction("edit").Trigger,
		"default":  actions.NewAction("edit").DefaultTrigger,
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Fatal("accepted a nil trigger")
				}
			}()
			configure(trigger)
		})
	}
}

func TestWithoutActionClearsTheOperationAndKeepsTheTrigger(t *testing.T) {
	newPage(t, actions.NewAction("edit").Link().URL("/edit").WithoutAction()).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.trigger", "link").AssertPropMissing("page.schema.0.props.url")
}

func TestOnlyAGroupsMenuDrawsItsActionsAsDropdownItems(t *testing.T) {
	client := newPage(t,
		actions.NewActionGroup("listed").WithoutDropdown().Actions([]filament.Component{
			actions.NewAction("visit").Link().URL("/visit"),
			actions.NewAction("open").URL("/open"),
		}),
		actions.NewActionGroup("menu").Actions([]filament.Component{
			actions.NewActionGroup("row").ButtonGroup(true).Actions([]filament.Component{actions.NewAction("share").Link().URL("/share")}),
			actions.NewActionGroup("section").WithoutDropdown().Actions([]filament.Component{actions.NewAction("copy").Link().URL("/copy")}),
		}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.trigger", "iconButton").
		AssertProp("page.schema.0.schema.0.props.trigger", "link").AssertProp("page.schema.0.schema.1.props.trigger", "button").
		AssertProp("page.schema.1.schema.0.props.trigger", "dropdownItem").AssertProp("page.schema.1.schema.0.schema.0.props.trigger", "dropdownItem").
		AssertProp("page.schema.1.schema.1.props.trigger", "dropdownItem").AssertProp("page.schema.1.schema.1.schema.0.props.trigger", "dropdownItem")
}

func TestDirectAndValidatedActionsAuthorizeThrottleAndRollBackInterruptedTransactions(t *testing.T) {
	for _, validated := range []bool{false, true} {
		t.Run(strconv.FormatBool(validated), func(t *testing.T) {
			allowed := false
			var events []string
			action := actions.NewAction("publish").Arguments(map[string]any{"title": "default"}).
				AuthorizeUsing(func(*filament.Context) error { return auth.Allow(allowed) }).
				RateLimit(rate.PerDay(3)).DatabaseTransaction(true).
				Before(func(ctx *filament.Context) error {
					events = append(events, "before")
					return model.Create(ctx, &persistedArticle{Title: "Before", Owner: "editor"})
				}).
				Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (string, error) {
					events = append(events, "handler")
					ctx.ReplaceAction("review", map[string]any{"title": data["title"]})
					if ctx.MountArguments()["stop"] == "halt" {
						return "", filament.ErrHalt
					}

					return data["title"], nil
				})).
				After(func(ctx *filament.Context) error {
					events = append(events, "after")
					if ctx.MountArguments()["stop"] == "cancel" {
						return filament.ErrCancel
					}

					return nil
				})
			prefix := ""
			if validated {
				action.Modal(schemas.NewModal().Lazy(false)).Schema([]filament.Component{forms.NewTextInput("title").Required(true)})
				prefix = "result."
			}
			client := newPage(t, action)
			request := func(stop string) map[string]any {
				arguments := map[string]any{"title": "browser", "stop": stop}
				if !validated {
					return call("publish", "action", arguments, map[string]any{})
				}

				return call("publish", "applySurface", map[string]any{
					"surface": "modal", "key": "modal", "mount": arguments,
					"request": call("form", "submit", map[string]any{}, map[string]any{"title": "editor"}),
				}, map[string]any{})
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.hidden", true).AssertPropMissing("page.schema.0.surfaces")
			if validated {
				client.PostJSON(methodsURL, call("publish", "prepareSurface", map[string]any{"surface": "modal"}, map[string]any{})).AssertNotFound()
			}
			client.PostJSON(methodsURL, request("halt")).AssertNotFound()
			allowed = true
			if validated {
				client.Get(editPage).AssertOK().AssertProp("page.schema.0.surfaces.modal.content.schema.0.key", "form")
			}
			for _, outcome := range []string{"halt", "cancel"} {
				client.PostJSON(methodsURL, request(outcome)).AssertOK().AssertJSONPath(prefix+"outcome", outcome).
					AssertJSONMissingPath(prefix + "submitted").AssertJSONMissingPath(prefix + "completion").AssertJSONMissingPath(prefix + "replacement")
				client.AssertDatabaseCount("persisted_articles", 0)
			}
			want := "browser"
			if validated {
				want = "editor"
			}
			response := client.PostJSON(methodsURL, request("continue")).AssertOK().AssertJSONPath(prefix+"result", want).
				AssertJSONPath(prefix+"replacement.action", "review").AssertJSONPath(prefix+"replacement.arguments.title", want)
			if validated {
				response.AssertJSONMissingPath("replacement").AssertJSONPath("result.completion.close", true)
			}
			client.PostJSON(methodsURL, request("continue")).AssertStatus(http.StatusTooManyRequests)
			client.AssertDatabaseCount("persisted_articles", 1)
			assertJSONEqual(t, events, []string{"before", "handler", "before", "handler", "after", "before", "handler", "after"})
		})
	}
}

func TestAnActionReportsFeedbackOnlyAfterItsTransactionSettles(t *testing.T) {
	client := newPage(t, actions.NewAction("publish").DatabaseTransaction(true).
		Before(func(ctx *filament.Context) error {
			ctx.ReplaceAction("review", nil)
			ctx.Failure("Publication pending.")

			return nil
		}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (string, error) {
			if err := model.Create(ctx, &persistedArticle{Title: data["title"], Owner: "editor"}); err != nil {
				return "", err
			}
			switch data["title"] {
			case "rejected", "sent":
				ctx.Failure("Not published.")
			case "timeout":
				ctx.Unknown("Published. Delivery unknown.")
			case "refused", "halt", "cancel":
				ctx.PartialSuccess("Published. Email not sent.")
				if data["title"] == "halt" {
					return "", filament.ErrHalt
				}
			}

			return "Done", nil
		})).
		After(func(ctx *filament.Context) error {
			title := ctx.MountArguments()["title"].(string)
			switch title {
			case "withdrawn":
				ctx.Failure("Withdrawn.")
			case "sent":
				ctx.Success()
			case "cancel":
				return filament.ErrCancel
			}

			return model.Create(ctx, &persistedArticle{Title: title + "-after", Owner: "editor"})
		}))
	publish := func(title string) map[string]any {
		return call("publish", "action", map[string]any{"title": title}, nil)
	}
	for _, test := range []struct{ title, outcome, message string }{
		{"pending", "failure", "Publication pending."},
		{"rejected", "failure", "Not published."},
		{"withdrawn", "failure", "Withdrawn."},
		{"timeout", "unknown", "Published. Delivery unknown."},
		{"refused", "partialSuccess", "Published. Email not sent."},
	} {
		client.PostJSON(methodsURL, publish(test.title)).AssertOK().AssertExactJSON(map[string]any{
			"result": nil, "outcome": test.outcome, "message": test.message,
		})
	}
	for _, outcome := range []string{"halt", "cancel"} {
		client.PostJSON(methodsURL, publish(outcome)).AssertOK().AssertExactJSON(map[string]any{"result": nil, "outcome": outcome})
	}
	ctx := client.Context()
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		t.Fatal(err)
	}
	within := client.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
	within.PostJSON(methodsURL, publish("rejected")).AssertOK().AssertExactJSON(map[string]any{
		"result": nil, "outcome": "failure", "message": "Not published.",
	})
	for _, title := range []string{"refused", "timeout"} {
		within.PostJSON(methodsURL, publish(title)).AssertOK().AssertExactJSON(map[string]any{
			"result": nil, "outcome": "unknown", "message": "The transaction has not committed yet. Check the result before continuing.",
		})
	}
	if err := transaction.Rollback(ctx); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, publish("sent")).AssertOK().AssertExactJSON(map[string]any{
		"result": "Done", "replacement": map[string]any{"action": "review"},
	})
	client.AssertDatabaseCount("persisted_articles", 12)
	for _, title := range []string{"pending", "rejected", "withdrawn", "timeout", "refused", "sent"} {
		client.AssertDatabaseHas("persisted_articles", db.Values{"title": title})
		client.AssertDatabaseHas("persisted_articles", db.Values{"title": title + "-after"})
	}
}

func TestADirectActionRollsBackBeforeReturningDraftInputErrors(t *testing.T) {
	client := newPage(t, forms.NewForm("editor").Schema([]filament.Component{
		forms.NewTextInput("title"),
		actions.NewAction("publish").ValidateParentForm(true).DatabaseTransaction(true).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, data struct {
				Reject bool `json:"reject"`
			},
			) (string, error) {
				ctx.Set("title", "Discarded")
				ctx.ReplaceAction("review", nil)
				if err := model.Create(ctx, &persistedArticle{Title: "Draft", Owner: "editor"}); err != nil {
					return "", err
				}
				ctx.PartialSuccess("Published. Email not sent.")
				if data.Reject {
					var invalid validation.Errors
					invalid.Add("title", "Choose a title.")
					invalid.Add("title", "Choose a different title.")

					return "Done", &web.InputError{Fields: invalid}
				}

				return "Done", nil
			})),
	}))
	request := func(arguments map[string]any) map[string]any {
		return call("editor.publish", "action", arguments, map[string]any{"title": "Draft"})
	}
	client.PostJSON(methodsURL, request(nil)).AssertUnprocessable().AssertInvalid("arguments")
	client.PostJSON(methodsURL, request(map[string]any{"reject": true})).AssertOK().
		AssertJSONPath("result", nil).AssertJSONPath("errors.title", "Choose a title.").
		AssertJSONMissingPath("outcome").AssertJSONMissingPath("message").AssertJSONMissingPath("state").AssertJSONMissingPath("replacement")
	client.AssertDatabaseCount("persisted_articles", 0)
	client.PostJSON(methodsURL, request(map[string]any{"reject": false})).AssertOK().
		AssertJSONPath("result", nil).AssertJSONPath("outcome", "partialSuccess").AssertJSONMissingPath("state").AssertJSONMissingPath("replacement")
	client.AssertDatabaseCount("persisted_articles", 1)
}

func TestAFormSubmitCannotSilentlyDiscardAnActionOutcome(t *testing.T) {
	client := newPage(t, forms.NewForm("editor").Schema([]filament.Component{forms.NewTextInput("title")}).
		SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
			ctx.PartialSuccess("Published. Receipt not sent.")

			return nil
		}))
	client.PostJSON(methodsURL, call("editor", "submit", nil, map[string]any{"title": "Post"})).
		AssertStatus(http.StatusInternalServerError).AssertJSONMissingPath("submitted")
}

func TestAnActionPreservesTheStatusOfAJoinedRejection(t *testing.T) {
	for _, transaction := range []bool{false, true} {
		client := newPage(t, actions.NewAction("publish").DatabaseTransaction(transaction).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) {
				return nil, errors.Join(web.Errorf(http.StatusForbidden, "Denied"), nil)
			})))
		client.PostJSON(methodsURL, call("publish", "action", nil, nil)).AssertStatus(http.StatusForbidden)
	}
}

func TestTransactionFailuresCannotBecomeActionFeedbackOrDraftErrors(t *testing.T) {
	var invalid validation.Errors
	invalid.Add("title", "Choose a title.")
	rejection := &web.InputError{Fields: invalid}
	rollback := errors.New("rollback failed")
	for name, failure := range map[string]error{
		"halt":        errors.Join(filament.ErrHalt, rollback),
		"input":       errors.Join(rejection, rollback),
		"afterCommit": &db.AfterCommitError{Err: rejection},
	} {
		t.Run(name, func(t *testing.T) {
			client := newPage(t, forms.NewForm("editor").Schema([]filament.Component{
				forms.NewTextInput("title"),
				actions.NewAction("publish").DatabaseTransaction(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Failure("Not published.")

						return nil, failure
					})),
			}))
			response := client.PostJSON(methodsURL, call("editor.publish", "action", nil, map[string]any{"title": "Draft"})).
				AssertStatus(http.StatusInternalServerError).AssertJSONMissingPath("outcome")
			if len(response.Reported) != 1 || !errors.Is(response.Reported[0], failure) {
				t.Fatalf("got reports %v, want the transaction failure %v", response.Reported, failure)
			}
		})
	}
}

func TestAnActionCannotReportSuccessWhenAfterCommitFails(t *testing.T) {
	var invalid validation.Errors
	invalid.Add("title", "Late rejection.")
	failure := &web.InputError{Fields: invalid}
	publish := filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (string, error) {
		if err := model.Create(ctx, &persistedArticle{Title: data["title"], Owner: "editor"}); err != nil {
			return "", err
		}
		if data["title"] == "Partial" {
			ctx.PartialSuccess("Published. Email not sent.")
		}

		return "Done", db.AfterCommit(ctx, func(context.Context) error { return failure })
	})
	for _, method := range []string{"action", "applySurface"} {
		t.Run(method, func(t *testing.T) {
			action := actions.NewAction("publish").DatabaseTransaction(true).Action(publish)
			if method == "applySurface" {
				action.Schema([]filament.Component{forms.NewTextInput("title")})
			}
			client := newPage(t, forms.NewForm("editor").Schema([]filament.Component{forms.NewTextInput("title"), action}))
			for _, title := range []string{"Published", "Partial"} {
				arguments := map[string]any{"title": title}
				want := map[string]any{"result": nil, "outcome": "unknown", "message": "Check the result before continuing."}
				if method == "applySurface" {
					arguments = map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, arguments)}
					want = map[string]any{"result": want}
				}
				request := call("editor.publish", method, arguments, map[string]any{"title": "Draft"})
				response := client.PostJSON(methodsURL, request).AssertOK().AssertExactJSON(want)
				client.AssertDatabaseHas("persisted_articles", db.Values{"title": title})
				if len(response.Reported) != 1 || !errors.Is(response.Reported[0], failure) {
					t.Fatalf("got reports %v, want the after-commit failure", response.Reported)
				}
			}
		})
	}
}

func TestAPanickingActionRollsBackItsTransaction(t *testing.T) {
	client := newPage(t, actions.NewAction("publish").DatabaseTransaction(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			if err := model.Create(ctx, &persistedArticle{Title: "Published", Owner: "editor"}); err != nil {
				return nil, err
			}
			panic("publish failed")
		})))
	client.PostJSON(methodsURL, call("publish", "action", nil, nil)).AssertStatus(http.StatusInternalServerError)
	client.AssertDatabaseCount("persisted_articles", 0)
}

func TestACommittedDirectWriteReportsAnUnknownOutcomeOnlyOnLateErrors(t *testing.T) {
	for _, stage := range []string{"hook", "render", "encode"} {
		t.Run(stage, func(t *testing.T) {
			var invalid validation.Errors
			invalid.Add("title", "Late rejection.")
			late := &web.InputError{Fields: invalid}
			client := newPage(t, forms.NewForm("editor").AfterStateUpdated(func(*filament.Context) error {
				if stage == "hook" {
					return late
				}

				return nil
			}).Schema([]filament.Component{
				forms.NewTextInput("title").Label(func(ctx *filament.Context) (string, error) {
					if stage == "render" && ctx.String("title") == "Published" {
						return "", late
					}

					return "Title", nil
				}),
				actions.NewAction("publish").DatabaseTransaction(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						if err := model.Create(ctx, &persistedArticle{Title: "Published", Owner: "editor"}); err != nil {
							return nil, err
						}
						ctx.Set("title", "Published")
						if stage == "encode" {
							return make(chan int), nil
						}
						if stage == "render" {
							ctx.Success()
						}

						return "Done", nil
					})),
			}))
			response := client.PostJSON(methodsURL, call("editor.publish", "action", nil, map[string]any{"title": "Draft"}))
			client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Published"})
			response.AssertOK().AssertExactJSON(map[string]any{
				"result": nil, "outcome": "unknown", "message": "Check the result before continuing.",
			})
			if len(response.Reported) != 1 || stage != "encode" && !errors.Is(response.Reported[0], late) {
				t.Fatalf("got reports %v, want the late %s error", response.Reported, stage)
			}
		})
	}
}

func TestAReportedFailureDoesNotMarkAnActionAsTerminal(t *testing.T) {
	late := errors.New("cannot render the form")
	client := newPage(t, forms.NewForm("editor").AfterStateUpdated(func(*filament.Context) error {
		return late
	}).Schema([]filament.Component{
		forms.NewTextInput("title"),
		actions.NewAction("publish").DatabaseTransaction(true).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				ctx.Failure("Not published.")

				return nil, nil
			})),
	}))
	request := call("editor.publish", "action", nil, map[string]any{"title": "Draft"})
	request["updated"] = []string{"title"}
	response := client.PostJSON(methodsURL, request).AssertStatus(http.StatusInternalServerError).AssertJSONMissingPath("outcome")
	if len(response.Reported) != 1 || !errors.Is(response.Reported[0], late) {
		t.Fatalf("got reports %v, want the late form error", response.Reported)
	}
}

func TestCommittedActionFeedbackSurvivesLateFormErrors(t *testing.T) {
	for _, test := range []struct {
		outcome string
		nested  bool
	}{
		{"partialSuccess", false},
		{"unknown", true},
	} {
		t.Run(test.outcome, func(t *testing.T) {
			var invalid validation.Errors
			invalid.Add("title", "Late rejection.")
			late := &web.InputError{Fields: invalid}
			editor := forms.NewForm("editor").AfterStateUpdated(func(*filament.Context) error {
				return late
			}).Schema([]filament.Component{
				forms.NewTextInput("title"),
				actions.NewAction("publish").DatabaseTransaction(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						if err := model.Create(ctx, &persistedArticle{Title: "Published", Owner: "editor"}); err != nil {
							return nil, err
						}
						if test.outcome == "partialSuccess" {
							ctx.PartialSuccess("Check delivery.")
						} else {
							ctx.Unknown("Check delivery.")
						}

						return "Done", nil
					})),
			})
			var component filament.Component = editor
			request := call("editor.publish", "action", map[string]any{}, map[string]any{"title": "Draft"})
			request["updated"] = []string{"title"}
			want := map[string]any{"result": nil, "outcome": test.outcome, "message": "Check delivery."}
			if test.nested {
				component = actions.NewAction("open").Modal(schemas.NewModal().Schema([]filament.Component{editor}))
				request = call("open", "surface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)
				want = map[string]any{"result": want}
			}
			client := newPage(t, component)
			response := client.PostJSON(methodsURL, request).AssertOK().AssertExactJSON(want)
			client.AssertDatabaseCount("persisted_articles", 1)
			if len(response.Reported) != 1 || !errors.Is(response.Reported[0], late) {
				t.Fatalf("got reports %v, want the late form error", response.Reported)
			}
		})
	}
}

func TestActionRateLimitsSeparateOwningPathsButGroupRepeaterRows(t *testing.T) {
	send := actions.NewAction("send").RateLimit(rate.PerDay(2)).RateLimit(rate.PerDay(1)).
		Action(filament.NewMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))
	modal := schemas.NewModal().Schema([]filament.Component{send})
	client := newPage(t,
		forms.NewForm("billing").Schema([]filament.Component{send}).Surface("preview", modal).Surface("details", modal),
		forms.NewForm("reports").Schema([]filament.Component{send}).Surface("preview", modal),
		forms.NewForm("settings").Schema([]filament.Component{
			forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{
				forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{send}),
			}),
		}),
	)
	for _, key := range []string{"billing.send", "reports.send"} {
		request := call(key, "action", nil, nil)
		client.PostJSON(methodsURL, request).AssertOK()
		client.PostJSON(methodsURL, request).AssertStatus(http.StatusTooManyRequests)
	}
	for _, test := range []struct{ owner, surface string }{{"billing", "preview"}, {"billing", "details"}, {"reports", "preview"}} {
		request := call(test.owner, "readSurface", map[string]any{
			"surface": test.surface, "key": test.surface, "request": call("send", "action", map[string]any{}, map[string]any{}),
		}, nil)
		client.PostJSON(methodsURL, request).AssertOK()
		client.PostJSON(methodsURL, request).AssertStatus(http.StatusTooManyRequests)
	}
	state := map[string]any{"teams": []string{"a", "b"}, "teams.a.members": []string{"first", "second"}, "teams.b.members": []string{"third"}}
	client.PostJSON(methodsURL, call("settings.teams.a.members.first.send", "action", nil, state)).AssertOK()
	client.PostJSON(methodsURL, call("settings.teams.a.members.second.send", "action", nil, state)).AssertStatus(http.StatusTooManyRequests)
	client.PostJSON(methodsURL, call("settings.teams.b.members.third.send", "action", nil, state)).AssertStatus(http.StatusTooManyRequests)
}

func TestAConfirmedActionOnlyReplacesItsOwnInvocationInsideASurface(t *testing.T) {
	confirm := actions.NewAction("confirm").RequiresConfirmation(true).
		Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
			if ctx.MountArguments()["review"] == true {
				ctx.ReplaceAction("review", map[string]any{})
			}

			return false, nil
		}))
	client := newPage(t, actions.NewAction("open").Schema([]filament.Component{
		confirm, actions.NewAction("review").HiddenTrigger(true).Modal(schemas.NewModal().Heading("Review")),
	}))
	arguments := map[string]any{"review": true}
	request := call("open", "readSurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("confirm", "action", arguments, map[string]any{}),
	}, nil)
	client.PostJSON(methodsURL, request).AssertOK().AssertExactJSON(map[string]any{
		"result": map[string]any{"result": false, "replacement": map[string]any{"action": "review"}},
	})
	arguments["review"] = false
	client.PostJSON(methodsURL, request).AssertOK().AssertExactJSON(map[string]any{"result": map[string]any{"result": false}})
}

func TestAnActionValidatesTheParentDraftWithoutSavingOrSharingWrites(t *testing.T) {
	var submitted map[string]any
	executions := 0
	handler := filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		executions++
		if ctx.String("title") != "Draft" {
			t.Error("the parent draft was transformed")
		}

		return ctx.ParentData()["title"], nil
	})
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("title").Required(true).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			title, _ := value.(string)
			return strings.ToUpper(title), nil
		}).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("title", strings.TrimPrefix(ctx.String("title"), "Prefix"))

			return nil
		}),
		actions.NewAction("check").ValidateParentForm(true).Action(handler),
		actions.NewAction("edit").ValidateParentForm(true).Schema([]filament.Component{
			forms.NewTextInput("name").Label(func(ctx *filament.Context) (string, error) {
				if drafts := ctx.AncestorDrafts(); len(drafts) == 1 {
					drafts[0]["title"] = "changed"
				}
				drafts := ctx.AncestorDrafts()
				if len(drafts) != 1 {
					t.Errorf("got %d ancestor drafts, want 1", len(drafts))
					return "", nil
				}
				title, _ := drafts[0]["title"].(string)

				return title, nil
			}),
		}).Action(handler).RateLimit(rate.PerDay(1)),
	}))
	state := map[string]any{"title": "Draft"}
	arguments := map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{})}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.validateParentForm", true).
		AssertProp("page.schema.0.schema.2.props.validateParentForm", true)
	client.PostJSON(methodsURL, call("form.check", "validateParentForm", nil, state)).AssertNotFound()
	client.PostJSON(methodsURL, call("form.edit", "action", nil, state)).AssertNotFound()
	validationRequest := call("form.edit", "validateParentForm", nil, map[string]any{"title": "Prefix"})
	validationRequest["updated"] = []string{"title"}
	client.PostJSON(methodsURL, validationRequest).AssertOK().AssertJSONStructure(map[string]any{"errors": []any{"title"}}).
		AssertJSONPath("outcome", "halt").AssertJSONPath("result", nil)
	validationRequest["state"] = map[string]any{"title": "PrefixDraft"}
	client.PostJSON(methodsURL, validationRequest).AssertOK().AssertJSONPath("errors", map[string]any{}).
		AssertJSONPath("state.title", "Draft").AssertJSONPath("result", nil).AssertJSONMissingPath("outcome").AssertJSONMissingPath("submitted")
	if executions != 0 {
		t.Errorf("got %d executions before opening, want 0", executions)
	}
	client.PostJSON(methodsURL, call("form.edit", "prepareSurface", arguments, state)).AssertOK().AssertJSONPath("result.schema.0.schema.0.props.label", "Draft")
	client.PostJSON(methodsURL, call("form.edit", "applySurface", arguments, map[string]any{})).AssertOK().AssertJSONStructure(map[string]any{"errors": []any{"title"}}).
		AssertJSONPath("result.outcome", "halt").AssertJSONPath("result.result", nil).AssertJSONMissingPath("outcome")
	client.PostJSON(methodsURL, call("form.check", "action", map[string]any{}, map[string]any{})).AssertOK().AssertJSONStructure(map[string]any{"errors": []any{"title"}}).
		AssertJSONPath("outcome", "halt").AssertJSONPath("result", nil)
	client.PostJSON(methodsURL, call("form.edit", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.result", "DRAFT").AssertJSONPath("errors", map[string]any{})
	client.PostJSON(methodsURL, call("form.check", "action", map[string]any{}, state)).AssertOK().AssertJSONPath("result", "DRAFT").AssertJSONPath("errors", map[string]any{})
	if submitted != nil {
		t.Error("the parent submitted")
	}
}

func TestNestedActionsReadEarlierSurfaceOwnersDraftsOutermostFirst(t *testing.T) {
	inspect := actions.NewAction("inspect").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) ([]map[string]any, error) {
		return ctx.AncestorDrafts(), nil
	}))
	owner := forms.NewForm("owner").Schema([]filament.Component{forms.NewTextInput("name")}).
		Surface("edit", schemas.NewModal().Schema([]filament.Component{forms.NewForm("editor").Schema([]filament.Component{inspect})}))
	client := newPage(t, forms.NewForm("outer").Schema([]filament.Component{
		forms.NewTextInput("title"),
		actions.NewAction("open").Modal(schemas.NewModal().Schema([]filament.Component{owner})),
	}))
	edit := call("owner", "surface", map[string]any{"surface": "edit", "key": "edit", "request": call("editor.inspect", "action", map[string]any{}, map[string]any{})}, map[string]any{"name": "Inner"})
	client.PostJSON(methodsURL, call("outer.open", "surface", map[string]any{"surface": "modal", "key": "modal", "request": edit}, map[string]any{"title": "Outer"})).
		AssertOK().AssertJSONPath("result.result.result", []any{map[string]any{"title": "Outer"}, map[string]any{"name": "Inner"}})
}

func TestParentValidationRunsPendingAncestorHooksOnceAndResolvesTheActionAgain(t *testing.T) {
	var events []string
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewSection("Address").Schema([]filament.Component{
			forms.NewTextInput("country").AfterStateUpdated(func(*filament.Context) error {
				events = append(events, "field")

				return nil
			}),
			forms.NewTextInput("city").Required(true),
			schemas.NewSection("Actions").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				city := ctx.String("city")
				if city == "Unavailable" {
					return nil, nil
				}

				return []filament.Component{actions.NewAction("review").RequiresConfirmation(true).ValidateParentForm(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						events = append(events, "review "+city)
						ctx.Set("city", "Reviewed")

						return ctx.ParentData()["city"], nil
					}))}, nil
			}).AfterStateUpdated(func(*filament.Context) error {
				events = append(events, "actions")

				return nil
			}),
		}).AfterStateUpdated(func(ctx *filament.Context) error {
			events = append(events, "address")
			ctx.Set("city", strings.TrimPrefix(ctx.String("city"), "Old"))

			return nil
		}),
	}))
	state := map[string]any{"country": "France", "city": "Old"}
	request := call("form.review", "action", nil, state)
	request["updated"] = []string{"country"}
	for _, method := range []string{"validateParentForm", "action"} {
		events = nil
		request["method"] = method
		state["city"] = "Old"
		client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("outcome", "halt").AssertJSONStructure(map[string]any{"errors": []any{"city"}})
		assertJSONEqual(t, events, []string{"field", "address"})
		state["city"] = "OldUnavailable"
		client.PostJSON(methodsURL, request).AssertNotFound()
	}
	events = nil
	state["city"] = "OldParis"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", "Paris").AssertJSONPath("state.city", "Reviewed")
	assertJSONEqual(t, events, []string{"field", "address", "review Paris", "actions"})
}

func TestParentValidationRestoresNewlyProtectedValuesBeforeResolvingTheAction(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("status").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("status", "locked")

			return nil
		}),
		forms.NewTextInput("owner").Default("Original").Disabled(filament.State("status").Is("locked")).SubmittedWhenDisabled(true),
		schemas.NewSection("Actions").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			owner := ctx.String("owner")

			return []filament.Component{actions.NewAction("review").ValidateParentForm(true).
				Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) ([]any, error) {
					return []any{owner, ctx.String("owner"), ctx.ParentData()["owner"]}, nil
				}))}, nil
		}),
	}))
	request := call("form.review", "action", nil, map[string]any{"status": "pending", "owner": "Edited"})
	request["updated"] = []string{"status"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", []any{"Original", "Original", "Original"})
}

func TestGroupedActionsReadTheGroupSubjectAndEnclosingState(t *testing.T) {
	client := newPage(t, forms.NewForm("settings").Schema([]filament.Component{
		schemas.NewSection("Details").StatePath("details").Schema([]filament.Component{
			forms.NewTextInput("title"),
			actions.NewActionGroup("tools").Subject(filament.NewMapSubject(map[string]any{"name": "Team"})).Actions([]filament.Component{
				actions.NewAction("review").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) ([]any, error) {
					subject, err := ctx.Subject[map[string]any]()
					if err != nil || subject == nil {
						return nil, err
					}

					return []any{(*subject)["name"], ctx.String("title")}, nil
				})),
			}),
		}),
	}))
	state := map[string]any{"details.title": "Draft"}
	client.PostJSON(methodsURL, call("settings.tools.review", "action", nil, state)).AssertOK().AssertJSONPath("result", []any{"Team", "Draft"})
}

func TestActionsResolveDependentDefaultsWhenTheyChangeASelectMode(t *testing.T) {
	subject := filament.NewMapSubject(map[string]any{"multiple": false})
	expand := filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		ctx.Set("mode", "many")

		return ctx.Get("choice"), nil
	})
	form := forms.NewForm("settings").Subject(subject).Schema([]filament.Component{
		forms.NewTextInput("mode").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("mode", "one")

			return nil
		}),
		schemas.NewSection("Options").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") == "none" {
				return nil, nil
			}

			return []filament.Component{
				forms.NewSelect("choice").Options([]forms.SelectOption{forms.NewSelectOption("a", "A")}).
					Default("a").Multiple(func(ctx *filament.Context) (bool, error) {
					settings, err := ctx.Subject[map[string]any]()
					if err != nil || settings == nil {
						return false, err
					}

					return ctx.String("mode") == "many" || (*settings)["multiple"] == true, nil
				}).AfterStateUpdated(func(*filament.Context) error {
					t.Error("changing the select mode triggered a state hook")

					return nil
				}),
			}, nil
		}),
		schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			choices, _ := ctx.Get("choice").([]any)
			if len(choices) != 1 || choices[0] != "a" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("company").Required(true).Default("Acme")}, nil
		}),
		actions.NewAction("direct").Action(expand),
		actions.NewAction("editor").Schema([]filament.Component{}).Action(expand),
		actions.NewAction("expand").ValidateParentForm(true).Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("mode", "many")

			return ctx.ParentData()["choice"], nil
		})),
		actions.NewAction("replace").ValidateParentForm(true).Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return ctx.ParentData()["choice"], ctx.ReplaceSubject(&map[string]any{"multiple": true})
		})),
	})
	pending := call("settings.expand", "action", nil, map[string]any{"mode": "none"})
	pending["updated"] = []string{"mode"}
	state := map[string]any{"mode": "one", "choice": "a"}
	for name, request := range map[string]map[string]any{
		"pending hook":        pending,
		"direct action":       call("settings.direct", "action", nil, state),
		"validating action":   call("settings.expand", "action", nil, state),
		"subject replacement": call("settings.replace", "action", nil, state),
	} {
		t.Run(name, func(t *testing.T) {
			newPage(t, form).PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", "a").
				AssertJSONPath("state.choice", []string{"a"}).AssertJSONPath("state.company", "Acme")
		})
	}
	arguments := map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{})}
	newPage(t, form).PostJSON(methodsURL, call("settings.editor", "applySurface", arguments, state)).AssertOK().
		AssertJSONPath("result.result", "a").AssertJSONPath("state.choice", []string{"a"}).AssertJSONPath("state.company", "Acme")
}

func TestAnActionKeepsEverySelectionWhenALaterFieldRestoresMultipleMode(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode"),
		forms.NewSelect("choices").Multiple(func(ctx *filament.Context) (bool, error) {
			_, multiple := ctx.Get("group").([]any)

			return ctx.String("mode") == "initial" || multiple, nil
		}),
		forms.NewSelect("group").Multiple(filament.State("mode").Is("expanded")),
		actions.NewAction("expand").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("mode", "expanded")

			return nil, nil
		})),
	}))
	state := map[string]any{"mode": "initial", "choices": []string{"a", "b"}, "group": "first"}
	client.PostJSON(methodsURL, call("form.expand", "action", nil, state)).AssertOK().
		AssertJSONPath("state.group", []string{"first"}).AssertJSONMissingPath("state.choices")
}

func TestAnActionCannotChangeItsParentValidationRequirementDuringPendingHooks(t *testing.T) {
	toggle := func(ctx *filament.Context) error {
		ctx.Set("validate", strconv.FormatBool(ctx.String("validate") != "true"))

		return nil
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("validate"),
		forms.NewTextInput("field").AfterStateUpdated(toggle),
		schemas.NewSection("Details").Schema([]filament.Component{forms.NewTextInput("nested")}).AfterStateUpdated(toggle),
		actions.NewActionGroup("tools").Actions(func(ctx *filament.Context) ([]filament.Component, error) {
			return []filament.Component{actions.NewAction("review").ValidateParentForm(ctx.String("validate") == "true").
				Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) {
					t.Error("replacement action executed")

					return true, nil
				}))}, nil
		}),
	}))
	for _, test := range []struct{ path, validate string }{{"field", "true"}, {"field", "false"}, {"nested", "true"}} {
		request := call("form.tools.review", "action", nil, map[string]any{"validate": test.validate, test.path: "changed"})
		request["updated"] = []string{test.path}
		client.PostJSON(methodsURL, request).AssertNotFound()
	}
}

func TestAnActionFormReplacesItsBindingsAndDecodesOnlyTransformedInput(t *testing.T) {
	type input struct {
		Name string `json:"name"`
	}
	handler := filament.NewWriteMethod(func(ctx *filament.Context, data input) (string, error) {
		title, _ := ctx.MountArguments()["name"].(string)
		ctx.Set("name", data.Name+"/"+title)

		return ctx.String("name"), nil
	})
	modal := schemas.NewModal().Lazy(false)
	editor := actions.NewAction("edit").Action(handler).Schema([]filament.Component{forms.NewTextInput("old")}).
		FillForm(map[string]any{"old": "old"}).FillForm(map[string]any(nil)).
		Schema([]filament.Component{forms.NewTextInput("name").Required(true).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			name, _ := value.(string)
			return strings.ToUpper(name), nil
		})}).RequiresConfirmation(true).RequiresConfirmation(false).Modal(modal)
	link := actions.NewAction("view").Modal(modal).Action(handler).Close().Submit().URL("/admin").IconButton().Link()
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("name"), editor, link}))
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.surfaces.modal.content.fill").
		AssertProp("page.schema.0.schema.2.surfaces.modal.action", true).AssertProp("page.schema.0.schema.2.props.trigger", "link").AssertPropMissing("page.schema.0.schema.2.props.submit")
	arguments := map[string]any{"surface": "modal", "key": "modal", "mount": map[string]any{"name": "mount"}, "request": call("form", "submit", map[string]any{"name": "argument"}, map[string]any{"name": "draft"})}
	client.PostJSON(methodsURL, call("form.edit", "applySurface", arguments, map[string]any{"name": "owner"})).AssertOK().AssertJSONPath("result.result", "DRAFT/mount").AssertJSONPath("result.submitted.state.name", "draft").AssertJSONPath("state.name", "DRAFT/mount")
}

func TestAnActionFillsItsFormFromTheOpeningOwnerThroughFieldConversions(t *testing.T) {
	calls := 0
	editor := actions.NewAction("edit").FillForm(map[string]any{"old": "unused"}).
		FillForm(func(ctx *filament.Context) (map[string]any, error) {
			calls++
			suffix, _ := ctx.MountArguments()["suffix"].(string)

			return map[string]any{"name": ctx.String("title") + suffix}, nil
		}).
		Schema([]filament.Component{forms.NewTextInput("name").FillUsing(func(_ *filament.Context, value any) (any, error) {
			name, _ := value.(string)
			return strings.ToUpper(name), nil
		})}).
		Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))
	client := newPage(t, forms.NewForm("settings").Schema([]filament.Component{forms.NewTextInput("title"), editor}))
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.surfaces.modal.content").AssertProp("page.schema.0.schema.1.props.action", nil)
	if calls != 0 {
		t.Errorf("got %d fill calls before opening, want 0", calls)
	}
	arguments := map[string]any{"surface": "modal", "mount": map[string]any{"suffix": "!"}}
	client.PostJSON(methodsURL, call("settings.edit", "prepareSurface", arguments, map[string]any{"title": "draft"})).AssertOK().
		AssertJSONMissingPath("result.fill").AssertJSONPath("result.schema.0.props.state.name", "DRAFT!")
	if calls != 1 {
		t.Errorf("got %d fill calls after opening, want 1", calls)
	}
}

func TestFormOwnedSurfacesSeparateMatchingFormKeysAndRollBackRejectedHandoffs(t *testing.T) {
	type input struct {
		Name string `json:"name"`
	}
	type profile struct{ Name string }
	draft := forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("name").Required(true)})
	editor := forms.NewForm("form").FillUsing(func(ctx *filament.Context) (any, error) {
		if ctx.SubjectType() != nil || ctx.Request() == nil {
			t.Error("editor inherited a subject or lost the request")
		}

		return ctx.MountArguments(), nil
	}).Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		SubmitResultUsing(func(ctx *filament.Context, data input) (string, error) {
			ctx.Set("name", "mutated")
			return strings.ToUpper(data.Name), nil
		})
	modal := schemas.NewModal().Heading(func(ctx *filament.Context) (string, error) {
		record, err := ctx.Subject[profile]()
		if err != nil || record == nil {
			return "", err
		}

		return record.Name + "/" + ctx.String("name"), nil
	}).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		if ctx.MountArguments()["draft"] == true {
			return []filament.Component{draft}, nil
		}

		return []filament.Component{editor}, nil
	}).ApplyUsing("form", func(ctx *filament.Context, data input, result any) (any, error) {
		ctx.Set("name", result)
		if err := ctx.ReplaceSubject(&profile{Name: data.Name}); err != nil {
			return nil, err
		}
		switch data.Name {
		case "halt":
			return nil, filament.ErrHalt
		case "cancel":
			return nil, filament.ErrCancel
		case "reject":
			var invalid validation.Errors
			invalid.Add("name", "Rejected")

			return nil, &web.InputError{Fields: invalid}
		}

		return result, nil
	})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[profile]().ResolveUsing(func(*filament.Context) (*profile, error) { return &profile{Name: "owner"}, nil })).
		Surface("editor", modal).Schema([]filament.Component{forms.NewTextInput("name").Default("initial")}))
	state := map[string]any{"name": "draft"}
	arguments := map[string]any{"surface": "editor", "key": "editor", "mount": map[string]any{"name": "mounted"}}
	client.PostJSON(methodsURL, call("form", "prepareSurface", arguments, state)).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "mounted")
	arguments["mount"] = map[string]any{"draft": true}
	for _, outcome := range []string{"halt", "cancel"} {
		arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{"name": outcome})
		client.PostJSON(methodsURL, call("form", "applySurface", arguments, state)).AssertOK().
			AssertJSONPath("result", map[string]any{"result": nil, "outcome": outcome}).
			AssertJSONMissingPath("state").AssertJSONPath("surfaces.editor.props.heading", "owner/draft")
	}
	arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{"name": "reject"})
	client.PostJSON(methodsURL, call("form", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.errors.name", "Rejected").AssertJSONMissingPath("state").AssertJSONPath("surfaces.editor.props.heading", "owner/draft")
	delete(arguments, "mount")
	client.PostJSON(methodsURL, call("form", "applySurface", arguments, state)).AssertOK().
		AssertExactJSON(map[string]any{"result": map[string]any{"result": nil, "savedWithoutReload": true}})
	arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{"name": "saved"})
	client.PostJSON(methodsURL, call("form", "applySurface", arguments, state)).AssertOK().AssertJSONPath("state.name", "SAVED").AssertJSONPath("result.submitted.state.name", "saved").AssertJSONPath("surfaces.editor.props.heading", "saved/SAVED")
}

func TestARejectedHandoffKeepsTheEditorDraftAndRollsBackTheOwnerAtEitherMaxItemsForProcessing(t *testing.T) {
	for _, test := range []struct {
		name   string
		limit  int
		shared bool
	}{{"form", 1, false}, {"shared repeater", 2, true}} {
		t.Run(test.name, func(t *testing.T) {
			fields := []filament.Component{forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")})}
			if test.shared {
				fields = append(fields, forms.NewRepeater("members").DefaultItems(0).Key("roles").MaxItemsForProcessing(1).Schema([]filament.Component{forms.NewTextInput("role")}))
			}
			invite := actions.NewAction("invite").Schema([]filament.Component{
				forms.NewTextInput("name").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("slug", strings.ToLower(ctx.String("name")))

					return nil
				}),
				forms.NewTextInput("slug"), forms.NewTextInput("guest"),
			}).Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]any) (bool, error) {
				members := map[string]any{"first": map[string]any{"name": data["slug"]}}
				if data["guest"] != nil {
					members["second"] = map[string]any{"name": data["guest"]}
				}
				ctx.Set("members", members)
				ctx.ReplaceAction("review", nil)

				return true, nil
			}))
			client := newPage(t, forms.NewForm("settings").MaxItemsForProcessing(test.limit).Schema(append(fields, invite)))
			state := map[string]any{"name": "Grace", "slug": "", "guest": "Ada"}
			child := call("form", "submit", map[string]any{}, state)
			child["updated"] = []string{"name"}
			request := call("settings.invite", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": child}, map[string]any{"members": []string{}})
			client.PostJSON(methodsURL, request).AssertOK().AssertJSONMissingPath("state.members").AssertJSONMissingPath("result.submitted").
				AssertJSONMissingPath("result.completion").AssertJSONMissingPath("result.replacement").
				AssertJSONPath("result.formErrors.0", "The change exceeds the form item limit.").AssertJSONPath("result.state.slug", "grace")
			state["slug"], state["guest"] = "grace", ""
			child["updated"] = []string{"guest"}
			client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.completion.close", true).AssertJSONPath("state.members", []string{"first"}).
				AssertJSONPath("result.replacement", map[string]any{"action": "review"})
		})
	}
}

func TestOnlyCompletedActionFormWritesReportASaveWhenEncodingFails(t *testing.T) {
	writes := 0
	rename := actions.NewAction("rename").Schema([]filament.Component{forms.NewTextInput("title")}).
		Action(filament.NewWriteMethod(func(_ *filament.Context, data map[string]string) (any, error) {
			if data["title"] == "Taken" {
				var invalid validation.Errors
				invalid.Add("title", "Unavailable")

				return nil, &web.InputError{Fields: invalid}
			}
			writes++

			return make(chan int), nil
		}))
	client := newPage(t, forms.NewForm("owner").Schema([]filament.Component{rename}))
	state := map[string]any{"title": "Taken"}
	request := call("owner.rename", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state)}, nil)
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.errors.title", "Unavailable").AssertJSONMissingPath("result.savedWithoutReload")
	state["title"] = "New"
	response := client.PostJSON(methodsURL, request).AssertOK().AssertExactJSON(map[string]any{"result": map[string]any{"result": nil, "savedWithoutReload": true}})
	if writes != 1 || len(response.Reported) != 1 {
		t.Fatalf("got %d writes and %d reports, want one each", writes, len(response.Reported))
	}
}

func TestNestedSavesSurviveHandoffAndEncodingFailuresWithoutReturningDrafts(t *testing.T) {
	for _, stage := range []string{"handoff", "validation", "halt", "cancel", "item limit", "encode"} {
		t.Run(stage, func(t *testing.T) {
			saves := 0
			editor := forms.NewForm("editor").SubmitUsing(func(*filament.Context, struct{}) error {
				saves++

				return nil
			})
			modal := schemas.NewModal().Schema([]filament.Component{editor}).ApplyUsing("editor", func(ctx *filament.Context, _ struct{}, _ any) (any, error) {
				ctx.Set("name", "Private")
				switch stage {
				case "handoff":
					return nil, web.Errorf(http.StatusForbidden, "Denied")
				case "validation":
					var invalid validation.Errors
					invalid.Add("name", "Rejected")

					return nil, &web.InputError{Fields: invalid}
				case "halt":
					return nil, filament.ErrHalt
				case "cancel":
					return nil, filament.ErrCancel
				case "item limit":
					ctx.Set("members", []any{map[string]any{}, map[string]any{}})

					return nil, nil
				}

				return make(chan int), nil
			})
			owner := forms.NewForm("owner").MaxItemsForProcessing(1).Schema([]filament.Component{forms.NewTextInput("name"), forms.NewRepeater("members").DefaultItems(0)}).Surface("edit", modal)
			client := newPage(t, actions.NewAction("open").Modal(schemas.NewModal().Schema([]filament.Component{owner})))
			apply := call("owner", "applySurface", map[string]any{"surface": "edit", "key": "edit", "request": call("editor", "submit", map[string]any{}, map[string]any{})}, map[string]any{})
			response := client.PostJSON(methodsURL, call("open", "surface", map[string]any{"surface": "modal", "key": "modal", "request": apply}, nil)).AssertOK().
				AssertExactJSON(map[string]any{"result": map[string]any{"result": map[string]any{"result": nil, "savedWithoutReload": true}}})
			if saves != 1 || len(response.Reported) != 1 {
				t.Fatalf("got %d saves and %d reports, want one each", saves, len(response.Reported))
			}
		})
	}
}

func TestMountedSurfacesRejectDirectFormsAtStartupAndWhenResolvingDynamicSchemas(t *testing.T) {
	const want = "only page forms can use SubmitDirectly"
	body := []filament.Component{schemas.NewSection("Invitation").Schema(filament.NewSchema(
		forms.NewForm("invitation").SubmitDirectly(true),
	))}
	open := actions.NewAction("open").Modal(schemas.NewModal().Schema(body))
	panel := filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(open)))
	if err := startupError(panel); err == nil || !strings.Contains(err.Error(), want) {
		t.Fatalf("got %v, want error containing %q", err, want)
	}

	modal := schemas.NewModal().Schema(func(*filament.Context) ([]filament.Component, error) {
		return body, nil
	})
	client := newPage(t, actions.NewAction("open").Modal(modal))
	client.Get(editPage).AssertOK()
	response := client.PostJSON(methodsURL, call("open", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertInternalServerError()
	if len(response.Reported) != 1 || !strings.Contains(response.Reported[0].Error(), want) {
		t.Errorf("got %v, want error containing %q", response.Reported, want)
	}
}

func TestOnlyThePrimaryFormClosesAModalWithAHandoff(t *testing.T) {
	body := []filament.Component{forms.NewForm("editor"), forms.NewForm("secondary")}
	client := newPage(t,
		actions.NewAction("edit").Modal(schemas.NewModal().Schema(body).ApplyUsing("editor", func(*filament.Context, struct{}, any) (bool, error) { return true, nil })),
		actions.NewAction("plain").Modal(schemas.NewModal().Schema(body)),
	)
	arguments := map[string]any{"surface": "modal", "key": "modal", "request": call("secondary", "submit", map[string]any{}, map[string]any{})}
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.completion.close", false).AssertJSONPath("result.result", nil)
	client.PostJSON(methodsURL, call("plain", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.completion.close", true)
	arguments["request"] = call("editor", "submit", map[string]any{}, map[string]any{})
	client.PostJSON(methodsURL, call("edit", "applySurface", arguments, nil)).AssertOK().AssertJSONPath("result.completion.close", true).AssertJSONPath("result.result", true)
}

func TestReadingAndDisabledOwnersCannotTunnelNestedWrites(t *testing.T) {
	modal := schemas.NewModal().Schema([]filament.Component{forms.NewForm("child").Schema([]filament.Component{actions.NewAction("write").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { t.Error("unexpected write"); return false, nil }))})})
	client := newPage(t, forms.NewForm("parent").Schema([]filament.Component{
		forms.NewTextInput("field").Surface("details", modal), actions.NewAction("locked").Disabled(true).Surface("details", modal),
	}))
	arguments := map[string]any{"surface": "details", "key": "details", "request": call("child.write", "action", map[string]any{}, map[string]any{})}
	client.PostJSON(methodsURL, call("parent.field", "readSurface", arguments, nil)).AssertForbidden()
	client.PostJSON(methodsURL, call("parent.locked", "surface", arguments, nil)).AssertForbidden()
	client.PostJSON(methodsURL, call("parent.field", "applySurface", arguments, nil)).AssertForbidden()
	arguments["request"] = call("child", "submit", map[string]any{}, map[string]any{})
	client.PostJSON(methodsURL, call("parent.field", "readSurface", arguments, nil)).AssertForbidden()
	arguments["request"] = map[string]any{"component": "child", "method": "submit", "arguments": map[string]any{}, "state": nil}
	client.PostJSON(methodsURL, call("parent.field", "surface", arguments, nil)).AssertStatus(http.StatusUnprocessableEntity)
}

func TestAnActionBelongsToTheFormWithTheLongestMatchingPrefix(t *testing.T) {
	client := newPage(t, forms.NewForm("settings"), forms.NewForm("settings.profile").Schema([]filament.Component{
		forms.NewTextInput("name"),
		actions.NewAction("preview").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			return ctx.String("name"), nil
		})),
	}))
	client.PostJSON(methodsURL, call("settings.profile.preview", "action", nil, map[string]any{"name": "Ada"})).AssertOK().AssertJSONPath("result", "Ada")
}

func TestModalAndActionTargetKeysCannotBeEmpty(t *testing.T) {
	for name, configure := range map[string]func(){
		"modal":       func() { schemas.NewModal().Key("") },
		"action form": func() { actions.NewAction("review").ParentForm("") },
		"group form":  func() { actions.NewActionGroup("tools").ParentForm("") },
		"success":     func() { actions.NewAction("delete").CancelParentActions("") },
		"dismissal":   func() { actions.NewAction("delete").CancelParentActionsOnClose("") },
		"replacement": func() { new(filament.Context).ReplaceAction("", nil) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Error("an empty key was accepted")
				}
			}()
			configure()
		})
	}
}

func TestOnlyDialogActionsCanOmitTheirTriggerWithoutHidingTheDialog(t *testing.T) {
	client := newPage(t,
		actions.NewAction("review").HiddenTrigger(true).Schema([]filament.Component{schemas.NewText("Preview")}),
		actions.NewAction("confirm").RequiresConfirmation(true).HiddenTrigger(true).HiddenTrigger(false),
		actions.NewAction("visit").HiddenTrigger(true).URL("/admin"),
		actions.NewAction("hidden").Modal(schemas.NewModal().Heading("Hidden")).Hidden(true),
	)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.hiddenTrigger", true).
		AssertProp("page.schema.0.surfaces.modal.key", "modal").AssertPropMissing("page.schema.1.props.hiddenTrigger").
		AssertPropMissing("page.schema.2.props.hiddenTrigger").AssertProp("page.schema.3.hidden", true)
	client.PostJSON(methodsURL, call("review", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.props.content", "Preview")
	client.PostJSON(methodsURL, call("hidden", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertNotFound()
}

func TestModalCallbacksCustomizeTheCurrentDialogOnceInDeclarationOrder(t *testing.T) {
	calls := 0
	leave := actions.NewAction("leave").URL("/home").RequiresConfirmation(true).
		Modal(func(modal *schemas.Modal) *schemas.Modal {
			calls++
			return modal.Heading("Leave?").Width(filament.WidthLarge)
		}).
		Modal(func(modal *schemas.Modal) {
			calls++
			modal.Heading("Leave the editor?").SubmitActionLabel("Leave")
		})
	if calls != 2 {
		t.Fatalf("got %d callbacks during configuration, want 2", calls)
	}

	client := newPage(t, leave,
		actions.NewAction("replace").URL("/next").RequiresConfirmation(false).
			Modal(schemas.NewModal().Width(filament.WidthSmall)).
			Modal(func(*schemas.Modal) *schemas.Modal { return schemas.NewModal().Heading("Next?") }).
			Modal(func(modal *schemas.Modal) *schemas.Modal {
				modal.Description("Continue to the next page.")
				return nil
			}),
		actions.NewAction("clear").URL("/view").RequiresConfirmation(true).
			Modal(schemas.NewModal().Heading("View?")).WithoutModal(),
	)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.requiresConfirmation", true).
		AssertProp("page.schema.0.surfaces.modal.props.heading", "Leave the editor?").
		AssertProp("page.schema.0.surfaces.modal.props.width", "lg").
		AssertProp("page.schema.0.surfaces.modal.props.submitActionLabel", "Leave").
		AssertProp("page.schema.0.surfaces.modal.content.schema.0.schema.1.props.submit", true).
		AssertProp("page.schema.1.props.requiresConfirmation", false).
		AssertProp("page.schema.1.surfaces.modal.props.heading", "Next?").
		AssertProp("page.schema.1.surfaces.modal.props.description", "Continue to the next page.").
		AssertPropMissing("page.schema.1.surfaces.modal.props.width").
		AssertProp("page.schema.2.props.url", "/view").AssertProp("page.schema.2.props.requiresConfirmation", true).
		AssertProp("page.schema.2.surfaces.modal.props.heading", "Clear").
		AssertProp("page.schema.2.surfaces.modal.props.description", "Are you sure you would like to do this?").
		AssertProp("page.schema.2.surfaces.modal.props.submitActionLabel", "Confirm").
		AssertProp("page.schema.2.surfaces.modal.props.cancelActionLabel", "Cancel")
	if calls != 2 {
		t.Errorf("got %d callbacks after rendering, want 2", calls)
	}
}

func TestConfirmationIsIndependentOfModalSettingsAndCannotBypassRequiredInput(t *testing.T) {
	modal := schemas.NewModal().Heading("Custom").Schema(filament.NewSchema().Columns(2)).Lazy(false)
	unused := func(*filament.Context) (bool, error) { panic("unused confirmation ran") }
	client := newPage(t, schemas.NewSection("Tools").Key("tools").Schema([]filament.Component{
		actions.NewAction("open").URL("/admin").Modal(modal).Modal(func(modal *schemas.Modal) *schemas.Modal { return modal.Heading("Open?") }).RequiresConfirmation(false).
			CancelParentActions(true).CancelParentActions(false).CancelParentActionsOnClose("editor").CancelParentActionsOnClose(false),
		actions.NewAction("leave").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })).
			RequiresConfirmation(true).Modal(func(modal *schemas.Modal) { modal.Heading("Old") }).Modal(modal).
			CancelParentActions(true).CancelParentActionsOnClose("editor"),
		actions.NewAction("edit").Schema(filament.NewSchema(forms.NewTextInput("title")).Columns(3)).Modal(modal).RequiresConfirmation(unused).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })),
		actions.NewAction("help").RequiresConfirmation(unused).Modal(schemas.NewModal().Lazy(false)).Schema([]filament.Component{schemas.NewText("Details")}),
		actions.NewAction("next").URL("/next").RequiresConfirmation(unused).Modal(schemas.NewModal().Schema([]filament.Component{schemas.NewText("Details")})),
		actions.NewAction("direct").URL("/home").RequiresConfirmation(false),
	}))
	const root = "page.schema.0.schema."
	client.Get(editPage).AssertOK().AssertProp(root+"0.props.url", "/admin").
		AssertProp(root+"0.props.requiresConfirmation", false).AssertProp(root+"0.surfaces.modal.props.heading", "Open?").
		AssertPropMissing(root+"0.props.cancelParentActions").AssertPropMissing(root+"0.props.cancelParentActionsOnClose").
		AssertProp(root+"1.surfaces.modal.props.heading", "Custom").AssertProp(root+"1.props.actionName", "leave").AssertProp(root+"1.props.requiresConfirmation", true).
		AssertProp(root+"1.props.cancelParentActions", true).AssertProp(root+"1.props.cancelParentActionsOnClose", "editor").
		AssertProp(root+"2.props.actionName", "edit").AssertProp(root+"2.surfaces.modal.applyForm", "form").AssertPropMissing(root+"2.props.requiresConfirmation").
		AssertPropMissing(root+"2.surfaces.modal.content.schemaLayout").AssertProp(root+"2.surfaces.modal.content.schema.0.schemaLayout.columns.lg", 3).
		AssertProp(root+"3.surfaces.modal.content.schema.0.type", "text").AssertProp(root+"3.surfaces.modal.applyForm", nil).AssertPropMissing(root + "3.props.requiresConfirmation").
		AssertPropMissing(root + "4.props.requiresConfirmation").AssertPropMissing(root + "5.props.surface").AssertPropMissing(root + "5.props.actionName")
}

func TestConditionalConfirmationAndModalSettingsUseTheOpeningScope(t *testing.T) {
	client := newPage(t, forms.NewForm("settings").Schema([]filament.Component{
		forms.NewTextInput("title").Default("Draft"),
		actions.NewAction("leave").URL("/home").RequiresConfirmation(filament.State("title").Is("Draft")).
			Modal(schemas.NewModal().
				Description(func(ctx *filament.Context) (string, error) { return ctx.String("title"), nil }).
				SlideOver(true).SubmitActionLabel("Leave").CancelActionLabel("Stay").
				CancelAction(false).
				ExtraFooterActions(actions.NewAction("preview").URL("/preview")).
				SubmitAction(func(action *actions.Action) *actions.Action { return action.Link() })),
		actions.NewAction("save").Submit().RequiresConfirmation(func(ctx *filament.Context) (bool, error) { return ctx.String("title") != "Draft", nil }),
	}))
	const action = "page.schema.0.schema.1."
	const modal = action + "surfaces.modal."
	client.Get(editPage).AssertOK().AssertProp(action+"props.requiresConfirmation", true).AssertProp(action+"expressions.requiresConfirmation.eq.0.state", "title").
		AssertProp(modal+"props.description", "Draft").AssertProp(modal+"props.slideOver", true).
		AssertProp(modal+"props.submitActionLabel", "Leave").AssertProp(modal+"props.cancelActionLabel", "Stay").
		AssertProp(modal+"content.schema.0.schema.0.key", "footer.preview").AssertProp(modal+"content.schema.0.schema.1.props.trigger", "link").
		AssertProp("page.schema.0.schema.2.props.requiresConfirmation", false)
}

func TestOnlyUsedDefaultFooterActionsAreCustomizedAndKeepTheirKeys(t *testing.T) {
	unused := func(*actions.Action) *actions.Action { t.Error("unused customizer ran"); return nil }
	client := newPage(t,
		actions.NewAction("save").Submit().Modal(schemas.NewModal().
			CancelAction(unused).CancelAction(false).SubmitActionLabel("Save").
			SubmitAction(func(action *actions.Action) *actions.Action { action.Key("changed").Label("Publish"); return nil })),
		actions.NewAction("help").Modal(schemas.NewModal().Heading("").SubmitAction(unused).CancelAction(unused).CancelAction(true)),
		actions.NewAction("leave").URL("/admin").Modal(schemas.NewModal().
			FooterActions([]filament.Component{actions.NewAction("done").Close()}).
			CancelAction(unused).SubmitAction(unused).ExtraFooterActions(actions.NewAction("done"))),
		actions.NewAction("review").Submit().Modal(schemas.NewModal().SubmitAction(false).
			CancelAction(unused).CancelAction((func(*actions.Action) *actions.Action)(nil))),
	)
	const footer = ".surfaces.modal.content.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0"+footer+"0.key", "footer.submit").AssertProp("page.schema.0"+footer+"0.props.submit", true).
		AssertProp("page.schema.0"+footer+"0.props.label", "Publish").AssertPropMissing("page.schema.0"+footer+"0.props.modalLabel").
		AssertProp("page.schema.1"+footer+"0.key", "footer.cancel").AssertProp("page.schema.1"+footer+"0.props.modalLabel", "cancel").
		AssertProp("page.schema.1"+footer+"0.props.label", "Close").AssertProp("page.schema.1.surfaces.modal.props.cancelActionLabel", "Close").
		AssertProp("page.schema.1.surfaces.modal.props.heading", "").AssertPropMissing("page.schema.1"+footer+"1").
		AssertProp("page.schema.2"+footer+"0.key", "footer.done").AssertPropMissing("page.schema.2"+footer+"1").
		AssertProp("page.schema.3"+footer+"0.props.modalLabel", "cancel").AssertPropMissing("page.schema.3" + footer + "1")
}

func TestModalFooterActionsUseTheChosenLocalFormWithoutChangingSharedSchemas(t *testing.T) {
	editor := forms.NewForm("editor").Schema([]filament.Component{forms.NewTextInput("title").Required(true)})
	other := forms.NewForm("other").Schema([]filament.Component{forms.NewTextInput("title").Default("Other").Required(true)}).
		SubmitAction(func(action *actions.Action) *actions.Action { return action.Link() })
	group := actions.NewActionGroup("tools").ParentForm(false).ParentForm("details.other").
		Disabled(filament.State("title").Is("Locked")).Hidden(filament.State("title").Is("Hidden")).
		Actions(func(ctx *filament.Context) ([]filament.Component, error) {
			return []filament.Component{
				actions.NewAction("review").Label(ctx.String("title")).RequiresConfirmation(true).ValidateParentForm(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.ReplaceAction("preview", nil)
						ctx.Set("title", "Reviewed")

						return ctx.ParentData()["title"], nil
					})),
				actions.NewAction("preview").HiddenTrigger(true).Modal(schemas.NewModal().Heading("Preview")),
			}, nil
		})
	reset := actions.NewAction("reset").ParentForm("missing").ParentForm(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			return ctx.String("title"), nil
		}))
	modal := schemas.NewModal().Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		if ctx.MountArguments()["omit"] == true {
			return []filament.Component{editor}, nil
		}

		return []filament.Component{editor, schemas.NewSection("Details").Key("details").Schema([]filament.Component{other})}, nil
	}).ApplyUsing("editor", func(*filament.Context, struct{}, any) (any, error) { return nil, nil }).
		ExtraFooterActions(reset, group, actions.NewAction("another").Submit())
	client := newPage(t,
		actions.NewAction("edit").Modal(modal),
		actions.NewAction("plain").Modal(schemas.NewModal().Schema([]filament.Component{editor}).FooterActions([]filament.Component{reset})),
	)
	arguments := map[string]any{"surface": "modal", "key": "modal"}
	client.PostJSON(methodsURL, call("edit", "prepareSurface", arguments, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.1.schema.0.key", "editor.modalFooter.reset").
		AssertJSONPath("result.schema.1.schema.0.schema.1.schema.0.schema.0.props.label", "Other").
		AssertJSONPath("result.schema.1.schema.0.schema.2.schema.0.key", "details.other.submitAction.submit").
		AssertJSONPath("result.schema.2.schema.1.props.form", "editor").
		AssertJSONPath("result.schema.2.schema.2.props.action", "details.other.modalFooter.tools").
		AssertJSONPath("result.schema.2.schema.3.props.submit", true)
	client.PostJSON(methodsURL, call("plain", "prepareSurface", arguments, nil)).AssertOK().
		AssertJSONMissingPath("result.schema.0.schema.1").AssertJSONPath("result.schema.1.schema.0.type", "button")
	state := map[string]any{"title": "Draft"}
	arguments["request"] = call("editor.modalFooter.reset", "action", map[string]any{}, state)
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.result", "Draft")
	client.PostJSON(methodsURL, call("plain", "surface", arguments, nil)).AssertNotFound()
	arguments["request"] = call("footer.reset", "action", map[string]any{}, state)
	client.PostJSON(methodsURL, call("plain", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.result", "")
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertNotFound()
	const review = "details.other.modalFooter.tools.review"
	arguments["request"] = call(review, "action", map[string]any{}, state)
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.result", "Draft").
		AssertJSONPath("result.state.title", "Reviewed").AssertJSONPath("result.replacement.action", "preview")
	arguments["request"] = call(review, "validateParentForm", map[string]any{}, state)
	client.PostJSON(methodsURL, call("edit", "readSurface", arguments, nil)).AssertForbidden()
	state["title"] = "Locked"
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertForbidden()
	state["title"] = "Hidden"
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertNotFound()
	arguments["mount"] = map[string]any{"omit": true}
	client.PostJSON(methodsURL, call("edit", "prepareSurface", arguments, nil)).AssertStatus(http.StatusInternalServerError)
}

func TestAnIndependentFooterGroupCannotValidateAFormFromItsDynamicChildren(t *testing.T) {
	group := actions.NewActionGroup("tools").ParentForm(false).Actions(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{actions.NewAction("review").ValidateParentForm(true).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))}, nil
	})
	client := newPage(t, actions.NewAction("edit").Schema([]filament.Component{forms.NewTextInput("title")}).
		Modal(schemas.NewModal().ExtraFooterActions(group)).
		Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })))
	response := client.PostJSON(methodsURL, call("edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertStatus(http.StatusInternalServerError)
	if len(response.Reported) != 1 || !strings.Contains(response.Reported[0].Error(), "requires a surrounding form") {
		t.Errorf("got %v, want a missing parent form error", response.Reported)
	}
}

func TestServerDisabledAncestorsLockAnAction(t *testing.T) {
	action := actions.NewAction("more").Disabled(filament.State("title").Is("Locked")).Modal(schemas.NewModal())
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("title"),
		schemas.NewSection("Actions").Disabled(true).Schema([]filament.Component{action}),
	}))
	const button = "page.schema.0.schema.1.schema.0"
	client.Get(editPage).AssertOK().AssertProp(button+".props.disabled", true).
		AssertPropMissing(button+".expressions.disabled").AssertProp(button+".surfaces.modal.key", "modal")
	client.PostJSON(methodsURL, call("form.more", "prepareSurface", map[string]any{"surface": "modal", "key": "modal"}, nil)).AssertOK()
}

func TestOnlyRetainedRepeaterMethodsAdvertiseTheirOperation(t *testing.T) {
	confirm := func(action *actions.Action) *actions.Action { return action.RequiresConfirmation(true) }
	rows := forms.NewRepeater("members").DefaultItems(0).AddBetween(true).AddAction(confirm).AddBetweenAction(confirm).
		MoveUpAction(confirm).MoveDownAction(confirm).CloneAction(confirm).DeleteAction(confirm).
		Schema([]filament.Component{forms.NewTextInput("name")})
	custom := forms.NewRepeater("custom").DefaultItems(0).AddAction(func(action *actions.Action) *actions.Action {
		return action.Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))
	})
	editor := forms.NewRepeater("editor").DefaultItems(0).AddAction(func(action *actions.Action) *actions.Action {
		return action.Schema([]filament.Component{forms.NewTextInput("name")})
	})
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Grace"}}}, nil
	}).Schema([]filament.Component{rows, custom, editor}))
	const root = "page.schema.0.schema."
	page := client.Get(editPage).AssertOK().AssertProp(root+"0.schema.0.schema.0.props.action.repeaterOperation", "add").
		AssertPropMissing(root+"1.schema.0.schema.0.props.action.repeaterOperation").AssertProp(root+"2.schema.0.schema.0.props.action", nil)
	for index, operation := range []string{"moveUp", "moveDown", "clone", "delete", "addBetween"} {
		page.AssertProp(root+"0.schema.1.schema."+strconv.Itoa(index)+".schema.0.props.action.repeaterOperation", operation)
	}
}

func TestCustomizedRepeaterButtonsRunInTheirOwnScopeAndIgnoreOtherTargets(t *testing.T) {
	configure := func(action *actions.Action) *actions.Action { return action.RequiresConfirmation(true) }
	rows := forms.NewRepeater("members").DefaultItems(0).AddBetween(true).Cloneable(true).AddAction(configure).AddBetweenAction(configure).
		MoveUpAction(configure).MoveDownAction(configure).CloneAction(configure).
		DeleteAction(func(*actions.Action) *actions.Action { t.Error("replaced callback ran"); return nil }).
		DeleteAction(func(ctx *filament.Context, action *actions.Action) (filament.Component, error) {
			return action.Label(ctx.ItemKey()).Disabled(ctx.ItemIndex() == 0), nil
		}).Schema([]filament.Component{forms.NewTextInput("name")})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{rows}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.surfaces.modal.props.heading", "Add to members")
	state := map[string]any{"members": []string{"a", "b"}, "members.a.name": "Ada", "members.b.name": "Grace"}
	for _, test := range []struct {
		operation string
		order     string
	}{
		{"@add", "ab*"}, {"a.@addBetween", "a*b"}, {"b.@moveUp", "ba"}, {"a.@moveDown", "ba"}, {"a.@clone", "a*b"}, {"b.@delete", "a"},
	} {
		response := client.PostJSON(methodsURL, call("form.members."+test.operation+"Button.button", "action", map[string]any{"item": "a"}, state)).AssertOK().AssertJSONPath("result", true).JSON[map[string]any]()
		changes, _ := response["state"].(map[string]any)
		keys, _ := changes["members"].([]any)
		if len(keys) != len(test.order) {
			t.Fatalf("%s got %v, want %q", test.operation, keys, test.order)
		}
		for index, key := range test.order {
			if key != '*' && keys[index] != string(key) {
				t.Errorf("%s got %v, want %q", test.operation, keys, test.order)
			}
		}
	}
	client.PostJSON(methodsURL, call("form.members.a.@deleteButton.button", "action", nil, state)).AssertForbidden()
	client.PostJSON(methodsURL, call("form.members.b.@moveDownButton.button", "action", nil, state)).AssertForbidden()
}

func TestNestedRepeaterActionsUseOnlyTheirOwnCollectionSelectorsAndKeepTheirSubjects(t *testing.T) {
	configure := func(ctx *filament.Context, action *actions.Action) (filament.Component, error) {
		key, index := ctx.ItemKey(), ctx.ItemIndex()

		return action.Label(func(ctx *filament.Context) (string, error) {
			if ctx.ItemKey() != key || ctx.ItemIndex() != index {
				t.Errorf("got item %q at %d, want the customizer's item %q at %d", ctx.ItemKey(), ctx.ItemIndex(), key, index)
			}
			subject, err := ctx.Subject[map[string]any]()
			if err != nil || subject == nil {
				return "", err
			}
			name, _ := (*subject)["name"].(string)

			return name + ":" + ctx.ItemKey() + ":" + strconv.Itoa(ctx.ItemIndex()), nil
		}), nil
	}
	members := forms.NewRepeater("members").DefaultItems(0).AddAction(configure).DeleteAction(configure).
		Schema(filament.NewSchema(forms.NewTextInput("name")).Subject(filament.NewMapSubject(map[string]any{"name": "Member"})))
	teams := forms.NewRepeater("teams").DefaultItems(0).Schema(filament.NewSchema(members).Subject(filament.NewMapSubject(map[string]any{"name": "Team"})))
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"teams": map[string]any{"outer": map[string]any{
			"members": map[string]any{"inner": map[string]any{"name": "Ada"}},
		}}}, nil
	}).Schema([]filament.Component{teams}))
	const collection = "page.schema.0.schema.0.schema.0.schema.0"
	client.Get(editPage).AssertOK().
		AssertProp(collection+".schema.0.schema.0.props.label", "Team::-1").
		AssertProp(collection+".schema.1.schema.0.schema.0.props.label", "Member:inner:0")
}

func TestRepeaterActionsInheritItemSubjectsAndSelectorsWithoutExposingSelectorsToOrdinaryComponents(t *testing.T) {
	checkItem := func(ctx *filament.Context) {
		t.Helper()
		subject, err := ctx.Subject[map[string]any]()
		if err != nil || subject == nil || (*subject)["key"] != "row" || ctx.ItemKey() != "row" || ctx.ItemIndex() != 0 {
			t.Errorf("got subject %v, error %v, item %q at %d, want row subject and item at 0", subject, err, ctx.ItemKey(), ctx.ItemIndex())
		}
	}
	inspect := actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		checkItem(ctx)

		return true, nil
	}))
	rows := forms.NewRepeater("members").DefaultItems(0).DeleteAction(func(ctx *filament.Context, action *actions.Action) (filament.Component, error) {
		checkItem(ctx)

		return action.Disabled(func(ctx *filament.Context) (bool, error) {
			checkItem(ctx)

			return false, nil
		}), nil
	}).Schema(func(ctx *filament.Context) (*filament.Schema, error) {
		return filament.NewSchema(
			schemas.NewSection("Member").Hidden(func(ctx *filament.Context) (bool, error) {
				return ctx.ItemKey() != "" || ctx.ItemIndex() != -1, nil
			}).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.ItemKey() != "" || ctx.ItemIndex() != -1 {
					t.Error("section received item selectors")
				}

				return []filament.Component{actions.NewActionGroup("tools").Actions(func(ctx *filament.Context) ([]filament.Component, error) {
					checkItem(ctx)

					return []filament.Component{inspect}, nil
				})}, nil
			}),
		).Subject(filament.NewMapSubject(map[string]any{"key": ctx.ItemKey()})), nil
	})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{rows}))
	state := map[string]any{"members": []string{"row"}}
	client.PostJSON(methodsURL, call("form.members.row.tools.inspect", "action", nil, state)).AssertOK().AssertJSONPath("result", true)
	client.PostJSON(methodsURL, call("form.members.row.@deleteButton.button", "action", nil, state)).AssertOK().AssertJSONPath("result", true)
}

func TestDirectAndCustomizedRepeaterMethodsCheckTheTargetItem(t *testing.T) {
	allowed := func(ctx *filament.Context) (bool, error) {
		return ctx.ItemKey() == "addButton" && ctx.ItemIndex() == 1 && ctx.String("name") == "Ada", nil
	}
	configure := func(action *actions.Action) *actions.Action { return action.RequiresConfirmation(true) }
	rows := forms.NewRepeater("members").DefaultItems(0).Deletable(allowed).Cloneable(allowed).
		AddAction(configure).DeleteAction(configure).CloneAction(configure).
		Schema([]filament.Component{forms.NewTextInput("name")})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{rows}))
	state := map[string]any{"members": []string{"other", "addButton"}, "members.addButton.name": "Ada"}
	for _, test := range []struct {
		operation string
		count     int
	}{{"delete", 1}, {"clone", 3}} {
		for _, request := range []map[string]any{
			call("form.members", test.operation, map[string]any{"item": "addButton"}, state),
			call("form.members.addButton.@"+test.operation+"Button.button", "action", nil, state),
		} {
			response := client.PostJSON(methodsURL, request).AssertOK().JSON[map[string]any]()
			changes, _ := response["state"].(map[string]any)
			keys, _ := changes["members"].([]any)
			if len(keys) != test.count {
				t.Errorf("%s got %v, want %d items", test.operation, keys, test.count)
			}
		}
	}
}

func TestRepeaterButtonsGetTheirDefaultLabelsAndItemButtonsAreLinks(t *testing.T) {
	keep := func(action *actions.Action) *actions.Action { return action }
	rows := forms.NewRepeater("members").DefaultItems(0).Label("API keys").ValidationAttribute("credentials").AddBetween(true).Cloneable(true).
		AddAction(keep).AddBetweenAction(keep).CloneAction(keep).DeleteAction(keep).ReorderAction(keep).MoveUpAction(keep).MoveDownAction(keep).
		CollapseAction(keep).ExpandAction(keep).CollapseAllAction(keep).ExpandAllAction(keep).
		ExtraItemActions([]*actions.Action{actions.NewAction("approve").Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil }))}).
		Schema([]filament.Component{forms.NewTextInput("name")})
	labelled := forms.NewRepeater("labelled").DefaultItems(0).AddActionLabel("Add key").
		AddAction(func(action *actions.Action) *actions.Action { return action.RequiresConfirmation(true) })
	customized := forms.NewRepeater("customized").DefaultItems(0).
		AddAction(func(action *actions.Action) *actions.Action { return action.Label("New secret") }).AddActionLabel("Add secret")
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Ada"}}}, nil
	}).Schema([]filament.Component{rows, labelled, customized}))

	const repeater = "page.schema.0.schema.0."
	page := client.Get(editPage).AssertOK()
	for index, want := range []struct{ operation, label string }{{"add", "Add to API keys"}, {"collapseAll", "Collapse all"}, {"expandAll", "Expand all"}} {
		button := repeater + "schema." + strconv.Itoa(index) + ".schema.0."
		page.AssertProp(button+"props.label", want.label).AssertProp(button+"props.action.repeaterOperation", want.operation).AssertProp(button+"props.trigger", "button")
	}
	for index, want := range []struct{ operation, label string }{
		{"reorder", "Move"},
		{"moveUp", "Move up"},
		{"moveDown", "Move down"},
		{"clone", "Clone"},
		{"delete", "Delete"},
		{"collapse", "Collapse"},
		{"expand", "Expand"},
		{"addBetween", "Insert between"},
	} {
		button := repeater + "schema.3.schema." + strconv.Itoa(index) + ".schema.0."
		page.AssertProp(button+"props.label", want.label).AssertProp(button+"props.action.repeaterOperation", want.operation).AssertPropMissing(button + "props.icon")
		if want.operation == "addBetween" {
			page.AssertProp(button+"props.trigger", "button")
		} else {
			page.AssertProp(button+"props.trigger", "link")
		}
	}
	page.AssertProp(repeater+"schema.3.schema.8.key", "form.members.0.@extraItemActions").
		AssertProp(repeater+"schema.3.schema.8.schema.0.props.trigger", "link").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.label", "Add key").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.requiresConfirmation", true).
		AssertProp("page.schema.0.schema.2.schema.0.schema.0.props.label", "New secret")

	state := map[string]any{"members": []string{"a", "b"}, "members.a.name": "Ada", "members.b.name": "Grace", "labelled": []string{}, "customized": []string{}}
	response := client.PostJSON(methodsURL, call("form.members.a.@reorderButton.button", "action", map[string]any{"items": []string{"b", "a"}}, state)).
		AssertOK().AssertJSONPath("result", true).JSON[map[string]any]()
	assertJSONEqual(t, response["state"].(map[string]any)["members"], []string{"b", "a"})
	client.PostJSON(methodsURL, call("form.members.a.@collapseButton.button", "action", map[string]any{}, state)).
		AssertOK().AssertJSONPath("result", false).AssertJSONMissingPath("state")
}

func TestARepeatersCollapseActionsCantOpenAModal(t *testing.T) {
	for name, repeater := range map[string]*forms.Repeater{
		"collapse":    forms.NewRepeater("members").CollapseAction(func(action *actions.Action) *actions.Action { return action.RequiresConfirmation(true) }),
		"expandAll":   forms.NewRepeater("members").ExpandAllAction(func(action *actions.Action) *actions.Action { return action.Modal(schemas.NewModal()) }),
		"collapseAll": forms.NewRepeater("members").CollapseAllAction(func(action *actions.Action) *actions.Action { return action.RequiresConfirmation(true) }),
	} {
		t.Run(name, func(t *testing.T) {
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{repeater}))
			response := client.Get(editPage).AssertStatus(http.StatusInternalServerError)
			if len(response.Reported) != 1 || !strings.Contains(response.Reported[0].Error(), "runs in the browser, so it can't open a modal") {
				t.Errorf("got %v, want a browser-only action error", response.Reported)
			}
		})
	}
}
