package schemas

import "github.com/filamentphp/filament-laravel-go"

// Stat shows a labelled value, with an optional description and trend chart.
type Stat = filament.Stat

// StatChartPoint is a labelled point of a stat's trend chart. A nil Value
// marks a missing point.
type StatChartPoint = filament.StatChartPoint

// NewStat returns a stat with the given [Stat.Label] and [Stat.Value].
func NewStat[V string | filament.HTMLString | func(ctx *filament.Context) (string, error) | func(ctx *filament.Context) (filament.HTMLString, error)](label V, value any) *Stat {
	return filament.NewStat(label, value)
}
