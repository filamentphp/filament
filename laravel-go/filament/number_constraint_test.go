package filament_test

import (
	"context"
	"slices"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/webtest"
)

type numberConstraintOrder struct {
	ID    int64
	Total *float64
	Items *int64
	Lines []numberConstraintLine `model:"has_many,foreign_key=order_id,scope=Visible"`
}

func (numberConstraintOrder) TableName() string { return "number_constraint_orders" }

type numberConstraintLine struct {
	ID      int64
	OrderID int64
	Amount  float64
	Hidden  bool
}

func (numberConstraintLine) TableName() string { return "number_constraint_lines" }

func (numberConstraintLine) Visible(query *model.Builder[numberConstraintLine]) *model.Builder[numberConstraintLine] {
	return query.WhereEq("hidden", false)
}

var numberConstraintMigration = db.Migration{Name: "2027_01_01_000001_create_number_constraint_orders", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "number_constraint_orders", func(table *schema.Blueprint) {
		table.Integer("id").Primary()
		table.Decimal("total", 10, 3).Nullable()
		table.Integer("items").Nullable()
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "number_constraint_lines", func(table *schema.Blueprint) {
		table.Integer("id").Primary()
		table.Integer("order_id")
		table.Decimal("amount", 10, 3)
		table.Boolean("hidden")
	})
}}

// seedNumberConstraintOrders stores totals on either side of 100 and 500. Order
// 1's lines average 1.3333…, which rounds to 1.33 at two decimal places, and
// order 2's average exactly 1.33. Order 3 has a hidden line.
func seedNumberConstraintOrders(t *testing.T, client *laraveltest.Client) {
	t.Helper()
	ctx := client.Context()
	if err := db.Table("number_constraint_orders").Insert(ctx,
		db.Values{"id": 1, "total": "99.999", "items": 1},
		db.Values{"id": 2, "total": "100", "items": 3},
		db.Values{"id": 3, "total": "250.5", "items": 4},
		db.Values{"id": 4, "total": "500", "items": 2},
		db.Values{"id": 5, "total": "500.001", "items": 9},
		db.Values{"id": 6, "total": nil, "items": nil},
	); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("number_constraint_lines").Insert(ctx,
		db.Values{"id": 1, "order_id": 1, "amount": "1", "hidden": false},
		db.Values{"id": 2, "order_id": 1, "amount": "1", "hidden": false},
		db.Values{"id": 3, "order_id": 1, "amount": "2", "hidden": false},
		db.Values{"id": 4, "order_id": 2, "amount": "1.33", "hidden": false},
		db.Values{"id": 5, "order_id": 3, "amount": "0.004", "hidden": false},
		db.Values{"id": 6, "order_id": 3, "amount": "0.004", "hidden": false},
		db.Values{"id": 7, "order_id": 3, "amount": "50", "hidden": true},
	); err != nil {
		t.Fatal(err)
	}
}

func numberConstraintOrders() *filament.Resource[numberConstraintOrder] {
	return filament.NewResource[numberConstraintOrder]().Slug("orders").Relationships(filament.NewRelationship[numberConstraintLine]("lines"))
}

func numberRule(constraint, operator string, settings map[string]any) map[string]any {
	rule := map[string]any{"constraint": constraint, "operator": operator}
	if settings != nil {
		rule["settings"] = settings
	}

	return map[string]any{"queryBuilder": map[string]any{"boolean": "and", "rules": []any{rule}}}
}

// newNumberConstraintTable returns a client for the orders table, and the keys
// of the records a rule matches through its getRecords method.
func newNumberConstraintTable(t *testing.T, orders *filament.Resource[numberConstraintOrder]) (*laraveltest.Client, func(constraint, operator string, settings map[string]any) []string) {
	t.Helper()
	client := newClient(t, filament.NewPanel("admin").Resources(orders).Pages(filament.NewPage("edit").Content([]filament.Component{orders.GetTable()}))).ActingAs(&panelUser{ID: 1})
	seedNumberConstraintOrders(t, client)

	return client, func(constraint, operator string, settings map[string]any) []string {
		t.Helper()
		result := client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": numberRule(constraint, operator, settings)}, nil)).AssertOK().
			JSON[map[string]any]()["result"].(map[string]any)
		keys := []string{}
		for _, record := range result["records"].([]any) {
			keys = append(keys, record.(map[string]any)["key"].(string))
		}

		return keys
	}
}

func TestNumberConstraintsCompareInclusivelyAtEachEndOfARangeAndLeaveBlankNumbersOutOfBothDirections(t *testing.T) {
	orders := numberConstraintOrders().Attributes([]filament.ResourceAttribute{filament.NewAttribute("total"), filament.NewAttribute("items")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
			filters.NewNumberConstraint("total").Nullable(true),
			filters.NewNumberConstraint("items").Integer(true),
		)}))
	client := newClient(t, filament.NewPanel("admin").Resources(orders))
	seedNumberConstraintOrders(t, client)
	for _, test := range []struct {
		constraint, operator string
		settings             map[string]any
		keys                 []int64
	}{
		{"total", "isMin", map[string]any{"number": 100}, []int64{2, 3, 4, 5}},
		{"total", "isMin.inverse", map[string]any{"number": 100}, []int64{1}},
		{"total", "isMax", map[string]any{"number": 500}, []int64{1, 2, 3, 4}},
		{"total", "isMax.inverse", map[string]any{"number": 500}, []int64{5}},
		{"total", "isBetween", map[string]any{"from": 100, "to": 500}, []int64{2, 3, 4}},
		{"total", "isBetween.inverse", map[string]any{"from": 100, "to": 500}, []int64{1, 5}},
		{"total", "isBetween", map[string]any{"from": 250.5, "to": 250.5}, []int64{3}},
		{"total", "equals", map[string]any{"number": 250.5}, []int64{3}},
		{"total", "equals.inverse", map[string]any{"number": 250.5}, []int64{1, 2, 4, 5}},
		// Three decimal places separate these from the range's ends.
		{"total", "isMax", map[string]any{"number": 99.999}, []int64{1}},
		{"total", "isMin", map[string]any{"number": 500.001}, []int64{5}},
		{"total", "isFilled.inverse", nil, []int64{6}},
		{"total", "isFilled", nil, []int64{1, 2, 3, 4, 5}},
		{"items", "isBetween", map[string]any{"from": 2, "to": 4}, []int64{2, 3, 4}},
	} {
		page, err := orders.Paginate(client.Context(), filament.ListOptions{PerPage: 10, Filters: numberRule(test.constraint, test.operator, test.settings)})
		if err != nil {
			t.Fatalf("%s %s %v: %v", test.constraint, test.operator, test.settings, err)
		}
		var keys []int64
		for _, record := range page.Items() {
			keys = append(keys, record.Key.(int64))
		}
		if !slices.Equal(keys, test.keys) {
			t.Errorf("%s %s %v: got %v, want %v", test.constraint, test.operator, test.settings, keys, test.keys)
		}
	}
}

func TestNumberConstraintsRejectRulesWithoutNumbersWithDecimalsForIntegersAndWithARangeThatEndsBeforeItStarts(t *testing.T) {
	orders := numberConstraintOrders().Table(tables.NewTable().Columns(tables.NewTextColumn("total"), tables.NewTextColumn("items")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
			filters.NewNumberConstraint("total"),
			filters.NewNumberConstraint("items").Integer(true),
		)}))
	client, _ := newNumberConstraintTable(t, orders)
	for _, test := range []struct {
		name, constraint, operator string
		settings                   map[string]any
		field, message             string
	}{
		{"text", "total", "isMin", map[string]any{"number": "a lot"}, "number", "must be a number"},
		{"missing", "total", "equals", map[string]any{"number": nil}, "number", "is required"},
		{"decimal for an integer", "items", "isMax", map[string]any{"number": 2.5}, "number", "must be an integer"},
		{"reversed range", "total", "isBetween", map[string]any{"from": 500.5, "to": 100}, "to", "Enter a number greater than or equal to 500.5."},
	} {
		t.Run(test.name, func(t *testing.T) {
			client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": numberRule(test.constraint, test.operator, test.settings)}, nil)).
				AssertUnprocessable().AssertInvalidMessage("arguments.filters.queryBuilder.rules.0.settings."+test.field, test.message)
		})
	}
	// Unknown settings stay rejected.
	client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": numberRule("total", "isMin", map[string]any{"number": 1, "aggregate": "sum"})}, nil)).
		AssertUnprocessable().AssertInvalid("arguments.filters.queryBuilder")
}

func TestNumberConstraintsCompareRelatedValuesAggregatesAndCountsOfReadableRelatedRecordsAtFullPrecision(t *testing.T) {
	orders := numberConstraintOrders().Table(tables.NewTable().
		Columns(tables.NewTextColumn("lines.amount"), tables.NewTextColumn("lines_count").Counts("lines")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
			// Operators that read the target as a column of the model can't compare related values.
			filters.NewNumberConstraint("amount").Attribute("lines.amount").Label("Line amount").PushOperators(
				filters.NewIsFilledOperator(),
				filters.NewContainsOperator(),
				filters.NewOperator("hasFourItems").BaseQuery[numberConstraintOrder](func(_ context.Context, query *model.Builder[numberConstraintOrder]) *model.Builder[numberConstraintOrder] {
					return query.WhereEq("items", 4)
				}),
			),
			filters.NewNumberConstraint("lines_count").Label("Lines").Integer(true),
			filters.NewTextConstraint("title").Attribute("lines.amount"),
		)}))
	client, matching := newNumberConstraintTable(t, orders)
	for _, test := range []struct {
		constraint, operator string
		settings             map[string]any
		keys                 []string
	}{
		// Rounding the average to two decimal places would also match order 1 here.
		{"amount", "isMax", map[string]any{"number": 1.333, "aggregate": "avg"}, []string{"2", "3"}},
		{"amount", "isMin", map[string]any{"number": 1.3334, "aggregate": "avg"}, []string{}},
		{"amount", "equals", map[string]any{"number": 0.008, "aggregate": "sum"}, []string{"3"}},
		{"amount", "isMax", map[string]any{"number": 0.01, "aggregate": "max"}, []string{"3"}},
		{"amount", "isBetween", map[string]any{"from": 1, "to": 1.33, "aggregate": "min"}, []string{"1", "2"}},
		// Without an aggregate, any readable related record can match. The hidden line of order 3 never does.
		{"amount", "equals", map[string]any{"number": 2}, []string{"1"}},
		{"amount", "isMin", map[string]any{"number": 10}, []string{}},
		{"lines_count", "isMax.inverse", map[string]any{"number": 2}, []string{"1"}},
		{"lines_count", "equals", map[string]any{"number": 0}, []string{"4", "5", "6"}},
		{"amount", "hasFourItems", nil, []string{"3"}},
	} {
		if keys := matching(test.constraint, test.operator, test.settings); !slices.Equal(keys, test.keys) {
			t.Errorf("%s %s %v: got %v, want %v", test.constraint, test.operator, test.settings, keys, test.keys)
		}
	}

	client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": numberRule("lines_count", "equals", map[string]any{"number": 1.5})}, nil)).
		AssertUnprocessable().AssertInvalid("arguments.filters.queryBuilder.rules.0.settings.number")
	// Only rules on several related values offer aggregates, and text constraints never compare related values.
	client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": numberRule("lines_count", "equals", map[string]any{"number": 1, "aggregate": "sum"})}, nil)).
		AssertUnprocessable()
	for _, rule := range []struct {
		constraint, operator string
		settings             map[string]any
	}{{"title", "contains", map[string]any{"text": "1"}}, {"amount", "contains", map[string]any{"text": "1"}}, {"amount", "isFilled", nil}} {
		client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": numberRule(rule.constraint, rule.operator, rule.settings)}, nil)).
			AssertUnprocessable()
	}
	client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": numberRule("amount", "isMax", map[string]any{"number": 5, "aggregate": "sum"})}, nil)).AssertOK().
		AssertJSONPath("result.filterIndicators.0.label", "Sum of Line amount is maximum 5")
}

func TestNumberConstraintsAreInferredForNumbersAndCountsAndRejectRelatedValuesTheCallerMayNotRead(t *testing.T) {
	orders := numberConstraintOrders().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("total"), filament.NewAttribute("items"), filament.NewAttribute("lines_count"), filament.NewAttribute("lines.amount").Readable(false),
	}).Table(tables.NewTable().
		Columns(tables.NewTextColumn("total"), tables.NewTextColumn("items"), tables.NewTextColumn("lines_count").Counts("lines"), tables.NewTextColumn("lines.amount")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder()}))
	client, matching := newNumberConstraintTable(t, orders)
	for _, test := range []struct {
		constraint, operator string
		settings             map[string]any
		keys                 []string
	}{
		{"total", "isMin", map[string]any{"number": 500}, []string{"4", "5"}},
		{"lines_count", "isMin", map[string]any{"number": 1}, []string{"1", "2", "3"}},
		{"total", "isFilled.inverse", nil, []string{"6"}},
	} {
		if keys := matching(test.constraint, test.operator, test.settings); !slices.Equal(keys, test.keys) {
			t.Errorf("%s %s %v: got %v, want %v", test.constraint, test.operator, test.settings, keys, test.keys)
		}
	}

	read := func(constraint, operator string, settings map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": numberRule(constraint, operator, settings)}, nil))
	}
	read("items", "equals", map[string]any{"number": 2.5}).AssertUnprocessable().AssertInvalid("arguments.filters.queryBuilder.rules.0.settings.number")
	read("lines_count", "isFilled", nil).AssertUnprocessable()
	read("lines.amount", "isMin", map[string]any{"number": 1}).AssertUnprocessable()
}

func TestNumberConstraintsDescribeRulesToRecordsAndSummarizeThemInTheRequestLocale(t *testing.T) {
	var selections []any
	client := newPage(t, tables.NewTable().Key("orders").Columns(tables.NewTextColumn("total"), tables.NewTextColumn("items")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
			filters.NewNumberConstraint("total"),
			filters.NewNumberConstraint("items").Integer(true).Operators(filters.NewNumberEqualsOperator().Label("Is exactly")),
		)}).
		Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
			selections = append(selections, options.Filters["queryBuilder"].(map[string]any)["rules"])

			return nil, nil
		}))
	rules := []any{
		map[string]any{"constraint": "total", "operator": "isBetween", "settings": map[string]any{"from": 1000, "to": 2500.125}},
		map[string]any{"constraint": "total", "operator": "isMax.inverse", "settings": map[string]any{"number": 0.1}},
		map[string]any{"constraint": "items", "operator": "equals", "settings": map[string]any{"number": 0}},
	}
	request := call("orders", "getRecords", map[string]any{"filters": map[string]any{"queryBuilder": map[string]any{"boolean": "or", "rules": rules}}}, nil)

	client.PostJSON(methodsURL, request).AssertOK().
		AssertJSONPath("result.filterIndicators.0.label", "Total is between 1,000 and 2,500.125 or Total is greater than 0.1 or Items is exactly 0")
	assertJSONEqual(t, selections[0], []any{
		map[string]any{"constraint": "total", "attribute": "total", "operator": "isBetween", "settings": map[string]any{"from": "1000", "to": "2500.125"}},
		map[string]any{"constraint": "total", "attribute": "total", "operator": "isMax.inverse", "settings": map[string]any{"number": "0.1"}},
		map[string]any{"constraint": "items", "attribute": "items", "operator": "equals", "settings": map[string]any{"number": 0}},
	})
	if number, ok := selections[0].([]any)[2].(map[string]any)["settings"].(map[string]any)["number"].(int64); !ok || number != 0 {
		t.Fatalf("got %#v, want the integer 0", selections[0].([]any)[2])
	}

	client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).PostJSON(methodsURL, request).AssertOK().
		AssertJSONPath("result.filterIndicators.0.label", "Total بين 1,000 و2,500.125 أو Total أكبر من 0.1 أو Items is exactly 0")
}
