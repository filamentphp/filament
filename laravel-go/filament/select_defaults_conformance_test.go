package filament_test

import (
	"errors"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func selectDefaultsConformancePage() *filament.Page {
	options := []forms.SelectOption{
		forms.NewSelectOption("a", "A"), forms.NewSelectOption("b", "B"),
	}
	form := recordingConformanceForm("form",
		forms.NewSelect("fixed").Multiple(true).Options(options).
			Default(func(*filament.Context) ([]string, error) { return nil, errors.New("replaced default ran") }).
			Default([]string{"b", "a", "b"}).
			FillUsing(func(_ *filament.Context, value any) (any, error) {
				choices, ok := value.([]any)
				if !ok || !slices.Equal(choices, []any{"b", "a", "b"}) {
					return nil, errors.New("expected raw default choices")
				}

				return value, nil
			}),
		forms.NewSelect("single").Options(options).Default([]string{"b", "a"}),
		forms.NewSelect("derived").Multiple(true).Default([]string{"b"}).
			Default(func(ctx *filament.Context) ([]string, error) { return []string{"a", ctx.String("single")}, nil }).
			Searchable(true).
			Options(func(*filament.Context, *string) ([]forms.SelectOption, error) { return nil, nil }).
			GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) { return options, nil }),
	)

	fillEmptyList := func(_ *filament.Context, value any) (any, error) {
		if choices, ok := value.([]any); ok && len(choices) == 0 {
			return []string{"b"}, nil
		}

		return value, nil
	}
	fill := forms.NewForm("fill").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"null": nil, "empty": []string{}, "filled": []string{"a"},
			"rows": []any{map[string]any{"tags": nil}, map[string]any{}, map[string]any{"tags": []string{}}},
		}, nil
	}).Schema([]filament.Component{
		forms.NewSelect("implicit").Multiple(true).FillUsing(fillEmptyList),
		forms.NewSelect("null").Multiple(true).Default([]string{"b"}).FillUsing(fillEmptyList),
		forms.NewSelect("empty").Multiple(true).Default([]string{"b"}),
		forms.NewSelect("filled").Multiple(true).Default([]string{"b"}),
		forms.NewSelect("blank").Default([]string{"", "b"}),
		forms.NewSelect("scalar").Multiple(true).Default("b"),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("name").Default("b"),
			forms.NewSelect("tags").Multiple(true).Options(options).
				Default(func(ctx *filament.Context) ([]string, error) { return []string{ctx.String("name"), "a"}, nil }),
		}),
	})
	multiple := filament.State("mode").Is("multiple")
	reactive := forms.NewForm("reactive").Schema([]filament.Component{
		forms.NewTextInput("mode").Default("multiple").Live(true),
		forms.NewSelect("first").Options(options).Default(filament.When(multiple, "b", "a")),
		forms.NewSelect("choice").Options(options).Multiple(filament.State("mode").IsNot("single")).
			Default(filament.When(multiple, []string{"b", "a"}, []string{"b"})),
		schemas.NewSection("Extra").Key("extra").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") != "extra" {
				return nil, nil
			}

			return []filament.Component{forms.NewSelect("introduced").Multiple(true).Options(options).
				Default(func(ctx *filament.Context) ([]string, error) { return []string{ctx.String("first"), "b"}, nil })}, nil
		}),
	})
	invalid := forms.NewForm("invalid").Schema([]filament.Component{
		forms.NewSelect("disabled").Multiple(true).Default([]string{"blocked"}).
			Options([]forms.SelectOption{{Value: "blocked", Label: "Blocked", Disabled: true}}),
		forms.NewSelect("unknown").Multiple(true).
			Default(func(*filament.Context) ([]string, error) { return []string{"missing"}, nil }).Options(options),
		forms.NewSelect("remote").Multiple(true).Default([]string{"missing"}).
			Searchable(true).
			Options(func(*filament.Context, *string) ([]forms.SelectOption, error) { return nil, nil }).
			GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) { return nil, nil }),
	})

	return filament.NewPage("select-defaults").Content([]filament.Component{form, fill, reactive, invalid})
}
