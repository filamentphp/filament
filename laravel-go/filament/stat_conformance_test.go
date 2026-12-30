package filament_test

import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func statsConformancePage() *filament.Page {
	return filament.NewPage("stats").RegisterNavigation(false).Content([]filament.Component{
		schemas.NewSection("Analytics").Description("This month").Contained(false).Columns(3).Schema([]filament.Component{
			schemas.NewStat("Revenue", 0).Money("usd").Icon("heroicon-o-banknotes").
				Description("32k increase").DescriptionIcon("heroicon-m-arrow-trending-up").DescriptionIconPosition(filament.IconPositionBefore).
				Color(filament.ColorSuccess).Chart([]float64{7, 2, 10}).ExtraAttributes(map[string]string{"data-stat": "revenue"}),
			schemas.NewStat("Bounce rate", 21).Suffix("%").
				Chart([]schemas.StatChartPoint{{Label: "Mon", Value: new(3.0)}, {Label: "Tue"}, {Label: "Wed", Value: new(1.0)}}).
				ChartColor(filament.ColorDanger).URL("/admin/reports").OpenURLInNewTab(true),
			schemas.NewStat("Visits", nil),
			schemas.NewStat("Orders", func(*filament.Context) (any, error) { return 5, nil }).Numeric().Placeholder("None").
				LazyLoaded(true).Poll(10 * time.Second),
		}),
	})
}
