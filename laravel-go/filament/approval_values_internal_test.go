package filament

import (
	"bytes"
	"encoding/json"
	"os"
	"testing"
)

func TestApprovalsCompareSubmittedNumbersExactly(t *testing.T) {
	raw, err := os.ReadFile("../../conformance/reviewer-applied.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Equivalent, Different []struct {
			Submitted, Saved any
			Numeric          bool
		}
	}
	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.UseNumber()
	if err := decoder.Decode(&cases); err != nil {
		t.Fatal(err)
	}
	for _, example := range cases.Equivalent {
		if !looselyEqual(example.Submitted, example.Saved, example.Numeric) {
			t.Errorf("got a change for %+v, want equivalent values", example)
		}
	}
	for _, example := range cases.Different {
		if looselyEqual(example.Submitted, example.Saved, example.Numeric) {
			t.Errorf("got equivalent values for %+v, want a change", example)
		}
	}

	for _, example := range []struct {
		submitted, saved any
		equal            bool
	}{
		{"89", int64(89), true},
		{"123", "00123", false},
		{"123", json.Number("123.0"), true},
		{" 89.0 ", int64(89), true},
		{"8.9e1", 89.0, true},
		{json.Number("89"), int64(89), true},
		{"9007199254740993", int64(9007199254740992), false},
		{json.Number("9007199254740993"), int64(9007199254740993), true},
		{"79.99", 79.99, true},
		{"0.1", float32(0.1), true},
		{"0.30000000000000001", 0.3, true},
		{"0.31", 0.3, false},
		{"0x59", int64(89), false},
		{"1e999999999", int64(1), false},
		{nil, "", true},
		{"[1]", []any{1}, false},
	} {
		if got := looselyEqual(example.submitted, example.saved, false); got != example.equal {
			t.Errorf("looselyEqual(%#v, %#v) = %v, want %v", example.submitted, example.saved, got, example.equal)
		}
	}
}
