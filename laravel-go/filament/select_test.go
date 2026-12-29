package filament_test

import (
	"context"
	"fmt"
	"slices"
	"strings"
	"testing"
	"time"

	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestASelectSendsItsProps(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owner_id"),
		forms.NewSelect("status").
			Label("Status").
			Placeholder("Pick one").
			HelperText("Where the post is.").
			Options([]forms.SelectOption{forms.NewSelectOption("draft", "Draft"), {Value: "archived", Label: "Archived", Disabled: true}}).
			Searchable(true).
			Required(true).
			Disabled(true).
			Prefix("Status").
			SuffixIcon("heroicon-m-flag").
			SuffixIconColor(filament.ColorSuccess),
		forms.NewSelect("tags").Multiple(true),
		forms.NewSelect("locked").Disabled(true).NoOptionsMessage(" ").SearchPrompt("Type a name"),
	}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0", map[string]any{"type": "select", "key": "form.owner_id", "props": map[string]any{
			"name": "owner_id", "live": nil, "label": "Owner id", "placeholder": "Select an option", "helperText": nil,
			"native": true, "loadingPlaceholder": nil,
			"required": false, "disabled": false, "multiple": false, "searchable": false, "searchesServer": false,
			"options": []any{}, "optionLabels": map[string]any{},
			"selectablePlaceholder": true, "noOptionsMessage": "No options available.", "noSearchResultsMessage": "No options match your search.",
			"searchPrompt": "Start typing to search", "searchingMessage": "Searching...", "maxItemsMessage": "Only :count can be selected.",
			"searchDebounce": 1000, "optionsLimit": 50, "searchLabels": true, "searchValues": false, "wrapOptionLabels": true, "minItems": nil, "maxItems": nil,
			"prefix": nil, "suffix": nil, "prefixIcon": nil, "suffixIcon": nil, "prefixIconColor": "gray", "suffixIconColor": "gray", "inlinePrefix": false, "inlineSuffix": false,
		}}).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "status", "live": nil, "label": "Status", "placeholder": "Pick one", "helperText": "Where the post is.",
			"native": true, "loadingPlaceholder": nil,
			"required": true, "disabled": true, "multiple": false, "searchable": true, "searchesServer": false,
			"options": []map[string]any{
				{"value": "draft", "label": "Draft"},
				{"value": "archived", "label": "Archived", "disabled": true},
			},
			"optionLabels":          map[string]any{},
			"selectablePlaceholder": true, "noOptionsMessage": "No options available.", "noSearchResultsMessage": "No options match your search.",
			"searchPrompt": "Start typing to search", "searchingMessage": "Searching...", "maxItemsMessage": "Only :count can be selected.",
			"searchDebounce": 1000, "optionsLimit": 50, "searchLabels": true, "searchValues": false, "wrapOptionLabels": true, "minItems": nil, "maxItems": nil,
			"prefix": "Status", "suffix": nil, "prefixIcon": nil, "suffixIcon": "heroicon-m-flag", "prefixIconColor": "gray", "suffixIconColor": "success", "inlinePrefix": false, "inlineSuffix": false,
		}).
		AssertProp("page.schema.0.schema.2.props.multiple", true).
		AssertProp("page.schema.0.schema.3.props.placeholder", nil).
		AssertProp("page.schema.0.schema.3.props.noOptionsMessage", "No options available.").
		AssertProp("page.schema.0.schema.3.props.searchPrompt", "Type a name")
}

func TestSelectOptionActionsPreserveSuffixActionsAndOnlyRunTheCurrentCustomizers(t *testing.T) {
	fields := []filament.Component{forms.NewTextInput("name")}
	unused := func(*actions.Action) *actions.Action { panic("replaced customization ran") }
	owner := forms.NewSelect("owner").Options([][2]string{{"0", "Ada"}, {"1", "Grace"}}).Default("0").
		ManageOptionForm(fields).Live(false).
		SuffixAction(actions.NewAction("help").Icon(filament.HeroiconPlus).URL("/help")).
		CreateOptionAction(unused).WithoutCreateOptionAction().
		CreateOptionModalHeading("New").WithoutCreateOptionModalHeading().
		EditOptionModalHeading(filament.When(filament.State("owner").Is("0"), "Edit Ada", "Edit Grace")).
		EditOptionAction(func(action *actions.Action) *actions.Action {
			return action.Label("Rename").Modal(func(modal *schemas.Modal) { modal.Key("fixed").SubmitActionLabel("Rename") })
		}).
		ManageOptionActions(unused).
		ManageOptionActions(func(action *actions.Action) *actions.Action { return action.Label("Manage") })
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		owner,
		forms.NewSelect("plain").ManageOptionForm(fields).WithoutManageOptionForm().
			Native(false).Native(true).LoadingPlaceholder("Wait").WithoutLoadingPlaceholder(),
		forms.NewSelect("tags").Multiple(true).ManageOptionForm(fields).WithoutEditOptionForm(),
		forms.NewSelect("locked").ManageOptionForm(fields).Disabled(true),
	}))
	const root = "page.schema.0.schema."
	const suffix = root + "0.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp(root+"0.props.live.onBlur", false).
		AssertProp(suffix+"0.key", "form.owner.@suffixActions.help").
		AssertProp(suffix+"1.props.label", "Manage").
		AssertProp(suffix+"1.surfaces.modal.props.heading", "Create").
		AssertProp(suffix+"2.props.label", "Rename").
		AssertProp(suffix+"2.surfaces.modal.key", "editOption:0").
		AssertProp(suffix+"2.surfaces.modal.props.heading", "Edit Ada").
		AssertProp(suffix+"2.surfaces.modal.props.submitActionLabel", "Rename").
		AssertPropMissing(root+"1.props.managesOptions").AssertProp(root+"1.props.live", nil).
		AssertProp(root+"1.props.native", true).AssertProp(root+"1.props.loadingPlaceholder", nil).
		AssertProp(root+"2.props.live.onBlur", false)
	client.PostJSON(methodsURL, call("form.owner.@suffixActions.editOption", "prepareSurface",
		map[string]any{"surface": "modal", "key": "editOption:0"}, map[string]any{"owner": "1"})).AssertNotFound()
	client.PostJSON(methodsURL, call("form.locked.@suffixActions.createOption", "prepareSurface",
		map[string]any{"surface": "modal"}, nil)).AssertNotFound()
	client.PostJSON(methodsURL, call("form.tags.@suffixActions.createOption", "prepareSurface",
		map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.1.schema.0.props.submit", true).
		AssertJSONPath("result.schema.1.schema.1.key", "footer.createAnother").
		AssertJSONPath("result.schema.1.schema.1.props.resetFormAfterSubmit", []string{}).
		AssertJSONPath("result.schema.1.schema.2.key", "footer.cancel")
}

func TestSelectOptionActionsFollowBrowserExpressionsButOnlyRunForEnabledFields(t *testing.T) {
	fields := []filament.Component{forms.NewTextInput("name")}
	locked := filament.State("title").Is("locked")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("title").Default("locked"),
		forms.NewSelect("owner").Disabled(locked).ManageOptionForm(fields).
			Options([][2]string{{"0", "Ada"}}).Default("0").
			SuffixAction(actions.NewAction("help").Icon(filament.HeroiconPlus).Modal(schemas.NewModal())),
		forms.NewSelect("hidden").Hidden(locked).CreateOptionForm(fields),
		forms.NewSelect("server").Disabled(func(*filament.Context) (bool, error) { return true, nil }).CreateOptionForm(fields),
	}))
	const root = "page.schema.0.schema."
	const suffix = root + "1.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp(suffix+"1.props.disabled", true).
		AssertProp(suffix+"1.expressions.disabled.eq.0.state", "title").
		AssertProp(suffix+"2.expressions.disabled.eq.0.state", "title").
		AssertProp(root+"2.hiddenWhen.eq.0.state", "title").
		AssertProp(root+"2.schema.0.schema.0.key", "form.hidden.@suffixActions.createOption").
		AssertPropMissing(root + "3.schema.0.schema.0")
	state := map[string]any{"title": "locked", "owner": "0"}
	client.PostJSON(methodsURL, call("form.owner.@suffixActions.help", "prepareSurface", map[string]any{"surface": "modal"}, state)).AssertOK()
	for _, test := range []struct{ component, key string }{
		{"form.owner.@suffixActions.createOption", "modal"},
		{"form.owner.@suffixActions.editOption", "editOption:0"},
		{"form.hidden.@suffixActions.createOption", "modal"},
	} {
		arguments := map[string]any{"surface": "modal", "key": test.key}
		client.PostJSON(methodsURL, call(test.component, "prepareSurface", arguments, state)).AssertNotFound()
		client.PostJSON(methodsURL, call(test.component, "prepareSurface", arguments, map[string]any{"title": "open", "owner": "0"})).AssertOK()
		arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{"name": "Grace"})
		client.PostJSON(methodsURL, call(test.component, "applySurface", arguments, state)).AssertNotFound()
	}
}

func TestSelectCreationKeepsAnExistingKeyWhenTheFieldBecomesMultiple(t *testing.T) {
	field := forms.NewSelect("members").Multiple(filament.State("mode").Is("team")).MaxItems(2).
		Options([][2]string{{"0", "Ada"}, {"1", "Grace"}}).
		CreateOptionForm([]filament.Component{forms.NewTextInput("name").Required(true)}).
		CreateOptionUsing(func(*filament.Context, map[string]string) (string, error) { return "1", nil })
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{field, forms.NewTextInput("mode")}))
	client.PostJSON(methodsURL, call("form.members.@suffixActions.createOption", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{"name": "Grace"}),
	}, map[string]any{"members": "0", "mode": "team"})).AssertOK().AssertJSONPath("state.members", []string{"0", "1"})
}

func TestSelectCreatesFromTypedDataAndBubblesTheSelectionInsideItsRepeaterItem(t *testing.T) {
	type person struct {
		Name string `json:"name"`
	}
	owner := forms.NewSelect("owner").Options([][2]string{{"0", "Ada"}}).
		CreateOptionForm(func(ctx *filament.Context) ([]filament.Component, error) {
			return []filament.Component{forms.NewTextInput("name").Required(ctx.String("title") == "Draft")}, nil
		}).
		CreateOptionUsing(func(ctx *filament.Context, data person) (int64, error) {
			if ctx.String("title") != "Draft" || data.Name != "Ada" {
				t.Errorf("got title %q and name %q, want Draft and Ada", ctx.String("title"), data.Name)
			}

			return 0, nil
		}).
		AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("title", ctx.String("title")+" by "+ctx.String("owner"))

			return nil
		})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("rows").Schema([]filament.Component{forms.NewTextInput("title"), owner}),
	}))
	state := map[string]any{"rows": []string{"first"}, "rows.first.title": "Draft", "rows.first.owner": nil}
	client.PostJSON(methodsURL, call("form.rows.first.owner.@suffixActions.createOption", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{"name": "Ada"}),
	}, state)).AssertOK().AssertJSONPath("state", map[string]any{"rows.first.owner": "0", "rows.first.title": "Draft by 0"})
}

func TestSelectExpressionsRestoreGroupedHTMLLabelsAndKeepPlainTextForCallbacks(t *testing.T) {
	markup := filament.HTMLString("<strong>Ada</strong><br>Owner")
	options := []forms.SelectOption{forms.NewSelectOptionGroup("People", forms.NewSelectOption("0", markup))}
	advanced := filament.State("mode").Is("advanced")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Default("advanced"),
		forms.NewSelect("owner").Default("0").Native(advanced).
			LoadingPlaceholder(filament.When(advanced, "Loading people", "Loading")).
			Options(filament.When(advanced, options, []forms.SelectOption{})).
			DisableOptionWhen(func(_ *filament.Context, value, label string) (bool, error) {
				return value == "0" && label == "Ada Owner", nil
			}),
	}))
	const root = "page.schema.0.schema.1."
	client.Get(editPage).AssertOK().AssertProp(root+"expressions.native.eq.0.state", "mode").
		AssertProp(root+"props.loadingPlaceholder", "Loading people").
		AssertProp(root+"props.options.0.options.0.disabled", true).
		AssertProp(root+"props.optionLabels.0", map[string]any{"html": string(markup), "plain": "Ada Owner"})
}

func TestSelectChecksFixedOptionFormsAtStartupWithoutRunningCustomizers(t *testing.T) {
	fields := []filament.Component{forms.NewTextInput("name"), forms.NewTextInput("name")}
	schema := filament.NewSchema(fields...)
	owner := forms.NewSelect("owner").CreateOptionForm(fields).EditOptionForm(schema).
		ManageOptionActions(func(*actions.Action) *actions.Action { panic("customizer ran at startup") })
	fields[1] = forms.NewTextInput("other")
	schema.Components(fields)
	page := filament.NewPage("edit").Content([]filament.Component{forms.NewForm("form").Schema([]filament.Component{
		owner,
		forms.NewSelect("category").ManageOptionForm([]filament.Component{forms.NewSelect("kind").OptionsLimit(0)}),
	})})
	err := startupError(filament.NewPanel("admin").Pages(page))
	if err == nil {
		t.Fatal("expected invalid option forms to prevent startup")
	}
	for _, action := range []string{"createOption", "editOption"} {
		for _, want := range []string{
			`component "form.owner.@suffixActions.` + action + `", surface "modal": more than one component has the key "form.name"`,
			`component "form.category.@suffixActions.` + action + `", surface "modal", form "form", field "kind": its OptionsLimit`,
		} {
			if !strings.Contains(err.Error(), want) {
				t.Errorf("got %v, want error containing %q", err, want)
			}
		}
	}
}

func TestSelectSkipsReplacedAndDynamicOptionFormsAtStartup(t *testing.T) {
	field := forms.NewSelect("owner").
		ManageOptionForm([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("name")}).
		WithoutEditOptionForm().
		CreateOptionForm(func(*filament.Context) ([]filament.Component, error) { panic("form ran at startup") }).
		CreateOptionModalHeading(func(*filament.Context) (string, error) { panic("heading ran at startup") }).
		CreateOptionAction(func(*actions.Action) *actions.Action { panic("customizer ran at startup") })
	page := filament.NewPage("edit").Content([]filament.Component{forms.NewForm("form").Schema([]filament.Component{field})})
	if err := startupError(filament.NewPanel("admin").Pages(page)); err != nil {
		t.Fatalf("got %v, want successful startup", err)
	}
}

func TestSelectRejectsInvalidFixedSearchDebounceAtStartup(t *testing.T) {
	for _, delay := range []time.Duration{-time.Millisecond, time.Nanosecond} {
		page := filament.NewPage("edit").Content([]filament.Component{
			forms.NewForm("form").Schema([]filament.Component{forms.NewSelect("owner").SearchDebounce(delay)}),
		})
		if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), "SearchDebounce") {
			t.Errorf("got %v for %s, want a SearchDebounce startup error", err, delay)
		}
	}
}

func TestSelectRejectsInvalidSearchDebounceCallbacks(t *testing.T) {
	for _, delay := range []time.Duration{-time.Millisecond, time.Nanosecond} {
		field := forms.NewSelect("owner").SearchDebounce(func(*filament.Context) (time.Duration, error) {
			return delay, nil
		})
		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{field}))
		client.Get(editPage).AssertInternalServerError()
	}
}

func TestSelectRejectsOptionsLimitsBelowOneFromCallbacksAndExpressions(t *testing.T) {
	for _, field := range []*forms.Select{
		forms.NewSelect("owner").OptionsLimit(func(*filament.Context) (int, error) { return 0, nil }),
		forms.NewSelect("owner").OptionsLimit(filament.When(filament.Value(true).IsTrue(), 0, 5)),
	} {
		newPage(t, forms.NewForm("form").Schema([]filament.Component{field})).Get(editPage).AssertInternalServerError()
	}
}

func TestASelectKeepsItsOwnCopyOfItsOptions(t *testing.T) {
	options := []forms.SelectOption{
		forms.NewSelectOption("draft", "Draft"),
		forms.NewSelectOptionGroup("Reviewed", forms.NewSelectOption("published", "Published")),
		forms.NewSelectOptionGroup("Empty"),
	}
	selectField := forms.NewSelect("status").Options(options)
	options[0] = forms.NewSelectOption("changed", "Changed")
	options[1].Options[0].Disabled = true

	newPage(t, forms.NewForm("form").Schema([]filament.Component{selectField})).
		Get(editPage).AssertProp("page.schema.0.schema.0.props.options.0.value", "draft").
		AssertPropMissing("page.schema.0.schema.0.props.options.1.options.0.disabled").
		AssertProp("page.schema.0.schema.0.props.options.2.options", []any{})
	if message := submitSelect(t, selectField, "published"); message != "" {
		t.Errorf("got %q, want the original grouped option to remain enabled", message)
	}
}

// submitSelect posts value as the select's value, and returns the field's
// error message, or "". The app doesn't trim or convert the value first.
func submitSelect(t *testing.T, selectField *forms.Select, value any) string {
	t.Helper()

	client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{selectField}))

	errors, _ := submit(client, map[string]any{"status": value}).AssertOK().JSON[map[string]any]()["errors"].(map[string]any)
	message, _ := errors["status"].(string)

	return message
}

func TestASelectAcceptsOnlyItsEnabledOptions(t *testing.T) {
	invalid := "The selected status is invalid."
	required := "The status field is required."

	single := func() *forms.Select {
		return forms.NewSelect("status").
			Options([]forms.SelectOption{forms.NewSelectOption("draft", "Draft"), forms.NewSelectOption("1", "One"), {Value: "archived", Label: "Archived", Disabled: true}})
	}
	multiple := func() *forms.Select { return single().Multiple(true) }

	for _, test := range []struct {
		name        string
		selectField *forms.Select
		value       any
		want        string
	}{
		{"an option", single(), "draft", ""},
		{"a disabled option", single(), "archived", invalid},
		{"another value", single(), "published", invalid},
		{"nothing", single(), nil, ""},
		{"empty", single(), "", ""},
		{"nothing when required", single().Required(true), nil, required},
		{"empty when required", single().Required(true), "", required},
		{"a number", single(), 1, invalid},
		{"a list for one", single(), []string{"draft"}, invalid},
		{"an object", single(), map[string]any{"value": "draft"}, invalid},
		{"options", multiple(), []string{"draft", "1"}, ""},
		{"no options", multiple(), []string{}, ""},
		{"no options when required", multiple().Required(true), []string{}, required},
		{"null for several", multiple(), nil, ""},
		{"null for several when required", multiple().Required(true), nil, required},
		{"one value for several", multiple(), "draft", invalid},
		{"a number in the list", multiple(), []any{"draft", 1}, invalid},
		{"a disabled option in the list", multiple(), []string{"draft", "archived"}, invalid},
		{"a duplicate", multiple(), []string{"draft", "draft"}, invalid},
	} {
		t.Run(test.name, func(t *testing.T) {
			if got := submitSelect(t, test.selectField, test.value); got != test.want {
				t.Errorf("got %q, want %q", got, test.want)
			}
		})
	}
}

func TestOptionGroupsInAnExpressionAreSentAndValidatedLikeOtherOptions(t *testing.T) {
	grouped := func() *forms.Select {
		return forms.NewSelect("status").Options(filament.When(filament.Value(true).IsTrue(), []forms.SelectOption{
			forms.NewSelectOption("top", "Top"),
			forms.NewSelectOptionGroup("In process", forms.NewSelectOption("draft", "Draft"), forms.SelectOption{Value: "review", Label: "Review", Disabled: true}),
			forms.NewSelectOptionGroup("Empty"),
		}, []forms.SelectOption{}))
	}

	newPage(t, forms.NewForm("form").Schema([]filament.Component{grouped()})).
		Get(editPage).
		AssertProp("page.schema.0.schema.0.props.options", []map[string]any{
			{"value": "top", "label": "Top"},
			{"label": "In process", "options": []map[string]any{{"value": "draft", "label": "Draft"}, {"value": "review", "label": "Review", "disabled": true}}},
			{"label": "Empty", "options": []any{}},
		})

	for value, want := range map[string]string{"draft": "", "top": "", "review": "The selected status is invalid.", "In process": "The selected status is invalid.", "Empty": "The selected status is invalid."} {
		if got := submitSelect(t, grouped(), value); got != want {
			t.Errorf("submitting %q: got %q, want %q", value, got, want)
		}
	}
}

func TestASelectRejectsGroupsInsideGroups(t *testing.T) {
	nested := []forms.SelectOption{forms.NewSelectOptionGroup("Outer", forms.NewSelectOptionGroup("Inner", forms.NewSelectOption("a", "A")))}
	load := func(*filament.Context) ([]forms.SelectOption, error) { return nested, nil }
	label := func(*filament.Context, []string) ([]forms.SelectOption, error) { return nested, nil }

	newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewSelect("status").Options(load)})).
		Get(editPage).AssertInternalServerError()

	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owner").Searchable(true).Options(func(*filament.Context, *string) ([]forms.SelectOption, error) { return nested, nil }).GetOptionLabelsUsing(label),
	}))
	client.PostJSON(methodsURL, map[string]any{"component": "form.owner", "method": "search", "arguments": map[string]any{"search": "a"}}).
		AssertInternalServerError()
	submit(client, map[string]any{"owner": "a"}).AssertInternalServerError()
}

func TestADependentSelectChecksTheDisabledFieldsFilledValue(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"country": "fr"}, nil }).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filament.Component{
			forms.NewSelect("country").Options([]forms.SelectOption{forms.NewSelectOption("fr", "France"), forms.NewSelectOption("us", "United States")}).Disabled(true),
			forms.NewSelect("city").Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
				state := ctx.State

				if state.String("country") == "fr" {
					return []forms.SelectOption{forms.NewSelectOption("Paris", "Paris")}, nil
				}

				return []forms.SelectOption{forms.NewSelectOption("New York", "New York")}, nil
			}),
		}))

	client.Get(editPage).AssertProp("page.schema.0.schema.1.props.options", []map[string]any{{"value": "Paris", "label": "Paris"}})

	// The city is checked against the filled country, not the one the
	// request claims.
	forged := map[string]any{"country": "us", "city": "New York"}
	assertErrors(t, submit(client, forged), "city")

	// Keys that aren't fields are dropped, and the disabled field isn't
	// submitted.
	assertSubmitted(t, submit(client, map[string]any{"country": "us", "city": "Paris", "is_admin": true}))

	if diff := gocmp.Diff(map[string]any{"city": "Paris"}, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
}

func TestAnEmptySingleSelectSubmitsNull(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		Schema([]filament.Component{forms.NewSelect("status").Options([]forms.SelectOption{forms.NewSelectOption("a", "A")})}))

	for _, status := range []any{"", nil} {
		assertSubmitted(t, submit(client, map[string]any{"status": status}))
		assertJSONEqual(t, submitted, map[string]any{"status": nil})
	}
}

func TestTypedChoicesDecodeIntoATypedSubmitHandler(t *testing.T) {
	type order struct {
		Status   orderStatus   `json:"status"`
		Priority int           `json:"priority"`
		Public   *bool         `json:"public"`
		Statuses []orderStatus `json:"statuses"`
	}

	var submitted order

	client := newRawInputPage(t, forms.NewForm("form").
		Schema([]filament.Component{
			forms.NewSelect("status").Options(forms.SelectOptions(orderStatuses...)),
			forms.NewSelect("priority").Options([]forms.SelectOption{forms.NewSelectOption(1, "Low"), forms.NewSelectOption(2, "High")}),
			forms.NewSelect("public").Boolean(),
			forms.NewSelect("statuses").Multiple(true).Options(forms.SelectOptions(orderStatuses...)),
		}).
		SubmitUsing(func(_ *filament.Context, values order) error {
			submitted = values

			return nil
		}))

	private := false
	for _, test := range []struct {
		public string
		want   *bool
	}{{"0", &private}, {"", nil}} {
		assertSubmitted(t, submit(client, map[string]any{"status": "shipped", "priority": "2", "public": test.public, "statuses": []string{"pending"}}))

		want := order{Status: orderStatusShipped, Priority: 2, Public: test.want, Statuses: []orderStatus{orderStatusPending}}
		if diff := gocmp.Diff(want, submitted); diff != "" {
			t.Fatalf("submitted (-want +got):\n%s", diff)
		}
	}
}

func TestLaterOptionsReplaceABooleanSelect(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, forms.NewForm("form").
		Schema([]filament.Component{
			forms.NewSelect("level").Boolean().Options([]forms.SelectOption{forms.NewSelectOption(1, "High")}),
			forms.NewSelect("public").Boolean().Options([]forms.SelectOption{forms.NewSelectOption(false, "Private")}),
		}).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			submitted = values

			return nil
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.options", []any{map[string]any{"value": "1", "label": "High"}})
	assertSubmitted(t, submit(client, map[string]any{"level": "1", "public": "false"}))
	assertJSONEqual(t, submitted, map[string]any{"level": 1, "public": false})
	assertErrors(t, submit(client, map[string]any{"level": "0"}), "level")
}

func TestAMultipleSelectFilledWithRepeatedValuesHoldsEachOnce(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"tags": []any{1, "2", 1, 2}}, nil }).
		Schema([]filament.Component{forms.NewSelect("tags").Multiple(true).Options([]forms.SelectOption{
			forms.NewSelectOption("1", "One"), forms.NewSelectOption("2", "Two"),
		})}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", []any{"1", "2"})

	assertSubmitted(t, submit(client, map[string]any{"tags": []any{"1", "2"}}))
	assertJSONEqual(t, submitted, map[string]any{"tags": []any{"1", "2"}})

	// The browser can't choose a value twice, so a request that does is
	// invalid.
	assertErrors(t, submit(client, map[string]any{"tags": []any{"1", "1"}}), "tags")
}

func TestEachCallbackGetsItsOwnCopyOfTheState(t *testing.T) {
	var seen []string

	vandal := func(ctx *filament.Context) ([]forms.SelectOption, error) {
		state := ctx.State

		seen = append(seen, state.String("country"))
		state.Set("country", "changed")

		return []forms.SelectOption{forms.NewSelectOption("a", "A")}, nil
	}

	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"country": "fr", "first": "a", "second": "a"}, nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("country"),
			stateVandal{},
			forms.NewSelect("first").Options(vandal),
			forms.NewSelect("second").Options(vandal),
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.country", "fr")
	assertSubmitted(t, submit(client, map[string]any{"country": "fr", "first": "a", "second": "a"}))

	for _, country := range seen {
		if country != "fr" {
			t.Fatalf("callbacks saw %v, want each to see fr", seen)
		}
	}
}

// stateVandal is a custom component that changes the state it renders with.
type stateVandal struct{}

func (stateVandal) Node() filament.Node {
	return filament.Node{Type: "vandal", Props: map[string]any{}}
}

func (v stateVandal) Render(ctx *filament.Context) (filament.Node, error) {
	state := ctx.State

	state.Set("country", "changed")

	return v.Node(), nil
}

// people are the records that searchPeople finds.
var people = []forms.SelectOption{
	forms.NewSelectOption("1", "Ada Lovelace"),
	forms.NewSelectOption("2", "Alan Turing"),
	forms.NewSelectOption("3", "Grace Hopper"),
}

func searchPeople(_ *filament.Context, search *string) ([]forms.SelectOption, error) {
	if search == nil {
		return nil, nil
	}
	var matches []forms.SelectOption

	for _, person := range people {
		if strings.Contains(strings.ToLower(person.Label), strings.ToLower(*search)) {
			matches = append(matches, person)
		}
	}

	return matches, nil
}

func resolvePeople(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
	var matches []forms.SelectOption
	for _, person := range people {
		if slices.Contains(values, person.Value) {
			matches = append(matches, person)
		}
	}

	return matches, nil
}

func TestASelectThatSearchesTheServerLabelsAndValidatesWithItsCallback(t *testing.T) {
	initial := []forms.SelectOption{forms.NewSelectOption("1", "Ada"), forms.NewSelectOption("9", "Former reviewer")}
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"owner": "3", "reviewers": []any{"1", "9"}}, nil
		}).
		Schema([]filament.Component{
			forms.NewSelect("owner").Searchable(true).Options(searchPeople).GetOptionLabelsUsing(resolvePeople),
			forms.NewSelect("reviewers").Multiple(true).Searchable(true).
				Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
					if search == nil && ctx.String("owner") == "3" {
						return initial, nil
					}

					return searchPeople(ctx, search)
				}).
				GetOptionLabelsUsing(resolvePeople),
		}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0.props.searchable", true).
		AssertProp("page.schema.0.schema.0.props.searchesServer", true).
		AssertProp("page.schema.0.schema.0.props.options", []any{}).
		AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]any{"3": "Grace Hopper"}).
		AssertProp("page.schema.0.schema.1.props.options", initial).
		// Only the resolver can label a selection, even when it appears in the initial options.
		AssertProp("page.schema.0.schema.1.props.optionLabels", map[string]any{"1": "Ada Lovelace", "9": "9"})

	client.PostJSON(methodsURL, map[string]any{"component": "form.owner", "method": "search", "arguments": map[string]any{"search": "AL"}}).
		AssertOK().
		AssertJSONPath("result", []map[string]any{{"value": "2", "label": "Alan Turing"}})

	assertSubmitted(t, submit(client, map[string]any{"owner": "2", "reviewers": []string{"1", "3"}}))
	assertErrors(t, submit(client, map[string]any{"owner": "3", "reviewers": []string{"1", "9"}}), "reviewers")
	assertErrors(t, submit(client, map[string]any{"owner": "9", "reviewers": []string{"1", "9"}}), "owner", "reviewers")
}

func TestASelectOnlyExposesItsLastSearchMethod(t *testing.T) {
	optionsPage := func(*filament.Context, *string, int, int) (forms.SelectOptionPage, error) {
		panic("search ran during configuration")
	}
	field := forms.NewSelect("owner").Options(searchPeople).Options(optionsPage)
	if err := field.Validate(); err == nil || !strings.Contains(err.Error(), "GetOptionLabelsUsing") {
		t.Fatalf("missing label resolver: got %v, want a GetOptionLabelsUsing error", err)
	}
	methods := field.Methods()
	if _, ok := methods["optionsPage"]; !ok || len(methods) != 1 {
		t.Fatalf("got %v, want only optionsPage", methods)
	}
	methods = field.Options(searchPeople).Methods()
	if _, ok := methods["search"]; !ok || len(methods) != 1 {
		t.Fatalf("got %v, want only search", methods)
	}
	for _, local := range []*forms.Select{forms.NewSelect("city").Options(optionsPage).Options(people), forms.NewSelect("active").Options(searchPeople).Boolean()} {
		if err := local.Validate(); err != nil || len(local.Methods()) != 0 {
			t.Fatalf("got methods %v and error %v, want local options", local.Methods(), err)
		}
	}
	for _, remote := range []*forms.Select{field, forms.NewSelect("author").Options(optionsPage)} {
		remote.GetOptionLabelsUsing(resolvePeople).WithoutOptionLabelsUsing()
		if err := remote.Validate(); err == nil || len(remote.Methods()) != 1 {
			t.Fatalf("got methods %v and error %v, want remote options without labels", remote.Methods(), err)
		}
		remote.GetOptionLabelsUsing(resolvePeople).Options(people)
		if err := remote.Validate(); err == nil {
			t.Fatal("local options retained a label callback without a validation error")
		}
		remote.WithoutOptionLabelsUsing()
		if err := remote.Validate(); err != nil || len(remote.Methods()) != 0 {
			t.Fatalf("got methods %v and error %v, want no methods or validation errors", remote.Methods(), err)
		}
	}
}

func TestASelectCanBrowsePagesWithoutAllowingTextSearch(t *testing.T) {
	calls := 0
	client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owner").Options(people).
			Options(func(_ *filament.Context, search *string, page, perPage int) (forms.SelectOptionPage, error) {
				calls++
				if search != nil {
					panic("unexpected text search")
				}

				return forms.SelectOptionPage{Options: people}, nil
			}).GetOptionLabelsUsing(resolvePeople),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.searchable", false).
		AssertProp("page.schema.0.schema.0.props.searchesServer", true).
		AssertProp("page.schema.0.schema.0.props.searchesPages", true).
		AssertProp("page.schema.0.schema.0.props.options", []any{})
	request := map[string]any{"component": "form.owner", "method": "optionsPage"}
	for _, search := range []any{"Ada", "", false, 1} {
		request["arguments"] = map[string]any{"search": search, "page": 1}
		client.PostJSON(methodsURL, request).AssertUnprocessable()
	}
	request["arguments"] = map[string]any{"search": nil, "page": 1}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.options", people)
	if calls != 1 {
		t.Fatalf("got %d page loads, want only the browse request", calls)
	}
}

func TestAMultipleSelectWithLocalOptionsIsSearchableUntilSearchableIsFalse(t *testing.T) {
	page := func(_ *filament.Context, _ *string, _, _ int) (forms.SelectOptionPage, error) {
		return forms.SelectOptionPage{Options: people}, nil
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode"),
		forms.NewSelect("tags").Multiple(true).Options(people),
		forms.NewSelect("browsed").Multiple(true).Searchable(false).Options(people),
		forms.NewSelect("following").Multiple(filament.State("mode").Is("many")).Options(people),
		forms.NewSelect("paged").Multiple(true).Options(page).GetOptionLabelsUsing(resolvePeople),
		forms.NewSelect("remote").Multiple(true).Options(searchPeople).GetOptionLabelsUsing(resolvePeople),
	}))
	fields := client.Get(editPage).AssertOK().Prop[[]map[string]any]("page.schema.0.schema")
	searchable := []any{}
	for _, field := range fields[1:] {
		searchable = append(searchable, field["props"].(map[string]any)["searchable"])
	}
	assertJSONEqual(t, searchable, []bool{true, false, false, false, false})
	expressions := fields[3]["expressions"].(map[string]any)
	assertJSONEqual(t, expressions["searchable"], expressions["multiple"])
	client.PostJSON(methodsURL, map[string]any{"component": "form.paged", "method": "optionsPage", "arguments": map[string]any{"search": "Ada", "page": 1}}).AssertUnprocessable()
}

func TestASelectChecksDynamicSearchabilityBeforeLoadingResults(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode"),
		forms.NewSelect("owner").Options(searchPeople).GetOptionLabelsUsing(resolvePeople).
			Searchable(filament.State("mode").Is("search")),
		forms.NewSelect("author").Searchable(func(ctx *filament.Context) (bool, error) {
			return ctx.String("mode") == "search", nil
		}).Options(func(ctx *filament.Context, search *string, page, perPage int) (forms.SelectOptionPage, error) {
			options, err := searchPeople(ctx, search)

			return forms.SelectOptionPage{Options: options}, err
		}).GetOptionLabelsUsing(resolvePeople),
	}))
	for component, method := range map[string]string{"form.owner": "search", "form.author": "optionsPage"} {
		request := map[string]any{"component": component, "method": method, "arguments": map[string]any{"search": "Ada", "page": 1}}
		client.PostJSON(methodsURL, request).AssertUnprocessable()
		request["state"] = map[string]any{"mode": "search"}
		client.PostJSON(methodsURL, request).AssertOK()
	}
}

func TestASelectIsolatesPaginatedSearchAndResolvesThePageSizeInScope(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewSection("Team").Key("team").StatePath("team").Schema([]filament.Component{
			forms.NewTextInput("country").Default("fr").Disabled(true),
			forms.NewSelect("owner").
				OptionsLimit(filament.When(filament.State("country").Is("fr"), 2, 1)).
				Searchable(true).
				Options(func(ctx *filament.Context, search *string, page, perPage int) (forms.SelectOptionPage, error) {
					ctx.Set("country", "changed")

					return forms.SelectOptionPage{Options: []forms.SelectOption{forms.NewSelectOption("1", fmt.Sprintf("%s:%d:%d", *search, page, perPage))}}, nil
				}).
				DisableOptionWhen(func(ctx *filament.Context, _, _ string) (bool, error) { return ctx.String("country") == "fr", nil }).
				GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) { panic("search resolved labels") }),
		}),
	}))
	request := map[string]any{
		"component": "form.team.owner", "method": "optionsPage",
		"arguments": map[string]any{"search": "Ada", "page": 4294967295, "perPage": 999},
		"state":     map[string]any{"team.country": "forged", "team.owner": "1"},
	}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", map[string]any{
		"options": []map[string]any{{"value": "1", "label": "Ada:4294967295:2", "disabled": true}}, "hasMore": false,
	})
	for _, page := range []any{nil, "1", -1, 0, 1.5, 4294967296} {
		request["arguments"] = map[string]any{"search": "Ada", "page": page}
		client.PostJSON(methodsURL, request).AssertUnprocessable()
	}
	request["arguments"] = map[string]any{"page": 1}
	client.PostJSON(methodsURL, request).AssertUnprocessable()
}

func TestASelectRejectsOversizedSearchPagesIncludingGroupedOptions(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owner").OptionsLimit(2).
			Searchable(true).
			Options(func(*filament.Context, *string, int, int) (forms.SelectOptionPage, error) {
				return forms.SelectOptionPage{Options: []forms.SelectOption{forms.NewSelectOptionGroup("People", people...)}}, nil
			}).GetOptionLabelsUsing(resolvePeople),
	}))
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.owner", "method": "optionsPage", "arguments": map[string]any{"search": "Ada", "page": 1},
	}).AssertStatus(500)
}

func TestASelectLoadsOnePageAndALookaheadRowAndBatchesLabelsSeparately(t *testing.T) {
	options := func(users []panelUser) []forms.SelectOption {
		results := make([]forms.SelectOption, 0, len(users))
		for _, user := range users {
			results = append(results, forms.NewSelectOption(user.ID, user.Name))
		}

		return results
	}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("authors").Multiple(true).Default([]string{"1", "10000"}).
			Searchable(true).
			Options(func(ctx *filament.Context, search *string, page, perPage int) (forms.SelectOptionPage, error) {
				query := model.Query[panelUser]()
				if search != nil {
					query = query.Where("name", "like", "%"+*search+"%")
				}
				authors, err := query.OrderBy("name").OrderBy("id").
					SimplePaginate(ctx, pagination.Page{Number: page, Size: perPage})
				if err != nil {
					return forms.SelectOptionPage{}, err
				}

				return forms.SelectOptionPage{Options: options(authors.Items()), HasMore: authors.HasMorePages()}, nil
			}).GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
			users, err := model.Query[panelUser]().WhereIn("id", values).Get(ctx)

			return options(users), err
		}),
	})
	var queries []string
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "panel_users") {
			queries = append(queries, query.SQL)
		}
	}, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{form})))
	for start := 1; start <= 10000; start += 200 {
		rows := make([]db.Values, 200)
		for index := range rows {
			id := start + index
			rows[index] = db.Values{"id": id, "name": "Ada", "email": fmt.Sprintf("%d@example.com", id), "password": ""}
		}
		if err := db.Table("panel_users").Insert(client.Context(), rows...); err != nil {
			t.Fatal(err)
		}
	}
	queries = nil
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.options", []any{}).
		AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]any{"1": "Ada", "10000": "Ada"})
	if len(queries) != 1 {
		t.Fatalf("got %v, want one label query", queries)
	}
	for _, page := range []int{1, 2, 200} {
		queries = nil
		client.PostJSON(methodsURL, map[string]any{
			"component": "form.authors", "method": "optionsPage", "arguments": map[string]any{"search": "Ada", "page": page},
			"state": map[string]any{"authors": []string{"1", "10000"}},
		}).AssertOK().AssertJSONCount("result.options", 50).AssertJSONPath("result.options.0.value", fmt.Sprint((page-1)*50+1)).
			AssertJSONPath("result.options.49.value", fmt.Sprint(page*50)).AssertJSONPath("result.hasMore", page < 200)
		if len(queries) != 1 || !strings.Contains(queries[0], " limit 51") {
			t.Fatalf("got %v, want one query limited to 51 rows", queries)
		}
	}
}

func TestARemoteResolverCannotMutateTheExpectedIDsOrTheirOrder(t *testing.T) {
	var resolved []string
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewSelect("owners").Multiple(true).Searchable(true).Options(searchPeople).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				values[0] = "injected"
				return []forms.SelectOption{forms.NewSelectOption("01", "Leading one"), forms.NewSelectOption("1", "One"), forms.NewSelectOption("injected", "Unrequested")}, nil
			}).DisableOptionWhen(func(_ *filament.Context, value, label string) (bool, error) {
			resolved = append(resolved, value)
			return false, nil
		}),
	}))
	assertSubmitted(t, submit(client, map[string]any{"owners": []string{"1", "01"}}))
	assertJSONEqual(t, submitted, map[string]any{"owners": []string{"1", "01"}})
	if diff := gocmp.Diff([]string{"1", "01"}, resolved); diff != "" {
		t.Fatalf("predicate values (-want +got):\n%s", diff)
	}
}

func TestAMultipleSelectBoundsResolutionBatches(t *testing.T) {
	lookups := 0

	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owners").
			Multiple(true).
			Searchable(true).
			Options(searchPeople).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				lookups++
				options := []forms.SelectOption{}
				for _, value := range values {
					if value != "nope" {
						options = append(options, forms.NewSelectOption(value, "Person "+value))
					}
				}

				return options, nil
			}),
	}))

	client.Get(editPage).AssertOK()
	assertSubmitted(t, submit(client, map[string]any{"owners": []string{}}))
	if lookups != 0 {
		t.Fatalf("empty selections ran %d resolvers, want none", lookups)
	}

	// laravel-go allows 1000 fields in a request.
	duplicates := make([]string, 500)
	for index := range duplicates {
		duplicates[index] = "1"
	}

	assertErrors(t, submit(client, map[string]any{"owners": duplicates}), "owners")

	if lookups != 0 {
		t.Fatalf("duplicates looked up %d labels, want none", lookups)
	}

	values := []string{"1", "nope"}
	for id := 2; id < 100; id++ {
		values = append(values, fmt.Sprint(id))
	}

	assertErrors(t, submit(client, map[string]any{"owners": values}), "owners")

	if lookups != 1 {
		t.Fatalf("an invalid batch ran %d resolvers, want 1", lookups)
	}

	// It accepts as many values as it labels when it renders, and more fail
	// without a lookup.
	values = values[:0]
	for id := 1; id <= 101; id++ {
		values = append(values, fmt.Sprint(id))
	}

	lookups = 0
	assertSubmitted(t, submit(client, map[string]any{"owners": values[:100]}))
	assertErrors(t, submit(client, map[string]any{"owners": values}), "owners")

	if lookups != 1 {
		t.Fatalf("100 and 101 values ran %d resolvers, want 1", lookups)
	}

	// Rendering labels each value the browser holds once, and only the first
	// ones.
	lookups = 0
	many := make([]string, 0, 398)
	for id := 2; id < 400; id++ {
		many = append(many, fmt.Sprint(id))
	}

	repeated := append(slices.Clone(duplicates[:300]), many...)

	client.PostJSON(methodsURL, update("owners", map[string]any{"owners": repeated})).AssertOK()

	if lookups != 1 {
		t.Fatalf("rendering ran %d resolvers, want 1", lookups)
	}

	assertSubmitted(t, submit(client, map[string]any{"owners": []string{"1", "2"}}))
}

func TestASelectsMultipleSearchableAndDefaultCanComeFromCallbacks(t *testing.T) {
	var submitted map[string]any

	team := func(ctx *filament.Context) (bool, error) { return ctx.String("plan") == "team", nil }
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"plan": "team", "tags": "a"}, nil
		}).
		SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
			submitted = ctx.State.All()

			return nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("plan").Live(true),
			forms.NewSelect("tags").
				Options([]forms.SelectOption{forms.NewSelectOption("a", "A"), forms.NewSelectOption("b", "B")}).
				Multiple(team).
				Searchable(team),
			forms.NewSelect("role").
				Options([]forms.SelectOption{forms.NewSelectOption("editor", "Editor"), forms.NewSelectOption("viewer", "Viewer")}).
				Default(func(*filament.Context) (string, error) { return "editor", nil }),
		}))

	// A filled value of the other shape becomes this one's.
	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state.tags", []any{"a"}).
		AssertProp("page.schema.0.props.state.role", "editor").
		AssertProp("page.schema.0.schema.1.props.multiple", true).
		AssertProp("page.schema.0.schema.1.props.searchable", true)

	// When the plan changes, the browser gets the value in the new shape and
	// the new props.
	client.PostJSON(methodsURL, update("plan", map[string]any{"plan": "solo", "tags": []any{"b", "a"}, "role": "viewer"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"tags": "b"}).
		AssertJSONPath("schema.1.props.multiple", false).
		AssertJSONPath("schema.1.props.searchable", false)

	assertErrors(t, submit(client, map[string]any{"plan": "team", "tags": "a", "role": "viewer"}), "tags")
	assertSubmitted(t, submit(client, map[string]any{"plan": "solo", "tags": "a", "role": "viewer"}))
	assertJSONEqual(t, submitted, map[string]any{"plan": "solo", "role": "viewer", "tags": "a"})
}

func TestAnEmptyScalarDefaultMeansNoSelectionInTheCurrentMode(t *testing.T) {
	client := newRawInputPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"loaded": ""}, nil }).
		Schema([]filament.Component{
			forms.NewSelect("fixed").Default(""),
			forms.NewSelect("derived").Default(func(*filament.Context) (string, error) { return "", nil }),
			forms.NewSelect("multiple").Multiple(true).Default(""),
			forms.NewSelect("loaded").Default("draft"),
			forms.NewSelect("transformed").Default("").FillUsing(func(_ *filament.Context, value any) (any, error) {
				if value == "" {
					return "draft", nil
				}

				return value, nil
			}),
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"fixed": nil, "derived": nil, "multiple": []any{}, "loaded": "", "transformed": "draft",
	})
}

func TestASelectsConversionAndDefaultReadEarlierFieldsAsConvertedOrDefaulted(t *testing.T) {
	var submitted map[string]any

	multiple := func(ctx *filament.Context) (bool, error) { return ctx.String("plan") == "1", nil }
	fields := func() []filament.Component {
		return []filament.Component{
			forms.NewSelect("plan").Options([]forms.SelectOption{forms.NewSelectOption("1", "Pro"), forms.NewSelectOption("2", "Solo")}),
			forms.NewSelect("features").
				Options([]forms.SelectOption{forms.NewSelectOption("a", "A"), forms.NewSelectOption("b", "B")}).
				Multiple(multiple),
		}
	}

	// A default the plan gets is what the features see.
	defaulted := fields()
	defaulted[0] = defaulted[0].(*forms.Select).Default("1")
	client := newPage(t, forms.NewForm("form").
		SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
			submitted = ctx.State.All()

			return nil
		}).
		Schema(defaulted))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state.features", []any{}).
		AssertProp("page.schema.0.schema.1.props.multiple", true)

	// A browser that still holds a multiple select as nil submits it empty.
	assertSubmitted(t, submit(client, map[string]any{"plan": "1", "features": nil}))
	assertJSONEqual(t, submitted, map[string]any{"plan": "1", "features": []any{}})

	// A filled number the plan converts to text is what the features see, so
	// they keep both.
	client = newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"plan": 1, "features": []any{"a", "b"}}, nil
		}).
		Schema(fields()))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state.plan", "1").
		AssertProp("page.schema.0.props.state.features", []any{"a", "b"})
}
