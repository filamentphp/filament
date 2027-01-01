package filament_test

import (
	"context"
	"fmt"
	"slices"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

type booleanConstraintProject struct {
	ID         int64
	IsArchived bool
	IsFeatured *bool
	IsInternal *bool
	Stock      *int64
}

var booleanConstraintMigration = db.Migration{Name: "2027_01_01_000000_create_boolean_constraint_projects", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "boolean_constraint_projects", func(table *schema.Blueprint) {
		table.Integer("id").Primary()
		table.Boolean("is_archived")
		table.Boolean("is_featured").Nullable()
		table.Boolean("is_internal").Nullable()
		table.Integer("stock").Nullable()
	})
}}

type booleanConstraintProjectAttribute string

const booleanConstraintProjectInternal booleanConstraintProjectAttribute = "is_internal"

func (a booleanConstraintProjectAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).Label("Internal").AuthorizeView(func(ctx *filament.Context) error {
		return auth.Allow(auth.User[accessCaller](ctx).Role == "staff")
	})
}

// newBooleanConstraintProjects lists one archived, featured and internal
// project, one that is none of them, and one whose nullable flags are null.
func newBooleanConstraintProjects(t *testing.T, table *tables.Table) (*laraveltest.Client, func(client *laraveltest.Client, rule map[string]any) (int, []any)) {
	t.Helper()
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[accessCaller](true).
		Pages(filament.NewPage("edit").Content(filament.NewSchema(table.Key("projects").Query[booleanConstraintProject](model.Query[booleanConstraintProject]())))))
	if err := db.Table("boolean_constraint_projects").Insert(client.Context(),
		db.Values{"id": 1, "is_archived": true, "is_featured": true, "is_internal": true, "stock": 0},
		db.Values{"id": 2, "is_archived": false, "is_featured": false, "is_internal": false, "stock": 1},
		db.Values{"id": 3, "is_archived": false, "is_featured": nil, "is_internal": nil, "stock": nil},
	); err != nil {
		t.Fatal(err)
	}

	return client, func(client *laraveltest.Client, rule map[string]any) (int, []any) {
		response := client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"filters": map[string]any{
			"queryBuilder": map[string]any{"boolean": "and", "rules": []any{rule}},
		}}, nil))
		if response.Status != 200 {
			return response.Status, nil
		}
		var keys []any
		for _, record := range response.JSON[map[string]any]()["result"].(map[string]any)["records"].([]any) {
			keys = append(keys, fmt.Sprint(record.(map[string]any)["key"]))
		}

		return response.Status, keys
	}
}

func TestBooleanConstraintsMatchTrueAndFalseExactlyAndCountFalseAsFilled(t *testing.T) {
	client, matching := newBooleanConstraintProjects(t, tables.NewTable().
		Columns(tables.NewTextColumn("is_archived"), tables.NewTextColumn("is_featured")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
			filters.NewBooleanConstraint("is_archived"),
			filters.NewBooleanConstraint("is_featured").Nullable(true),
		)}))
	for _, test := range []struct {
		rule   map[string]any
		status int
		keys   []any
	}{
		{map[string]any{"constraint": "is_archived", "operator": "isTrue"}, 200, []any{"1"}},
		{map[string]any{"constraint": "is_archived", "operator": "isTrue.inverse"}, 200, []any{"2", "3"}},
		{map[string]any{"constraint": "is_featured", "operator": "isTrue"}, 200, []any{"1"}},
		{map[string]any{"constraint": "is_featured", "operator": "isTrue.inverse"}, 200, []any{"2"}},
		{map[string]any{"constraint": "is_featured", "operator": "isFilled"}, 200, []any{"1", "2"}},
		{map[string]any{"constraint": "is_featured", "operator": "isFilled.inverse"}, 200, []any{"3"}},
		{map[string]any{"constraint": "is_archived", "operator": "isTrue", "settings": map[string]any{}}, 200, []any{"1"}},
	} {
		status, keys := matching(client.ActingAs(&accessCaller{ID: 1, Role: "staff"}), test.rule)
		if status != test.status || !slices.Equal(keys, test.keys) {
			t.Errorf("%v: got %d %v, want %d %v", test.rule, status, keys, test.status, test.keys)
		}
	}
}

func TestBooleanConstraintsDescribeTrueAndFalseToRecordsAsValues(t *testing.T) {
	var selections []any
	client := newPage(t, tables.NewTable().Key("projects").Columns(tables.NewTextColumn("is_archived"), tables.NewTextColumn("is_featured")).
		Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
			filters.NewBooleanConstraint("is_archived").Label("Archived"),
			filters.NewBooleanConstraint("is_featured").Label("Featured").Nullable(true),
		)}).
		Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
			selections = append(selections, options.Filters["queryBuilder"].(map[string]any)["rules"])

			return nil, nil
		}))
	rules := []any{
		map[string]any{"constraint": "is_archived", "operator": "isTrue"},
		map[string]any{"constraint": "is_archived", "operator": "isTrue.inverse"},
		map[string]any{"constraint": "is_featured", "operator": "isFilled.inverse"},
	}
	filtered := func(boolean string, rules ...any) map[string]any {
		return call("projects", "getRecords", map[string]any{"filters": map[string]any{"queryBuilder": map[string]any{"boolean": boolean, "rules": rules}}}, nil)
	}
	client.PostJSON(methodsURL, filtered("or", rules...)).AssertOK().
		AssertJSONPath("result.filterIndicators.0.label", "Archived is true or Archived is false or Featured is blank")
	assertJSONEqual(t, selections[0], []any{
		map[string]any{"constraint": "is_archived", "attribute": "is_archived", "operator": "isTrue", "value": true},
		map[string]any{"constraint": "is_archived", "attribute": "is_archived", "operator": "isTrue.inverse", "value": false},
		map[string]any{"constraint": "is_featured", "attribute": "is_featured", "operator": "isFilled.inverse"},
	})
	client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).
		PostJSON(methodsURL, filtered("and", rules[1])).AssertOK().AssertJSONPath("result.filterIndicators.0.label", "Archived خاطئ")
}

func TestBooleanConstraintsAreInferredAsNullableOnlyForBoolsTheCallerCanView(t *testing.T) {
	client, matching := newBooleanConstraintProjects(t, tables.NewTable().Columns(
		tables.NewTextColumn("is_archived"),
		tables.NewTextColumnFromAttribute(booleanConstraintProjectInternal),
		tables.NewTextColumn("stock"),
	).Filters([]filament.ListFilter{filters.NewQueryBuilder()}))
	const constraints = "page.schema.0.props.filters.0.props.constraints"
	staff := client.ActingAs(&accessCaller{ID: 1, Role: "staff"})
	// The integer stock column gets a number constraint after the bools.
	response := staff.WithHeader("X-Inertia", "true").Get(editPage).AssertOK().AssertPropCount(constraints, 3).
		AssertProp(constraints+".2.name", "stock").AssertProp(constraints+".2.icon", "query-builder::constraints.number")
	for index, want := range [][2]string{{"is_archived", "Is archived"}, {"is_internal", "Internal"}} {
		prefix := fmt.Sprintf("%s.%d.", constraints, index)
		response.AssertProp(prefix+"name", want[0]).AssertProp(prefix+"label", want[1]).
			AssertProp(prefix+"icon", "query-builder::constraints.boolean").AssertPropCount(prefix+"operators", 2).
			AssertProp(prefix+"operators.0.name", "isTrue").AssertProp(prefix+"operators.1.name", "isFilled")
	}
	response.AssertProp(constraints+".0.operators.0.label", "Is true").AssertProp(constraints+".0.operators.0.inverseLabel", "Is false")
	staff.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).WithHeader("X-Inertia", "true").Get(editPage).AssertOK().
		AssertProp(constraints+".0.operators.0.label", "صحيح").AssertProp(constraints+".0.operators.0.inverseLabel", "خاطئ")
	if status, keys := matching(staff, map[string]any{"constraint": "is_internal", "operator": "isTrue.inverse"}); status != 200 || !slices.Equal(keys, []any{"2"}) {
		t.Errorf("staff is_internal isTrue.inverse: got %d %v, want 200 [2]", status, keys)
	}

	guest := client.ActingAs(&accessCaller{ID: 2, Role: "guest"})
	guest.WithHeader("X-Inertia", "true").Get(editPage).AssertOK().
		AssertPropCount(constraints, 2).AssertProp(constraints+".0.name", "is_archived").AssertProp(constraints+".1.name", "stock")
	if status, _ := matching(guest, map[string]any{"constraint": "is_internal", "operator": "isTrue"}); status != 422 {
		t.Errorf("guest is_internal isTrue: got %d, want 422", status)
	}
}
