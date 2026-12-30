package forms

import (
	"errors"
	"fmt"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/date"
)

// DateRangePicker edits an inclusive pair of dates as a single form value.
type DateRangePicker struct{ picker[*DateRangePicker] }

var _ filament.Field = (*DateRangePicker)(nil)

type dateRangeSettings struct {
	presets          filament.Prop[[]DateRangePreset]
	minDays, maxDays *filament.Prop[int]
}

// NewDateRangePicker returns a custom calendar that closes after the second selection.
func NewDateRangePicker(name string) *DateRangePicker {
	field := &DateRangePicker{}
	field.init(field, name, "date-range-picker")
	field.Native(false).Time(false).CloseOnDateSelection(true)
	field.dateOnly = true
	field.period = &dateRangeSettings{}
	fields.DescribeInputUsing(field, func(bool) map[string]any {
		day := map[string]any{"type": "string", "format": "date"}

		return map[string]any{
			"type": "object", "properties": map[string]any{"start": day, "end": day},
			"required": []string{"start", "end"}, "additionalProperties": false,
		}
	}, nil, nil)

	return field
}

// NewDateRangePickerFromAttribute uses the attribute's name, label, rules and access.
func NewDateRangePickerFromAttribute(attributeCase filament.HasAttribute) *DateRangePicker {
	return filament.FromAttribute(attributeCase, NewDateRangePicker)
}

// Default sets the initial start and end in the storage format, before FillUsing.
func (p *DateRangePicker) Default[V map[string]string | map[string]any | []string | dynamicPickerDefault[map[string]string] | dynamicPickerDefault[map[string]any] | dynamicPickerDefault[[]string] | dynamicPickerDefault[any]](value V) *DateRangePicker {
	switch value := any(value).(type) {
	case func(*filament.Context) (map[string]string, error):
		return p.FieldBase.Default(pickerCallback(value))
	case func(*filament.Context) (map[string]any, error):
		return p.FieldBase.Default(pickerCallback(value))
	case func(*filament.Context) ([]string, error):
		return p.FieldBase.Default(pickerCallback(value))
	default:
		return p.FieldBase.Default(value)
	}
}

// Presets replaces the shortcuts in order. Pass true for all eight or false for none.
func (p *DateRangePicker) Presets[V pickerFlag | []DateRangePreset | func(*filament.Context) ([]DateRangePreset, error)](presets V) *DateRangePicker {
	switch presets := any(presets).(type) {
	case bool:
		p.period.presets = filament.NewProp[[]DateRangePreset](builtInPresets(presets))
	case func(*filament.Context) (bool, error):
		p.period.presets = filament.NewProp[[]DateRangePreset](func(ctx *filament.Context) ([]DateRangePreset, error) {
			show, err := presets(ctx)

			return builtInPresets(show), err
		})
	default:
		p.period.presets = filament.NewProp[[]DateRangePreset](presets)
	}

	return p
}

// MinDays requires at least this many calendar days, including both endpoints.
func (p *DateRangePicker) MinDays[V pickerNumber](days V) *DateRangePicker {
	p.period.minDays = new(filament.NewProp[int](days))

	return p
}

// WithoutMinDays removes the minimum length.
func (p *DateRangePicker) WithoutMinDays() *DateRangePicker {
	p.period.minDays = nil

	return p
}

// MaxDays allows at most this many calendar days, including both endpoints.
func (p *DateRangePicker) MaxDays[V pickerNumber](days V) *DateRangePicker {
	p.period.maxDays = new(filament.NewProp[int](days))

	return p
}

// WithoutMaxDays removes the maximum length.
func (p *DateRangePicker) WithoutMaxDays() *DateRangePicker {
	p.period.maxDays = nil

	return p
}

// DateRangePreset is a relative shortcut or a labeled pair from NewDateRangePreset.
type DateRangePreset interface{ dateRangePreset() }

type relativePreset string

// Relative presets are calculated in the browser on the user's calendar.
const (
	DateRangePresetToday          relativePreset = "today"
	DateRangePresetYesterday      relativePreset = "yesterday"
	DateRangePresetWeekToDate     relativePreset = "weekToDate"
	DateRangePresetPastSevenDays  relativePreset = "pastSevenDays"
	DateRangePresetPastThirtyDays relativePreset = "pastThirtyDays"
	DateRangePresetMonthToDate    relativePreset = "monthToDate"
	DateRangePresetPreviousMonth  relativePreset = "previousMonth"
	DateRangePresetYearToDate     relativePreset = "yearToDate"
)

type customPreset struct {
	label      string
	start, end filament.Prop[string]
}

func (relativePreset) dateRangePreset() {}
func (customPreset) dateRangePreset()   {}

// NewDateRangePreset creates a shortcut with ISO dates or calendar dates in the supplied locations.
func NewDateRangePreset[Start, End pickerDate](label string, start Start, end End) DateRangePreset {
	return customPreset{label: label, start: pickerDateProp(start, time.DateOnly), end: pickerDateProp(end, time.DateOnly)}
}

func builtInPresets(show bool) []DateRangePreset {
	if !show {
		return nil
	}

	return []DateRangePreset{
		DateRangePresetToday, DateRangePresetYesterday, DateRangePresetWeekToDate,
		DateRangePresetPastSevenDays, DateRangePresetPastThirtyDays, DateRangePresetMonthToDate,
		DateRangePresetPreviousMonth, DateRangePresetYearToDate,
	}
}

func (r *dateRangeSettings) addProps(ctx *filament.Context, props map[string]any) error {
	presets, err := r.presets.Resolve(ctx)
	if err != nil {
		return err
	}
	props["minDays"], props["maxDays"] = nil, nil
	if r.minDays != nil {
		props["minDays"] = *r.minDays
	}
	if r.maxDays != nil {
		props["maxDays"] = *r.maxDays
	}
	props["presets"], err = resolvePresets(ctx, presets)

	return err
}

func resolvePresets(ctx *filament.Context, presets []DateRangePreset) ([]any, error) {
	options := make([]any, 0, len(presets))
	for _, preset := range presets {
		switch preset := preset.(type) {
		case relativePreset:
			options = append(options, string(preset))
		case customPreset:
			if strings.TrimSpace(preset.label) == "" {
				return nil, errors.New("filament: a custom date range preset needs a label")
			}
			start, fixedStart := preset.start.Value()
			end, fixedEnd := preset.end.Value()
			if !fixedStart || !fixedEnd {
				if ctx == nil {
					continue
				}
				var err error
				start, err = preset.start.Resolve(ctx)
				if err != nil {
					return nil, err
				}
				end, err = preset.end.Resolve(ctx)
				if err != nil {
					return nil, err
				}
			}
			first, startErr := date.Parse(start)
			last, endErr := date.Parse(end)
			if startErr != nil || endErr != nil || first.Year < 1 || last.Year < 1 || start > end {
				return nil, fmt.Errorf("filament: the %q preset needs valid dates in chronological order", preset.label)
			}
			options = append(options, map[string]string{"label": preset.label, "start": start, "end": end})
		default:
			return nil, errors.New("filament: a date range preset must not be nil")
		}
	}

	return options, nil
}
