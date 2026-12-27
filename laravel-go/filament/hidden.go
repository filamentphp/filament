package filament

// Hidden holds a browser-editable value without a visible control.
type Hidden struct{ FieldBase[*Hidden] }

var _ Field = (*Hidden)(nil)

// NewHidden returns a hidden field for the form value name.
func NewHidden(name string) *Hidden {
	field := &Hidden{}
	field.FieldBase = NewFieldBase(field, "hidden", name)

	return field
}

// LocalItemSupport lets new repeater items use the field's fixed default.
func (h *Hidden) LocalItemSupport() LocalItemSupport {
	return LocalItemSupport{Component: h, FixedDefault: true}
}

// CanPreserveValue excludes hidden inputs from the next draft.
func (h *Hidden) CanPreserveValue(*Context) (bool, error) { return false, nil }

// Props uses only the shared field props.
func (h *Hidden) Props(*Context, ResolvedField) (any, error) { return nil, nil }
