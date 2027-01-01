package forms

import (
	"cmp"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

const richEditorActions = "filament-forms::components.rich_editor.actions."

func richEditorModal(action string) *schemas.Modal {
	return schemas.NewModal().Heading(translated(richEditorActions + action + ".modal.heading")).
		Width(filament.WidthLarge).SubmitActionLabel(translated(richEditorActions + "apply.label")).Lazy(true)
}

func (r *RichEditor) attachFilesAction() filament.Surface {
	const formKey = richEditorActions + "attach_files.modal.form."

	return richEditorModal("attach_files").
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			resizable, err := r.resizableImages.Resolve(ctx)
			if err != nil {
				return nil, err
			}

			return []filament.Component{NewForm("attachFiles").SubmitActionLabel("").
				FillUsing(func(ctx *filament.Context) (any, error) {
					arguments := ctx.MountArguments()
					alt, _ := arguments["alt"].(string)
					state := map[string]any{"alt": alt}
					if width := richNumber(arguments["width"], 1, 10000, 0); width != 0 {
						state["width"] = width
					}

					return state, nil
				}).Schema([]filament.Component{
				NewTextInput("alt").Label(localization.Get(ctx, formKey+"alt.label")).MaxLength(1000).Autofocus(true),
				NewTextInput("width").Label(localization.Get(ctx, formKey+"width.label")).Integer().MinValue(1).MaxValue(10000).Visible(resizable),
			})}, nil
		}).ApplyUsing("attachFiles", func(_ *filament.Context, data map[string]any, _ any) (map[string]any, error) {
		return data, nil
	})
}

func (r *RichEditor) textColorAction() filament.Surface {
	const formKey = richEditorActions + "text_color.modal.form."

	return richEditorModal("text_color").
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			content, err := r.settings(ctx)
			if err != nil {
				return nil, err
			}
			options := make([]SelectOption, len(content.colors))
			for index, preset := range content.colors {
				label := cmp.Or(preset.Label, preset.Name)
				if defaultTextColor[preset] {
					label = localization.Get(ctx, formKey+"color.options."+preset.Name)
				}
				color := cmp.Or(preset.Color, preset.Name)
				options[index] = NewSelectOption(preset.Name, filament.HTMLString(
					`<span class="fi-fo-rich-editor-text-color-select-option"><span class="color" data-color="`+richEscape.Replace(preset.Name)+
						`" style="--color: `+richEscape.Replace(color)+`; --dark-color: `+richEscape.Replace(cmp.Or(preset.DarkColor, color))+
						`"></span><span>`+richEscape.Replace(label)+`</span></span>`,
				))
			}
			custom := NewColorPicker("customColor").Label(localization.Get(ctx, formKey+"custom_color.label")).Placeholder("#0ea5e9").Trim(true).HexColor().Visible(false)
			if content.customColors {
				custom.Visible(filament.State("color").IsBlank())
			}

			return []filament.Component{NewForm("textColor").SubmitActionLabel("").
				FillUsing(func(ctx *filament.Context) (any, error) {
					color, _ := ctx.MountArguments()["color"].(string)
					if strings.TrimSpace(color) != "" {
						for _, option := range options {
							if option.Value == color {
								return map[string]any{"color": color}, nil
							}
						}
						if content.customColors {
							return map[string]any{"customColor": color}, nil
						}
					}

					return map[string]any{}, nil
				}).Schema([]filament.Component{
				NewSelect("color").Label(localization.Get(ctx, formKey+"color.label")).Options(options).Native(false).Visible(len(options) > 0), custom,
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
	name                string
	columns, start, end int
}{
	{"two", 2, 0, 0},
	{"three", 3, 0, 0},
	{"four", 4, 0, 0},
	{"five", 5, 0, 0},
	{"two_start_third", 2, 1, 2},
	{"two_end_third", 2, 2, 1},
	{"two_start_fourth", 2, 1, 3},
	{"two_end_fourth", 2, 3, 1},
}

func gridAction() filament.Surface {
	const formKey = richEditorActions + "grid.modal.form."

	return richEditorModal("grid").
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			twoColumns := filament.State("columns").Is(2)
			asymmetric := twoColumns.And(filament.State("isAsymmetric").IsTrue())
			options := make([][2]string, len(gridPresets))
			for index, preset := range gridPresets {
				options[index] = [2]string{preset.name, localization.Get(ctx, formKey+"preset.options."+preset.name)}
			}
			breakpoints := make([][2]string, len(gridBreakpoints))
			for index, breakpoint := range gridBreakpoints {
				breakpoints[index] = [2]string{breakpoint, localization.Get(ctx, formKey+"from_breakpoint.options."+breakpoint)}
			}

			return []filament.Component{NewForm("grid").SubmitActionLabel("").Columns(2).Schema([]filament.Component{
				NewSelect("preset").Label(localization.Get(ctx, formKey+"preset.label")).Placeholder(localization.Get(ctx, formKey+"preset.placeholder")).
					Submitted(false).Live(true).Options(options).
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
				NewSelect("fromBreakpoint").Label(localization.Get(ctx, formKey+"from_breakpoint.label")).Default("lg").Options(breakpoints),
				NewToggle("isAsymmetric").Label(localization.Get(ctx, formKey+"is_asymmetric.label")).ColumnSpanFull().Visible(twoColumns),
				NewTextInput("columns").Label(localization.Get(ctx, formKey+"columns.label")).Integer().MinValue(2).MaxValue(12).Default("2").Hidden(asymmetric),
				NewTextInput("startSpan").Label(localization.Get(ctx, formKey+"start_span.label")).Integer().MinValue(1).MaxValue(12).Visible(asymmetric),
				NewTextInput("endSpan").Label(localization.Get(ctx, formKey+"end_span.label")).Integer().MinValue(1).MaxValue(12).Visible(asymmetric),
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
