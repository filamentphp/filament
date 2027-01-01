package filament_test

import (
	"errors"
	"fmt"
	"strings"
	"testing"
	"time"

	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/numeric"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestStatShowsZeroAndOtherFilledValuesAndATranslatedPlaceholderForBlankOnes(t *testing.T) {
	response := newArabicStatsPage(t,
		schemas.NewStat("Zero", 0),
		schemas.NewStat("Zero text", "0"),
		schemas.NewStat("False", false),
		schemas.NewStat("Null", nil),
		schemas.NewStat("Empty", ""),
		schemas.NewStat("Whitespace", "   ").Placeholder("Unknown"),
		schemas.NewStat("Average", (*float64)(nil)),
		schemas.NewStat("Rating", new(2.5)),
		schemas.NewStat("Count", func(*filament.Context) (int, error) { return 0, nil }),
		schemas.NewStat("Minimum", func(*filament.Context) (*float64, error) { return nil, nil }),
	).Get(editPage).AssertOK()

	for index, want := range []any{"0", "0", "false", nil, nil, nil, nil, "2.5", "0", nil} {
		response.AssertProp(fmt.Sprintf("page.schema.%d.props.value", index), want)
	}
	response.AssertProp("page.schema.3.props.placeholder", "لا توجد بيانات").
		AssertProp("page.schema.5.props.placeholder", "Unknown")
}

func TestStatFormatsAValueWithTheLastOfNumericMoneyAndFormatStateUsingKeepingItsUnit(t *testing.T) {
	stat := func() *schemas.Stat { return schemas.NewStat("Revenue", 1234.5).Suffix(" net") }
	response := newPage(t,
		stat().Money("eur").Numeric().NumericDecimalPlaces(1),
		stat().Value(123456).Numeric().Money("eur").MoneyDivideBy(100),
		stat().Money("eur").FormatStateUsing(func(_ *filament.Context, state any) (string, error) {
			return fmt.Sprintf("~%v", state), nil
		}),
		schemas.NewStat("Refunds", 0).Money("gbp").Prefix("-"),
		schemas.NewStat("Notes", filament.HTMLString("<em>Paused</em>")).Suffix(" ").
			FormatStateUsing(func(*filament.Context, any) (string, error) { return "five", nil }),
		schemas.NewStat("Sales", numeric.MustParse("1234.50")).Money("usd"),
		schemas.NewStat("Average sale", new(numeric.MustParse("1234.5"))).Money("eur"),
		schemas.NewStat("Hidden", 5).FormatStateUsing(func(*filament.Context, any) (string, error) { return " ", nil }),
	).Get(editPage).AssertOK()

	for index, want := range [][3]any{
		{nil, "1,234.5", " net"},
		{nil, "€1,234.56", " net"},
		{nil, "~1234.5", " net"},
		{"-", "£0.00", nil},
	} {
		response.AssertProp(fmt.Sprintf("page.schema.%d.props.prefix", index), want[0]).
			AssertProp(fmt.Sprintf("page.schema.%d.props.value", index), want[1]).
			AssertProp(fmt.Sprintf("page.schema.%d.props.suffix", index), want[2])
	}
	response.AssertProp("page.schema.4.props.value.plain", "Paused").AssertProp("page.schema.4.props.suffix", nil).
		AssertProp("page.schema.5.props.value", "$1,234.50").
		AssertProp("page.schema.6.props.value", "€1,234.50").
		AssertProp("page.schema.7.props.value", nil).AssertProp("page.schema.7.props.placeholder", "No data")
}

func TestStatSendsRoundedDigitsForTheBrowserToLocalizeOnlyWhenALocaleApplies(t *testing.T) {
	response := newPage(t,
		schemas.NewStat("Revenue", 123450).Money("eur").MoneyDivideBy(100).MoneyLocale("de-DE").Suffix(" net"),
		schemas.NewStat("Orders", "1234.565").Numeric().NumericDecimalPlaces(2).
			NumericLocale(func(*filament.Context) (string, error) { return "en-IN", nil }),
		schemas.NewStat("Visits", 1234.5).Numeric().NumericLocale("de-DE").WithoutNumericLocale(),
		schemas.NewStat("Refunds", 0).Money("gbp").MoneyLocale("fr-FR").WithoutMoneyLocale(),
		schemas.NewStat("Weight", 1234.5).Numeric().NumericLocale("de-DE").NumericDecimalSeparator(","),
		schemas.NewStat("Notes", "n/a").Numeric().NumericLocale("de-DE"),
		schemas.NewStat("Blank", nil).Money("eur").MoneyLocale("de-DE"),
		schemas.NewStat("Custom", 5).MoneyLocale("de-DE").Money("eur").
			FormatStateUsing(func(*filament.Context, any) (string, error) { return "five", nil }),
	).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.value", "1234.50").AssertProp("page.schema.0.props.numberLocale", "de-DE").
		AssertProp("page.schema.0.props.currency", "EUR").AssertProp("page.schema.0.props.suffix", " net").
		AssertProp("page.schema.1.props.value", "1234.56").AssertProp("page.schema.1.props.numberLocale", "en-IN").
		AssertPropMissing("page.schema.1.props.currency")

	for index, value := range map[int]any{2: "1,234.5", 3: "£0.00", 4: "1,234,5", 5: "n/a", 6: nil, 7: "five"} {
		response.AssertProp(fmt.Sprintf("page.schema.%d.props.value", index), value).
			AssertPropMissing(fmt.Sprintf("page.schema.%d.props.numberLocale", index)).
			AssertPropMissing(fmt.Sprintf("page.schema.%d.props.currency", index))
	}
}

func TestStatDescribesATrendOnlyWhenTheDeveloperGivesNoDescription(t *testing.T) {
	newArabicStatsPage(t,
		schemas.NewStat("Up", 1).Chart([]*float64{new(2.0), nil, new(5.0)}),
		schemas.NewStat("Flat", 1).Chart([]int{4, 1, 4}),
		schemas.NewStat("Single", 1).Chart([]*float64{nil, new(4.0)}),
		schemas.NewStat("Described", 1).Chart([]float64{5, 2}).Description("Fewer returns"),
		schemas.NewStat("Down", 1).Chart([]schemas.StatChartPoint{{Label: "Mon", Value: new(3.0)}, {Label: "Tue"}, {Label: "Wed", Value: new(1.5)}}),
	).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.description", "ارتفاع إجمالي").
		AssertProp("page.schema.0.props.chart", map[string]any{"values": []any{2, nil, 5}, "labels": nil}).
		AssertProp("page.schema.1.props.description", "لا تغيير إجمالي").
		AssertProp("page.schema.1.props.chart.values", []any{4, 1, 4}).
		AssertProp("page.schema.2.props.description", nil).
		AssertProp("page.schema.3.props.description", "Fewer returns").
		AssertProp("page.schema.4.props.description", "انخفاض إجمالي").
		AssertProp("page.schema.4.props.chart", map[string]any{"values": []any{3, nil, 1.5}, "labels": []any{"Mon", "Tue", "Wed"}})
}

func TestStatReadsItsValueAndTrendOnEachLoadAndRefreshAndStopsWhenHidden(t *testing.T) {
	visible, reads := true, 0
	client := newPage(t, schemas.NewStat("Orders", func(*filament.Context) (any, error) {
		reads++

		return reads, nil
	}).
		Chart(func(*filament.Context) ([]float64, error) { return []float64{float64(reads), float64(reads * 2)}, nil }).
		Color(func(*filament.Context) (filament.Color, error) {
			if reads > 1 {
				return filament.ColorDanger, nil
			}

			return filament.ColorSuccess, nil
		}).
		Visible(func(*filament.Context) (bool, error) { return visible, nil }).
		LazyLoaded(true).
		Poll(5*time.Second))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.key", "orders::stat").
		AssertProp("page.schema.0.lazyLoaded.target", "component")
	if reads != 0 {
		t.Fatalf("got %d reads before loading, want 0", reads)
	}

	client.PostJSON(editPage, call("orders::stat", "filament:load", nil, nil)).AssertOK().
		AssertJSONPath("result.props.value", "1").
		AssertJSONPath("result.props.chart.values", []any{1, 2}).
		AssertJSONPath("result.props.chartColor", "success")
	refresh := call("orders::stat", "filament:refresh", nil, nil)
	client.PostJSON(editPage, refresh).AssertOK().
		AssertJSONPath("result.props.value", "2").
		AssertJSONPath("result.props.chartColor", "danger")

	visible = false
	client.PostJSON(editPage, refresh).AssertNotFound()
	if reads != 2 {
		t.Fatalf("got %d reads, want 2", reads)
	}
}

func TestStatSettersReplaceEarlierCallsAndRestoreDefaults(t *testing.T) {
	unused := func(*filament.Context) (string, error) { panic("replaced setting evaluated") }
	unusedFormat := func(*filament.Context, any) (string, error) { panic("replaced format evaluated") }
	unusedChart := func(*filament.Context) ([]float64, error) { panic("replaced setting evaluated") }
	values := []float64{1, 2}
	revenue := schemas.NewStat("Revenue", 5).Money("eur").FormatStateUsing(unusedFormat).WithoutFormatStateUsing().
		Chart(values).Color(filament.ColorWarning).ChartColor(filament.ColorGray)
	values[0] = 10

	newPage(t,
		schemas.NewStat(unused, nil).Label("Visits").Value(func(*filament.Context) (any, error) { return nil, nil }).
			Placeholder(unused).WithoutPlaceholder().Description(unused).WithoutDescription().
			Icon(unused).WithoutIcon().DescriptionIcon(unused).WithoutDescriptionIcon().URL(unused).WithoutURL().
			Chart(unusedChart).WithoutChart().Color(filament.ColorDanger).DescriptionColor(filament.ColorInfo),
		revenue,
	).Get(editPage).AssertOK().
		AssertProp("page.schema.0.key", "visits::stat").
		AssertProp("page.schema.0.props.label", "Visits").AssertProp("page.schema.0.props.value", nil).
		AssertProp("page.schema.0.props.placeholder", "No data").AssertProp("page.schema.0.props.description", nil).
		AssertProp("page.schema.0.props.descriptionIcon", nil).AssertProp("page.schema.0.props.descriptionIconPosition", "after").
		AssertProp("page.schema.0.props.url", nil).AssertProp("page.schema.0.props.chart", nil).
		AssertPropMissing("page.schema.0.props.color").AssertPropMissing("page.schema.0.props.icon").
		AssertProp("page.schema.0.props.descriptionColor", "info").AssertProp("page.schema.0.props.chartColor", "danger").
		AssertProp("page.schema.1.props.value", "5").AssertProp("page.schema.1.props.chart.values", []any{1, 2}).
		AssertProp("page.schema.1.props.descriptionColor", "warning").AssertProp("page.schema.1.props.chartColor", "gray")
}

func TestStatRequiresAStableKeyWithoutEvaluatingItsLabel(t *testing.T) {
	label := func(*filament.Context) (string, error) { panic("evaluated a dynamic label") }
	for _, component := range []filament.Component{
		schemas.NewStat(label, 1).Realtime(true),
		schemas.NewStat(filament.HTMLString("Orders"), 1).Poll(time.Minute),
		schemas.NewStat("", 1).Poll(time.Minute),
	} {
		page := filament.NewPage("edit").Content(filament.NewSchema(component))
		if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), "a stat needs Key() or a fixed label") {
			t.Errorf("got %v, want a startup error for the missing key", err)
		}
	}

	newPage(t, schemas.NewStat("Orders", func(*filament.Context) (any, error) { return 0, errors.New("orders are unavailable") })).
		Get(editPage).AssertInternalServerError()
}

func TestStatRejectsUnsupportedValuesWhenTheyAreSet(t *testing.T) {
	defer func() {
		if recovered := fmt.Sprint(recover()); !strings.Contains(recovered, "a stat value must be") {
			t.Fatalf("got %q, want a panic for the unsupported value", recovered)
		}
	}()
	schemas.NewStat("Orders", func(*filament.Context) (struct{}, error) { return struct{}{}, nil })
}

// newArabicStatsPage works like newPage, for requests in Arabic.
func newArabicStatsPage(t *testing.T, components ...filament.Component) *laraveltest.Client {
	t.Helper()
	arabic := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), "ar")))
	})

	return newClient(t, filament.NewPanel("admin").Middleware(arabic).Pages(filament.NewPage("edit").Content(components)))
}
