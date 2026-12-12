package filament_test

import (
	"errors"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
)

func selectDefaultsConformancePage() *filament.Page {
	options := []filament.SelectOption{
		filament.NewSelectOption("a", "A"), filament.NewSelectOption("b", "B"),
	}
	form := recordingConformanceForm("form",
		filament.NewSelect("fixed").Multiple(true).Options(options).
			Default(func(*filament.Context) ([]string, error) { return nil, errors.New("replaced default ran") }).
			Default([]string{"b", "a", "b"}).
			FillUsing(func(_ *filament.Context, value any) (any, error) {
				choices, ok := value.([]any)
				if !ok || !slices.Equal(choices, []any{"b", "a", "b"}) {
					return nil, errors.New("expected raw default choices")
				}

				return value, nil
			}),
		filament.NewSelect("single").Options(options).Default([]string{"b", "a"}),
		filament.NewSelect("derived").Multiple(true).Default([]string{"b"}).
			Default(func(ctx *filament.Context) ([]string, error) { return []string{"a", ctx.String("single")}, nil }).
			SearchOptionsUsing(func(*filament.Context, string) ([]filament.SelectOption, error) { return nil, nil }).
			ResolveOptionsUsing(func(*filament.Context, []string) ([]filament.SelectOption, error) { return options, nil }),
	)

	fillEmptyList := func(_ *filament.Context, value any) (any, error) {
		if choices, ok := value.([]any); ok && len(choices) == 0 {
			return []string{"b"}, nil
		}

		return value, nil
	}
	fill := filament.NewForm("fill").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"null": nil, "empty": []string{}, "filled": []string{"a"},
			"rows": []any{map[string]any{"tags": nil}, map[string]any{}, map[string]any{"tags": []string{}}},
		}, nil
	}).Schema([]filament.Component{
		filament.NewSelect("implicit").Multiple(true).FillUsing(fillEmptyList),
		filament.NewSelect("null").Multiple(true).Default([]string{"b"}).FillUsing(fillEmptyList),
		filament.NewSelect("empty").Multiple(true).Default([]string{"b"}),
		filament.NewSelect("filled").Multiple(true).Default([]string{"b"}),
		filament.NewSelect("blank").Default([]string{"", "b"}),
		filament.NewSelect("scalar").Multiple(true).Default("b"),
		filament.NewRepeater("rows").Schema([]filament.Component{
			filament.NewTextInput("name").Default("b"),
			filament.NewSelect("tags").Multiple(true).Options(options).
				Default(func(ctx *filament.Context) ([]string, error) { return []string{ctx.String("name"), "a"}, nil }),
		}),
	})
	multiple := filament.State("mode").Is("multiple")
	reactive := filament.NewForm("reactive").Schema([]filament.Component{
		filament.NewTextInput("mode").Default("multiple").Live(true),
		filament.NewSelect("first").Options(options).Default(filament.When(multiple, "b", "a")),
		filament.NewSelect("choice").Options(options).Multiple(filament.State("mode").IsNot("single")).
			Default(filament.When(multiple, []string{"b", "a"}, []string{"b"})),
		filament.NewSection("Extra").Key("extra").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") != "extra" {
				return nil, nil
			}

			return []filament.Component{filament.NewSelect("introduced").Multiple(true).Options(options).
				Default(func(ctx *filament.Context) ([]string, error) { return []string{ctx.String("first"), "b"}, nil })}, nil
		}),
	})
	invalid := filament.NewForm("invalid").Schema([]filament.Component{
		filament.NewSelect("disabled").Multiple(true).Default([]string{"blocked"}).
			Options([]filament.SelectOption{{Value: "blocked", Label: "Blocked", Disabled: true}}),
		filament.NewSelect("unknown").Multiple(true).
			Default(func(*filament.Context) ([]string, error) { return []string{"missing"}, nil }).Options(options),
		filament.NewSelect("remote").Multiple(true).Default([]string{"missing"}).
			SearchOptionsUsing(func(*filament.Context, string) ([]filament.SelectOption, error) { return nil, nil }).
			ResolveOptionsUsing(func(*filament.Context, []string) ([]filament.SelectOption, error) { return nil, nil }),
	})

	return filament.NewPage("select-defaults").Schema([]filament.Component{form, fill, reactive, invalid})
}
