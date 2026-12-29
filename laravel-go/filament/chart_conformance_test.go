package filament_test

import (
	"fmt"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func chartsConformancePage() *filament.Page {
	return filament.NewPage("charts").RegisterNavigation(false).Content([]filament.Component{
		schemas.NewChart("bar").Heading("Orders").Description("This quarter").Collapsible(true).
			Data(map[string]any{"labels": []string{"Jan", "Feb"}, "datasets": []map[string]any{
				{"label": "Paid", "data": []int{0, 17}},
				{"label": "Pending", "data": []any{3, nil}, "backgroundColor": "blue"},
			}}).
			Options(map[string]any{
				"plugins": map[string]any{"legend": map[string]any{"display": false}},
				"scales":  map[string]any{"y": map[string]any{"min": 0}},
			}).
			MaxHeight("18rem").Color(filament.ColorInfo).LazyLoaded(false).WithoutPolling(),
		schemas.NewChart("pie"),
		forms.NewForm("editor").Schema([]filament.Component{
			forms.NewTextInput("period").Default("month"),
			schemas.NewChart("line").Heading("Net sales").LazyLoaded(true).Poll(10 * time.Second).
				Data(func(ctx *filament.Context) (map[string]any, error) {
					if ctx.String("period") != "year" {
						return nil, nil
					}

					return map[string]any{"labels": []string{"Jan", "Feb"}, "datasets": []map[string]any{{"data": []int{3, 9}}}}, nil
				}).
				ChartAssistiveContent(func(_ *filament.Context, data map[string]any) (string, error) {
					return fmt.Sprintf("Sales rose to %d", data["datasets"].([]map[string]any)[0]["data"].([]int)[1]), nil
				}).
				EmptyState(schemas.NewEmptyState("No sales").Footer([]filament.Component{
					actions.NewAction("import").Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return "Imported", nil })),
				})),
		}),
	})
}
