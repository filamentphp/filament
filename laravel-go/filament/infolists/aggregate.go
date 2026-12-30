package infolists

import (
	"errors"
	"fmt"
	"math/big"
	"reflect"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/numbers"
)

type relationshipSource interface {
	string | func(ctx *filament.Context) (any, error)
}

type summaryColumn interface {
	string | func(ctx *filament.Context) (string, error)
}

// Counts uses the number of rows already loaded on the current map subject,
// or returned by a callback, as the entry's state. A missing source stays nil.
func (e *TextEntry) Counts[R relationshipSource](relationship R) *TextEntry {
	return e.aggregate("count", relationship, "")
}

// Sum adds the non-nil values of a numeric column from the rows [TextEntry.Counts] accepts.
func (e *TextEntry) Sum[R relationshipSource, C summaryColumn](relationship R, column C) *TextEntry {
	return e.aggregate("sum", relationship, column)
}

// Avg averages the non-nil values of a numeric column from the rows [TextEntry.Counts] accepts.
func (e *TextEntry) Avg[R relationshipSource, C summaryColumn](relationship R, column C) *TextEntry {
	return e.aggregate("avg", relationship, column)
}

// Min selects the lowest non-nil value of a numeric column from the rows [TextEntry.Counts] accepts.
func (e *TextEntry) Min[R relationshipSource, C summaryColumn](relationship R, column C) *TextEntry {
	return e.aggregate("min", relationship, column)
}

// Max selects the highest non-nil value of a numeric column from the rows [TextEntry.Counts] accepts.
func (e *TextEntry) Max[R relationshipSource, C summaryColumn](relationship R, column C) *TextEntry {
	return e.aggregate("max", relationship, column)
}

func (e *TextEntry) aggregate[R relationshipSource, C summaryColumn](operation string, relationship R, column C) *TextEntry {
	source := filament.NewProp[any](relationship)
	name := filament.NewProp[string](column)

	return e.State(func(ctx *filament.Context) (any, error) {
		rows, err := source.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if key, ok := rows.(string); ok {
			if ctx.SubjectType() != reflect.TypeFor[map[string]any]() {
				return nil, nil
			}
			subject, err := ctx.Subject[map[string]any]()
			if err != nil || subject == nil {
				return nil, err
			}
			rows = (*subject)[key]
		}

		items, err := filament.NewDisplayItems(rows)
		if err != nil || rows == nil {
			return nil, err
		}
		collection := reflect.ValueOf(rows)
		if collection.Kind() != reflect.Array && collection.IsNil() {
			return nil, nil
		}
		if operation == "count" {
			return items.Len(), nil
		}

		column, err := name.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if strings.TrimSpace(column) == "" {
			return nil, errors.New("filament: a relationship summary requires a column name")
		}

		return summarize(collection, operation, column)
	})
}

func summarize(rows reflect.Value, operation, column string) (any, error) {
	var result *big.Rat
	var count int64
	for _, row := range rows.Seq2() {
		cell, ok := summaryCell(row.Interface(), column)
		if !ok {
			return nil, fmt.Errorf("filament: missing relationship summary column %q", column)
		}
		if cell == nil {
			continue
		}
		value, ok := numbers.Parse(cell)
		if !ok {
			return nil, fmt.Errorf("filament: relationship summary column %q must be numeric or nil", column)
		}
		count++
		switch {
		case result == nil:
			result = value
		case operation == "min":
			if value.Cmp(result) < 0 {
				result = value
			}
		case operation == "max":
			if value.Cmp(result) > 0 {
				result = value
			}
		default:
			result.Add(result, value)
		}
	}
	if result == nil {
		return nil, nil
	}
	if operation == "avg" {
		result.Quo(result, big.NewRat(count, 1))
	}
	if result.IsInt() {
		if result.Num().IsInt64() {
			return result.Num().Int64(), nil
		}

		return result.Num().String(), nil
	}
	number, _ := result.Float64()
	// Keep terminating decimals as text if a float would lose digits before formatting.
	if places, exact := result.FloatPrec(); exact {
		decimal := result.FloatString(places)
		if decimal != strconv.FormatFloat(number, 'f', -1, 64) {
			return decimal, nil
		}
	}

	return number, nil
}

// Only read stored keys or exported fields. Never invoke a relationship method.
func summaryCell(row any, column string) (any, bool) {
	record := reflect.Indirect(reflect.ValueOf(row))
	var cell reflect.Value
	switch record.Kind() {
	case reflect.Map:
		if record.Type().Key().Kind() == reflect.String {
			cell = record.MapIndex(reflect.ValueOf(column).Convert(record.Type().Key()))
		}
	case reflect.Struct:
		if field, found := record.Type().FieldByName(column); found && field.IsExported() {
			cell, _ = record.FieldByIndexErr(field.Index)
		}
	}
	if !cell.IsValid() || !cell.CanInterface() {
		return nil, false
	}
	value := reflect.Indirect(reflect.ValueOf(cell.Interface()))
	if !value.IsValid() {
		return nil, true
	}

	return value.Interface(), true
}
