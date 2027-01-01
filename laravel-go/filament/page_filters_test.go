package filament_test

import (
	"cmp"
	"fmt"
	"strings"
	"testing"

	"go.laravel.com/laraveltest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

const salesPage = "/admin/sales"

func regionStat(ctx *filament.Context) (string, error) {
	filters, err := ctx.PageFilters()
	region, _ := filters["region"].(string)

	return cmp.Or(region, "all"), err
}

// newFilteredSales returns a client for a sales page whose filters choose a
// region and a minimum, and whose stat shows the applied region.
func newFilteredSales(t *testing.T, configure func(*filament.Page) *filament.Page) *laraveltest.Client {
	t.Helper()

	page := filament.NewPage("sales").
		FiltersForm([]filament.Component{
			forms.NewSelect("region").Options([][2]string{{"north", "North"}, {"south", "South"}}).Default("north").Required(true),
			forms.NewTextInput("minimum").Integer().MinValue(0),
		}).
		Content([]filament.Component{schemas.NewStat("Region", regionStat)})
	if configure != nil {
		page = configure(page)
	}

	return newClient(t, filament.NewPanel("admin").Pages(page))
}

func applyPageFilters(filters map[string]any) map[string]any {
	return map[string]any{"component": "filament:pageFilters", "method": "apply", "arguments": map[string]any{"filters": filters}}
}

func TestPageFiltersShowTheirDefaultsMarkTheStatsThatReadThemAndRefreshThemWithTheAppliedValues(t *testing.T) {
	client := newFilteredSales(t, nil)

	response := client.Get(salesPage).AssertOK()
	assertJSONEqual(t, response.Prop[map[string]any]("page.filters.applied"), map[string]any{"region": "north", "minimum": nil})
	assertJSONEqual(t, response.Prop[map[string]any]("page.filters.columns"), map[string]any{"md": 2, "xl": 3, "2xl": 4})
	response.AssertPropMissing("page.filters.layout").
		AssertPropMissing("page.filters.deferred").
		AssertPropMissing("page.filters.triggerAction").
		AssertProp("page.schema.0.key", "region::stat").
		AssertProp("page.schema.0.pageState", []any{"pageFilters"}).
		AssertProp("page.schema.0.props.value", "north")

	refresh := func(filters map[string]any) map[string]any {
		return map[string]any{"component": "region::stat", "method": "filament:refresh", "pageFilters": filters}
	}
	client.PostJSON(salesPage, refresh(map[string]any{"region": "south", "minimum": "5"})).AssertOK().
		AssertJSONPath("result.props.value", "south")
	client.PostJSON(salesPage, refresh(map[string]any{"region": "west"})).AssertUnprocessable()
	client.PostJSON(salesPage, refresh(map[string]any{"minimum": "-1"})).AssertUnprocessable().AssertInvalid("filters.minimum")
	// The defaults pass validation, so an empty object is validated like any other.
	client.PostJSON(salesPage, refresh(map[string]any{})).AssertUnprocessable().AssertInvalid("filters.region")
}

func TestPageFiltersAreRememberedPerUserUntilTheyResetThem(t *testing.T) {
	client := newFilteredSales(t, nil)
	first := client.ActingAs(&projectUser{ID: 1})
	value := func(client *laraveltest.Client) any {
		return client.Get(salesPage).AssertOK().Prop[any]("page.schema.0.props.value")
	}

	first.PostJSON(salesPage, applyPageFilters(map[string]any{"region": "west"})).AssertUnprocessable()
	first.PostJSON(salesPage, applyPageFilters(map[string]any{"minimum": "many"})).AssertUnprocessable().AssertInvalid("filters.minimum")
	if got := value(first); got != "north" {
		t.Fatalf("got the region %v after invalid filters, want north", got)
	}

	first.PostJSON(salesPage, applyPageFilters(map[string]any{"region": "south", "minimum": "3"})).AssertOK().
		AssertJSONPath("result", map[string]any{"filters": map[string]any{"region": "south", "minimum": "3"}})
	if got := value(first); got != "south" {
		t.Fatalf("got the region %v after applying south, want south", got)
	}
	if got := value(client.ActingAs(&projectUser{ID: 2})); got != "north" {
		t.Fatalf("another user got the region %v, want north", got)
	}

	first.PostJSON(salesPage, map[string]any{"component": "filament:pageFilters", "method": "reset"}).AssertOK().
		AssertJSONPath("result", map[string]any{"filters": map[string]any{"region": "north", "minimum": nil}})
	if got := value(first); got != "north" {
		t.Fatalf("got the region %v after resetting, want north", got)
	}
}

func TestPageFiltersLastOneVisitWhenThePageDoesNotPersistThemAndOpenInADeferredModal(t *testing.T) {
	client := newFilteredSales(t, func(page *filament.Page) *filament.Page {
		return page.PersistFiltersInSession(false).FiltersLayout(filament.FiltersLayoutModal).DeferFilters(true)
	})

	client.PostJSON(salesPage, applyPageFilters(map[string]any{"region": "south"})).AssertOK()
	client.Get(salesPage).AssertOK().
		AssertProp("page.filters.applied.region", "north").
		AssertProp("page.filters.layout", "modal").
		AssertProp("page.filters.columns", map[string]any{"lg": 1}).
		AssertProp("page.filters.deferred", true).
		AssertProp("page.filters.triggerAction.props.label", "Filter").
		AssertProp("page.filters.triggerAction.props.icon", "panels::pages.dashboard.actions.filter").
		AssertProp("page.filters.triggerAction.modal.props.heading", "Filter").
		AssertProp("page.filters.triggerAction.modal.props.slideOver", true).
		AssertProp("page.filters.triggerAction.modal.props.width", "md").
		AssertProp("page.filters.triggerAction.modal.props.cancelActionLabel", "Cancel")
}

func TestPageFiltersFormColumnsAlwaysSendABreakpointMap(t *testing.T) {
	for _, layout := range []filament.FiltersLayout{filament.FiltersLayoutAboveContent, filament.FiltersLayoutDropdown, filament.FiltersLayoutModal} {
		t.Run(string(layout), func(t *testing.T) {
			client := newFilteredSales(t, func(page *filament.Page) *filament.Page { return page.FiltersLayout(layout).FiltersFormColumns(2) })

			assertJSONEqual(t, client.Get(salesPage).AssertOK().Prop[map[string]any]("page.filters.columns"), map[string]any{"lg": 2})
		})
	}
}

func TestPageFiltersDropdownUsesOneColumnByDefault(t *testing.T) {
	client := newFilteredSales(t, func(page *filament.Page) *filament.Page { return page.FiltersLayout(filament.FiltersLayoutDropdown) })

	assertJSONEqual(t, client.Get(salesPage).AssertOK().Prop[map[string]any]("page.filters.columns"), map[string]any{"lg": 1})
}

func TestPageFiltersRejectAComponentThatReadsThemWithoutAKey(t *testing.T) {
	client := newFilteredSales(t, func(page *filament.Page) *filament.Page {
		return page.Content([]filament.Component{schemas.NewText(func(ctx *filament.Context) (string, error) { return regionStat(ctx) })})
	})

	client.Get(salesPage).AssertServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "reads page state")
	})
}

func TestPageFiltersRefreshAKeyedParentForTheFiltersItsChildrenRead(t *testing.T) {
	client := newFilteredSales(t, func(page *filament.Page) *filament.Page {
		return page.Content([]filament.Component{
			schemas.NewSection("Summary").Key("summary").Schema([]filament.Component{
				schemas.NewText(func(ctx *filament.Context) (string, error) {
					region, err := regionStat(ctx)

					return "Region: " + region, err
				}),
			}),
		})
	})

	client.Get(salesPage).AssertOK().AssertProp("page.schema.0.pageState", []any{"pageFilters"})
	client.PostJSON(salesPage, map[string]any{"component": "summary", "method": "filament:refresh", "pageFilters": map[string]any{"region": "south"}}).
		AssertOK().AssertJSONPath("result.schema.0.props.content", "Region: south")
}

func TestChartFiltersGiveCallbacksAValidatedChoiceAndFiltersFormAndRefreshThePlotWithThem(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("sales").Content([]filament.Component{
		schemas.NewChart("bar").Heading("Orders").
			Filters([][2]string{{"week", "Last week"}, {"month", "Last month"}}).Filter("week").
			FiltersForm([]filament.Component{forms.NewTextInput("limit").Integer().Required(true).Default("3")}).
			Data(func(ctx *filament.Context) (map[string]any, error) {
				label := fmt.Sprintf("%s:%v", ctx.ChartFilter(), ctx.ChartFilters()["limit"])

				return map[string]any{"datasets": []map[string]any{{"label": label, "data": []int{1}}}}, nil
			}),
	})))

	response := client.Get(salesPage).AssertOK().
		AssertProp("page.schema.0.key", "orders::chart").
		AssertProp("page.schema.0.props.filter.value", "week").
		AssertProp("page.schema.0.props.filter.options.1.value", "month").
		AssertProp("page.schema.0.schema.0.key", "orders::chart.plot").
		AssertProp("page.schema.0.schema.0.pageState", []any{"chartFilters.orders::chart"}).
		AssertProp("page.schema.0.schema.0.props.data.datasets.0.label", "week:3")
	assertJSONEqual(t, response.Prop[map[string]any]("page.schema.0.props.filtersForm.applied"), map[string]any{"limit": 3})

	refresh := func(filters map[string]any) map[string]any {
		return map[string]any{"component": "orders::chart.plot", "method": "filament:refresh", "chartFilters": map[string]any{"orders::chart": filters}}
	}
	client.PostJSON(salesPage, refresh(map[string]any{"filter": "month", "filters": map[string]any{"limit": "7"}})).AssertOK().
		AssertJSONPath("result.props.data.datasets.0.label", "month:7")
	client.PostJSON(salesPage, refresh(map[string]any{"filter": "year"})).AssertUnprocessable().AssertInvalid("filter")

	apply := func(arguments map[string]any) map[string]any {
		return map[string]any{"component": "orders::chart", "method": "applyFilters", "arguments": arguments}
	}
	client.PostJSON(salesPage, apply(map[string]any{"filters": map[string]any{"limit": "x"}})).AssertUnprocessable().AssertInvalid("filters.limit")
	client.PostJSON(salesPage, apply(map[string]any{"filters": map[string]any{}})).AssertUnprocessable().AssertInvalid("filters.limit")
	client.PostJSON(salesPage, refresh(map[string]any{"filters": map[string]any{}})).AssertUnprocessable().AssertInvalid("filters.limit")
	client.PostJSON(salesPage, apply(map[string]any{"reset": true})).AssertOK().
		AssertJSONPath("result", map[string]any{"filters": map[string]any{"limit": 3}})
}

func TestPageAndChartFiltersShowDefaultsThatFailValidationWithoutApplyingThem(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("sales").
		FiltersForm([]filament.Component{forms.NewSelect("region").Options([][2]string{{"north", "North"}}).Required(true)}).
		Content([]filament.Component{
			schemas.NewStat("Region", regionStat),
			schemas.NewChart("bar").Heading("Orders").
				Filters([][2]string{{"week", "Last week"}, {"month", "Last month"}}).
				FiltersForm([]filament.Component{forms.NewTextInput("limit").Integer().Required(true)}).
				Data(func(ctx *filament.Context) (map[string]any, error) {
					limit := ctx.ChartFilters()["limit"]
					if limit == nil {
						limit = "none"
					}
					label := fmt.Sprintf("%s:%v", ctx.ChartFilter(), limit)

					return map[string]any{"datasets": []map[string]any{{"label": label, "data": []int{1}}}}, nil
				}),
		})))

	response := client.Get(salesPage).AssertOK()
	assertJSONEqual(t, response.Prop[map[string]any]("page.filters.applied"), map[string]any{})
	assertJSONEqual(t, response.Prop[map[string]any]("page.filters.drafts"), map[string]any{"region": nil})
	assertJSONEqual(t, response.Prop[map[string]any]("page.schema.1.props.filtersForm.applied"), map[string]any{})
	response.AssertProp("page.schema.0.props.value", "all")

	client.PostJSON(salesPage, map[string]any{"component": "region::stat", "method": "filament:refresh", "pageFilters": map[string]any{}}).AssertOK().
		AssertJSONPath("result.props.value", "all")
	client.PostJSON(salesPage, map[string]any{"component": "filament:pageFilters", "method": "reset"}).AssertOK().
		AssertJSONPath("result", map[string]any{"filters": map[string]any{}, "drafts": map[string]any{"region": nil}})
	client.PostJSON(salesPage, map[string]any{"component": "orders::chart", "method": "applyFilters", "arguments": map[string]any{"filter": "month", "filters": map[string]any{}}}).AssertOK()
	client.PostJSON(salesPage, map[string]any{
		"component": "orders::chart.plot", "method": "filament:refresh",
		"chartFilters": map[string]any{"orders::chart": map[string]any{"filter": "month", "filters": map[string]any{}}},
	}).AssertOK().AssertJSONPath("result.props.data.datasets.0.label", "month:none")
}

func TestPageFiltersForgetStoredFiltersThatNoLongerPassValidation(t *testing.T) {
	regions := [][2]string{{"north", "North"}, {"south", "South"}}
	client := newFilteredSales(t, func(page *filament.Page) *filament.Page {
		return page.FiltersForm([]filament.Component{
			forms.NewSelect("region").Options(func(*filament.Context) ([]forms.SelectOption, error) {
				options := make([]forms.SelectOption, len(regions))
				for index, region := range regions {
					options[index] = forms.NewSelectOption(region[0], region[1])
				}

				return options, nil
			}).Default("north"),
		})
	})

	client.PostJSON(salesPage, applyPageFilters(map[string]any{"region": "south"})).AssertOK()
	regions = regions[:1]
	client.Get(salesPage).AssertOK().AssertProp("page.filters.applied", map[string]any{"region": "north"})
	regions = [][2]string{{"north", "North"}, {"south", "South"}}
	client.Get(salesPage).AssertOK().AssertProp("page.filters.applied", map[string]any{"region": "north"})
}

func TestPageFiltersShowHideAndBuildComponents(t *testing.T) {
	client := newFilteredSales(t, func(page *filament.Page) *filament.Page {
		return page.Content([]filament.Component{
			schemas.NewStat("South only", 1).Key("south").Visible(func(ctx *filament.Context) (bool, error) {
				region, err := regionStat(ctx)

				return region == "south", err
			}),
			schemas.NewSection("Regions").Key("regions").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				region, err := regionStat(ctx)

				return []filament.Component{schemas.NewText("Showing " + region)}, err
			}),
		})
	})

	client.Get(salesPage).AssertOK().
		AssertProp("page.schema.0.key", "south").
		AssertProp("page.schema.0.hidden", true).
		AssertProp("page.schema.0.pageState", []any{"pageFilters"}).
		AssertProp("page.schema.1.pageState", []any{"pageFilters"})

	refresh := func(component, region string) map[string]any {
		return map[string]any{"component": component, "method": "filament:refresh", "pageFilters": map[string]any{"region": region}}
	}
	client.PostJSON(salesPage, refresh("south", "south")).AssertOK().
		AssertJSONPath("result.props.value", "1").
		AssertJSONPath("result.pageState", []any{"pageFilters"})
	// A component the filters hide again stays in place, following them.
	client.PostJSON(salesPage, refresh("south", "north")).AssertOK().
		AssertExactJSON(map[string]any{"result": map[string]any{"type": "stat", "key": "south", "hidden": true, "props": map[string]any{}, "pageState": []any{"pageFilters"}}})
	client.PostJSON(salesPage, refresh("regions", "south")).AssertOK().
		AssertJSONPath("result.schema.0.props.content", "Showing south")
}

func TestPageFiltersReadByAncestorSchemaOrDisabledCallbacksDoNotRefreshAnIndependentlyHiddenChild(t *testing.T) {
	for _, dependency := range []string{"schema", "disabled"} {
		t.Run(dependency, func(t *testing.T) {
			client := newFilteredSales(t, func(page *filament.Page) *filament.Page {
				children := []filament.Component{
					schemas.NewStat("Hidden", 1).Key("hidden").Hidden(func(*filament.Context) (bool, error) { return true, nil }),
					schemas.NewStat("Visible", 2).Key("visible"),
				}
				parent := schemas.NewSection("Summary").Key("summary").Schema(children)
				if dependency == "schema" {
					parent.Schema(func(ctx *filament.Context) ([]filament.Component, error) {
						_, err := ctx.PageFilters()

						return children, err
					})
				} else {
					parent.Disabled(func(ctx *filament.Context) (bool, error) {
						_, err := ctx.PageFilters()

						return false, err
					})
				}

				return page.Content([]filament.Component{parent})
			})

			client.Get(salesPage).AssertOK().
				AssertProp("page.schema.0.pageState", []any{"pageFilters"}).
				AssertPropMissing("page.schema.0.schema.0.pageState").
				AssertPropMissing("page.schema.0.schema.1.pageState")
			for _, component := range []string{"summary.hidden", "summary.visible"} {
				client.PostJSON(salesPage, map[string]any{
					"component": component, "method": "filament:refresh", "pageFilters": map[string]any{"region": "south"},
				}).AssertNotFound()
			}
		})
	}
}

func TestPageFiltersReadByAncestorVisibilityRefreshHiddenChildrenAndTheirParentEvenInAChildFirstBatch(t *testing.T) {
	client := newFilteredSales(t, func(page *filament.Page) *filament.Page {
		return page.Content([]filament.Component{
			schemas.NewSection("Summary").Key("summary").Visible(func(ctx *filament.Context) (bool, error) {
				region, err := regionStat(ctx)

				return region == "south", err
			}).Schema([]filament.Component{schemas.NewStat("Total", 1).Key("total")}),
		})
	})

	client.Get(salesPage).AssertOK().
		AssertProp("page.schema.0.hidden", true).
		AssertProp("page.schema.0.pageState", []any{"pageFilters"})
	for _, component := range []string{"summary.total", "summary"} {
		client.PostJSON(salesPage, map[string]any{
			"component": component, "method": "filament:refresh", "pageFilters": map[string]any{"region": "north"},
		}).AssertOK().AssertJSONPath("result.key", component).
			AssertJSONPath("result.hidden", true).
			AssertJSONPath("result.pageState", []any{"pageFilters"})
	}
	client.PostJSON(salesPage, map[string]any{
		"component": "summary.total", "method": "filament:refresh", "pageFilters": map[string]any{"region": "north"},
		"arguments": map[string]any{"components": []string{"summary.total", "summary"}},
	}).AssertOK().
		AssertJSONPath("result.0.component", "summary.total").
		AssertJSONPath("result.0.status", 200).
		AssertJSONPath("result.0.result.hidden", true).
		AssertJSONPath("result.0.result.pageState", []any{"pageFilters"}).
		AssertJSONPath("result.1.component", "summary").
		AssertJSONPath("result.1.status", 200).
		AssertJSONPath("result.1.result.hidden", true).
		AssertJSONPath("result.1.result.pageState", []any{"pageFilters"})
}

func TestPageFiltersReadOnAPageWithoutAFiltersFormAreEmptyAndUntracked(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("sales").Content([]filament.Component{
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			filters, err := ctx.PageFilters()

			return fmt.Sprintf("Filters: %d", len(filters)), err
		}),
	})))

	client.Get(salesPage).AssertOK().
		AssertProp("page.schema.0.props.content", "Filters: 0").
		AssertPropMissing("page.schema.0.pageState")
}

func TestPageFiltersIsolateNestedValuesBetweenCallbacksIncludingCachedReads(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("sales").
		FiltersForm([]filament.Component{
			forms.NewTextInput("region.name").Default("north"),
			forms.NewSelect("regions").Multiple(true).Options([][2]string{{"north", "North"}, {"south", "South"}}).Default([]string{"north"}),
		}).Content([]filament.Component{
		schemas.NewSection("Summary").Key("summary").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			filters, err := ctx.PageFilters()
			if err != nil {
				return nil, err
			}
			filters["region"].(map[string]any)["name"] = "south"
			filters["regions"].([]any)[0] = "south"

			return []filament.Component{
				schemas.NewStat("Region", func(ctx *filament.Context) (string, error) {
					filters, err := ctx.PageFilters()
					if err != nil {
						return "", err
					}

					return fmt.Sprintf("%v:%v", filters["region"].(map[string]any)["name"], filters["regions"].([]any)[0]), nil
				}),
			}, nil
		}),
	})))

	client.Get(salesPage).AssertOK().AssertProp("page.schema.0.schema.0.props.value", "north:north")
	client.PostJSON(salesPage, map[string]any{
		"component": "summary", "method": "filament:refresh",
		"pageFilters": map[string]any{"region.name": "north", "regions": []string{"north"}},
	}).AssertOK().AssertJSONPath("result.schema.0.props.value", "north:north")
}

func TestChartCanRemoveAnInheritedDefaultFilterWithoutRemovingItsChoices(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*filament.Chart) *filament.Chart
		value     any
	}{
		{"fixed default", func(chart *filament.Chart) *filament.Chart { return chart.Filter("week").WithoutFilter() }, nil},
		{"callback default", func(chart *filament.Chart) *filament.Chart {
			return chart.Filter(func(*filament.Context) (string, error) { panic("removed default evaluated") }).WithoutFilter()
		}, nil},
		{"replacement default", func(chart *filament.Chart) *filament.Chart { return chart.WithoutFilter().Filter("month") }, "month"},
	} {
		t.Run(test.name, func(t *testing.T) {
			chart := test.configure(schemas.NewChart("bar").Heading("Orders").
				Filters([][2]string{{"week", "Last week"}, {"month", "Last month"}}).Filter("week").
				Data(func(ctx *filament.Context) (map[string]any, error) {
					return map[string]any{"datasets": []map[string]any{{"label": ctx.ChartFilter(), "data": []int{1}}}}, nil
				}))
			client := newPage(t, chart)
			client.Get(editPage).AssertOK().
				AssertProp("page.schema.0.props.filter.value", test.value).
				AssertProp("page.schema.0.props.filter.options", []any{
					map[string]any{"value": "week", "label": "Last week"},
					map[string]any{"value": "month", "label": "Last month"},
				})
			client.PostJSON(editPage, map[string]any{
				"component": "orders::chart.plot", "method": "filament:refresh",
				"chartFilters": map[string]any{"orders::chart": map[string]any{"filter": "month"}},
			}).AssertOK().AssertJSONPath("result.props.data.datasets.0.label", "month")
		})
	}
}
