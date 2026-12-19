package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go/infolists"
)

func TestKeyValueEntriesSendNativeMapsInKeyOrderAndStructRowsInTheirOwnOrder(t *testing.T) {
	type row struct {
		Key   string `json:"key"`
		Value any    `json:"value"`
	}
	newPage(t,
		infolists.NewKeyValueEntry("map").State(map[int]string{10: "ten", 2: "<b>two</b>"}),
		infolists.NewKeyValueEntry("rows").State([]any{row{"z", 9007199254740993}, map[string]any{"key": uint64(18446744073709551615), "value": []string{"x/y"}}}).
			ValueLabel(" "),
	).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.rows", []map[string]any{{"key": "10", "value": "ten"}, {"key": "2", "value": "<b>two</b>"}}).
		AssertProp("page.schema.1.props.rows", []map[string]any{{"key": "z", "value": "9007199254740993"}, {"key": "18446744073709551615", "value": `["x/y"]`}}).
		AssertProp("page.schema.1.props.valueLabel", "Value")
}

func TestKeyValueEntriesRejectValuesThatAreNotNamed(t *testing.T) {
	for name, state := range map[string]any{
		"text":              "meta",
		"row without a key": []map[string]any{{"value": "A"}},
		"float key":         []map[string]any{{"key": 1.5, "value": "A"}},
	} {
		t.Run(name, func(t *testing.T) {
			newPage(t, infolists.NewKeyValueEntry("meta").State(state)).Get(editPage).AssertServerError()
		})
	}
}
