package filament

import (
	"slices"
	"strings"
)

type recordStyleSettings struct {
	recordColor           Prop[Color]
	recordClasses         Prop[[]string]
	extraRecordAttributes []Prop[map[string]string]
	recordDescription     Prop[string]
	striped               Prop[bool]
}

// RecordColor tints each row with one of the panel's named colors, such as
// [ColorDanger], or the color a callback returns for the row's record. An
// empty color leaves the row unstyled.
func (t *Table) RecordColor[V Color | func(ctx *Context, record Record) (Color, error)](color V) *Table {
	t.recordColor = layoutProp[Color](color)

	return t
}

// WithoutRecordColor leaves every row unstyled.
func (t *Table) WithoutRecordColor() *Table {
	t.recordColor = Prop[Color]{}

	return t
}

// RecordClasses adds CSS classes to each row, or the classes a callback
// returns for the row's record. They come before any class from
// [Table.ExtraRecordAttributes], and empty classes are left out.
func (t *Table) RecordClasses[V string | []string | func(ctx *Context, record Record) (string, error) | func(ctx *Context, record Record) ([]string, error)](classes V) *Table {
	switch value := any(classes).(type) {
	case string:
		t.recordClasses = fixed([]string{value})
	case []string:
		t.recordClasses = fixed(slices.Clone(value))
	case func(*Context, Record) (string, error):
		if value == nil {
			panic("filament: a record setting takes a callback, not nil")
		}
		t.recordClasses = layoutProp[[]string](func(ctx *Context, record Record) ([]string, error) {
			class, err := value(ctx, record)

			return []string{class}, err
		})
	default:
		t.recordClasses = layoutProp[[]string](classes)
	}

	return t
}

// WithoutRecordClasses removes the classes added by [Table.RecordClasses].
func (t *Table) WithoutRecordClasses() *Table {
	t.recordClasses = Prop[[]string]{}

	return t
}

// ExtraRecordAttributes sets HTML attributes for each row, such as
// {"data-status": "overdue"}, replacing those set before: a map, or a
// callback that works them out from the row's record. The row's own
// attributes win, except class, which joins them, and the browser ignores
// event handler attributes. An empty value adds an attribute without a value.
func (t *Table) ExtraRecordAttributes[V layoutAttributes](attributes V) *Table {
	t.extraRecordAttributes = []Prop[map[string]string]{layoutProp[map[string]string](attributes)}

	return t
}

// MergeExtraRecordAttributes adds HTML attributes for each row to those set
// before, as [Table.ExtraRecordAttributes] takes them. A later class joins an
// earlier one, and other names replace earlier values.
func (t *Table) MergeExtraRecordAttributes[V layoutAttributes](attributes V) *Table {
	t.extraRecordAttributes = append(slices.Clip(t.extraRecordAttributes), layoutProp[map[string]string](attributes))

	return t
}

// RecordDescription gives each row visually hidden text that describes it to
// assistive technology, or the text a callback returns for the row's record.
// A blank description is left out.
func (t *Table) RecordDescription[V string | func(ctx *Context, record Record) (string, error)](description V) *Table {
	t.recordDescription = layoutProp[string](description)

	return t
}

// WithoutRecordDescription removes the row descriptions.
func (t *Table) WithoutRecordDescription() *Table {
	t.recordDescription = Prop[string]{}

	return t
}

// Striped shades every other row, restarting in each group.
func (t *Table) Striped[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.striped = NewProp[bool](condition)

	return t
}

// A row callback may read any of the table's attributes, not only the shown columns'.
func (t *Table) stylesRecordsByRecord() bool {
	return HasCallbacks(t.recordColor, t.recordClasses, t.recordDescription) ||
		slices.ContainsFunc(t.extraRecordAttributes, func(setting Prop[map[string]string]) bool { return HasCallbacks(setting) })
}

// recordStyleProps resolves the row settings in the row's layout context, which holds its record.
func (t *Table) recordStyleProps(ctx *Context, record map[string]any) error {
	color, err := t.recordColor.Resolve(ctx)
	if err != nil {
		return err
	}
	if color != "" {
		if _, err := ColorProp(ctx, fixed(color), "record"); err != nil {
			return err
		}
		record["color"] = string(color)
	}

	classes, err := t.recordClasses.Resolve(ctx)
	if err != nil {
		return err
	}
	attributes, err := resolveAttributes(ctx, t.extraRecordAttributes)
	if err != nil {
		return err
	}
	classes = slices.DeleteFunc(slices.Clone(classes), func(class string) bool { return class == "" })
	if len(classes) > 0 {
		if attributes == nil {
			attributes = map[string]any{}
		}
		if class, ok := attributes["class"].(string); ok {
			classes = append(classes, class)
		}
		attributes["class"] = strings.Join(classes, " ")
	}
	if len(attributes) > 0 {
		record["extraAttributes"] = attributes
	}

	description, err := t.recordDescription.Resolve(ctx)
	if err != nil {
		return err
	}
	if strings.TrimSpace(description) != "" {
		record["description"] = description
	}

	return nil
}
