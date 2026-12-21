package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"reflect"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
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
