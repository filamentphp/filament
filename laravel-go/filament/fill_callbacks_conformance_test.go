package filamentlaravel_test

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

func fillCallbacksConformancePage() *filamentlaravel.Page {
	items := filamentlaravel.NewForm("items").
		FillUsing(func(ctx *filamentlaravel.Context) (any, error) {
			return map[string]any{"rows": fillCallbackSource(ctx)}, nil
		}).
		SubmitUsing(rejectFilledRows).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("rows").RecordIdentity(true).
				FillUsing(func(*filamentlaravel.Context, any) (any, error) {
					return nil, errors.New("replaced callback ran")
				}).
				FillUsing(func(ctx *filamentlaravel.Context, value any) (any, error) {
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
				Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("name").FillUsing(func(ctx *filamentlaravel.Context, value any) (any, error) {
						if ctx.Get("/injected") != nil || value != json.Number("42") {
							return nil, fmt.Errorf("expected isolated raw child value, got %v in %v", value, ctx.State)
						}

						return 43, nil
					}),
					filamentlaravel.NewTextInput("removed").Default("Default"),
					filamentlaravel.NewRepeater("parts").RecordIdentity(true).
						FillUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
							actual, _ := json.Marshal(value)
							if string(actual) != `[{"_record":9,"name":"Nested"}]` {
								return nil, fmt.Errorf("expected raw nested items, got %s", actual)
							}

							return map[string]any{"child": map[string]any{"_record": 9, "name": "Changed"}}, nil
						}).
						Schema([]filamentlaravel.Component{
							filamentlaravel.NewTextInput("name").FillUsing(func(ctx *filamentlaravel.Context, value any) (any, error) {
								if ctx.String("../../name") != "43" {
									return nil, errors.New("expected scoped converted parent value")
								}

								return "filled:" + value.(string), nil
							}),
						}),
				}),
		})
	defaults := filamentlaravel.NewForm("defaults").SubmitUsing(rejectFilledRows).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{
				filamentlaravel.NewRepeater("parts").Disabled(true).SubmittedWhenDisabled(true).
					FillUsing(func(*filamentlaravel.Context, any) (any, error) {
						return []any{map[string]any{"name": "Server"}}, nil
					}).Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("name").Default("Unused").
						FillUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
							return "filled:" + value.(string), nil
						}),
				}),
			}),
		})

	restored := filamentlaravel.NewForm("restored").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"outer": []any{map[string]any{"name": "Ada"}}}, nil
		}).
		SubmitUsing(func(_ *filamentlaravel.Context, data map[string]any) error {
			outer, err := json.Marshal(data["outer"])
			if err != nil {
				return err
			}
			var invalid validation.Errors
			invalid.Add("outer", string(outer))

			return &web.InputError{Fields: invalid}
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("mode").Default("off"),
			filamentlaravel.NewRepeater("outer").Disabled(true).SubmittedWhenDisabled(true).
				Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("name"),
					filamentlaravel.NewSection("Details").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
						if ctx.String("/mode") != "on" {
							return nil, nil
						}

						return []filamentlaravel.Component{filamentlaravel.NewTextInput("t").Default("D").
							FillUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
								return "filled:" + value.(string), nil
							})}, nil
					}),
				}),
		})

	return filamentlaravel.NewPage("fill-callbacks").Schema([]filamentlaravel.Component{items, defaults, restored})
}

func fillCallbackSource(ctx *filamentlaravel.Context) any {
	item := map[string]any{"_record": 7, "name": "Original", "removed": "Original"}
	if ctx.Request().Header.Get("X-Fill-Source-Object") == "true" {
		return map[string]any{"original": item}
	}

	return []any{item}
}

func rejectFilledRows(_ *filamentlaravel.Context, values map[string]any) error {
	rows, err := json.Marshal(values["rows"])
	if err != nil {
		return err
	}
	var invalid validation.Errors
	invalid.Add("rows", string(rows))

	return &web.InputError{Fields: invalid}
}

func fillCallbackErrorsConformancePage() *filamentlaravel.Page {
	return filamentlaravel.NewPage("fill-callback-errors").Schema([]filamentlaravel.Component{
		filamentlaravel.NewForm("failing").Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("rows").FillUsing(func(*filamentlaravel.Context, any) (any, error) {
				return nil, errors.New("cannot fill items")
			}),
		}),
	})
}
