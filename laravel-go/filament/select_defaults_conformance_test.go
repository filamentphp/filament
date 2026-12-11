package filament_test

import (
	"errors"

	"github.com/filamentphp/filament-laravel-go"
)

func selectDefaultsConformancePage() *filament.Page {
	options := []filament.SelectOption{
		filament.NewSelectOption("a", "A"), filament.NewSelectOption("b", "B"),
	}
	form := recordingConformanceForm("form",
		filament.NewTextInput("mode").Default("multiple").Live(true),
		filament.NewSelect("fixed").Multiple(true).Options(options).
			Default(func(*filament.Context) ([]string, error) { return nil, errors.New("replaced default ran") }).
			Default([]string{"b", "a", "b"}).
			FillUsing(func(_ *filament.Context, value any) (any, error) {
				choices, ok := value.([]any)
				if !ok || len(choices) != 3 || choices[0] != "b" || choices[1] != "a" || choices[2] != "b" {
					return nil, errors.New("expected raw default choices")
				}

				return value, nil
			}),
		filament.NewSelect("derived").Multiple(true).Options(options).
			Default([]string{"b"}).
			Default(func(ctx *filament.Context) ([]string, error) {
				if ctx.String("mode") == "multiple" {
					return []string{"a", "b"}, nil
				}

				return []string{"b"}, nil
			}),
		filament.NewSelect("null").Multiple(true).Options(options).Default([]string{"b", "a"}),
		filament.NewSelect("empty").Multiple(true).Options(options).Default([]string{"b", "a"}),
		filament.NewSelect("filled").Multiple(true).Options(options).Default([]string{"b", "a"}),
		filament.NewSelect("mode_choice").Multiple(filament.State("mode").IsNot("single")).Options(options).Default([]string{"b", "a"}),
		filament.NewSelect("single").Options(options).Default(filament.When(filament.State("mode").Is("multiple"), []string{"b", "a"}, []string{"a"})),
		filament.NewSelect("scalar").Multiple(true).Options(options).Default("b"),
		filament.NewSelect("remote").Multiple(true).Default([]string{"2", "1"}).
			SearchOptionsUsing(func(*filament.Context, string) ([]filament.SelectOption, error) { return nil, nil }).
			ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
				var options []filament.SelectOption
				for _, value := range values {
					if value == "1" || value == "2" {
						options = append(options, filament.NewSelectOption(value, "Person "+value))
					}
				}

				return options, nil
			}),
		filament.NewRepeater("rows").Schema([]filament.Component{
			filament.NewTextInput("name").Default("b"),
			filament.NewSelect("tags").Multiple(true).Options(options).
				Default(func(ctx *filament.Context) ([]string, error) { return []string{ctx.String("name"), "a"}, nil }),
		}),
		filament.NewSection("Extra").Key("extra").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") != "extra" {
				return nil, nil
			}

			return []filament.Component{filament.NewSelect("introduced").Multiple(true).Options(options).
				Default(func(ctx *filament.Context) ([]string, error) {
					if ctx.String("single") == "a" {
						return []string{"a", "b"}, nil
					}

					return []string{"b"}, nil
				})}, nil
		}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"null": nil, "empty": []string{}, "filled": []string{"a"},
			"rows": []any{map[string]any{"tags": nil}, map[string]any{}, map[string]any{"tags": []string{}}},
		}, nil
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

	return filament.NewPage("select-defaults").Schema([]filament.Component{form, invalid})
}

func selectDefaultEdgesConformancePage() *filament.Page {
	identity := func(_ *filament.Context, value any) (any, error) { return value, nil }

	return filament.NewPage("select-default-edges").Schema([]filament.Component{
		filament.NewForm("conversion").FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"filled": []string{"", "b"}, "loaded_null": nil, "loaded_empty": []string{}}, nil
		}).Schema([]filament.Component{
			filament.NewSelect("plain").Default([]string{"", "b"}),
			filament.NewSelect("identity").Default([]string{"", "b"}).FillUsing(identity),
			filament.NewSelect("filled"),
			filament.NewSelect("implicit").Multiple(true).FillUsing(func(_ *filament.Context, value any) (any, error) {
				choices, ok := value.([]any)
				if !ok || len(choices) != 0 {
					return nil, errors.New("expected implicit empty choices")
				}

				return []string{"b"}, nil
			}),
			filament.NewSelect("loaded_null").Multiple(true).FillUsing(func(_ *filament.Context, value any) (any, error) {
				if value != nil {
					return nil, errors.New("expected raw null")
				}

				return value, nil
			}),
			filament.NewSelect("loaded_empty").Multiple(true).FillUsing(identity),
			filament.NewSelect("scalar_expression").Default(filament.When(filament.State("flag").IsTrue(), "b", "a")),
			filament.NewSelect("list_expression").Multiple(true).Default(filament.When(filament.State("flag").IsTrue(), []string{"b"}, []string{"a"})),
		}),
	})
}
