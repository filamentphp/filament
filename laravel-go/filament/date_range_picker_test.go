package filament_test

import (
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
)

func TestDateRangePickerAndDatePickerDefaultsAcceptExpressionsAndTypedAndGenericCallbacks(t *testing.T) {
	chosen := filament.State("plan").Is("sale")
	pair := map[string]string{"start": "2026-03-02", "end": "2026-03-05"}
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("plan").Default("sale"),
		forms.NewDateRangePicker("period").Default(filament.When(chosen, pair, map[string]string{})),
		forms.NewDateRangePicker("copy").Default(func(ctx *filament.Context) (any, error) { return ctx.Get("period"), nil }),
		forms.NewDatePicker("day").Default(func(ctx *filament.Context) (any, error) { return ctx.Get("period.start"), nil }),
		forms.NewDatePicker("last").Default(filament.When(chosen, date.Date{Year: 2026, Month: 3, Day: 5}, date.Date{})),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"plan": "sale", "period": pair, "copy": pair, "day": "2026-03-02", "last": "2026-03-05",
	})
}

func TestDateRangePickerFormatsBothDatesAndRunsFieldTransformsAroundStorageConversion(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewDateRangePicker("period").Native(true).Date(false).Time(true).
			Format("02/01/2006").DisplayFormat("2 January 2006").Locale("ar").Timezone("America/Los_Angeles").
			Default(func(*filament.Context) ([]string, error) { return []string{"28/02/2028", "29/02/2028"}, nil }).
			FillUsing(func(_ *filament.Context, value any) (map[string]any, error) {
				pair := value.([]string)

				return map[string]any{"start": pair[0], "end": pair[1]}, nil
			}).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			pair := value.(map[string]any)

			return []any{pair["start"], pair["end"]}, nil
		}),
	)))
	initial := map[string]any{"start": "2028-02-28", "end": "2028-02-29"}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.period", initial).
		AssertProp("page.schema.0.schema.0.props.displayText", "28 فبراير 2028 – 29 فبراير 2028").
		AssertProp("page.schema.0.schema.0.props.presets", []any{}).
		AssertProp("page.schema.0.schema.0.props.native", false).
		AssertProp("page.schema.0.schema.0.props.date", true).
		AssertProp("page.schema.0.schema.0.props.time", false)
	pair := map[string]any{"start": "2028-03-29", "end": "2028-04-01"}
	state := map[string]any{"period": pair}
	client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "afterStateUpdated", "updated": []string{"period"}, "old": map[string]any{"period": initial}, "state": state,
	}).AssertOK().AssertJSONMissingPath("state")
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.period", "method": "format", "arguments": map[string]any{"value": pair}, "state": state,
	}).AssertOK().AssertJSONPath("result", "29 مارس 2028 – 1 أبريل 2028")
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.period", "method": "format", "arguments": map[string]any{"value": map[string]string{"start": "2028-02-29", "end": "2028-02-30"}}, "state": state,
	}).AssertOK().AssertJSONPath("result", nil)
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, map[string]any{"period": []string{"29/03/2028", "01/04/2028"}})
}

func TestDateRangePickerResolvesOrderedPresetsAndDayLimitsFromCurrentState(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewDatePicker("day").Default(date.Date{Year: 2026, Month: time.May, Day: 2}),
		forms.NewDateRangePicker("all").Presets(true).MinDays(1).MaxDays(90),
		forms.NewDateRangePicker("period").Presets(true).Presets(func(*filament.Context) ([]forms.DateRangePreset, error) {
			return []forms.DateRangePreset{
				forms.DateRangePresetWeekToDate,
				forms.NewDateRangePreset("Sale", func(ctx *filament.Context) (string, error) { return ctx.String("day"), nil }, time.Date(2026, 5, 8, 0, 0, 0, 0, time.UTC)),
				forms.DateRangePresetYesterday,
			}, nil
		}).MinDays(func(*filament.Context) (int, error) { return 2, nil }).MaxDays(4).WithoutMaxDays().CloseOnDateSelection(false),
		forms.NewDateRangePicker("none").Presets(true).Presets(false),
	)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.presets", []any{"today", "yesterday", "weekToDate", "pastSevenDays", "pastThirtyDays", "monthToDate", "previousMonth", "yearToDate"}).
		AssertProp("page.schema.0.schema.2.props.presets", []any{"weekToDate", map[string]any{"label": "Sale", "start": "2026-05-02", "end": "2026-05-08"}, "yesterday"}).
		AssertProp("page.schema.0.schema.2.props.minDays", 2).
		AssertProp("page.schema.0.schema.2.props.maxDays", nil).
		AssertProp("page.schema.0.schema.2.props.closeOnDateSelection", false).
		AssertProp("page.schema.0.schema.3.props.presets", []any{})
}

func TestDateRangePickerDistinguishesAZeroDayLimitFromNoLimit(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewDateRangePicker("fixed").MaxDays(0),
		forms.NewDateRangePicker("dynamic").MaxDays(func(*filament.Context) (int, error) { return 0, nil }),
		forms.NewDateRangePicker("reset").MaxDays(0).WithoutMaxDays(),
	)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.maxDays", 0).
		AssertProp("page.schema.0.schema.1.props.maxDays", 0).
		AssertProp("page.schema.0.schema.2.props.maxDays", nil)
	period := map[string]string{"start": "2026-03-07", "end": "2026-03-07"}
	assertErrors(t, submit(client, map[string]any{"fixed": period, "dynamic": period, "reset": period}), "fixed", "dynamic")
	assertSubmitted(t, submit(client, map[string]any{"fixed": nil, "dynamic": nil, "reset": period}))
}

func TestDateRangePickerRejectsMalformedOptionalValuesAndCountsInclusiveDaysAcrossAClockChange(t *testing.T) {
	var submitted map[string]any
	client := newRawInputPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewDateRangePicker("period").MinDate("2026-03-07").MaxDate("2026-03-18").Timezone("America/New_York").
			DisabledDates([]string{"2026-03-12"}).MinDays(1).MaxDays(func(*filament.Context) (int, error) { return 3, nil }).
			ValidationMessages(map[string]string{"max": "At most :max days."}),
	)))
	for _, period := range []any{
		"", " ", false, 0,
		[]string{},
		"2026-03-07",
		[]string{"2026-03-07", "2026-03-08"},
		map[string]any{"start": "2026-03-07", "end": nil},
		map[string]any{"start": "2026-03-07", "end": "2026-03-08", "extra": "untrusted"},
		map[string]any{"start": "2026-03-07", "end": []string{"2026-03-08"}},
		map[string]any{"start": "2026-03-07", "end": "2026-03-08T00:00"},
		map[string]any{"start": "2026-03-07", "end": "2026-3-8"},
		map[string]any{"start": "2026-03-11", "end": "2026-03-12"},
		map[string]any{"start": "2026-03-12", "end": "2026-03-13"},
	} {
		assertErrors(t, submit(client, map[string]any{"period": period}), "period")
	}
	messages := assertErrors(t, submit(client, map[string]any{"period": map[string]string{"start": "2026-03-07", "end": "2026-03-10"}}), "period")
	assertJSONEqual(t, messages, map[string]any{"period": "At most 3 days."})
	for _, period := range []any{map[string]string{"start": "2026-03-07", "end": "2026-03-09"}, map[string]string{"start": "2026-03-18", "end": "2026-03-18"}, nil} {
		state := map[string]any{"period": period}
		assertSubmitted(t, submit(client, state))
		assertJSONEqual(t, submitted, state)
	}
}
