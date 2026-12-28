package forms

import (
	"cmp"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func (r *RichEditor) textColorAction() filament.Surface {
	return schemas.NewModal().Heading("Text color").Width(filament.WidthLarge).SubmitActionLabel("Apply").Lazy(true).
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			content, err := r.settings(ctx)
			if err != nil {
				return nil, err
			}
			options := make([][2]string, len(content.colors))
			for index, preset := range content.colors {
				options[index] = [2]string{preset.Name, cmp.Or(preset.Label, preset.Name)}
			}
			custom := NewTextInput("customColor").Placeholder("#0ea5e9").Trim(true).HexColor().Visible(false)
			if content.customColors {
				custom.Visible(filament.State("color").IsBlank())
			}

			return []filament.Component{NewForm("textColor").SubmitActionLabel("").
				FillUsing(func(ctx *filament.Context) (any, error) {
					color, _ := ctx.MountArguments()["color"].(string)
					if strings.TrimSpace(color) != "" {
						for _, option := range options {
							if option[0] == color {
								return map[string]any{"color": color}, nil
							}
						}
						if content.customColors {
							return map[string]any{"customColor": color}, nil
						}
					}

					return map[string]any{}, nil
				}).Schema([]filament.Component{
				NewSelect("color").Options(options).Native(false).Visible(len(options) > 0), custom,
			})}, nil
		}).ApplyUsing("textColor", func(_ *filament.Context, data map[string]any, _ any) (map[string]any, error) {
		color := data["color"]
		if color == nil {
			color = data["customColor"]
		}

		return map[string]any{"color": color}, nil
	})
}

var gridPresets = []struct {
	name, label         string
	columns, start, end int
}{
	{"two", "Two", 2, 0, 0}, {"three", "Three", 3, 0, 0}, {"four", "Four", 4, 0, 0}, {"five", "Five", 5, 0, 0},
	{"two_start_third", "Two (Start Third)", 2, 1, 2}, {"two_end_third", "Two (End Third)", 2, 2, 1},
	{"two_start_fourth", "Two (Start Fourth)", 2, 1, 3}, {"two_end_fourth", "Two (End Fourth)", 2, 3, 1},
}

func gridAction() filament.Surface {
	return schemas.NewModal().Heading("Grid").Width(filament.WidthLarge).SubmitActionLabel("Apply").Lazy(true).
		Schema(func(*filament.Context) ([]filament.Component, error) {
			twoColumns := filament.State("columns").Is(2)
			asymmetric := twoColumns.And(filament.State("isAsymmetric").IsTrue())
			options := make([][2]string, len(gridPresets))
			for index, preset := range gridPresets {
				options[index] = [2]string{preset.name, preset.label}
			}

			return []filament.Component{NewForm("grid").SubmitActionLabel("").Columns(2).Schema([]filament.Component{
				NewSelect("preset").Label("Preset").Placeholder("None").Submitted(false).Live(true).Options(options).
					AfterStateUpdated(func(ctx *filament.Context) error {
						for _, preset := range gridPresets {
							if ctx.String("preset") != preset.name {
								continue
							}
							ctx.Set("columns", preset.columns)
							ctx.Set("isAsymmetric", preset.start != 0)
							if preset.start == 0 {
								ctx.Set("startSpan", nil)
								ctx.Set("endSpan", nil)
							} else {
								ctx.Set("startSpan", preset.start)
								ctx.Set("endSpan", preset.end)
							}
							break
						}
						return nil
					}),
				NewSelect("fromBreakpoint").Label("From breakpoint").Default("lg").Options([][2]string{
					{"default", "All"}, {"sm", "Small"}, {"md", "Medium"}, {"lg", "Large"}, {"xl", "Extra large"}, {"2xl", "Two extra large"},
				}),
				NewToggle("isAsymmetric").Label("Two asymmetric columns").ColumnSpanFull().Visible(twoColumns),
				NewTextInput("columns").Integer().MinValue(2).MaxValue(12).Default("2").Hidden(asymmetric),
				NewTextInput("startSpan").Integer().MinValue(1).MaxValue(12).Visible(asymmetric),
				NewTextInput("endSpan").Integer().MinValue(1).MaxValue(12).Visible(asymmetric),
			})}, nil
		}).ApplyUsing("grid", func(_ *filament.Context, data map[string]any, _ any) (map[string]any, error) {
		breakpoint, _ := data["fromBreakpoint"].(string)
		var columns []int
		if data["isAsymmetric"] == true {
			columns = []int{richNumber(data["startSpan"], 1, 12, 1), richNumber(data["endSpan"], 1, 12, 1)}
		} else {
			columns = make([]int, richNumber(data["columns"], 2, 12, 2))
			for index := range columns {
				columns[index] = 1
			}
		}

		return map[string]any{"columns": columns, "fromBreakpoint": cmp.Or(breakpoint, "lg")}, nil
	})
}
