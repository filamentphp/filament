package filament_test

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

var ternaryFilterMigration = db.Migration{Name: "2027_01_01_000000_create_ternary_products", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "ternary_categories", func(table *schema.Blueprint) {
		table.Integer("id").Primary()
		table.Boolean("is_featured")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "ternary_products", func(table *schema.Blueprint) {
		table.Integer("id").Primary()
		table.Integer("category_id")
		table.Boolean("is_featured").Nullable()
		table.Timestamp("verified_at").Nullable()
	})
}}

type ternaryProduct struct {
	ID         int64
	CategoryID int64
	IsFeatured *bool
	VerifiedAt *time.Time
}

func (ternaryProduct) TableName() string { return "ternary_products" }

type ternaryProductAttribute string

const (
	ternaryProductFeatured ternaryProductAttribute = "is_featured"
	ternaryProductVerified ternaryProductAttribute = "verified_at"
)

// User 2 may not view whether a product is featured.
func (a ternaryProductAttribute) Attribute() *filament.Attribute {
	if a == ternaryProductFeatured {
		return filament.NewAttribute(string(a)).Label("Featured").AuthorizeView(func(ctx *filament.Context) error {
			return auth.Allow(auth.ID(ctx) != "2")
		})
	}

	return filament.NewAttribute(string(a))
}

func seedTernaryProducts(t *testing.T, client *laraveltest.Client) {
	t.Helper()
	ctx := client.Context()
	if err := db.Table("ternary_categories").Insert(ctx, db.Values{"id": 1, "is_featured": true}, db.Values{"id": 2, "is_featured": false}); err != nil {
		t.Fatal(err)
	}
	verified := time.Date(2026, 12, 1, 9, 0, 0, 0, time.UTC)
	if err := db.Table("ternary_products").Insert(ctx,
		db.Values{"id": 1, "category_id": 2, "is_featured": true, "verified_at": verified},
		db.Values{"id": 2, "category_id": 1, "is_featured": false, "verified_at": nil},
		db.Values{"id": 3, "category_id": 1, "is_featured": nil, "verified_at": verified},
	); err != nil {
		t.Fatal(err)
	}
}

func TestTernaryFiltersMatchStoredBooleansAndFilledValuesOnAJoinedQuery(t *testing.T) {
	// Both tables have `is_featured`, so an unqualified column would be ambiguous.
	query := model.Query[ternaryProduct]().Join("ternary_categories", "ternary_categories.id", "=", "category_id")
	client := newPage(t, tables.NewTable().Query[ternaryProduct](query).
		Columns(tables.NewTextColumn("id"), tables.NewTextColumn("is_featured"), tables.NewTextColumn("verified_at")).
		Filters([]filament.ListFilter{
			filters.NewTernaryFilter("is_featured"),
			filters.NewTernaryFilter("verified").Attribute("verified_at").Nullable().
				Label("Email verification").Placeholder("All users").TrueLabel("Verified users").FalseLabel("Not verified users"),
		})).ActingAs(&projectUser{ID: 1})
	seedTernaryProducts(t, client)

	options := func(props map[string]any) map[string]any {
		labels := map[string]any{}
		for _, option := range props["options"].([]any) {
			labels[option.(map[string]any)["value"].(string)] = option.(map[string]any)["label"]
		}

		return labels
	}
	page := filamenttest.Page(t, client, editPage).
		AssertTableFilterExists("is_featured", func(props map[string]any) bool {
			return props["label"] == "Is featured" && props["placeholder"] == "All" && gocmp.Equal(options(props), map[string]any{"1": "Yes", "0": "No"})
		}).
		AssertTableFilterExists("verified", func(props map[string]any) bool {
			return props["label"] == "Email verification" && props["placeholder"] == "All users" &&
				gocmp.Equal(options(props), map[string]any{"1": "Verified users", "0": "Not verified users"})
		}).
		AssertCountTableRecords(3)

	// A null value matches neither choice of a boolean filter.
	page.FilterTable("is_featured", "1").AssertCanSeeTableRecords("1").AssertCountTableRecords(1)
	page.FilterTable("is_featured", "0").AssertCanSeeTableRecords("2").AssertCountTableRecords(1)
	page.ResetTableFilters().AssertCountTableRecords(3)

	// A nullable filter treats a stored `false` as filled.
	page.FilterTable("verified", "1").AssertCanSeeTableRecords("1", "3").AssertCountTableRecords(2)
	page.FilterTable("verified", "0").AssertCanSeeTableRecords("2").AssertCountTableRecords(1)

	// The table's select holds the same text as its options, whichever spelling the request used.
	for _, value := range []any{true, "true", 1, "1"} {
		client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"verified": value}}, nil)).
			AssertOK().AssertJSONPath("result.total", 2).AssertJSONPath("result.appliedFilters.verified", "1")
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"is_featured": "maybe"}}, nil)).
		AssertInvalid("arguments.filters.is_featured")
}

func TestTernaryFilterDefaultsApplyOnTheFirstLoadAndCanBeRemoved(t *testing.T) {
	for _, choice := range []bool{true, false} {
		// Each case gets its own app and database transaction, so seeding the same rows doesn't wait on the other's locks.
		t.Run(map[bool]string{true: "defaults to true", false: "defaults to false"}[choice], func(t *testing.T) {
			client := newPage(t, tables.NewTable().Query[ternaryProduct](model.Query[ternaryProduct]()).
				Columns(tables.NewTextColumn("id"), tables.NewTextColumn("is_featured"), tables.NewTextColumn("verified_at"), tables.NewTextColumn("category_id")).
				Filters([]filament.ListFilter{
					filters.NewTernaryFilter("is_featured").Default(func(context.Context) (bool, error) { return choice, nil }),
					filters.NewTernaryFilter("verified_at").Nullable().Default(true).WithoutDefault(),
					// A nil choice leaves the filter unselected instead of choosing false.
					filters.NewTernaryFilter("category_id").Nullable().Default(func(context.Context) (*bool, error) { return nil, nil }),
				})).ActingAs(&projectUser{ID: 1})
			seedTernaryProducts(t, client)
			want := "2"
			if choice {
				want = "1"
			}

			filamenttest.Page(t, client, editPage).AssertCanSeeTableRecords(want).AssertCountTableRecords(1).
				ResetTableFilters().AssertCountTableRecords(1).
				RemoveTableFilter("is_featured").AssertCountTableRecords(3)
		})
	}
}

func TestTernaryFilterBaseQueryJoinsATableForTheChosenAndBlankQueries(t *testing.T) {
	type builder = *model.Builder[ternaryProduct]
	client := newPage(t, tables.NewTable().Query[ternaryProduct](model.Query[ternaryProduct]()).
		Columns(tables.NewTextColumn("id")).
		Filters([]filament.ListFilter{
			filters.NewTernaryFilter("category").
				BaseQuery(func(_ context.Context, query builder) builder {
					return query.Join("ternary_categories", "ternary_categories.id", "=", "category_id")
				}).
				Queries(
					func(_ context.Context, query builder) builder {
						return query.WhereEq("ternary_categories.is_featured", true)
					},
					func(_ context.Context, query builder) builder {
						return query.WhereEq("ternary_categories.is_featured", false)
					},
				).
				// Reading the joined table fails unless the base query also runs for the blank choice.
				BlankQuery(func(_ context.Context, query builder) builder {
					return query.WhereEq("ternary_categories.is_featured", false)
				}),
		})).ActingAs(&projectUser{ID: 1})
	seedTernaryProducts(t, client)

	page := filamenttest.Page(t, client, editPage).AssertCanSeeTableRecords("1").AssertCountTableRecords(1)
	page.FilterTable("category", "1").AssertCanSeeTableRecords("2", "3").AssertCountTableRecords(2)
	page.FilterTable("category", "0").AssertCanSeeTableRecords("1").AssertCountTableRecords(1)
}

func TestTernaryFilterCustomQueriesMakeANamedFilterIncludingTheBlankChoice(t *testing.T) {
	products := filament.NewResource[ternaryProduct]().Slug("products").
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("id")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("id"))).
		List(filament.NewRecordList().Filters([]filament.ListFilter{
			filters.NewTernaryFilter("verified").
				BlankQuery(func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
					return query.WhereNe("id", 3)
				}).
				Queries(
					func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
						return query.WhereNotNull("verified_at").WhereEq("is_featured", true)
					},
					func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
						return query.WhereNull("verified_at").OrWhereEq("is_featured", false)
					},
				),
		})).API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("staff").Resources(products).
		Pages(filament.NewPage("overview").Content([]filament.Component{products.GetTable()}))).ActingAs(&projectUser{ID: 1})
	seedTernaryProducts(t, client)

	// The filter isn't one attribute, so it's available without a readable `verified` attribute.
	const path = "/api/staff/products"
	client.Get(path+"?filter[verified]=true").AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "1")
	client.Get(path+"?filter[verified]=0").AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "2")
	client.Get(path).AssertOK().AssertJSONPath("meta.total", 2)
	filamenttest.Page(t, client, "/staff/overview").Table("products").AssertCanSeeTableRecords("1", "2").AssertCountTableRecords(2).
		FilterTable("verified", "0").AssertCanSeeTableRecords("2").AssertCountTableRecords(1)

	// Nullable replaces the custom queries, so the filter compares its attribute again.
	resolved := filters.NewTernaryFilter("verified").Queries(
		func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
			return query.WhereEq("id", 1)
		},
		func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
			return query.WhereEq("id", 2)
		},
	).Nullable().Attribute("verified_at")
	page, err := filament.NewResource[ternaryProduct]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("id"), filament.NewAttribute("verified_at")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{resolved})).
		Paginate(client.Context(), filament.ListOptions{Filters: map[string]any{"verified": true}})
	if err != nil || recordTotal(t, page) != 2 {
		t.Fatalf("got %v, %v, want the two verified products", page, err)
	}
}

func TestTernaryFiltersFromAttributesShareTheAPIAndTheCallersViewAccess(t *testing.T) {
	for _, custom := range []bool{false, true} {
		t.Run(map[bool]string{false: "attribute condition", true: "custom queries"}[custom], func(t *testing.T) {
			filter := filters.NewTernaryFilterFromAttribute(ternaryProductFeatured)
			if custom {
				// Custom queries still check the attribute's view access.
				filter.Queries(
					func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
						return query.WhereEq("is_featured", true)
					},
					func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
						return query.WhereEq("is_featured", false)
					},
				)
			}
			products := filament.NewResource[ternaryProduct]().Slug("products").
				Attributes([]filament.ResourceAttribute{filament.NewAttribute("id"), filament.NewAttributeFromAttribute(ternaryProductFeatured)}).
				Table(tables.NewTable().Columns(tables.NewTextColumn("id"), tables.NewTextColumnFromAttribute(ternaryProductFeatured))).
				List(filament.NewRecordList().Filters([]filament.ListFilter{filter})).
				API(filament.NewAPI())
			client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(products).
				Pages(filament.NewPage("overview").Content([]filament.Component{products.GetTable()}))).ActingAs(&projectUser{ID: 1})
			seedTernaryProducts(t, client)

			const path = "/api/staff/products"
			client.Get(path+"?filter[is_featured]=true").AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "1")
			client.Get(path+"?filter[is_featured]=false").AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "2")
			client.Get(path + "?filter[is_featured]=maybe").AssertStatus(400)
			document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
			parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
			assertJSONEqual(t, openAPIObject(parameters, "filter[is_featured]"), map[string]any{"type": "boolean"})
			filamenttest.Page(t, client, "/staff/overview").Table("products").
				AssertTableFilterExists("is_featured", func(props map[string]any) bool { return props["label"] == "Featured" })

			client.ActingAs(&projectUser{ID: 2}).Get(path + "?filter[is_featured]=true").AssertStatus(400)
		})
	}
}

func TestTernaryFiltersPassADataSourceTheChosenBoolean(t *testing.T) {
	var received []map[string]any
	source := filament.NewDataSource().Name("products").
		Attributes([]filament.HasAttribute{ternaryProductFeatured, ternaryProductVerified}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTernaryFilter("verified_at").Nullable()})).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			received = append(received, options.Filters)

			return nil, nil
		})
	client := newClient(t, webRoutes(source.Register)).ActingAs(&projectUser{ID: 1})

	client.PostJSON("/_data/products", map[string]any{"filters": map[string]any{"verified_at": "0"}}).AssertOK()
	client.PostJSON("/_data/products", map[string]any{"filters": map[string]any{"verified_at": "maybe"}}).AssertStatus(422)
	if diff := gocmp.Diff([]map[string]any{{"verified_at": false}}, received); diff != "" {
		t.Fatalf("records callback filters (-want +got):\n%s", diff)
	}

	// The records callback reads the value as filled, and can't run a model query.
	for _, test := range []struct {
		filter *filters.TernaryFilter
		want   string
	}{
		{filters.NewTernaryFilter("verified_at"), `unsupported data source filter "verified_at"`},
		{filters.NewTernaryFilter("verified_at").Nullable().Queries(
			func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
				return query
			},
			func(_ context.Context, query *model.Builder[ternaryProduct]) *model.Builder[ternaryProduct] {
				return query
			},
		), `filter "verified_at" requires a model query`},
	} {
		_, err := filament.NewResourceFromSource(source).List(filament.NewRecordList().Filters([]filament.ListFilter{test.filter})).Paginate(client.Context())
		if err == nil || !strings.Contains(err.Error(), test.want) {
			t.Errorf("got %v, want an error containing %q", err, test.want)
		}
	}
}

func TestTernaryFilterNarrowsTheResourceListOnlyWithTheSameMode(t *testing.T) {
	for _, nullable := range []bool{true, false} {
		t.Run(map[bool]string{true: "same mode", false: "different mode"}[nullable], func(t *testing.T) {
			narrowed := filters.NewTernaryFilter("verified").Attribute("verified_at")
			if nullable {
				narrowed.Nullable()
			}
			products := filament.NewResource[ternaryProduct]().Slug("products").
				Attributes([]filament.ResourceAttribute{filament.NewAttribute("id"), filament.NewAttribute("verified_at")}).
				List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTernaryFilter("verified").Attribute("verified_at").Nullable()})).
				API(filament.NewAPI().DefaultList(filament.NewRecordList().Filters([]filament.ListFilter{narrowed})))
			client := newClient(t, filament.NewPanel("staff").Resources(products)).ActingAs(&projectUser{ID: 1})
			seedTernaryProducts(t, client)

			response := client.Get("/api/staff/products?filter[verified]=0")
			if nullable {
				response.AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "2")
			} else {
				response.AssertStatus(400)
			}
		})
	}
}
