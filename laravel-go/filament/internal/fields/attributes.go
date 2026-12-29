package fields

// ResolveAttributes merges attribute settings in order. A later class joins
// an earlier one, other names replace earlier values, and an empty value is
// sent as true, an attribute without a value.
func ResolveAttributes[C any, P interface {
	Resolve(*C) (map[string]string, error)
}](ctx *C, settings []P) (map[string]any, error) {
	merged := map[string]string{}
	for _, setting := range settings {
		attributes, err := setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		for name, value := range attributes {
			if class, ok := merged[name]; ok && name == "class" {
				value = class + " " + value
			}
			merged[name] = value
		}
	}
	if len(merged) == 0 {
		return nil, nil
	}

	attributes := make(map[string]any, len(merged))
	for name, value := range merged {
		attributes[name] = value
		if value == "" {
			attributes[name] = true
		}
	}

	return attributes, nil
}
