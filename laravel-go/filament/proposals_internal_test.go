package filament

import (
	"encoding/json"
	"testing"
)

func TestProposalsCompareSubmittedNumbersExactly(t *testing.T) {
	for _, example := range []struct {
		submitted, saved any
		equal            bool
	}{
		{"89", int64(89), true},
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
		{"", nil, true},
	} {
		if got := looselyEqual(example.submitted, example.saved); got != example.equal {
			t.Errorf("looselyEqual(%#v, %#v) = %v, want %v", example.submitted, example.saved, got, example.equal)
		}
	}
}
