package filament_test

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

func fillCallbacksConformancePage() *filament.Page {
	items := filament.NewForm("items").
		FillUsing(func(ctx *filament.Context) (any, error) {
			return map[string]any{"rows": fillCallbackSource(ctx)}, nil
		}).
		SubmitUsing(rejectFilledRows).
		Schema([]filament.Component{
			filament.NewRepeater("rows").RecordIdentity(true).
				FillUsing(func(*filament.Context, any) (any, error) {
					return nil, errors.New("replaced callback ran")
				}).
				FillUsing(func(ctx *filament.Context, value any) (any, error) {
					actual, _ := json.Marshal(value)
					expected, _ := json.Marshal(fillCallbackSource(ctx))
					if !bytes.Equal(actual, expected) {
						return nil, fmt.Errorf("expected raw items %s, got %s", expected, actual)
					}
					ctx.Set("injected", true)

					return map[string]any{"kept": map[string]any{
						"_record": 7, "name": 42,
						"parts": []any{map[string]any{"_record": 9, "name": "Nested"}},
					}}, nil
				}).
				Schema([]filament.Component{
					filament.NewTextInput("name").FillUsing(func(ctx *filament.Context, value any) (any, error) {
						if ctx.Get("/injected") != nil || value != json.Number("42") {
							return nil, fmt.Errorf("expected isolated raw child value, got %v in %v", value, ctx.State)
						}

						return 43, nil
					}),
					filament.NewTextInput("removed").Default("Default"),
					filament.NewRepeater("parts").RecordIdentity(true).
						FillUsing(func(_ *filament.Context, value any) (any, error) {
							actual, _ := json.Marshal(value)
							if string(actual) != `[{"_record":9,"name":"Nested"}]` {
								return nil, fmt.Errorf("expected raw nested items, got %s", actual)
							}

							return map[string]any{"child": map[string]any{"_record": 9, "name": "Changed"}}, nil
						}).
						Schema([]filament.Component{
							filament.NewTextInput("name").FillUsing(func(ctx *filament.Context, value any) (any, error) {
								if ctx.String("../../name") != "43" {
									return nil, errors.New("expected scoped converted parent value")
								}

								return "filled:" + value.(string), nil
							}),
						}),
				}),
		})
	defaults := filament.NewForm("defaults").SubmitUsing(rejectFilledRows).
		Schema([]filament.Component{
			filament.NewRepeater("rows").Schema([]filament.Component{
				filament.NewRepeater("parts").Disabled(true).SubmittedWhenDisabled(true).
					FillUsing(func(*filament.Context, any) (any, error) {
						return []any{map[string]any{"name": "Server"}}, nil
					}).Schema([]filament.Component{
					filament.NewTextInput("name").Default("Unused").
						FillUsing(func(_ *filament.Context, value any) (any, error) {
							return "filled:" + value.(string), nil
						}),
				}),
			}),
		})

	restored := filament.NewForm("restored").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"outer": []any{map[string]any{"name": "Ada"}}}, nil
		}).
		SubmitUsing(func(_ *filament.Context, data map[string]any) error {
			outer, err := json.Marshal(data["outer"])
			if err != nil {
				return err
			}
			var invalid validation.Errors
			invalid.Add("outer", string(outer))

			return &web.InputError{Fields: invalid}
		}).
		Schema([]filament.Component{
			filament.NewTextInput("mode").Default("off"),
			filament.NewRepeater("outer").Disabled(true).SubmittedWhenDisabled(true).
				Schema([]filament.Component{
					filament.NewTextInput("name"),
					filament.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
						if ctx.String("/mode") != "on" {
							return nil, nil
						}

						return []filament.Component{filament.NewTextInput("t").Default("D").
							FillUsing(func(_ *filament.Context, value any) (any, error) {
								return "filled:" + value.(string), nil
							})}, nil
					}),
				}),
		})

	return filament.NewPage("fill-callbacks").Schema([]filament.Component{items, defaults, restored})
}

func fillCallbackSource(ctx *filament.Context) any {
	item := map[string]any{"_record": 7, "name": "Original", "removed": "Original"}
	if ctx.Request().Header.Get("X-Fill-Source-Object") == "true" {
		return map[string]any{"original": item}
	}

	return []any{item}
}

func rejectFilledRows(_ *filament.Context, values map[string]any) error {
	rows, err := json.Marshal(values["rows"])
	if err != nil {
		return err
	}
	var invalid validation.Errors
	invalid.Add("rows", string(rows))

	return &web.InputError{Fields: invalid}
}

func fillCallbackErrorsConformancePage() *filament.Page {
	return filament.NewPage("fill-callback-errors").Schema([]filament.Component{
		filament.NewForm("failing").Schema([]filament.Component{
			filament.NewRepeater("rows").FillUsing(func(*filament.Context, any) (any, error) {
				return nil, errors.New("cannot fill items")
			}),
		}),
	})
}
