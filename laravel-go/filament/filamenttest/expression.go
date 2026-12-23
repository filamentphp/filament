package filamenttest

import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
)

// Rendered paths are already absolute. Resolve them against the flat draft,
// then use Filament's comparisons for JSON values, blanks and numeric strings.
func evaluate(expression, state map[string]any) any {
	resolve := func(node any) any { return evaluate(node.(map[string]any), state) }
	if subject, ok := expression["switch"]; ok {
		value := filament.Value(resolve(subject))
		for _, pair := range expression["cases"].([]any) {
			entry := pair.([]any)
			if matches(value.Is(entry[0])) {
				return resolve(entry[1])
			}
		}

		return resolve(expression["otherwise"])
	}
	for operation, argument := range expression {
		switch operation {
		case "value":
			return argument
		case "state":
			return state[argument.(string)]
		case "not":
			return resolve(argument) != true
		case "filled":
			return matches(filament.Value(resolve(argument)).IsFilled())
		}
		arguments := argument.([]any)
		switch operation {
		case "entryState":
			for _, candidate := range arguments {
				value := resolve(candidate)
				switch value.(type) {
				case bool, float64, string:
					if matches(filament.Value(value).IsFilled()) {
						return value
					}
				}
			}

			return nil
		case "all", "any":
			for _, child := range arguments {
				if (resolve(child) == true) == (operation == "any") {
					return operation == "any"
				}
			}

			return operation == "all"
		case "if":
			if resolve(arguments[0]) == true {
				return resolve(arguments[1])
			}

			return resolve(arguments[2])
		case "eq":
			return matches(filament.Value(resolve(arguments[0])).Is(resolve(arguments[1])))
		case "in":
			return matches(filament.Value(resolve(arguments[0])).IsIn(resolve(arguments[1]).([]any)...))
		case "gt":
			return matches(filament.Value(resolve(arguments[0])).IsGreaterThan(resolve(arguments[1]).(float64)))
		case "lt":
			return matches(filament.Value(resolve(arguments[0])).IsLessThan(resolve(arguments[1]).(float64)))
		}
	}
	panic("filamenttest: unknown rendered expression")
}

func matches(expression filament.Expression[bool]) bool {
	value, err := filament.NewProp[bool](expression).Resolve(&filament.Context{})
	if err != nil {
		panic(fmt.Sprintf("filamenttest: evaluating a rendered expression: %v", err))
	}

	return value
}
