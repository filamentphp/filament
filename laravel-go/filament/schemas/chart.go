package schemas

import "github.com/filamentphp/filament-laravel-go"

// Chart displays Chart.js data in a page or form.
type Chart = filament.Chart

// NewChart returns a chart of the given type, such as "line" or "bar".
func NewChart[V string | func(ctx *filament.Context) (string, error)](chartType V) *Chart {
	return filament.NewChart(chartType)
}
