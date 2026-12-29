package filament_test

import (
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
	"go.laravel.com/lang"
	"go.laravel.com/web"
)

func TestDatePickerUsesTheStorageCalendarForModelTimestampsAndPartialDates(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewDatePicker("birthday").Native(false).Timezone("Asia/Tokyo").Format("01-02").DefaultFocusedDate("02-29"),
		forms.NewDatePicker("day").Timezone("Asia/Tokyo").Format(time.RFC3339).Default("2025-01-01T00:30:00+02:00"),
	)))
	client.TravelTo(time.Date(2024, 12, 31, 23, 30, 0, 0, time.UTC))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"birthday": nil, "day": "2024-12-31"}).
		AssertProp("page.schema.0.schema.0.props.defaultFocusedDate", "2024-02-29")
	assertSubmitted(t, submit(client, map[string]any{"birthday": "2024-02-29", "day": "2024-12-31"}))
	assertJSONEqual(t, submitted, map[string]any{"birthday": "02-29", "day": "2024-12-31T00:00:00Z"})
}

func TestDateTimePickerProjectsLocalPartsAfterALiveChangeButConvertsStoredTimestamps(t *testing.T) {
	const timestamp = "2026-03-05T23:30:12.345-05:00"
	full := func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "full", nil }
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("mode").Default("partial"),
		forms.NewDateTimePicker("day").Time(full).Default(timestamp),
		forms.NewDateTimePicker("clock").Date(full).Timezone("Asia/Tokyo").Default(timestamp),
	)))
	client.TravelTo(time.Date(2026, 3, 31, 23, 15, 0, 0, time.UTC))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.day", "2026-03-06").
		AssertProp("page.schema.0.props.state.clock", "13:30:12")
	client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "afterStateUpdated", "updated": []string{"mode"},
		"state": map[string]any{"mode": "partial", "day": timestamp, "clock": timestamp}, "old": map[string]any{"mode": "full"},
	}).AssertOK().AssertJSONPath("state.day", "2026-03-05").AssertJSONPath("state.clock", "23:30:12.345")
	client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "afterStateUpdated", "updated": []string{"mode"},
		"state": map[string]any{"mode": "full", "day": "2026-03-05", "clock": "23:30:12.345"}, "old": map[string]any{"mode": "partial"},
	}).AssertOK().AssertJSONPath("state.day", "2026-03-05T00:00:00").AssertJSONPath("state.clock", "2026-04-01T23:30:12.345")
}

func TestDateTimePickerDropsOnlyUnstoredFractionsWhenFillingModelTimestamps(t *testing.T) {
	var submitted map[string]any
	moment := time.Date(2026, 11, 1, 6, 30, 17, 123456000, time.UTC)
	client := newPage(t, recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"start": moment, "clock": moment, "precise": moment}, nil
	}).Schema(filament.NewSchema(
		forms.NewDateTimePicker("start").Timezone("America/New_York"),
		forms.NewTimePicker("clock").Seconds(false).Format(time.TimeOnly),
		forms.NewDateTimePicker("precise").Format(time.RFC3339Nano).Step(0.001),
	)))
	state := map[string]any{"start": "2026-11-01T01:30:17-05:00", "clock": "06:30:17", "precise": "2026-11-01T06:30:17.123"}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state)
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, map[string]any{"start": "2026-11-01 06:30:17", "clock": "06:30:17", "precise": "2026-11-01T06:30:17.123Z"})
}

func TestDateTimePickerConvertsTypedAndOffsetLimitsToTheFieldTimezone(t *testing.T) {
	var submitted map[string]any
	opening := time.Date(2026, 3, 1, 9, 30, 0, 0, time.FixedZone("Tokyo", 9*60*60))
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewTimePicker("clock").Seconds(false).Timezone("Asia/Kathmandu").MinDate(opening).
			MaxDate(func(*filament.Context) (time.Time, error) { return opening.Add(time.Hour), nil }),
		forms.NewDateTimePicker("start").Seconds(false).Timezone("America/New_York").MinDate(opening.Format(time.RFC3339)).MaxDate(opening),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.minDate", "06:15").
		AssertProp("page.schema.0.schema.0.props.maxDate", "07:15").
		AssertProp("page.schema.0.schema.1.props.minDate", "2026-02-28T19:30").
		AssertProp("page.schema.0.schema.1.props.maxDate", "2026-02-28T19:30")
	assertErrors(t, submit(client, map[string]any{"clock": "06:14", "start": "2026-02-28T19:29"}), "clock", "start")
	assertSubmitted(t, submit(client, map[string]any{"clock": "07:15", "start": "2026-02-28T19:30"}))
}

func TestDateTimePickerKeepsNativeLimitsWhenOnlyTheZoneNameChanges(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewDateTimePicker("start").Timezone("America/Whitehorse").MinDate("2020-11-01T12:00:00Z").MinutesStep(15),
	)))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.minDate", "2020-11-01T05:00:00").
		AssertProp("page.schema.0.schema.0.props.step", 900)
}

func TestDateTimePickerKeepsSuggestionsOnlyWhenTheBrowserCanUnlockTheField(t *testing.T) {
	locked := filament.State("mode").Is("locked")
	suggestions := []string{"08:00"}
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("mode").Default("locked"),
		forms.NewTimePicker("read_only").ReadOnly(locked).Datalist(suggestions),
		forms.NewTimePicker("disabled").Disabled(locked).Datalist(suggestions),
		forms.NewTimePicker("fixed").Disabled(true).Datalist(suggestions),
		forms.NewTimePicker("server").ReadOnly(func(*filament.Context) (bool, error) { return true, nil }).Datalist(suggestions),
		forms.NewTimePickerFromAttribute(lockedAttribute("denied")).Disabled(locked).Datalist(suggestions),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.readOnly", true).
		AssertProp("page.schema.0.schema.1.props.datalist", suggestions).
		AssertProp("page.schema.0.schema.2.props.disabled", true).
		AssertProp("page.schema.0.schema.2.props.datalist", suggestions).
		AssertProp("page.schema.0.schema.3.props.datalist", []any{}).
		AssertProp("page.schema.0.schema.4.props.datalist", []any{}).
		AssertProp("page.schema.0.schema.5.props.datalist", []any{})
}

func TestDateTimePickerPreservesTheLaterFoldThroughRefreshAndChoosesTheEarlierOneForNewInput(t *testing.T) {
	var submitted map[string]any
	var old any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewTextInput("zone").Default("America/New_York"),
		forms.NewDateTimePicker("start").Native(false).
			Timezone(func(ctx *filament.Context) (string, error) { return ctx.String("zone"), nil }).
			Default(time.Date(2026, 11, 1, 6, 30, 0, 0, time.UTC)).DisplayFormat("2 January 2006 15:04").Locale("ar"),
		forms.NewDatePicker("day").Time(true).Format("02/01/2006").Timezone("America/Los_Angeles").Default("01/11/2026"),
		forms.NewTimePicker("alarm").Date(true).Seconds(false).Timezone("Asia/Kathmandu").Default("20:00").
			AfterStateUpdated(func(ctx *filament.Context) error { old = ctx.Old; return nil }),
	)))
	state := map[string]any{"zone": "America/New_York", "start": "2026-11-01T01:30:00-05:00", "day": "2026-11-01", "alarm": "01:45"}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state).
		AssertProp("page.schema.0.schema.1.props.displayText", "1 نوفمبر 2026 01:30")
	client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "afterStateUpdated", "updated": []string{"alarm"}, "state": state,
		"old": map[string]any{"alarm": "01:30"},
	}).AssertOK().AssertJSONMissingPath("state")
	if old != "01:30" {
		t.Fatalf("got old clock %v, want 01:30", old)
	}
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, map[string]any{"zone": "America/New_York", "start": "2026-11-01 06:30:00", "day": "01/11/2026", "alarm": "20:00"})

	state["start"] = "2026-11-01T01:30"
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.start", "method": "format", "arguments": map[string]any{"value": "2026-07-02T12:20"}, "state": state,
	}).AssertOK().AssertJSONPath("result", "2 يوليو 2026 12:20")
	assertSubmitted(t, submit(client, state))
	if got := submitted["start"]; got != "2026-11-01 05:30:00" {
		t.Fatalf("got %v, want the earlier 05:30 UTC", got)
	}
}

func TestDateTimePickerRejectsGapsForgedOffsetsAndInvalidCalendarAndClockValues(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewDateTimePicker("start").Timezone("America/New_York").Native(false).MinutesStep(15).SecondsStep(5),
		forms.NewDatePicker("day").MinDate(date.Date{Year: 2026, Month: 3, Day: 2}).MaxDate("2026-03-07").
			DisabledDates([]date.Date{{Year: 2026, Month: 3, Day: 4}}).ValidationMessages(map[string]string{"not_in": "Unavailable."}),
		forms.NewTimePicker("alarm").Seconds(false).MinDate("09:05").MinutesStep(15),
	)))
	for _, test := range []struct {
		start      any
		day, alarm string
	}{
		{"2026-03-08T02:30", "2026-02-30", "24:00"},
		{"2026-03-08T03:30:01", "2026-03-01", "09:15"},
		{"2026-11-01T01:30+02:00", "2026-03-08", "08:50"},
		{"2026-11-01T01:30:00.0001", "0000-01-01", "9:20"},
		{[]string{"invalid"}, "2026-03-04", "12:99"},
	} {
		messages := assertErrors(t, submit(client, map[string]any{"start": test.start, "day": test.day, "alarm": test.alarm}), "start", "day", "alarm")
		if test.day == "2026-03-04" && messages["day"] != "Unavailable." {
			t.Fatalf("got %v, want Unavailable.", messages["day"])
		}
	}
	if submitted != nil {
		t.Fatalf("invalid selection submitted %v", submitted)
	}
	assertSubmitted(t, submit(client, map[string]any{"start": "2026-03-08T03:30", "day": "2026-03-07", "alarm": "09:20"}))
	assertJSONEqual(t, submitted, map[string]any{"start": "2026-03-08 07:30:00", "day": "2026-03-07", "alarm": "09:20"})
}

func TestDateTimePickerUsesExactNativeStepsAndKeepsHiddenSecondsWithAnExplicitLayout(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewTimePicker("clock").Format("15:04:05.000").Seconds(false).MinutesStep(5).Step(0.1).Default("13:05:17.300"),
		forms.NewDatePicker("day").Step(2).MinDate("2026-03-01"),
		forms.NewDateTimePicker("start").Seconds(false).Step("any").Format(time.RFC3339).MaxDate("2026-03-03 10:30"),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.clock", "13:05:17.300")
	assertErrors(t, submit(client, map[string]any{"clock": "13:05:17.301", "day": "2026-03-02", "start": "2026-03-03T10:31"}), "clock", "day", "start")
	assertSubmitted(t, submit(client, map[string]any{"clock": "13:05:17.300", "day": "2026-03-03", "start": "2026-03-03T10:30:45"}))
	assertJSONEqual(t, submitted, map[string]any{"clock": "13:05:17.300", "day": "2026-03-03", "start": "2026-03-03T10:30:45Z"})
}

func TestDateTimePickerResolvesLocalePerRequestAndReplacesEarlierSettings(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	field := forms.NewDatePickerFromAttribute(orderCountry).Label("Delivery").Native(false).
		Locale("fr").WithoutLocale().Format("02/01/2006").WithoutFormat().Default("2026-03-02").
		DisplayFormat("2006").WithoutDisplayFormat().DefaultDateDisplayFormat("2 January").
		WeekStartsOnSunday().ResetFirstDayOfWeek().MaxDate("2026-01-01").WithoutMaxDate().
		LoadingPlaceholder(filament.HTMLString("<span>Calendar</span>")).
		ExtraTriggerAttributes(map[string]string{"data-old": "yes"}).
		ExtraTriggerAttributes(map[string]string{"class": "calendar"}).
		MergeExtraTriggerAttributes(func(ctx *filament.Context) (map[string]string, error) {
			return map[string]string{"class": "compact", "data-date": ctx.String("country")}, nil
		})
	if field.AttributeCase() != orderCountry {
		t.Fatal("the date picker lost its attribute case")
	}
	client := newClient(t, filament.NewPanel("admin").Middleware(locale).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		forms.NewForm("form").Schema(filament.NewSchema(
			field,
			forms.NewDatePicker("fixed").Native(false).Default("2026-03-02").DisplayFormat("2 January").Locale("ar"),
			forms.NewTimePicker("suggested").Datalist([]string{"08:00"}).ReadOnly(true),
			forms.NewTimePicker("clock").Native(false).Native(true).Step("any").WithoutStep().MinutesStep(15).SecondsStep(5).WithoutSecondsStep(),
		)),
	))))
	for _, test := range []struct{ locale, text string }{{"ar", "2 مارس"}, {"en", "2 March"}} {
		client.WithHeader("X-Locale", test.locale).Get(editPage).AssertOK().
			AssertProp("page.schema.0.schema.0.props.label", "Delivery").
			AssertProp("page.schema.0.schema.0.props.displayText", test.text).
			AssertProp("page.schema.0.schema.0.props.maxDate", nil).
			AssertProp("page.schema.0.schema.0.props.firstDayOfWeek", 1).
			AssertProp("page.schema.0.schema.0.props.loadingPlaceholder", "<span>Calendar</span>").
			AssertProp("page.schema.0.schema.0.props.extraTriggerAttributes", map[string]any{"class": "calendar compact", "data-date": "2026-03-02"}).
			AssertProp("page.schema.0.schema.1.props.displayText", "2 مارس").
			AssertProp("page.schema.0.schema.2.props.datalist", []any{}).
			AssertProp("page.schema.0.schema.3.props.step", 900)
	}
}
