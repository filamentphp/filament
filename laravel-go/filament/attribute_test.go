package filament_test

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"os"
	"reflect"
	"regexp"
	"slices"
	"strconv"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/webtest"
)

type orderAttribute string

const (
	orderTotal   orderAttribute = "total"
	orderState   orderAttribute = "status"
	orderCountry orderAttribute = "country"
)

func (a orderAttribute) Attribute() *filament.Attribute {
	attribute := filament.NewAttribute(string(a))
	switch a {
	case orderTotal:
		return attribute.Label("Order total").
			Rules([]validation.Rule{rule.Numeric}).
			Rules([]validation.Rule{rule.Min(0)}).
			Sortable(true).
			Description("Amount in cents")
	case orderState:
		return attribute.DependsOn(orderCountry).Searchable(true)
	}

	return attribute
}

type attributeStatus string

const (
	statusPending attributeStatus = "pending"
	statusPaid    attributeStatus = "paid"
)

func (s attributeStatus) Label() string {
	if s == statusPending {
		return "Pending"
	}

	return "Paid"
}

func (attributeStatus) Options() []forms.SelectOption {
	return forms.SelectOptions(statusPending, statusPaid)
}

type attributePriority int

func (attributePriority) Label() string { return "High" }

func (attributePriority) Options() []forms.SelectOption {
	return forms.SelectOptions(attributePriority(1))
}

func TestAttributesDescribeAnIndependentRecord(t *testing.T) {
	type order struct {
		Total   int
		Status  *attributeStatus
		Country string
	}
	var record *order
	ctx := &filament.Context{Context: t.Context()}
	var got []map[string]any
	for _, name := range []orderAttribute{orderTotal, orderState, orderCountry} {
		attribute := name.Attribute()
		nullable, found := attribute.IsNullable(record)
		if !found {
			t.Fatalf("missing field %s", name)
		}
		options := []any{}
		for _, option := range attributeResult(attribute.GetOptions(ctx, record)) {
			options = append(options, option.Key())
		}
		got = append(got, map[string]any{
			"name": attribute.Name(), "label": attributeResult(attribute.GetLabel(ctx)), "ruleCount": len(attributeResult(attribute.GetRules(ctx))),
			"sortable": attributeResult(attribute.IsSortable(ctx)), "searchable": attributeResult(attribute.IsSearchable(ctx)),
			"dependencies": append([]string{}, attribute.Dependencies()...), "description": attributeResult(attribute.GetDescription(ctx)),
			"nullable": nullable, "options": options,
		})
	}
	data, err := os.ReadFile("../../conformance/attributes.json")
	if err != nil {
		t.Fatal(err)
	}
	var want []map[string]any
	if err := json.Unmarshal(data, &want); err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, got, want)
	if got := orderTotal.Attribute().Type(order{}); got != reflect.TypeFor[int]() {
		t.Fatalf("got %v, want int", got)
	}
}

func attributeResult[T any](value T, err error) T {
	if err != nil {
		panic(err)
	}

	return value
}

func TestAttributeOptionsOverrideAndRestoreFieldInference(t *testing.T) {
	record := struct {
		State    *attributeStatus `db:"status"`
		Country  string           `db:"-"`
		Priority attributePriority
	}{}
	ctx := &filament.Context{Context: t.Context()}
	attribute := orderState.Attribute()
	if got := attribute.Type(&record); got != reflect.TypeFor[attributeStatus]() {
		t.Fatalf("got %v, want attributeStatus", got)
	}
	if _, found := orderCountry.Attribute().IsNullable(record); found || orderCountry.Attribute().Type(record) != nil {
		t.Fatal("inferred a skipped field")
	}
	attribute.Options([][2]string{{"held", "On hold"}})
	assertJSONEqual(t, attributeResult(attribute.GetOptions(ctx, record)), []forms.SelectOption{forms.NewSelectOption("held", "On hold")})
	attribute.Options([]forms.SelectOption{})
	assertJSONEqual(t, attributeResult(attribute.GetOptions(ctx, record)), []forms.SelectOption{})
	attribute.WithoutOptions()
	options := attributeResult(attribute.GetOptions(ctx, record))
	assertJSONEqual(t, options, []forms.SelectOption{{Value: "pending", Label: "Pending"}, {Value: "paid", Label: "Paid"}})
	if got := options[0].Key(); got != statusPending {
		t.Fatalf("got %T(%v), want statusPending", got, got)
	}
	priority := filament.NewAttribute("priority")
	if got := attributeResult(priority.GetOptions(ctx, record))[0].Key(); got != attributePriority(1) {
		t.Fatalf("got %T(%v), want attributePriority(1)", got, got)
	}
}

func TestAttributeCallbacksRunOnlyWhenRequested(t *testing.T) {
	ctx := &filament.Context{Context: t.Context()}
	failure := errors.New("policy unavailable")
	calls := 0
	attribute := orderState.Attribute().
		AuthorizeView(func(*filament.Context) error { return auth.DenyAsNotFound() }).
		AuthorizeUpdate(func(*filament.Context) error { calls++; return failure }).
		Sortable(func(context.Context) (bool, error) { calls++; return true, nil }).
		Searchable(false).
		DependsOn("region").
		Options(func(*filament.Context) ([]forms.SelectOption, error) {
			calls++

			return forms.SelectOptions(statusPaid), nil
		}).
		RulesWhen(func(*filament.Context) ([]validation.Rule, error) { calls++; return nil, failure }, false).
		Label(func(*filament.Context) (string, error) { calls++; return "Old", nil }).Label("State")
	assertJSONEqual(t, attribute.Dependencies(), []string{"region"})
	assertJSONEqual(t, attributeResult(attribute.GetLabel(ctx)), "State")
	if len(attributeResult(attribute.GetRules(ctx))) != 0 || attributeResult(attribute.IsSearchable(ctx)) || calls != 0 {
		t.Fatal("ran a deferred, disabled or replaced callback")
	}
	assertJSONEqual(t, attributeResult(attribute.GetOptions(ctx, nil)), []forms.SelectOption{{Value: "paid", Label: "Paid"}})
	if !attributeResult(attribute.IsSortable(ctx)) || !errors.Is(attribute.UpdateAuthorization(ctx, nil), failure) || calls != 3 {
		t.Fatal("expected options, sort and update callbacks")
	}
	type labelKey struct{}
	ctx.Context = context.WithValue(ctx.Context, labelKey{}, "Current status")
	attribute.Label(func(ctx *filament.Context) (string, error) {
		return ctx.Value(labelKey{}).(string), nil
	}).RulesWhen(func(*filament.Context) ([]validation.Rule, error) {
		return []validation.Rule{rule.Required}, nil
	}, true)
	assertJSONEqual(t, attributeResult(attribute.GetLabel(ctx)), "Current status")
	if len(attributeResult(attribute.GetRules(ctx))) != 1 {
		t.Fatal("expected the enabled rule only")
	}
	if err := attribute.AuthorizeUpdate(nil).UpdateAuthorization(ctx, nil); err != nil {
		t.Fatal(err)
	}
	if denial, ok := errors.AsType[*auth.Denial](attribute.ViewAuthorization(ctx, nil)); !ok || denial.Status != 404 {
		t.Fatalf("got %v, want a 404 denial", denial)
	}
}

type invoiceAttribute string

const (
	invoiceTotal   invoiceAttribute = "total"
	invoiceStatus  invoiceAttribute = "status"
	invoiceNotes   invoiceAttribute = "notes"
	invoiceCountry invoiceAttribute = "country"
)

func (a invoiceAttribute) Attribute() *filament.Attribute {
	attribute := filament.NewAttribute(string(a))
	switch a {
	case invoiceTotal:
		return attribute.Label("Invoice total").
			Rules([]validation.Rule{rule.Numeric}).
			Rules([]validation.Rule{atLeast(0)}).
			RulesWhen([]validation.Rule{atMost(1000)}, func(*filament.Context) (bool, error) { return true, nil }).
			RulesWhen([]validation.Rule{rule.Integer}, false).
			Sortable(true)
	case invoiceStatus:
		return attribute.Label("Payment status").
			Options([][2]string{{"pending", "Pending"}, {"paid", "Paid"}})
	case invoiceNotes:
		return attribute.Label("Payment notes").
			Rules([]validation.Rule{rule.Min(3)})
	}

	return attribute
}

func TestComponentsBuiltFromAnAttributeCopyItsSettingsUntilTheComponentOverridesThem(t *testing.T) {
	data, err := os.ReadFile("../../conformance/attribute-components.json")
	if err != nil {
		t.Fatal(err)
	}
	var want map[string][]map[string]any
	if err := json.Unmarshal(data, &want); err != nil {
		t.Fatal(err)
	}
	fields := []struct {
		form, name string
		field      interface {
			filament.Field
			AttributeCase() filament.HasAttribute
		}
	}{
		{"create", "total", forms.NewTextInputFromAttribute(invoiceTotal)},
		{"refund", "total", forms.NewTextInputFromAttribute(invoiceTotal).Label("Refund amount").Rules([]validation.Rule{atMost(100)})},
		{"plain", "total", forms.NewTextInput("total")},
		{"status", "status", forms.NewSelectFromAttribute(invoiceStatus)},
		{"notes", "notes", forms.NewTextareaFromAttribute(invoiceNotes).MaxLength(12)},
	}
	columns := []*tables.TextColumn{
		tables.NewTextColumnFromAttribute(invoiceTotal),
		tables.NewTextColumnFromAttribute(invoiceTotal).Label("Amount"),
		tables.NewTextColumn("total"),
	}
	entry := infolists.NewTextEntryFromAttribute(invoiceStatus)
	selectFilter, textFilter := filters.NewSelectFilterFromAttribute(invoiceStatus), filters.NewTextFilterFromAttribute(invoiceCountry)
	components := []filament.Component{}
	for _, test := range fields {
		components = append(components, forms.NewForm(test.form).
			SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
			Schema([]filament.Component{test.field}))
	}
	noRecords := func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }
	for index, column := range columns {
		components = append(components, tables.NewTable().Key(fmt.Sprintf("table%d", index)).Columns(column).Records(noRecords))
	}
	components = append(components, entry, tables.NewTable().Key("filters").
		Columns(tables.NewTextColumn("status"), tables.NewTextColumn("country")).
		Filters([]filament.ListFilter{selectFilter, textFilter}).
		Records(noRecords))
	client := newPage(t, components...)
	var page struct {
		Schema []struct {
			Props  map[string]any
			Schema []struct{ Props map[string]any }
		}
	}
	data, err = json.Marshal(client.WithHeader("X-Inertia", "true").Get(editPage).AssertOK().JSON[map[string]any]()["props"].(map[string]any)["page"])
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &page); err != nil {
		t.Fatal(err)
	}
	schema := page.Schema
	got := map[string][]map[string]any{}
	for index, test := range fields {
		outcomes := map[string][]string{"valid": {}, "invalid": {}}
		for _, outcome := range []string{"valid", "invalid"} {
			for _, value := range want["fields"][index][outcome].([]any) {
				body := client.PostJSON(editPage, map[string]any{"component": test.form, "method": "submit", "state": map[string]any{test.name: value}}).
					AssertOK().JSON[map[string]any]()
				if _, invalid := body["errors"]; invalid {
					outcomes["invalid"] = append(outcomes["invalid"], value.(string))
				} else {
					outcomes["valid"] = append(outcomes["valid"], value.(string))
				}
			}
		}
		got["fields"] = append(got["fields"], map[string]any{
			"form": test.form, "description": want["fields"][index]["description"], "case": invoiceCase(test.field.AttributeCase()),
			"label": schema[index].Schema[0].Props["label"], "valid": outcomes["valid"], "invalid": outcomes["invalid"],
		})
	}
	for index, column := range columns {
		header := schema[len(fields)+index].Props["columns"].([]any)[0].(map[string]any)
		got["columns"] = append(got["columns"], map[string]any{
			"description": want["columns"][index]["description"], "case": invoiceCase(column.AttributeCase()),
			"label": header["label"], "sortable": header["sortable"],
		})
	}
	got["entries"] = []map[string]any{{
		"description": want["entries"][0]["description"], "case": invoiceCase(entry.AttributeCase()),
		"label": schema[len(fields)+len(columns)].Props["label"],
	}}
	controls := schema[len(fields)+len(columns)+1].Props["filters"].([]any)
	for index, attributeCase := range []filament.HasAttribute{selectFilter.AttributeCase(), textFilter.AttributeCase()} {
		var options []any
		if choices, ok := controls[index].(map[string]any)["props"].(map[string]any)["options"].([]any); ok && index == 0 {
			options = []any{}
			for _, choice := range choices {
				options = append(options, choice.(map[string]any)["value"])
			}
		}
		got["filters"] = append(got["filters"], map[string]any{
			"description": want["filters"][index]["description"], "case": invoiceCase(attributeCase), "options": options,
		})
	}
	assertJSONEqual(t, got, want)
}

// atLeast and atMost compare a number submitted as text by its value, since
// rule.Min and rule.Max count a text value's characters.
func atLeast(limit float64) validation.Rule {
	return rule.Func(func(_ context.Context, field validation.Field) error {
		if number, ok := field.Number(); ok && number < limit {
			return field.Fail(fmt.Sprintf("The total must be at least %v.", limit))
		}

		return nil
	})
}

func atMost(limit float64) validation.Rule {
	return rule.Func(func(_ context.Context, field validation.Field) error {
		if number, ok := field.Number(); ok && number > limit {
			return field.Fail(fmt.Sprintf("The total must not be greater than %v.", limit))
		}

		return nil
	})
}

func invoiceCase(attributeCase filament.HasAttribute) any {
	if attributeCase == nil {
		return nil
	}

	return string(attributeCase.(invoiceAttribute))
}

type shippingAttribute string

const shippingCost shippingAttribute = "cost"

func (a shippingAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).
		Label(func(ctx *filament.Context) (string, error) {
			return "Cost in " + cmp.Or(ctx.Request().URL.Query().Get("currency"), "GBP"), nil
		}).
		Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
			limit, err := strconv.Atoi(cmp.Or(ctx.Request().URL.Query().Get("limit"), "10"))

			return []validation.Rule{rule.Numeric, atMost(float64(limit))}, err
		})
}

func TestAttributeCallbacksCopiedToAFieldRunForEachRequest(t *testing.T) {
	field := forms.NewTextInputFromAttribute(shippingCost)
	if got := field.AttributeCase(); got != shippingCost {
		t.Fatalf("got %v, want shippingCost", got)
	}
	if got := forms.NewTextInput("cost").AttributeCase(); got != nil {
		t.Fatalf("got %v, want nil for a field made with a name", got)
	}
	client := newPage(t, forms.NewForm("form").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{field}))
	inertia := client.WithHeader("X-Inertia", "true")
	inertia.Get(editPage+"?currency=EUR").AssertOK().AssertJSONPath("props.page.schema.0.schema.0.props.label", "Cost in EUR")
	inertia.Get(editPage).AssertOK().AssertJSONPath("props.page.schema.0.schema.0.props.label", "Cost in GBP")
	body := map[string]any{"component": "form", "method": "submit", "state": map[string]any{"cost": "15"}}
	assertSubmitted(t, client.PostJSON(editPage+"?limit=20", body))
	assertErrors(t, client.PostJSON(editPage, body), "cost")
}

type inferredAttribute string

func (a inferredAttribute) Attribute() *filament.Attribute {
	attribute := filament.NewAttribute(string(a))
	if a == "stage" {
		return attribute.Options([]forms.SelectOption{})
	}

	return attribute
}

func TestSelectsAndRadiosFromAnAttributeInferOptionsFromTheSubjectUnlessSet(t *testing.T) {
	type inferredOrder struct {
		Status   attributeStatus   `json:"status"`
		Priority attributePriority `json:"priority"`
		Stage    *attributeStatus  `json:"stage"`
		Review   attributeStatus   `json:"review"`
	}

	var submitted inferredOrder
	client := newPage(t,
		forms.NewForm("form").Subject(filament.NewSubject[inferredOrder]()).
			SubmitUsing(func(_ *filament.Context, data inferredOrder) error {
				submitted = data

				return nil
			}).
			Schema([]filament.Component{
				forms.NewSelectFromAttribute(inferredAttribute("status")),
				forms.NewRadioFromAttribute(inferredAttribute("priority")),
				forms.NewSelectFromAttribute(inferredAttribute("stage")),
				forms.NewSelectFromAttribute(inferredAttribute("review")).Options([][2]string{{"held", "On hold"}}),
			}),
		forms.NewForm("plain").Schema([]filament.Component{forms.NewSelectFromAttribute(inferredAttribute("status"))}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.options", []forms.SelectOption{{Value: "pending", Label: "Pending"}, {Value: "paid", Label: "Paid"}}).
		AssertProp("page.schema.0.schema.1.props.options", []forms.SelectOption{{Value: "1", Label: "High"}}).
		AssertProp("page.schema.0.schema.2.props.options", []any{}).
		AssertProp("page.schema.0.schema.3.props.options", []forms.SelectOption{{Value: "held", Label: "On hold"}}).
		AssertProp("page.schema.1.schema.0.props.options", []any{})
	submit := func(state map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "state": state})
	}
	assertErrors(t, submit(map[string]any{"status": "refunded", "priority": "1"}), "status")
	assertErrors(t, submit(map[string]any{"stage": "paid"}), "stage")
	assertErrors(t, submit(map[string]any{"review": "paid"}), "review")
	assertSubmitted(t, submit(map[string]any{"status": "paid", "priority": "1", "review": "held"}))
	if submitted.Status != statusPaid || submitted.Priority != 1 || submitted.Review != "held" {
		t.Fatalf("unexpected submitted order: %+v", submitted)
	}
}

// accessOrderMigration creates the access tests' table before each test's transaction starts, since MySQL commits a
// transaction that creates a table.
var accessOrderMigration = db.Migration{Name: "2026_12_26_000000_create_access_orders", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "access_orders", func(columns *schema.Blueprint) {
		columns.ID()
		columns.String("status")
		columns.BigInteger("total")
		columns.String("note")
	})
}}

type accessOrder struct {
	ID     int64
	Status string
	Total  int64
	Note   string
}

type accessCaller struct {
	ID   int64
	Role string
}

func (c accessCaller) AuthIdentifier() string { return strconv.FormatInt(c.ID, 10) }

func (accessCaller) AuthPassword() string { return "" }

func (accessCaller) AuthRememberToken() string { return "" }

type accessOrderAttribute string

const (
	accessOrderTotal  accessOrderAttribute = "total"
	accessOrderNote   accessOrderAttribute = "note"
	accessOrderStatus accessOrderAttribute = "status"
)

func (a accessOrderAttribute) Attribute() *filament.Attribute {
	if a == accessOrderStatus {
		return filament.NewAttribute(string(a)).Options([][2]string{{"paid", "Paid"}, {"disputed", "Disputed"}})
	}
	if a != accessOrderTotal {
		return filament.NewAttribute(string(a))
	}

	return filament.NewAttribute(string(a)).
		Sortable(true).
		AuthorizeView(func(ctx *filament.Context) error {
			order, err := ctx.Subject[accessOrder]()
			if err != nil {
				return err
			}
			role := auth.User[accessCaller](ctx).Role

			return auth.Allow(role != "guest" && (role != "auditor" || order != nil) && (order == nil || order.Status != "disputed" || role == "finance" || role == "auditor"))
		}).
		AuthorizeUpdate(func(ctx *filament.Context) error {
			if auth.User[accessCaller](ctx).Role == "finance" && ctx.PanelID() == "admin" {
				return nil
			}

			return auth.Deny("Only finance can change totals.")
		})
}

func TestAttributeAccessDecisionsApplyToComponentsAndTheResourceAPI(t *testing.T) {
	data, err := os.ReadFile("../../conformance/attribute-access.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Orders  []map[string]any
		Callers []struct {
			Role   string
			Fields []struct {
				Order             int
				Visible, Disabled bool
			}
			Submissions []struct {
				Order  int
				Total  *int64
				Error  *string
				Stored int64
			}
			Cells   []any
			Records []struct {
				Order      int
				Attributes map[string]any
			}
			Columns         []string
			SelectionStatus int
			OpenAPI         []string `json:"openApi"`
		}
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	// Each caller gets a fresh database, as submissions change the orders.
	newOrders := func(t *testing.T) *laraveltest.Client {
		orders := filament.NewResource[accessOrder]().Slug("orders").
			Attributes([]filament.HasAttribute{accessOrderTotal, accessOrderNote, accessOrderStatus}).
			Table(tables.NewTable().Columns(tables.NewTextColumnFromAttribute(accessOrderTotal), tables.NewTextColumn("note"))).
			List(filament.NewRecordList().
				DefaultSort("total").
				Filters([]filament.ListFilter{filters.NewTextFilterFromAttribute(accessOrderTotal).Attribute("note")})).
			API(filament.NewAPI().Only("total", "note"))
		editor := func(key string, id int64) filament.Component {
			return forms.NewForm(key).
				Subject(filament.NewSubject[accessOrder]().ResolveUsing(func(ctx *filament.Context) (*accessOrder, error) {
					record, err := model.Find[accessOrder](ctx, id)

					return &record, err
				})).
				Persistence(filament.NewModelPersistence[accessOrder]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
				Schema([]filament.Component{
					forms.NewTextInputFromAttribute(accessOrderTotal).Integer().Disabled(false).Visible(filament.State("note").IsFilled()),
					forms.NewTextInputFromAttribute(accessOrderNote),
				})
		}
		page := filament.NewPage("orders").Content([]filament.Component{
			editor("order1", 1),
			editor("order2", 2),
			schemas.NewSection("Disputed").Schema(filament.NewSchema(
				infolists.NewTextEntryFromAttribute(accessOrderTotal),
				infolists.NewTextEntry("note"),
			).Subject(orders.GetRecordSubject(2))),
			orders.GetTable().Key("orders"),
		})
		client := newClient(t, filament.NewPanel("admin").CanAccessPanel[accessCaller](true).OpenAPI(true).Resources(orders).Pages(page))
		for _, order := range cases.Orders {
			if err := db.Table("access_orders").Insert(client.Context(), db.Values(order)); err != nil {
				t.Fatal(err)
			}
		}

		return client
	}
	// A JSON number holding 900, which a digest's hexadecimal text can't be.
	disputedTotal := regexp.MustCompile(`[:,\[]"?900"?[,\]}]`)

	for _, caller := range cases.Callers {
		t.Run(caller.Role, func(t *testing.T) {
			client := newOrders(t).ActingAs(&accessCaller{ID: 1, Role: caller.Role})
			api := client.WithHeader("Accept", apiMediaType)
			response := client.WithHeader("X-Inertia", "true").Get("/admin/orders").AssertOK()
			rendered := response.JSON[map[string]any]()["props"].(map[string]any)["page"].(map[string]any)["schema"].([]any)
			node := func(path ...int) map[string]any {
				current := map[string]any{"schema": rendered}
				for _, index := range path {
					current = current["schema"].([]any)[index].(map[string]any)
				}

				return current
			}
			for index, want := range caller.Fields {
				total := node(index, 0)
				disabled, sent := total["props"].(map[string]any)["disabled"].(bool)
				_, held := node(index)["props"].(map[string]any)["state"].(map[string]any)["total"]
				got := map[string]any{"order": want.Order, "visible": total["hidden"] != true, "disabled": disabled || !sent, "held": held}
				assertJSONEqual(t, got, map[string]any{"order": want.Order, "visible": want.Visible, "disabled": want.Disabled, "held": want.Visible})
			}
			// The infolist shows the disputed order.
			if visible := node(2, 0)["hidden"] != true; visible != caller.Fields[1].Visible {
				t.Errorf("the disputed order's total entry is visible: %v, want %v", visible, caller.Fields[1].Visible)
			}
			var wantTotal any
			if caller.Fields[1].Visible {
				wantTotal = cases.Orders[1]["total"]
			}
			entryProps, _ := node(2, 0)["props"].(map[string]any)
			assertJSONEqual(t, entryProps["state"], wantTotal)
			assertJSONEqual(t, node(2, 1)["props"].(map[string]any)["state"], "Late")
			if !caller.Fields[1].Visible && disputedTotal.MatchString(response.Body) {
				t.Error("the page sent the disputed order's total")
			}

			table := client.PostJSON("/admin/orders", call("orders", "getRecords", map[string]any{}, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
			var columns []string
			for _, column := range table["columns"].([]any) {
				columns = append(columns, column.(map[string]any)["name"].(string))
			}
			totalColumn := slices.Index(columns, "total")
			var cells []any
			for _, record := range table["records"].([]any) {
				if totalColumn < 0 {
					cells = append(cells, nil)
				} else {
					cells = append(cells, record.(map[string]any)["cells"].([]any)[totalColumn].(map[string]any)["props"].(map[string]any)["state"])
				}
			}
			assertJSONEqual(t, columns, caller.Columns)
			assertJSONEqual(t, cells, caller.Cells)

			for _, record := range caller.Records {
				api.Get(fmt.Sprintf("/api/admin/orders/%d", record.Order)).AssertOK().AssertJSONPath("data.attributes", record.Attributes)
			}
			api.Get("/api/admin/orders?sort=total").AssertStatus(caller.SelectionStatus)
			// The filter matches notes, so only the attribute's view decision can refuse it.
			api.Get("/api/admin/orders?filter[total]=Gift").AssertStatus(caller.SelectionStatus)
			paths := client.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()["paths"].(map[string]any)
			for _, path := range []string{"/api/admin/orders/{key}", "/api/admin/orders"} {
				data := paths[path].(map[string]any)["get"].(map[string]any)["responses"].(map[string]any)["200"].(map[string]any)["content"].(map[string]any)[apiMediaType].(map[string]any)["schema"].(map[string]any)["properties"].(map[string]any)["data"].(map[string]any)
				if items, ok := data["items"].(map[string]any); ok {
					data = items
				}
				properties := data["properties"].(map[string]any)["attributes"].(map[string]any)["properties"].(map[string]any)
				assertJSONEqual(t, slices.Sorted(maps.Keys(properties)), slices.Sorted(slices.Values(caller.OpenAPI)))
			}

			for _, submission := range caller.Submissions {
				state := node(submission.Order - 1)["props"].(map[string]any)["state"].(map[string]any)
				// Send the total in the representation the browser received, as a disabled field does.
				total := state["total"]
				if submission.Total != nil {
					total = *submission.Total
					if _, text := state["total"].(string); text {
						total = strconv.FormatInt(*submission.Total, 10)
					}
				}
				body := client.PostJSON("/admin/orders", map[string]any{
					"component": fmt.Sprintf("order%d", submission.Order), "method": "submit",
					"state": map[string]any{"total": total, "note": "Changed"},
				}).AssertOK().JSON[map[string]any]()
				var message any
				if errors, ok := body["errors"].(map[string]any); ok {
					message = errors["total"]
				}
				assertJSONEqual(t, message, submission.Error)
				stored, err := model.Find[accessOrder](client.Context(), submission.Order)
				if err != nil {
					t.Fatal(err)
				}
				note := "Changed"
				if submission.Error != nil {
					note = cases.Orders[submission.Order-1]["note"].(string)
				}
				assertJSONEqual(t, map[string]any{"total": stored.Total, "note": stored.Note}, map[string]any{"total": submission.Stored, "note": note})
			}
		})
	}
}

type lockedAttribute string

func (a lockedAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).AuthorizeUpdate(func(*filament.Context) error {
		return auth.Deny("Locked.")
	})
}

func TestAnUpdateDeniedRepeaterAcceptsItsUnchangedItemKeys(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"lines": []any{map[string]any{"name": "Gift wrap"}}}, nil
		}).
		Schema([]filament.Component{
			forms.NewRepeaterFromAttribute(lockedAttribute("lines")).DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
			forms.NewTextInput("note"),
		}))

	// The browser holds the repeater as its item keys.
	assertSubmitted(t, submit(client, map[string]any{"lines": []any{"0"}, "lines.0.name": "Gift wrap", "note": "Changed"}))
	errors := assertErrors(t, submit(client, map[string]any{"lines": []any{"0", "new"}, "lines.0.name": "Gift wrap", "lines.new.name": "Rush", "note": "Added"}), "lines")
	assertJSONEqual(t, errors["lines"], "Locked.")
}
