package filament_test

import (
	"context"
	"errors"
	"slices"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/schema"
)

type dateConstraintOrder struct {
	ID        int64
	Reference *string
	PlacedOn  *date.Date
	PlacedAt  *time.Time
}

var dateConstraintMigration = db.Migration{Name: "2026_12_31_000002_create_date_constraint_orders", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "date_constraint_orders", func(table *schema.Blueprint) {
		table.Integer("id").Primary()
		table.Text("reference").Nullable()
		table.Date("placed_on").Nullable()
		table.Timestamp("placed_at").Nullable()
	})
}}

// newDateConstraintOrders lists orders whose dates fall around 1 March 2026 in
// Chisinau, where DST starts on 29 March, so February is UTC+2 and the end of
// March UTC+3. It is 10:30:45 UTC on 31 March.
func newDateConstraintOrders(t *testing.T, builder *filters.QueryBuilder) (*laraveltest.Client, func(constraint, operator string, settings map[string]any) ([]int64, error)) {
	t.Helper()
	orders := filament.NewResource[dateConstraintOrder]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("reference"), filament.NewAttribute("placed_on"), filament.NewAttribute("placed_at"),
	}).List(filament.NewRecordList().Filters([]filament.ListFilter{builder}))
	client := newClient(t, filament.NewPanel("admin").Resources(orders))
	client.TravelTo(time.Date(2026, 3, 31, 10, 30, 45, 0, time.UTC))
	if err := db.Table("date_constraint_orders").Insert(client.Context(),
		db.Values{"id": 1, "placed_on": "2026-02-27", "placed_at": time.Date(2026, 2, 28, 21, 59, 59, 0, time.UTC)},
		db.Values{"id": 2, "placed_on": "2026-02-28", "placed_at": time.Date(2026, 2, 28, 22, 0, 0, 0, time.UTC)},
		db.Values{"id": 3, "placed_on": "2026-03-01", "placed_at": time.Date(2026, 3, 1, 21, 59, 59, 0, time.UTC)},
		db.Values{"id": 4, "placed_on": "2026-03-02", "placed_at": time.Date(2026, 3, 1, 22, 0, 0, 0, time.UTC)},
		db.Values{"id": 5, "placed_on": nil, "placed_at": nil},
		db.Values{"id": 6, "placed_on": "2025-12-31", "placed_at": time.Date(2026, 3, 31, 7, 31, 0, 0, time.UTC)},
	); err != nil {
		t.Fatal(err)
	}

	return client, func(constraint, operator string, settings map[string]any) ([]int64, error) {
		rule := map[string]any{"constraint": constraint, "operator": operator}
		if settings != nil {
			rule["settings"] = settings
		}
		page, err := orders.Paginate(client.Context(), filament.ListOptions{PerPage: 10, Filters: map[string]any{
			"queryBuilder": map[string]any{"boolean": "and", "rules": []any{rule}},
		}})
		if err != nil {
			return nil, err
		}
		var keys []int64
		for _, record := range page.Items() {
			keys = append(keys, record.Key.(int64))
		}

		return keys, nil
	}
}

func dateConstraints() *filters.QueryBuilder {
	return filters.NewQueryBuilder().Constraints(
		filters.NewDateConstraint("placed_on").Nullable(true),
		filters.NewDateConstraint("placed_at").Time(true).Timezone("Europe/Chisinau"),
	)
}

type dateConstraintCase struct {
	constraint, operator string
	settings             map[string]any
	keys                 []int64
}

func assertDateConstraintMatches(t *testing.T, matching func(string, string, map[string]any) ([]int64, error), cases []dateConstraintCase) {
	t.Helper()
	for _, test := range cases {
		keys, err := matching(test.constraint, test.operator, test.settings)
		if test.keys == nil {
			if !errors.Is(err, filament.InvalidSelection("filters.queryBuilder")) {
				t.Errorf("%s %s %v: got %v, want an invalid selection", test.constraint, test.operator, test.settings, err)
			}

			continue
		}
		if err != nil {
			t.Fatalf("%s %s %v: %v", test.constraint, test.operator, test.settings, err)
		}
		if !slices.Equal(keys, test.keys) {
			t.Errorf("%s %s %v: got %v, want %v", test.constraint, test.operator, test.settings, keys, test.keys)
		}
	}
}

func TestDateConstraintsCompareCalendarDatesInclusivelyAndLeaveBlankDatesOutOfBothDirections(t *testing.T) {
	_, matching := newDateConstraintOrders(t, dateConstraints())
	assertDateConstraintMatches(t, matching, []dateConstraintCase{
		{"placed_on", "isAfter", map[string]any{"date": "2026-03-01"}, []int64{3, 4}},
		{"placed_on", "isAfter.inverse", map[string]any{"date": "2026-03-01"}, []int64{1, 2, 6}},
		{"placed_on", "isBefore", map[string]any{"date": "2026-02-28"}, []int64{1, 2, 6}},
		{"placed_on", "isBefore.inverse", map[string]any{"date": "2026-02-28"}, []int64{3, 4}},
		{"placed_on", "isDate", map[string]any{"date": "2026-02-28"}, []int64{2}},
		{"placed_on", "isDate.inverse", map[string]any{"date": "2026-02-28"}, []int64{1, 3, 4, 6}},
		{"placed_on", "isMonth", map[string]any{"month": "2"}, []int64{1, 2}},
		{"placed_on", "isMonth.inverse", map[string]any{"month": "2"}, []int64{3, 4, 6}},
		{"placed_on", "isYear", map[string]any{"year": "2025"}, []int64{6}},
		{"placed_on", "isYear.inverse", map[string]any{"year": 2025}, []int64{1, 2, 3, 4}},
		{"placed_on", "isFilled.inverse", nil, []int64{5}},
		{"placed_on", "isFilled", nil, []int64{1, 2, 3, 4, 6}},
	})
}

func TestDateConstraintsUseDayBoundariesInTheConstraintTimeZoneForTimes(t *testing.T) {
	_, matching := newDateConstraintOrders(t, dateConstraints())
	assertDateConstraintMatches(t, matching, []dateConstraintCase{
		// 1 March in Chisinau runs from 22:00 UTC on 28 February to 22:00 UTC on 1 March.
		{"placed_at", "isDate", map[string]any{"date": "2026-03-01"}, []int64{2, 3}},
		{"placed_at", "isYear", map[string]any{"year": 2026}, []int64{1, 2, 3, 4, 6}},
		{"placed_at", "isAfter", map[string]any{"date": "2026-03-01T00:00:00"}, []int64{2, 3, 4, 6}},
		// Picker values are local times. The selected second is included.
		{"placed_at", "isBefore", map[string]any{"date": "2026-03-01T23:59:59"}, []int64{1, 2, 3}},
		{"placed_at", "isBefore", map[string]any{"date": "2026-03-02T00:00:00"}, []int64{1, 2, 3, 4}},
	})
}

func TestDateConstraintsResolveRollingWindowsFromNowInTheConstraintTimeZoneWithoutSkippingShortMonths(t *testing.T) {
	_, matching := newDateConstraintOrders(t, dateConstraints())
	relative := func(preset string, custom ...any) map[string]any {
		settings := map[string]any{"mode": "relative", "preset": preset}
		for index := 0; index < len(custom); index += 2 {
			settings[custom[index].(string)] = custom[index+1]
		}

		return settings
	}
	assertDateConstraintMatches(t, matching, []dateConstraintCase{
		// One month before 31 March is 28 February, not 3 March.
		{"placed_on", "isAfter", relative("past_month"), []int64{2, 3, 4}},
		{"placed_on", "isAfter", relative("custom", "tense", "past", "relative_value", "1", "relative_unit", "month"), []int64{2, 3, 4}},
		{"placed_on", "isBefore", relative("this_year"), []int64{6}},
		// It is 13:30:45 in Chisinau, so the past three hours start at 07:30:45 UTC.
		{"placed_at", "isAfter", relative("custom", "tense", "past", "relative_value", 3, "relative_unit", "hour"), []int64{6}},
		{"placed_at", "isAfter", relative("today"), []int64{6}},
		{"placed_on", "isAfter", relative("past_hour"), nil},
		{"placed_on", "isAfter", relative("custom", "tense", "past", "relative_value", 1, "relative_unit", "hour"), nil},
		{"placed_on", "isAfter", relative("custom", "tense", "past", "relative_value", 3000, "relative_unit", "year"), nil},
		{"placed_on", "isAfter", relative("custom", "tense", "future", "relative_value", "99999999999999999999", "relative_unit", "second"), nil},
		{"placed_on", "isYear", map[string]any{"year": 10_000}, nil},
	})
}

func TestDateConstraintsDescribeRulesToRecordsAsResolvedRangesAndMonths(t *testing.T) {
	var selections []any
	client := newPage(t, tables.NewTable().Key("orders").Columns(tables.NewTextColumn("placed_on"), tables.NewTextColumn("placed_at")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
			filters.NewDateConstraint("placed_on"),
			filters.NewDateConstraint("placed_at").Time(true).Timezone("Europe/Chisinau"),
		)}).
		Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
			selections = append(selections, options.Filters["queryBuilder"].(map[string]any)["rules"])

			return nil, nil
		}))
	client.TravelTo(time.Date(2026, 3, 31, 10, 30, 45, 0, time.UTC))
	rules := []any{
		map[string]any{"constraint": "placed_at", "operator": "isDate", "settings": map[string]any{"date": "2026-03-01"}},
		map[string]any{"constraint": "placed_on", "operator": "isBefore.inverse", "settings": map[string]any{"mode": "relative", "preset": "past_month"}},
		map[string]any{"constraint": "placed_on", "operator": "isMonth", "settings": map[string]any{"month": "2"}},
		map[string]any{"constraint": "placed_at", "operator": "isAfter", "settings": map[string]any{"mode": "relative", "preset": "past_hour"}},
	}
	filtered := func(rules ...any) map[string]any {
		return call("orders", "getRecords", map[string]any{"filters": map[string]any{"queryBuilder": map[string]any{"boolean": "or", "rules": rules}}}, nil)
	}
	client.PostJSON(methodsURL, filtered(rules...)).AssertOK().
		AssertJSONPath("result.filterIndicators.0.label", "Placed at is Mar 1, 2026 or Placed on is not before Feb 28, 2026 or Placed on is February or Placed at is after Tue, Mar 31, 2026 12:30:45").
		AssertJSONPath("result.appliedFilters.queryBuilder.rules.1", rules[1])
	assertJSONEqual(t, selections[0], []any{
		map[string]any{"constraint": "placed_at", "attribute": "placed_at", "operator": "isDate", "settings": map[string]any{"date": "2026-03-01"}, "range": map[string]any{"from": "2026-02-28T22:00:00+00:00", "until": "2026-03-01T22:00:00+00:00"}},
		map[string]any{"constraint": "placed_on", "attribute": "placed_on", "operator": "isBefore.inverse", "settings": map[string]any{"mode": "relative", "preset": "past_month"}, "range": map[string]any{"from": nil, "until": "2026-03-01"}},
		map[string]any{"constraint": "placed_on", "attribute": "placed_on", "operator": "isMonth", "settings": map[string]any{"month": "2"}, "month": 2},
		map[string]any{"constraint": "placed_at", "attribute": "placed_at", "operator": "isAfter", "settings": map[string]any{"mode": "relative", "preset": "past_hour"}, "range": map[string]any{"from": "2026-03-31T09:30:45+00:00", "until": nil}},
	})
	client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).
		PostJSON(methodsURL, filtered(rules[2])).AssertOK().AssertJSONPath("result.filterIndicators.0.label", "Placed on هو فبراير")
}

func TestDateConstraintsAreInferredWithTimesForTimeFields(t *testing.T) {
	_, matching := newDateConstraintOrders(t, filters.NewQueryBuilder())
	assertDateConstraintMatches(t, matching, []dateConstraintCase{
		{"placed_at", "isAfter", map[string]any{"date": "2026-03-01T21:59:59"}, []int64{3, 4, 6}},
		{"placed_on", "isAfter", map[string]any{"date": "2026-03-01"}, []int64{3, 4}},
		{"placed_at", "isAfter", map[string]any{"mode": "relative", "preset": "custom", "tense": "past", "relative_value": "3", "relative_unit": "hour"}, []int64{6}},
		{"placed_on", "isAfter", map[string]any{"mode": "relative", "preset": "past_hour"}, nil},
		{"placed_on", "isFilled.inverse", nil, []int64{5}},
		{"reference", "isFilled.inverse", nil, []int64{1, 2, 3, 4, 5, 6}},
	})
}

func TestDateConstraintsKeepTheirValuesInSummariesWithCustomOperatorLabels(t *testing.T) {
	client := newPage(t, tables.NewTable().Key("orders").Columns(tables.NewTextColumn("placed_on")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
			filters.NewDateConstraint("placed_on").Operators(filters.NewIsAfterOperator().Label("Since"), filters.NewIsMonthOperator().Label("In")),
		)}).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }))
	client.PostJSON(methodsURL, call("orders", "getRecords", map[string]any{"filters": map[string]any{"queryBuilder": map[string]any{"boolean": "and", "rules": []any{
		map[string]any{"constraint": "placed_on", "operator": "isAfter", "settings": map[string]any{"date": "2026-03-01"}},
		map[string]any{"constraint": "placed_on", "operator": "isMonth", "settings": map[string]any{"month": "2"}},
	}}}}, nil)).AssertOK().AssertJSONPath("result.filterIndicators.0.label", "Placed on since Mar 1, 2026 and Placed on in February")
}
