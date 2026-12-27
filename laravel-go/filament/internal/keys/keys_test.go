package keys

import "testing"

type redactedKey struct{ value string }

func (redactedKey) String() string { return "[redacted]" }

type textKeyWithLabel struct{ redactedKey }

func (k *textKeyWithLabel) MarshalText() ([]byte, error) { return []byte(k.value), nil }

func (k *textKeyWithLabel) UnmarshalText(text []byte) error {
	k.value = string(text)

	return nil
}

func TestIdentityDistinguishesKeysWithTheSameDisplayLabel(t *testing.T) {
	for _, want := range []string{"first", "second"} {
		key := textKeyWithLabel{redactedKey{want}}
		got, err := Identity(key)
		if err != nil {
			t.Fatal(err)
		}
		if got != want {
			t.Errorf("got %q, want %q", got, want)
		}
	}

	if _, err := Identity(redactedKey{"first"}); err == nil {
		t.Fatal("accepted a display-only key")
	}
}
