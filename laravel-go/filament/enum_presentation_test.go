package filament_test

import (
	"context"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

type localizedStatus string

func (localizedStatus) String() string { return "Display only" }
func (localizedStatus) Label() string  { panic("used a static label instead of the request locale") }

func (localizedStatus) Description() string {
	panic("used a static description instead of the request locale")
}

func (localizedStatus) LabelContext(ctx context.Context) string {
	return lang.Locale(ctx) + " label"
}

func (localizedStatus) DescriptionContext(ctx context.Context) string {
	return lang.Locale(ctx) + " description"
}

func TestEnumPresentationKeepsRequestTranslationsOutOfDetachedRepeaterTemplates(t *testing.T) {
	const sent localizedStatus = "sent"
	options := forms.SelectOptions(sent)
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("groups").DefaultItems(0).Simple(forms.NewSelect("status").Options([]forms.SelectOption{forms.NewSelectOptionGroup("Orders", options...)})),
		forms.NewRepeater("fixed").DefaultItems(0).Simple(forms.NewRadio("status").Options(options)),
		forms.NewRepeater("conditional").DefaultItems(0).Simple(forms.NewSelect("status").Options(filament.When(filament.State("active").IsTrue(), options, nil))),
		forms.NewRepeater("cases").DefaultItems(0).Simple(forms.NewRadio("status").Options(filament.Switch(filament.State("mode"), forms.SelectOptions(shipped), filament.Case("other", options)))),
		forms.NewRepeater("ordinary").DefaultItems(0).Simple(forms.NewRadio("status").Options(forms.SelectOptions(shipped))),
	}))
	const fields = "page.schema.0.props.localItems.fields."
	client.Get(editPage).AssertOK().
		AssertProp(fields+"groups.mode", "existing").
		AssertProp(fields+"fixed.mode", "existing").
		AssertProp(fields+"conditional.mode", "existing").
		AssertProp(fields+"cases.mode", "existing").
		AssertProp(fields+"ordinary.mode", "create")

	client = newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("orders").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("name"), infolists.NewTextEntry("status").State([]localizedStatus{sent}),
		}),
	}))
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.localItems")
}

func TestEnumPresentationComparesResolvedLabelsForDuplicateRemoteOptions(t *testing.T) {
	duplicate := forms.NewSelectOption(shipped, "Shipped")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("status").Default("sent").Searchable(true).Options(searchPeople).
			GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) {
				return append(forms.SelectOptions(shipped), duplicate), nil
			}),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.optionLabels.sent", "Shipped")
	duplicate = forms.SelectOptions(localizedStatus("sent"))[0]
	client.Get(editPage).AssertStatus(500)
}

func TestEnumPresentationUsesTheCurrentLocaleForFixedAndDynamicChoices(t *testing.T) {
	const sent localizedStatus = "sent"
	options := forms.SelectOptions(sent)
	page := filament.NewPage("edit").Content(filament.NewSchema(
		infolists.NewTextEntry("status").State(sent),
		tables.NewTable().Columns(tables.NewTextColumn("status")).
			Filters([]filament.ListFilter{filters.NewSelectFilter("status").Options(options)}).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: "first", Attributes: map[string]any{"status": sent}}}, nil
			}),
		forms.NewForm("form").Schema([]filament.Component{
			forms.NewSelect("status").Options(options),
			forms.NewRadio("delivery").Options(func(*filament.Context) ([]forms.SelectOption, error) { return options, nil }),
			forms.NewRadio("override").Options(options).Descriptions(map[string]string{"sent": "Explicit"}),
			forms.NewSelect("conditional").Options(filament.When(filament.State("status").IsFilled(), forms.SelectOptions(shipped), options)),
			forms.NewRadio("method").Options(filament.Switch(filament.State("status"), forms.SelectOptions("ready_for_pickup"), filament.Case("sent", options))),
		}),
	))
	client := newClient(t, filament.NewPanel("admin").Pages(page).Middleware(web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request, request.Header.Get("X-Locale"))))
	})))
	for _, locale := range []string{"en", "fr", "en"} {
		choice := map[string]any{"label": locale + " label", "description": locale + " description", "value": "sent"}
		client.WithHeader("X-Locale", locale).Get(editPage).AssertOK().
			AssertProp("page.schema.0.props.items.0.text", locale+" label").
			AssertProp("page.schema.1.props.records.0.cells.0.props.state", locale+" label").
			AssertProp("page.schema.1.props.filters.0.props.options.0", choice).
			AssertProp("page.schema.2.schema.0.props.options.0", choice).
			AssertProp("page.schema.2.schema.1.props.options.0", choice).
			AssertProp("page.schema.2.schema.2.props.descriptions.sent", "Explicit").
			AssertProp("page.schema.2.schema.3.props.options.0", choice).
			AssertProp("page.schema.2.schema.3.expressions.options.if.1.value.0.label", "Shipped").
			AssertProp("page.schema.2.schema.4.props.options.0.label", "Ready for pickup").
			AssertProp("page.schema.2.schema.4.expressions.options.cases.0.1.value.0", choice).
			AssertPropMissing("page.schema.2.schema.4.expressions.descriptions").
			AssertProp("page.schema.2.schema.4.props.descriptions", map[string]any{})
	}
}

type shipmentAttribute string

func (a shipmentAttribute) Attribute() *filament.Attribute {
	attribute := filament.NewAttribute(string(a))
	switch a {
	case "number":
		return attribute.Options([][2]string{{"0", "Free"}})
	case "delivery":
		type delivery string

		return attribute.Options(forms.SelectOptions(delivery("ready_for_pickup")))
	case "owner_id":
		return attribute.Options([]forms.SelectOption{forms.NewSelectOption(projectID(1), "Oak")})
	case "city":
		return attribute.Options(func(*filament.Context) ([]forms.SelectOption, error) {
			panic("display ran a form loader")
		})
	}

	return attribute.Options(forms.SelectOptions(awaitingPickup, shipped))
}

func TestEnumPresentationKeepsServerDefaultsInBrowserExpressions(t *testing.T) {
	const status, number shipmentAttribute = "status", "number"
	selected := filament.State("mode").IsFilled()
	radio := forms.NewRadio("delivery").Options(forms.SelectOptions(shipped)).
		Descriptions(filament.When(selected, map[string]string{"sent": "Explicit"}, nil))
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Live(true),
		infolists.NewTextEntryFromAttribute(status).State(filament.When(selected, "sent", "")),
		infolists.NewTextEntryFromAttribute(number).State(filament.When(selected, "0", "")),
		infolists.NewTextEntry("current").State(shipped).
			Color(filament.When(selected, filament.ColorWarning, filament.Color(""))).
			Icon(filament.When(selected, "other", "")),
		radio.HelperText(func(ctx *filament.Context) (string, error) {
			description, err := radio.Description(ctx, "sent")
			return description.(string), err
		}),
	}))
	client.Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.schema.1.expressions.state").
		AssertProp("page.schema.0.schema.2.expressions.state.entryState.0.if.1.value", "0").
		AssertProp("page.schema.0.schema.3.props.color", "success").
		AssertProp("page.schema.0.schema.3.expressions.color.if.1.value", "warning").
		AssertProp("page.schema.0.schema.3.expressions.color.if.2.value", "success").
		AssertProp("page.schema.0.schema.3.expressions.icon.if.2.value", "heroicon-truck").
		AssertProp("page.schema.0.schema.4.props.helperText", shipped.Description()).
		AssertProp("page.schema.0.schema.4.props.options.0.description", shipped.Description()).
		AssertProp("page.schema.0.schema.4.props.descriptions", map[string]any{}).
		AssertProp("page.schema.0.schema.4.expressions.descriptions.if.1.value.sent", "Explicit").
		AssertProp("page.schema.0.schema.4.expressions.descriptions.if.2.value", map[string]any{})
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "sent"})).AssertOK().
		AssertJSONPath("schema.1.props.items.0.text", "Shipped").
		AssertJSONPath("schema.3.props.icon", "other").
		AssertJSONPath("schema.4.props.helperText", "Explicit").
		AssertJSONPath("schema.4.props.descriptions.sent", "Explicit")
}

func TestEnumPresentationLeavesOrdinaryAttributeValuesAndFormOptionLoadersAlone(t *testing.T) {
	const number, owner, city, delivery shipmentAttribute = "number", "owner_id", "city", "delivery"
	client := newPage(t,
		tables.NewTable().Columns(
			tables.NewTextColumnFromAttribute(number),
			tables.NewTextColumnFromAttribute(owner),
			tables.NewTextColumnFromAttribute(city),
			tables.NewTextColumnFromAttribute(delivery),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: "first", Attributes: map[string]any{"number": 0, "owner_id": 1, "city": "uk", "delivery": "ready_for_pickup"}}}, nil
		}),
		infolists.NewTextEntryFromAttribute(number).State(0),
		infolists.NewTextEntryFromAttribute(owner).State(1),
		infolists.NewTextEntryFromAttribute(city).State("uk"),
		infolists.NewTextEntryFromAttribute(delivery).State("ready_for_pickup"),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", 0).
		AssertProp("page.schema.0.props.records.0.cells.1.props.state", 1).
		AssertProp("page.schema.0.props.records.0.cells.2.props.state", "uk").
		AssertProp("page.schema.0.props.records.0.cells.3.props.state", "Ready for pickup").
		AssertProp("page.schema.1.props.state", 0).
		AssertProp("page.schema.2.props.state", 1).
		AssertProp("page.schema.3.props.state", "uk").
		AssertProp("page.schema.4.props.items.0.text", "Ready for pickup")
}

type unlabeledStatus string

func (unlabeledStatus) Icon() string { return "" }

func TestEnumPresentationPreservesRawItemsAndAppliesOverridesIndependently(t *testing.T) {
	const status shipmentAttribute = "status"
	values := []any{nil, "  ", "pending", "sent", false, 0, unlabeledStatus("ready_to_ship")}
	client := newPage(t,
		tables.NewTable().Columns(
			tables.NewTextColumnFromAttribute(status).State(values).Badge(true).Badge(false).
				Color(func(ctx *filament.Context) (filament.Color, error) {
					if ctx.ColumnState() == "sent" {
						return filament.ColorWarning, nil
					}

					return "", nil
				}),
			tables.NewTextColumn("override").State(shipped).WithoutColor().Icon("old").WithoutIcon().
				FormatStateUsing(func(ctx *filament.Context, state any) (any, error) {
					if state != shipped || ctx.ColumnState() != shipped {
						t.Fatalf("got %v and %v, want original enum", state, ctx.ColumnState())
					}

					return awaitingPickup, nil
				}),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: "first", Attributes: map[string]any{}}}, nil
		}),
		infolists.NewTextEntryFromAttribute(status).State(values).WithoutIcon().Icon("new"),
		infolists.NewTextEntry("override").State(shipped).WithoutColor().WithoutIcon().
			FormatStateUsing(func(ctx *filament.Context, state any) (shippingStatus, error) {
				if state != shipped || ctx.EntryState() != shipped {
					t.Fatalf("got %v and %v, want original enum", state, ctx.EntryState())
				}

				return awaitingPickup, nil
			}),
	)
	client.Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.props.records.0.cells.0.props.badge").
		AssertProp("page.schema.0.props.records.0.cells.0.props.items", []map[string]any{
			{"state": "Awaiting pickup"},
			{"state": "Shipped", "color": "warning", "icon": "heroicon-truck"},
			{"state": false},
			{"state": 0},
			{"state": "Ready to ship"},
		}).
		AssertProp("page.schema.0.props.records.0.cells.1.props", map[string]any{"state": "Awaiting pickup"}).
		AssertProp("page.schema.1.props.items.1.text", "Shipped").
		AssertProp("page.schema.1.props.items.1.icon", "new").
		AssertProp("page.schema.1.props.items.1.color", "success").
		AssertProp("page.schema.1.props.items.4.text", "Ready to ship").
		AssertProp("page.schema.2.props.items.0.text", "Awaiting pickup").
		AssertPropMissing("page.schema.2.props.icon").AssertPropMissing("page.schema.2.props.color")
}

type shippingProject struct {
	ID     int64
	Status shippingStatus
}

func (shippingProject) TableName() string { return "projects" }

func TestEnumPresentationInfersModelChoicesAndKeepsStoredFilterAndSubmissionKeys(t *testing.T) {
	type updateStatus struct {
		Status shippingStatus `json:"status"`
	}

	const status inferredAttribute = "status"
	var submitted updateStatus
	client := newPage(t,
		tables.NewTable().Query[shippingProject](model.Query[shippingProject]()).
			Columns(tables.NewTextColumnFromAttribute(status).Sortable(true).Searchable(true)).
			Filters([]filament.ListFilter{filters.NewSelectFilterFromAttribute(status)}),
		forms.NewForm("form").Subject(filament.NewSubject[shippingProject]()).
			Schema([]filament.Component{forms.NewRadioFromAttribute(status), infolists.NewTextEntryFromAttribute(status).State("sent").Key("preview")}).
			SubmitUsing(func(_ *filament.Context, data updateStatus) error {
				submitted = data

				return nil
			}),
	)
	for _, row := range []project{{ID: 1, Status: "sent"}, {ID: 2, Status: "pending"}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.filters.0.props.options.1.description", shipped.Description()).
		AssertProp("page.schema.1.schema.0.props.options.1.description", shipped.Description()).
		AssertProp("page.schema.1.schema.1.props.items.0.text", "Shipped").
		AssertProp("page.schema.1.schema.1.props.icon", "heroicon-truck")
	arguments := map[string]any{"filters": map[string]any{"status": "sent"}, "sort": "status", "direction": "asc", "page": 1, "perPage": 10}
	client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().
		AssertJSONPath("result.records.0.cells.0.props.state", "Shipped").AssertJSONPath("result.total", 1)
	arguments["search"] = "sent"
	client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().AssertJSONPath("result.total", 1)
	arguments["search"] = "Shipped"
	client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().AssertJSONPath("result.total", 0)
	delete(arguments, "search")
	arguments["filters"] = map[string]any{"status": "Shipped"}
	client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertStatus(422)
	assertSubmitted(t, submit(client, map[string]any{"status": "sent"}))
	if submitted.Status != shipped {
		t.Fatalf("got %v, want %v", submitted.Status, shipped)
	}
}
