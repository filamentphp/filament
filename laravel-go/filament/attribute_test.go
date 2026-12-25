package filament_test

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"reflect"
	"strconv"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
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
	if !attributeResult(attribute.IsSortable(ctx)) || !errors.Is(attribute.UpdateAuthorization(ctx), failure) || calls != 3 {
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
	if err := attribute.AuthorizeUpdate(nil).UpdateAuthorization(ctx); err != nil {
		t.Fatal(err)
	}
	if denial, ok := errors.AsType[*auth.Denial](attribute.ViewAuthorization(ctx)); !ok || denial.Status != 404 {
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
