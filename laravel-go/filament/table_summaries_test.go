package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
)

// seedSummaryProjects inserts the shared projects, six of them in organization 7.
func seedSummaryProjects(t *testing.T, client *laraveltest.Client) {
	t.Helper()

	var fixture struct{ Projects []db.Values }
	data, err := os.ReadFile("../../conformance/reads.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("projects").Insert(client.Context(), fixture.Projects...); err != nil {
		t.Fatal(err)
	}
}

func organizationProjects() *model.Builder[project] {
	return model.Query[project]().WhereEq("organization_id", 7)
}

// summaryTable displays the organization's projects on one page of ten.
func summaryTable(list *filament.RecordList) *tables.Table {
	return tables.NewTable().Query[project](organizationProjects()).
		Columns(tables.NewTextColumn("name").Searchable(true), tables.NewTextColumn("status").Toggleable(true), tables.NewTextColumn("budget")).
		DefaultSort("name").Paginated(10).List(list)
}

// summaryStates returns each column's formatted states, or ranges, from a summary row.
func summaryStates(t *testing.T, summary any) map[string][]any {
	t.Helper()

	row, ok := summary.(map[string]any)
	if !ok {
		t.Fatalf("got summary %v, want an object", summary)
	}
	states := map[string][]any{}
	for column, values := range row["columns"].(map[string]any) {
		for _, value := range values.([]any) {
			value := value.(map[string]any)
			if endpoints, isRange := value["range"]; isRange {
				states[column] = append(states[column], endpoints)
			} else {
				states[column] = append(states[column], value["state"])
			}
		}
	}

	return states
}

func readSummaries(t *testing.T, client *laraveltest.Client, arguments map[string]any) map[string]any {
	t.Helper()

	return client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
}

func TestTableSummariesMatchTheSharedTableSummaryCases(t *testing.T) {
	var cases []struct {
		Mode           filament.PaginationMode
		Arguments      map[string]any
		Keys           []string
		Summaries      any
		GroupSummaries any
	}
	data, err := os.ReadFile("../../conformance/table-summaries.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	table := tables.NewTable().Query[project](organizationProjects()).
		Columns(tables.NewTextColumn("name").Searchable(true), tables.NewTextColumn("status"), tables.NewTextColumn("budget")).
		DefaultSort("name").Paginated(2, 5).
		List(filament.NewRecordList().
			Groups([]string{"status"}).
			Summarize("budget", filament.NewSum(), filament.NewAverage(), filament.NewCount(), filament.NewRange()).
			Summarize("status", filament.NewCount().ID("open").Label("Open").Query(func(_ context.Context, query *db.Query) *db.Query {
				return query.WhereEq("status", "open")
			})))
	client := newPage(t, table)
	seedSummaryProjects(t, client)

	for index, test := range cases {
		t.Run(fmt.Sprint(index), func(t *testing.T) {
			table.PaginationMode(test.Mode)
			result := readSummaries(t, client, test.Arguments)
			var keys []string
			for _, record := range result["records"].([]any) {
				keys = append(keys, record.(map[string]any)["key"].(string))
			}
			assertJSONEqual(t, keys, test.Keys)
			assertJSONEqual(t, result["summaries"], test.Summaries)
			assertJSONEqual(t, result["groupSummaries"], test.GroupSummaries)
		})
	}
}

func TestTableSummariesKeepZeroEmptyNarrowedAndCustomSummariesDistinct(t *testing.T) {
	where := func(column string, value any) func(context.Context, *db.Query) *db.Query {
		return func(_ context.Context, query *db.Query) *db.Query { return query.WhereEq(column, value) }
	}
	// An unchanged builder reads every organization's projects.
	table := tables.NewTable().Query[project](model.Query[project]()).Columns(tables.NewTextColumn("name"), tables.NewTextColumn("budget")).Paginated(10).
		List(filament.NewRecordList().Summarize("budget",
			filament.NewSum().ID("open").Query(where("status", "open")).Placeholder("None"),
			filament.NewSum().ID("missing").Query(func(_ context.Context, query *db.Query) *db.Query { return query.WhereNull("budget") }).Placeholder("None"),
			filament.NewCount().ID("nothing").Query(where("status", "void")),
			filament.NewAverage().ID("hidden").Hidden(true),
			filament.NewSummarizer().ID("uncalculated").Label("Uncalculated"),
			filament.NewSummarizer().ID("lowest").Label("Lowest").Prefix("$").Using(func(ctx context.Context, query *db.Query, attribute string) (*int64, error) {
				return query.Min[*int64](ctx, attribute)
			}),
		))
	client := newPage(t, table)
	seedSummaryProjects(t, client)

	result := readSummaries(t, client, map[string]any{})
	summaries := result["summaries"].(map[string]any)
	if _, paged := summaries["page"]; paged {
		t.Fatalf("got a page summary of a single page: %v", summaries)
	}
	assertJSONEqual(t, summaries["all"].(map[string]any)["heading"], "Summary")
	assertJSONEqual(t, summaryStates(t, summaries["all"]), map[string][]any{"budget": {"310", "None", "0", "$0"}})
	var labels []any
	for _, value := range summaries["all"].(map[string]any)["columns"].(map[string]any)["budget"].([]any) {
		labels = append(labels, value.(map[string]any)["label"])
	}
	assertJSONEqual(t, labels, []any{"Sum", "Sum", "Count", "Lowest"})
}

func TestTableSummariesFormatNumbersMoneyRangesAndSanitizedMarkup(t *testing.T) {
	table := summaryTable(filament.NewRecordList().
		Summarize("budget",
			filament.NewSum().ID("money").Money("EUR").MoneyDivideBy(10),
			filament.NewAverage().ID("rounded").NumericDecimalPlaces(1),
			filament.NewSum().ID("markup").HTML(true).FormatStateUsing(func(_ context.Context, state any) (any, error) {
				return fmt.Sprintf("<b>%v</b><script>alert(1)</script>", state), nil
			}),
			filament.NewSum().ID("empty").HTML(true).Placeholder("—").Query(func(_ context.Context, query *db.Query) *db.Query { return query.WhereNull("budget") }),
		).
		Summarize("name", filament.NewRange().MinimalTextualDifference()))
	client := newPage(t, table)
	seedSummaryProjects(t, client)

	all := readSummaries(t, client, map[string]any{})["summaries"].(map[string]any)["all"]
	assertJSONEqual(t, summaryStates(t, all), map[string][]any{
		"budget": {"€24.00", "40.0", "<b>240</b><script>alert(1)</script>", "—"},
		"name":   {[]any{"A", "O"}},
	})
	assertJSONEqual(t, all.(map[string]any)["columns"].(map[string]any)["budget"].([]any)[2], map[string]any{"label": "Sum", "state": "<b>240</b><script>alert(1)</script>", "html": true})
}

func TestLocalizedSummariesSendRoundedDigitsForTheBrowser(t *testing.T) {
	amount := func(context.Context, *db.Query, string) (float64, error) { return 1234.5, nil }
	locale := func(context.Context) (string, error) { return "ar", nil }
	table := summaryTable(filament.NewRecordList().
		Summarize("budget",
			tables.NewSummarizer().ID("arabic").Using(amount).Numeric().NumericLocale(locale),
			tables.NewSummarizer().ID("german").Using(amount).Numeric().NumericDecimalPlaces(2).NumericLocale("de"),
			tables.NewSummarizer().ID("pounds").Using(amount).Money("gbp").MoneyLocale("de"),
			// Money rounds half to even, like ICU.
			tables.NewSummarizer().ID("yen").Using(amount).Money("JPY").MoneyLocale("ar"),
			// The browser adds a prefix and suffix around the localized amount.
			tables.NewSummarizer().ID("prefixed").Using(amount).Money("GBP").MoneyLocale("de").Prefix("~").Suffix(" net"),
			// Separators or a limit change the digits, so those keep English formatting.
			tables.NewSummarizer().ID("separated").Using(amount).Numeric().NumericLocale("de").NumericDecimalSeparator(","),
			tables.NewSummarizer().ID("limited").Using(amount).Numeric().NumericLocale("de").Limit(3).Prefix("~"),
		).
		Summarize("status", tables.NewCount().NumericLocale("ar")).
		Summarize("name", tables.NewRange().ID("lengths").Numeric().NumericLocale("de").Prefix("#").Using(func(ctx context.Context, query *db.Query, _ string) ([2]any, error) {
			return [2]any{1234.5, 90000}, nil
		})))
	client := newPage(t, table)
	seedSummaryProjects(t, client)

	columns := readSummaries(t, client, map[string]any{})["summaries"].(map[string]any)["all"].(map[string]any)["columns"].(map[string]any)
	assertJSONEqual(t, columns["budget"], []any{
		map[string]any{"state": "1234.5", "numberLocale": "ar"},
		map[string]any{"state": "1234.50", "numberLocale": "de"},
		map[string]any{"state": "1234.50", "numberLocale": "de", "currency": "GBP"},
		map[string]any{"state": "1234", "numberLocale": "ar", "currency": "JPY"},
		map[string]any{"state": "1234.50", "numberLocale": "de", "currency": "GBP", "prefix": "~", "suffix": " net"},
		map[string]any{"state": "1,234,5"},
		map[string]any{"state": "~1,2..."},
	})
	assertJSONEqual(t, columns["status"], []any{map[string]any{"label": "Count", "state": "6", "numberLocale": "ar"}})
	assertJSONEqual(t, columns["name"], []any{map[string]any{"range": []any{"1234.5", "90000"}, "numberLocale": "de", "prefix": "#"}})
}

func TestTableSummariesShowOnlyThePageByDefaultWithSimpleAndCursorPagination(t *testing.T) {
	for _, mode := range []filament.PaginationMode{filament.PaginationModeSimple, filament.PaginationModeCursor} {
		t.Run(string(mode), func(t *testing.T) {
			list := func() *filament.RecordList { return filament.NewRecordList().Summarize("budget", filament.NewSum()) }
			table := func(key string) *tables.Table {
				return summaryTable(list()).Key(key).Paginated(2).PaginationMode(mode)
			}
			client := newPage(t, table("default"), table("all").SummariesAllTableCondition(true), table("none").SummariesPageCondition(false))
			seedSummaryProjects(t, client)
			read := func(key string) map[string]any {
				return client.PostJSON(methodsURL, call(key, "getRecords", map[string]any{}, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
			}

			summaries := read("default")["summaries"].(map[string]any)
			if _, all := summaries["all"]; all {
				t.Fatalf("got %v, want only the page", summaries)
			}
			assertJSONEqual(t, summaries["page"].(map[string]any)["heading"], "This page")
			assertJSONEqual(t, summaryStates(t, read("all")["summaries"].(map[string]any)["all"]), map[string][]any{"budget": {"240"}})
			if summaries, present := read("none")["summaries"]; present {
				t.Fatalf("got %v, want no summaries", summaries)
			}
		})
	}
}

func TestTableSummariesFollowSearchesAndVisibleColumns(t *testing.T) {
	client := newPage(t, summaryTable(filament.NewRecordList().
		Summarize("budget", filament.NewSum()).
		Summarize("status", filament.NewCount())))
	seedSummaryProjects(t, client)

	result := readSummaries(t, client, map[string]any{"search": "Oak", "columnManager": map[string]any{
		"reordered": false, "columns": []map[string]any{{"name": "status", "visible": false}},
	}})
	assertJSONEqual(t, summaryStates(t, result["summaries"].(map[string]any)["all"]), map[string][]any{"budget": {"180"}})
}

func TestGroupSummariesFollowTheirLastRecordOrAppearInTheHeader(t *testing.T) {
	table := func(key string, header bool) *tables.Table {
		return summaryTable(filament.NewRecordList().
			Groups([]*filament.Group{filament.NewGroup("status").SummariesInHeader(header)}).
			DefaultGroup("status").
			Summarize("budget", filament.NewSum())).Key(key).Paginated(2)
	}
	client := newPage(t, table("trailing", false), table("header", true))
	seedSummaryProjects(t, client)
	groups := func(key string, page int) (map[string]any, [][]any) {
		result := client.PostJSON(methodsURL, call(key, "getRecords", map[string]any{"page": page}, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
		summaries, _ := result["groupSummaries"].([]any)
		described := [][]any{}
		for _, group := range summaries {
			group := group.(map[string]any)
			described = append(described, []any{group["key"], group["heading"], summaryStates(t, group)["budget"]})
		}

		return result, described
	}

	// The open group continues on the next page, so its summary waits for it.
	first, trailing := groups("trailing", 1)
	assertJSONEqual(t, trailing, [][]any{{"closed", "closed summary", []any{"10"}}})
	if _, present := first["summariesInHeader"]; present {
		t.Fatal("got summariesInHeader for trailing summaries")
	}
	_, middle := groups("trailing", 2)
	assertJSONEqual(t, middle, [][]any{})
	_, last := groups("trailing", 3)
	assertJSONEqual(t, last, [][]any{{"open", "open summary", []any{"230"}}})

	header, headers := groups("header", 1)
	assertJSONEqual(t, header["summariesInHeader"], true)
	assertJSONEqual(t, headers, [][]any{{"closed", "closed summary", []any{"10"}}, {"open", "open summary", []any{"230"}}})
}

func TestGroupsOnlyTablesShowAPageOfGroupSummaries(t *testing.T) {
	table := summaryTable(filament.NewRecordList().
		Groups([]*filament.Group{filament.NewGroup("status").GetTitleFromRecordUsing(func(_ context.Context, record filament.Record) (string, error) {
			return strings.ToUpper(record.Attributes["status"].(string)), nil
		})}).
		DefaultGroup("status").DefaultGroupDirection(db.Desc).
		Summarize("budget", filament.NewSum())).Paginated(1).GroupsOnly(true)
	client := newPage(t, table)
	seedSummaryProjects(t, client)

	for page, want := range [][]any{{"open", "OPEN", []any{"230"}}, {"closed", "CLOSED", []any{"10"}}} {
		result := readSummaries(t, client, map[string]any{"page": page + 1})
		assertJSONEqual(t, result["records"], []any{})
		assertJSONEqual(t, result["groupsOnly"], true)
		assertJSONEqual(t, result["total"], 2)
		group := result["groupSummaries"].([]any)[0].(map[string]any)
		assertJSONEqual(t, []any{group["key"], group["heading"], summaryStates(t, group)["budget"]}, want)
		assertJSONEqual(t, summaryStates(t, result["summaries"].(map[string]any)["all"]), map[string][]any{"budget": {"240"}})
	}
}

func TestRecordsTablesRunOnlyCustomRecordSummaries(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("amount")).
		List(filament.NewRecordList().Summarize("amount",
			filament.NewSum(),
			filament.NewSummarizer().ID("total").Label("Total").UsingRecords(func(_ context.Context, summary filament.SummaryRecords) (int, error) {
				if summary.Scope == filament.SummaryScopePage {
					return len(summary.Records), nil
				}
				if summary.Attribute != "amount" {
					return 0, errors.New("unexpected attribute")
				}

				return 999, nil
			}),
		)).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: 1, Attributes: map[string]any{"amount": 3}}, {Key: 2, Attributes: map[string]any{"amount": 4}}}, nil
		})
	client := newPage(t, table)

	assertJSONEqual(t, readSummaries(t, client, map[string]any{})["summaries"], map[string]any{
		"all": map[string]any{"heading": "Summary", "columns": map[string]any{"amount": []any{map[string]any{"label": "Total", "state": "999"}}}},
	})
}

func summaryResource() *filament.Resource[project] {
	return filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", 7)
		}).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name").Searchable(true),
			filament.NewAttribute("status"),
			filament.NewAttribute("budget"),
			filament.NewAttribute("active").AuthorizeView(func(*filament.Context) error { return nil }),
		}).
		List(filament.NewRecordList().
			Paginated(3).
			Groups([]string{"status"}).
			Summarize("budget", filament.NewSum(), filament.NewCount()).
			Summarize("active", filament.NewCount().ID("actives")).
			Summarize("budget", filament.NewSummarizer().ID("uncalculated"))).
		API(true)
}

func TestResourceSummariesCoverEveryMatchingRecordForOtherCallers(t *testing.T) {
	projects := summaryResource()
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&panelUser{ID: 1})
	seedSummaryProjects(t, client)
	ctx := client.Context()

	total, err := projects.Summarize(ctx, []string{"budget_sum"})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, total, map[string]any{"budget_sum": 240})
	search := "Oak"
	matching, err := projects.Summarize(ctx, []string{"budget_sum", "budget_count"}, filament.ListOptions{Search: &search})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, matching, map[string]any{"budget_count": 3, "budget_sum": 180})
	// A per-record view check can't apply to a total.
	if _, err := projects.Summarize(ctx, []string{"actives"}); !errors.Is(err, filament.InvalidSelection("summaries")) {
		t.Fatalf("got %v, want an invalid selection", err)
	}
}

func TestResourceAPIReturnsRequestedRawSummariesAlongsideThePage(t *testing.T) {
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(summaryResource())).ActingAs(&panelUser{ID: 1})
	seedSummaryProjects(t, client)

	client.Get("/api/staff/projects?groupBy=status&summaries[all]=budget_sum&summaries[page]=budget_sum,budget_count&summaries[groups]=budget_sum").AssertOK().
		AssertJSONPath("meta.total", 6).
		AssertJSONPath("meta.summaries", map[string]any{
			"all":    map[string]any{"budget_sum": 240},
			"page":   map[string]any{"budget_sum": 120, "budget_count": 3},
			"groups": []any{map[string]any{"id": "status", "key": "closed", "values": map[string]any{"budget_sum": 10}}, map[string]any{"id": "status", "key": "open", "values": map[string]any{"budget_sum": 230}}},
		})
	client.Get("/api/staff/projects").AssertOK().AssertJSONMissingPath("meta.summaries")
	for query, parameter := range map[string]string{
		"summaries[all]=actives":       "summaries[all]",
		"summaries[page]=uncalculated": "summaries[page]",
		"summaries[groups]=budget_sum": "summaries[groups]",
		"summaries[page]=budget_sum,":  "summaries[page]",
	} {
		client.Get("/api/staff/projects?" + query).AssertStatus(400).AssertExactJSON(invalidSelectionDocument(parameter))
	}

	operation := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()["paths"].(map[string]any)["/api/staff/projects"].(map[string]any)["get"].(map[string]any)
	var enum any
	for _, parameter := range operation["parameters"].([]any) {
		if parameter := parameter.(map[string]any); parameter["name"] == "summaries[all]" {
			enum = parameter["schema"].(map[string]any)["items"].(map[string]any)["enum"]
		}
	}
	assertJSONEqual(t, enum, []any{"budget_sum", "budget_count"})
	meta := operation["responses"].(map[string]any)["200"].(map[string]any)["content"].(map[string]any)["application/vnd.api+json"].(map[string]any)["schema"].(map[string]any)["properties"].(map[string]any)["meta"].(map[string]any)
	groups := meta["properties"].(map[string]any)["summaries"].(map[string]any)["properties"].(map[string]any)["groups"].(map[string]any)
	assertJSONEqual(t, groups["items"].(map[string]any)["properties"].(map[string]any)["values"].(map[string]any)["properties"].(map[string]any)["budget_count"], map[string]any{"type": "integer", "minimum": 0})
}

func TestTableSummariesUseAFixedNumberOfQueriesForAnyPageSize(t *testing.T) {
	var queries int
	table := func(key string, size int) *tables.Table {
		return summaryTable(filament.NewRecordList().
			Groups([]string{"status"}).
			Summarize("budget", filament.NewSum(), filament.NewCount().ID("open").Query(func(_ context.Context, query *db.Query) *db.Query {
				return query.WhereEq("status", "open")
			}))).Key(key).Paginated(size)
	}
	client := newAppWithQueryListener(t, false, func(context.Context, db.ExecutedQuery) { queries++ },
		filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{table("one", 1), table("three", 3)})))
	seedSummaryProjects(t, client)
	count := func(key string) int {
		queries = 0
		client.PostJSON(methodsURL, call(key, "getRecords", map[string]any{"grouping": "status"}, nil)).AssertOK()

		return queries
	}

	if one, three := count("one"), count("three"); one != three {
		t.Fatalf("got %d queries for one record and %d for three, want the same", one, three)
	}
}

type summaryOrganization struct {
	ID   int64
	Name string
}

func (summaryOrganization) TableName() string { return "data_organizations" }

type summaryProject struct {
	ID             int64
	OrganizationID int64 `json:"-"`
	Name           string
	Status         string
	Budget         int64
	Organization   *summaryOrganization `model:"belongs_to"`
}

func (summaryProject) TableName() string { return "projects" }

func TestResourceTablesSummarizeAndGroupRelatedValues(t *testing.T) {
	projects := filament.NewResource[summaryProject]().Slug("projects").
		Relationships(filament.NewRelationship[summaryOrganization]("organization")).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("organization.name"), filament.NewAttribute("budget")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("organization.name"), tables.NewTextColumn("budget"))).
		List(filament.NewRecordList().
			Groups([]string{"organization.name"}).
			Summarize("budget", filament.NewSum()).
			Summarize("organization.name", filament.NewRange())).
		API(true)
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{projects.GetTable()}))).ActingAs(&panelUser{ID: 1})
	if err := db.Table("data_organizations").Insert(client.Context(), db.Values{"id": 7, "name": "North"}, db.Values{"id": 9, "name": "South"}); err != nil {
		t.Fatal(err)
	}
	seedSummaryProjects(t, client)

	result := client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"grouping": "organization.name"}, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
	assertJSONEqual(t, summaryStates(t, result["summaries"].(map[string]any)["all"]), map[string][]any{"budget": {"320"}, "organization.name": {[]any{"North", "South"}}})
	var groups [][]any
	for _, group := range result["groupSummaries"].([]any) {
		group := group.(map[string]any)
		groups = append(groups, []any{group["key"], group["heading"], summaryStates(t, group)})
	}
	assertJSONEqual(t, groups, [][]any{
		{"North", "North summary", map[string][]any{"budget": {"240"}, "organization.name": {[]any{"North"}}}},
		{"South", "South summary", map[string][]any{"budget": {"80"}, "organization.name": {[]any{"South"}}}},
	})
	// The API and other callers read the same related figures as the table.
	client.Get("/api/admin/projects?groupBy=organization.name&summaries[all]=organization_name_range,budget_sum&summaries[groups]=budget_sum").AssertOK().
		AssertJSONPath("meta.summaries", map[string]any{
			"all":    map[string]any{"budget_sum": 320, "organization_name_range": []any{"North", "South"}},
			"groups": []any{map[string]any{"id": "organization.name", "key": "North", "values": map[string]any{"budget_sum": 240}}, map[string]any{"id": "organization.name", "key": "South", "values": map[string]any{"budget_sum": 80}}},
		})
	values, err := projects.Summarize(client.Context(), []string{"organization_name_range"})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, values, map[string]any{"organization_name_range": []any{"North", "South"}})

	// A per-record view rule on the related attribute leaves its summary out everywhere.
	restricted := filament.NewResource[summaryProject]().Slug("restricted").
		Relationships(filament.NewRelationship[summaryOrganization]("organization")).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("organization.name").AuthorizeView(func(*filament.Context) error { return nil }), filament.NewAttribute("budget")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("organization.name"), tables.NewTextColumn("budget"))).
		List(filament.NewRecordList().Summarize("budget", filament.NewSum()).Summarize("organization.name", filament.NewRange())).
		API(true)
	other := newClient(t, filament.NewPanel("admin").Resources(restricted).Pages(filament.NewPage("edit").Content([]filament.Component{restricted.GetTable()}))).ActingAs(&panelUser{ID: 1})
	if err := db.Table("data_organizations").Insert(other.Context(), db.Values{"id": 7, "name": "North"}, db.Values{"id": 9, "name": "South"}); err != nil {
		t.Fatal(err)
	}
	seedSummaryProjects(t, other)
	result = other.PostJSON(methodsURL, call("restricted", "getRecords", map[string]any{}, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
	assertJSONEqual(t, summaryStates(t, result["summaries"].(map[string]any)["all"]), map[string][]any{"budget": {"320"}})
	other.Get("/api/admin/restricted?summaries[all]=organization_name_range").AssertStatus(400).AssertExactJSON(invalidSelectionDocument("summaries[all]"))
	if _, err := restricted.Summarize(other.Context(), []string{"organization_name_range"}); !errors.Is(err, filament.InvalidSelection("summaries")) {
		t.Fatalf("got %v, want an invalid selection", err)
	}
}

// checkedStatus is the status with a view rule for each record.
type checkedStatus struct{}

func (checkedStatus) Attribute() *filament.Attribute {
	return filament.NewAttribute("status").AuthorizeView(func(*filament.Context) error { return nil })
}

func TestGroupSummariesAreLeftOutWhenTheGroupAttributeChecksEachRecord(t *testing.T) {
	table := tables.NewTable().Query[project](organizationProjects()).
		Columns(tables.NewTextColumnFromAttribute(checkedStatus{}), tables.NewTextColumn("budget")).
		List(filament.NewRecordList().Groups([]string{"status"}).DefaultGroup("status").Summarize("budget", filament.NewSum()))
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", 7)
		}).
		Attributes([]filament.ResourceAttribute{filament.NewAttributeFromAttribute(checkedStatus{}), filament.NewAttribute("budget")}).
		List(filament.NewRecordList().Groups([]string{"status"}).Summarize("budget", filament.NewSum())).
		API(true)
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{table}))).ActingAs(&panelUser{ID: 1})
	seedSummaryProjects(t, client)

	operation := client.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()["paths"].(map[string]any)["/api/admin/projects"].(map[string]any)["get"].(map[string]any)
	var parameters []any
	for _, parameter := range operation["parameters"].([]any) {
		if name := parameter.(map[string]any)["name"].(string); strings.HasPrefix(name, "summaries[") {
			parameters = append(parameters, name)
		}
	}
	assertJSONEqual(t, parameters, []any{"summaries[all]", "summaries[page]"})

	result := readSummaries(t, client, map[string]any{})
	if groups, present := result["groupSummaries"]; present {
		t.Fatalf("got group summaries %v for a group key that each record authorizes", groups)
	}
	assertJSONEqual(t, summaryStates(t, result["summaries"].(map[string]any)["all"]), map[string][]any{"budget": {"240"}})
	client.Get("/api/admin/projects?groupBy=status&summaries[groups]=budget_sum").AssertStatus(400).AssertExactJSON(invalidSelectionDocument("summaries[groups]"))
	read := client.Get("/api/admin/projects?groupBy=status&summaries[all]=budget_sum").AssertOK().AssertJSONPath("meta.summaries.all.budget_sum", 240).JSON[map[string]any]()

	// Agent list tools take the same parameters as arguments and return the same document.
	ctx := auth.WithUser(client.Context(), &panelUser{ID: 1})
	tools, err := agents.NewResourceTools().Resource("projects", "list").Tools(ctx, "admin")
	if err != nil {
		t.Fatal(err)
	}
	document, _ := newToolRunner(client).run(ctx, t, tools, "projects_list", map[string]any{"groupBy": "status", "summaries": map[string]any{"all": []any{"budget_sum"}}})
	assertJSONEqual(t, document, read)
}

func TestGroupSummariesOnlySummarizeTheGroupsOnThePage(t *testing.T) {
	var queries, custom int
	table := summaryTable(filament.NewRecordList().
		Groups([]string{"status"}).
		DefaultGroup("status").
		Summarize("budget",
			filament.NewSum(),
			filament.NewCount().ID("large").Query(func(_ context.Context, query *db.Query) *db.Query { return query.WhereGt("budget", 20) }),
			filament.NewSummarizer().ID("highest").Using(func(ctx context.Context, query *db.Query, attribute string) (*int64, error) {
				custom++

				return query.Max[*int64](ctx, attribute)
			}),
		)).Paginated(3)
	client := newAppWithQueryListener(t, false, func(context.Context, db.ExecutedQuery) { queries++ },
		filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{table})))
	seedSummaryProjects(t, client)
	// Blank statuses share the null group, which comes first.
	if err := db.Table("projects").Insert(client.Context(),
		db.Values{"id": 20, "organization_id": 7, "active": true, "name": "Yew", "status": "", "budget": 5},
		db.Values{"id": 21, "organization_id": 7, "active": true, "name": "Bay", "status": " ", "budget": 7},
	); err != nil {
		t.Fatal(err)
	}
	read := func() ([][]any, int) {
		queries, custom = 0, 0
		result := readSummaries(t, client, map[string]any{})
		var groups [][]any
		for _, group := range result["groupSummaries"].([]any) {
			group := group.(map[string]any)
			groups = append(groups, []any{group["key"], summaryStates(t, group)["budget"]})
		}

		return groups, queries
	}

	want := [][]any{{nil, []any{"12", "0", "7"}}, {"closed", []any{"10", "0", "10"}}}
	groups, few := read()
	assertJSONEqual(t, groups, want)
	// The page and all records run the custom summary once each, and each group on the page once.
	if custom != 4 {
		t.Fatalf("got %d custom summaries with few groups, want 4", custom)
	}
	var others []db.Values
	for index := range 20 {
		others = append(others, db.Values{"id": 100 + index, "organization_id": 7, "active": true, "name": "Pine", "status": fmt.Sprintf("z%02d", index), "budget": 1})
	}
	if err := db.Table("projects").Insert(client.Context(), others...); err != nil {
		t.Fatal(err)
	}
	groups, many := read()
	assertJSONEqual(t, groups, want)
	if custom != 4 || many != few {
		t.Fatalf("got %d queries and %d custom summaries with many groups off the page, want %d and 4", many, custom, few)
	}
}

func TestRangesShowThePlaceholderWhenEmptyAndPrefixMinimalEndpoints(t *testing.T) {
	table := summaryTable(filament.NewRecordList().
		Summarize("budget", filament.NewRange().ID("none").Query(func(_ context.Context, query *db.Query) *db.Query { return query.WhereNull("budget") }).Placeholder("—")).
		Summarize("status", filament.NewRange().ID("statuses").MinimalTextualDifference().Prefix("#").Suffix("!")))
	client := newPage(t, table)
	seedSummaryProjects(t, client)

	all := readSummaries(t, client, map[string]any{})["summaries"].(map[string]any)["all"]
	assertJSONEqual(t, summaryStates(t, all), map[string][]any{"budget": {"—"}, "status": {[]any{"#c!", "#o!"}}})
	assertJSONEqual(t, all.(map[string]any)["columns"].(map[string]any)["budget"], []any{map[string]any{"state": "—"}})
}

func TestDataSourcesRejectSummaries(t *testing.T) {
	source := func(name string) *filament.DataSource {
		return filament.NewDataSource().Name(name).
			Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: 1, Attributes: map[string]any{"budget": 40}}}, nil
			})
	}
	attributes := []filament.ResourceAttribute{filament.NewAttribute("budget")}
	budgets := filament.NewResourceFromSource(source("budgets")).Attributes(attributes).List(filament.NewRecordList()).API(true)
	summarized := filament.NewResourceFromSource(source("summarized")).Attributes(attributes).
		List(filament.NewRecordList().Summarize("budget", filament.NewSum()))
	standalone := source("totals").List(filament.NewRecordList().Summarize("budget", filament.NewSum()))
	client := newClient(t, filament.NewPanel("admin").Pages().Resources(budgets, summarized), webRoutes(standalone.Register)).ActingAs(&panelUser{ID: 1})

	// A list derived from a source, and a standalone source's own list, can't declare summaries.
	if _, err := summarized.Paginate(client.Context()); err == nil || err.Error() != "filament: a data source does not support summaries" {
		t.Fatalf("got %v, want the summaries configuration error", err)
	}
	client.PostJSON("/_data/totals", map[string]any{}).AssertStatus(500)
	if _, err := budgets.Summarize(client.Context(), []string{"budget_sum"}); err == nil || err.Error() != "filament: a data source does not support summaries" {
		t.Fatalf("got %v, want the summaries configuration error", err)
	}
	// A source has no summaries, so the API rejects any requested scope as unknown.
	client.Get("/api/admin/budgets?summaries[page]=budget_sum").AssertStatus(400).AssertExactJSON(invalidSelectionDocument("summaries[page]"))
	client.Get("/api/admin/budgets?summaries[groups]=budget_sum&summaries[all]=budget_sum").AssertStatus(400).AssertExactJSON(invalidSelectionDocument("summaries[all]"))
	client.Get("/api/admin/budgets").AssertOK().AssertJSONPath("data.0.attributes.budget", 40).AssertJSONMissingPath("meta.summaries")
}

func TestGroupsOnlyTablesRejectCursorPaginationAndSuppliedRecords(t *testing.T) {
	table := func(key string, groupsOnly bool) *tables.Table {
		return summaryTable(filament.NewRecordList().
			Groups([]string{"status"}).
			PaginationMode(filament.PaginationModeCursor).
			Summarize("budget", filament.NewSum())).Key(key).GroupsOnly(groupsOnly)
	}
	supplied := func(key string, groupsOnly bool) *tables.Table {
		return tables.NewTable().Key(key).Columns(tables.NewTextColumn("status"), tables.NewTextColumn("budget")).
			List(filament.NewRecordList().Groups([]string{"status"}).DefaultGroup("status").Summarize("budget", filament.NewSum())).
			GroupsOnly(groupsOnly).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: 1, Attributes: map[string]any{"status": "open", "budget": 3}}}, nil
			})
	}
	client := newPage(t, table("records", false), table("groups", true), supplied("supplied", false), supplied("suppliedGroups", true))
	seedSummaryProjects(t, client)

	client.PostJSON(methodsURL, call("records", "getRecords", map[string]any{}, nil)).AssertOK()
	client.PostJSON(methodsURL, call("groups", "getRecords", map[string]any{}, nil)).AssertStatus(500)
	client.PostJSON(methodsURL, call("supplied", "getRecords", map[string]any{}, nil)).AssertOK()
	client.PostJSON(methodsURL, call("suppliedGroups", "getRecords", map[string]any{}, nil)).AssertStatus(500)
}

func TestGroupsOnlyPagesSummarizeOnlyTheirWindowOfGroups(t *testing.T) {
	var statements []string
	var custom int
	table := summaryTable(filament.NewRecordList().
		Groups([]string{"status"}).
		DefaultGroup("status").
		Summarize("budget",
			filament.NewSum(),
			filament.NewCount().ID("large").Query(func(_ context.Context, query *db.Query) *db.Query { return query.WhereGt("budget", 20) }),
			filament.NewSummarizer().ID("highest").Using(func(ctx context.Context, query *db.Query, attribute string) (*int64, error) {
				custom++

				return query.Max[*int64](ctx, attribute)
			}),
		)).Paginated(1).GroupsOnly(true)
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) { statements = append(statements, query.SQL) },
		filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{table})))
	seedSummaryProjects(t, client)
	read := func(total int) int {
		t.Helper()
		statements, custom = nil, 0
		result := readSummaries(t, client, map[string]any{"page": 2})
		assertJSONEqual(t, result["total"], total)
		var groups [][]any
		for _, group := range result["groupSummaries"].([]any) {
			group := group.(map[string]any)
			groups = append(groups, []any{group["key"], summaryStates(t, group)["budget"]})
		}
		assertJSONEqual(t, groups, [][]any{{"open", []any{"230", "4", "90"}}})
		// All records run the custom summary once, and the page's group once.
		if custom != 2 {
			t.Fatalf("got %d custom summaries, want 2", custom)
		}
		// The database reads only the window of groups, and the narrowed summary only for its groups.
		var windowed, narrowed int
		for _, statement := range statements {
			if strings.Contains(statement, "filament_group_record") && strings.Contains(statement, " limit ") && strings.Contains(statement, " offset ") {
				windowed++
			}
			if strings.Contains(statement, "group by") && strings.Contains(statement, `"budget" > ?`) && strings.Contains(statement, ") = (?)") {
				narrowed++
			}
		}
		if windowed != 1 || narrowed != 1 {
			t.Fatalf("got %d windowed and %d restricted narrowed group reads, want 1 each, in:\n%s", windowed, narrowed, strings.Join(statements, "\n"))
		}

		return len(statements)
	}

	few := read(2)
	var others []db.Values
	for index := range 20 {
		others = append(others, db.Values{"id": 100 + index, "organization_id": 7, "active": true, "name": "Pine", "status": fmt.Sprintf("z%02d", index), "budget": 1})
	}
	if err := db.Table("projects").Insert(client.Context(), others...); err != nil {
		t.Fatal(err)
	}
	if many := read(22); many != few {
		t.Fatalf("got %d queries with many groups and %d with few, want the same", many, few)
	}
}

func TestSummariesRequireTheRequestConnection(t *testing.T) {
	table := tables.NewTable().Query[project](func(ctx *filament.Context) (*model.Builder[project], error) {
		return organizationProjects().On(db.From(ctx)), nil
	}).Columns(tables.NewTextColumn("budget")).List(filament.NewRecordList().Summarize("budget", filament.NewSum()))
	client := newPage(t, table)

	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{}, nil)).AssertStatus(500).
		AssertErrorWhere(func(err error) bool {
			return err.Error() == "filament: summaries require a query on the request connection"
		})
}

func TestPageSummariesReadUnionQueries(t *testing.T) {
	query := organizationProjects().Union(model.Query[project]().WhereEq("organization_id", 9))
	table := tables.NewTable().Query[project](query).
		Columns(tables.NewTextColumn("name"), tables.NewTextColumn("budget")).
		DefaultSort("name").Paginated(2).
		List(filament.NewRecordList().Summarize("budget", filament.NewSum()))
	client := newPage(t, table)
	seedSummaryProjects(t, client)

	summaries := readSummaries(t, client, map[string]any{})["summaries"].(map[string]any)
	assertJSONEqual(t, summaryStates(t, summaries["page"]), map[string][]any{"budget": {"80"}})
	assertJSONEqual(t, summaryStates(t, summaries["all"]), map[string][]any{"budget": {"320"}})
}

func TestSuppliedRecordSummariesNeedAnAttributeViewableWithoutARecord(t *testing.T) {
	total := func(context.Context, filament.SummaryRecords) (int, error) { return 999, nil }
	table := tables.NewTable().Columns(tables.NewTextColumnFromAttribute(checkedStatus{}), tables.NewTextColumn("budget")).
		List(filament.NewRecordList().
			Summarize("status", filament.NewSummarizer().ID("statuses").UsingRecords(total)).
			Summarize("budget", filament.NewSummarizer().ID("budgets").UsingRecords(total))).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: 1, Attributes: map[string]any{"status": "open", "budget": 3}}}, nil
		})
	client := newPage(t, table)

	assertJSONEqual(t, summaryStates(t, readSummaries(t, client, map[string]any{})["summaries"].(map[string]any)["all"]), map[string][]any{"budget": {"999"}})
}

// groupSummaryStates returns each group summary's key and its states under the column.
func groupSummaryStates(t *testing.T, result map[string]any, column string) [][]any {
	t.Helper()

	var groups [][]any
	for _, group := range result["groupSummaries"].([]any) {
		group := group.(map[string]any)
		groups = append(groups, []any{group["key"], summaryStates(t, group)[column]})
	}

	return groups
}

func TestGroupSummariesUseACustomKeyWithTitlesThatReadOtherAttributes(t *testing.T) {
	group := filament.NewGroup("status").
		GetKeyFromRecordUsing(func(_ context.Context, record filament.Record) (string, error) {
			return strings.ToLower(record.Attributes["status"].(string)), nil
		}).
		GetTitleFromRecordUsing(func(_ context.Context, record filament.Record) (string, error) {
			return fmt.Sprintf("%s from %s", record.Attributes["status"], record.Attributes["name"]), nil
		}).
		OrderQueryUsing[project](func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
		return query.OrderByRaw("lower(status) " + direction.String())
	}).
		GroupQueryUsing(func(context.Context) (db.Expr, error) { return db.Raw("lower(status)"), nil })
	list := func() *filament.RecordList {
		return filament.NewRecordList().Groups([]*filament.Group{group}).DefaultGroup("status").
			Summarize("budget", filament.NewSum(), filament.NewSummarizer().ID("highest").Using(func(ctx context.Context, query *db.Query, attribute string) (*int64, error) {
				return query.Max[*int64](ctx, attribute)
			}))
	}
	client := newPage(t, summaryTable(list()).Key("records"), summaryTable(list()).Key("groups").GroupsOnly(true))
	seedSummaryProjects(t, client)
	if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"status": "OPEN"}); err != nil {
		t.Fatal(err)
	}
	read := func(key string) map[string]any {
		return client.PostJSON(methodsURL, call(key, "getRecords", map[string]any{}, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
	}

	want := [][]any{{"closed", []any{"10", "10"}}, {"open", []any{"230", "90"}}}
	assertJSONEqual(t, groupSummaryStates(t, read("records"), "budget"), want)
	groupsOnly := read("groups")
	assertJSONEqual(t, groupSummaryStates(t, groupsOnly, "budget"), want)
	var headings []any
	for _, group := range groupsOnly["groupSummaries"].([]any) {
		headings = append(headings, group.(map[string]any)["heading"])
	}
	assertJSONEqual(t, headings, []any{"closed from Fir", "OPEN from Oak"})
}

type reservedEntry struct {
	ID    int64
	Group *string
	Order int64
}

func (reservedEntry) TableName() string { return "summary_entries" }

type datedEntry struct {
	ID       int64
	PlacedAt *time.Time
	Amount   int64
}

func (datedEntry) TableName() string { return "summary_dated_entries" }

type summaryMembership struct {
	ID        int64
	ProjectID int64
	Role      string
	Hours     int64
}

func (summaryMembership) TableName() string { return "summary_memberships" }

func TestGroupSummariesQuoteReservedColumnsGroupDatesByDayAndCountEachJoinedLinkOnce(t *testing.T) {
	reserved := tables.NewTable().Key("reserved").Query[reservedEntry](model.Query[reservedEntry]()).
		Columns(tables.NewTextColumn("group"), tables.NewTextColumn("order")).
		List(filament.NewRecordList().Groups([]string{"group"}).DefaultGroup("group").
			Summarize("order", filament.NewSum().Query(func(_ context.Context, query *db.Query) *db.Query { return query.WhereGt("order", 2) })))
	dated := tables.NewTable().Key("dated").Query[datedEntry](model.Query[datedEntry]()).
		Columns(tables.NewTextColumn("amount")).
		List(filament.NewRecordList().Groups([]*filament.Group{filament.NewGroup("placed_at").Date(true)}).DefaultGroup("placed_at").
			Summarize("amount", filament.NewSum()))
	// Links 1 and 2 repeat a project, and link 4 joins a project of another organization.
	memberships := tables.NewTable().Key("memberships").
		Query[summaryMembership](model.Query[summaryMembership]().Join("projects", "projects.id", "=", "summary_memberships.project_id").WhereEq("projects.organization_id", 7)).
		Columns(tables.NewTextColumn("role"), tables.NewTextColumn("hours")).
		List(filament.NewRecordList().Groups([]string{"role"}).DefaultGroup("role").Summarize("hours", filament.NewSum(), filament.NewCount()))
	client := newPage(t, reserved, dated, memberships)
	seedSummaryProjects(t, client)
	ctx := client.Context()
	for _, statement := range []string{
		`create temporary table summary_entries (id integer primary key, "group" text null, "order" integer)`,
		"create temporary table summary_dated_entries (id integer primary key, placed_at timestamp null, amount integer)",
		"create temporary table summary_memberships (id integer primary key, project_id integer, role text, hours integer)",
	} {
		if _, err := db.Exec(ctx, statement); err != nil {
			t.Fatal(err)
		}
	}
	for table, rows := range map[string][]db.Values{
		"summary_entries": {{"id": 1, "group": "a", "order": 2}, {"id": 2, "group": "a", "order": 3}, {"id": 3, "group": nil, "order": 7}},
		"summary_dated_entries": {
			{"id": 1, "placed_at": "2026-04-03 01:00:00", "amount": 5}, {"id": 2, "placed_at": "2026-04-03 22:00:00", "amount": 7},
			{"id": 3, "placed_at": "2026-04-04 08:00:00", "amount": 1}, {"id": 4, "placed_at": nil, "amount": 2},
		},
		"summary_memberships": {
			{"id": 1, "project_id": 1, "role": "lead", "hours": 5}, {"id": 2, "project_id": 1, "role": "lead", "hours": 3},
			{"id": 3, "project_id": 3, "role": "member", "hours": 2}, {"id": 4, "project_id": 2, "role": "lead", "hours": 100},
		},
	} {
		if err := db.Table(table).Insert(ctx, rows...); err != nil {
			t.Fatal(err)
		}
	}
	read := func(key string) map[string]any {
		return client.PostJSON(methodsURL, call(key, "getRecords", map[string]any{}, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
	}

	result := read("reserved")
	assertJSONEqual(t, summaryStates(t, result["summaries"].(map[string]any)["all"]), map[string][]any{"order": {"10"}})
	assertJSONEqual(t, groupSummaryStates(t, result, "order"), [][]any{{nil, []any{"7"}}, {"a", []any{"3"}}})
	assertJSONEqual(t, groupSummaryStates(t, read("dated"), "amount"), [][]any{{nil, []any{"2"}}, {"2026-04-03", []any{"12"}}, {"2026-04-04", []any{"1"}}})
	result = read("memberships")
	assertJSONEqual(t, summaryStates(t, result["summaries"].(map[string]any)["all"]), map[string][]any{"hours": {"10", "3"}})
	assertJSONEqual(t, groupSummaryStates(t, result, "hours"), [][]any{{"lead", []any{"8", "2"}}, {"member", []any{"2", "1"}}})
}
