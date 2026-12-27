package infolists

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// KeyValueEntry displays named values, such as metadata, as a table of keys
// and their values.
type KeyValueEntry struct {
	filament.EntryBase[*KeyValueEntry]

	keyLabel   filament.Prop[string]
	valueLabel filament.Prop[string]
}

var _ filament.EntryStateNormalizer = (*KeyValueEntry)(nil)

// NewKeyValueEntry uses name as the path of the values and the source of its
// label. The values are a map, displayed in key order, or a list of rows with
// "key" and "value", displayed in their order. Nested values display as JSON.
func NewKeyValueEntry(name string) *KeyValueEntry {
	entry := &KeyValueEntry{
		keyLabel:   orTranslated(filament.Prop[string]{}, "filament-infolists::components.entries.key_value.columns.key.label"),
		valueLabel: orTranslated(filament.Prop[string]{}, "filament-infolists::components.entries.key_value.columns.value.label"),
	}
	entry.EntryBase = filament.NewEntryBase(entry, name)

	return entry.Placeholder(func(ctx *filament.Context) (string, error) {
		return localization.Get(ctx, "filament-infolists::components.entries.key_value.placeholder"), nil
	})
}

// NewKeyValueEntryFromAttribute returns a key-value entry named after the
// case, with its attribute's label.
func NewKeyValueEntryFromAttribute(attributeCase filament.HasAttribute) *KeyValueEntry {
	return filament.FromAttribute(attributeCase, NewKeyValueEntry)
}

// KeyLabel sets the heading of the key column. Blank text falls back to "Key".
func (e *KeyValueEntry) KeyLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *KeyValueEntry {
	e.keyLabel = orTranslated(filament.NewProp[string](label), "filament-infolists::components.entries.key_value.columns.key.label")

	return e
}

// ValueLabel sets the heading of the value column. Blank text falls back to "Value".
func (e *KeyValueEntry) ValueLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *KeyValueEntry {
	e.valueLabel = orTranslated(filament.NewProp[string](label), "filament-infolists::components.entries.key_value.columns.value.label")

	return e
}

// Node returns the entry's type.
func (e *KeyValueEntry) Node() filament.Node { return filament.Node{Type: "key-value-entry"} }

// DisplaysStateInBrowser reports false, since the server sends the rows.
func (e *KeyValueEntry) DisplaysStateInBrowser() bool { return false }

// NormalizeEntryState converts the values into a list of rows, or nil when
// there are none.
func (e *KeyValueEntry) NormalizeEntryState(_ *filament.Context, state any) (any, error) {
	decoded, err := wire.Normalize(state)
	if err != nil {
		return nil, err
	}

	var rows []any
	switch values := decoded.(type) {
	case nil:
		return nil, nil
	case map[string]any:
		for _, key := range slices.Sorted(maps.Keys(values)) {
			rows, err = appendRow(rows, key, values[key])
			if err != nil {
				return nil, err
			}
		}
	case []any:
		isListOfRows := len(values) > 0 && !slices.ContainsFunc(values, func(item any) bool {
			switch item.(type) {
			case map[string]any, []any:
				return false
			}

			return true
		})
		for index, item := range values {
			key, value := any(strconv.Itoa(index)), item
			if isListOfRows {
				row, _ := item.(map[string]any)
				key, value = row["key"], row["value"]
			}
			rows, err = appendRow(rows, key, value)
			if err != nil {
				return nil, err
			}
		}
	default:
		return nil, fmt.Errorf("filament: key-value entry %q requires a map of keys to values or a list of rows, got %T", e.EntryName(), state)
	}
	if len(rows) == 0 {
		return nil, nil
	}

	return rows, nil
}

// Render adds the column headings and rows to the entry's props.
func (e *KeyValueEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	rows, _ := ctx.EntryState().([]any)
	if rows == nil {
		rows = []any{}
	}
	props["keyLabel"] = e.keyLabel
	props["valueLabel"] = e.valueLabel
	props["rows"] = rows

	return filament.Node{Type: "key-value-entry", Props: props}, nil
}

func appendRow(rows []any, key, value any) ([]any, error) {
	text, err := rowKey(key)
	if err != nil {
		return nil, err
	}
	value, err = rowValue(value)
	if err != nil {
		return nil, err
	}

	return append(rows, map[string]any{"key": text, "value": value}), nil
}

func rowKey(key any) (string, error) {
	switch key := key.(type) {
	case string:
		return key, nil
	case json.Number:
		if _, err := key.Int64(); err == nil {
			return key.String(), nil
		}
		if _, err := strconv.ParseUint(key.String(), 10, 64); err == nil {
			return key.String(), nil
		}
	}

	return "", errors.New("filament: each key-value row requires a string or integer key")
}

func rowValue(value any) (any, error) {
	switch value := value.(type) {
	case map[string]any, []any:
		var text bytes.Buffer
		encoder := json.NewEncoder(&text)
		encoder.SetEscapeHTML(false)
		if err := encoder.Encode(value); err != nil {
			return nil, err
		}

		return strings.TrimSuffix(text.String(), "\n"), nil
	}

	return wire.BrowserNumber(value), nil
}
