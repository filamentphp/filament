package filament

import (
	"encoding/json"
	"fmt"
	"maps"
	"slices"

	"go.laravel.com/validation"
)

// Columns sets positive column counts by minimum viewport width: default,
// sm (40rem), md (48rem), lg (64rem), xl (80rem) and 2xl (96rem).
// Each count applies until the next configured breakpoint, starting at one.
type Columns map[string]int

// ColumnSpan sets either a positive Count or Full to span every available column.
type ColumnSpan struct {
	Count int
	Full  bool
}

// ColumnSpans sets a component's span at the same breakpoints as [Columns].
// Each span applies until the next configured breakpoint, starting at one.
type ColumnSpans map[string]ColumnSpan

// A nil gap or dense leaves the usual spacing.
type schemaLayout struct {
	Columns   Columns
	gap       *bool
	dense     *bool
	alignment Alignment
}

func (l schemaLayout) wireGap() string {
	switch {
	case l.gap != nil && !*l.gap:
		return "none"
	case l.dense != nil && *l.dense:
		return "compact"
	default:
		return ""
	}
}

func (l schemaLayout) IsZero() bool {
	return len(l.Columns) == 0 && l.wireGap() == "" && l.alignment == ""
}

func (l schemaLayout) MarshalJSON() ([]byte, error) {
	return json.Marshal(struct {
		Columns   Columns   `json:"columns,omitempty"`
		Gap       string    `json:"gap,omitempty"`
		Alignment Alignment `json:"alignment,omitempty"`
	}{l.Columns, l.wireGap(), l.alignment})
}

// A nil pointer inherits the schema's setting, unlike an explicit reset.
type schemaLayoutOverrides struct {
	columns *Columns
	gap     *bool
	dense   *bool
}

func (o schemaLayoutOverrides) apply(layout schemaLayout) schemaLayout {
	if o.columns != nil {
		layout.Columns = *o.columns
	}
	if o.gap != nil {
		layout.gap = o.gap
	}
	if o.dense != nil {
		layout.dense = o.dense
	}

	return layout
}

type wireColumnSpan map[string]any

// Schema configures a fixed component list, its layout, subject and entry defaults.
// It adds no key, state path or persistence boundary. Assigning it
// snapshots its configuration, but does not clone the components themselves.
// The zero Schema is an empty, one-column schema.
type Schema struct {
	name               string
	inputs             map[string][]validation.Rule
	components         []Component
	layout             schemaLayout
	subject            subjectSetting
	fromState          *bool
	inlineLabel        *bool
	lazyLoaded         Prop[bool]
	loadingPlaceholder Prop[*HTMLString]
}

// NewSchema returns a one-column schema containing components.
func NewSchema(components ...Component) *Schema {
	return (&Schema{}).Components(components)
}

type componentList interface {
	[]Component | []string | []HTMLString
}

type fixedSchemaContent interface {
	componentList | *Schema
}

// SchemaContent is a schema, a list of components or text, or a callback returning one of them.
type SchemaContent interface {
	fixedSchemaContent | func(ctx *Context) (*Schema, error) | func(ctx *Context) ([]Component, error) |
		func(ctx *Context) ([]string, error) | func(ctx *Context) ([]HTMLString, error)
}

type fixedSlotContent interface {
	fixedSchemaContent | string | HTMLString
}

// SlotContent also accepts a single string or HTMLString, fixed or from a callback.
type SlotContent interface {
	SchemaContent | string | HTMLString | func(ctx *Context) (string, error) | func(ctx *Context) (HTMLString, error)
}

// Start aligns text, components or a schema to the start of a slot.
func Start[V fixedSlotContent](content V) *Schema {
	return aligned(content, AlignmentStart)
}

// Center centers text, components or a schema in a slot.
func Center[V fixedSlotContent](content V) *Schema {
	return aligned(content, AlignmentCenter)
}

// End aligns text, components or a schema to the end of a slot.
func End[V fixedSlotContent](content V) *Schema {
	return aligned(content, AlignmentEnd)
}

// Between spreads the content of a slot across the line, with space between items.
func Between[V fixedSlotContent](content V) *Schema {
	return aligned(content, AlignmentBetween)
}

func aligned[V fixedSlotContent](content V, alignment Alignment) *Schema {
	schema := fixedSchema(content)
	schema.layout.alignment = alignment

	return schema
}

// Components replaces the fixed component list. Each string or HTMLString becomes a text component.
func (s *Schema) Components[V componentList](components V) *Schema {
	switch components := any(components).(type) {
	case []Component:
		s.components = slices.Clone(components)
	case []string:
		s.components = textComponents(components)
	case []HTMLString:
		s.components = textComponents(components)
	}

	return s
}

// LazyLoaded defers rendering a keyed component's child schema, not its form state.
func (s *Schema) LazyLoaded[V bool | func(ctx *Context) (bool, error)](condition V) *Schema {
	s.lazyLoaded = NewProp[bool](condition)

	return s
}

// LoadingPlaceholder replaces the loading indicator with decorative markup.
// A callback may return a nil *HTMLString to use the default indicator.
func (s *Schema) LoadingPlaceholder[V loadingPlaceholderContent](placeholder V) *Schema {
	s.loadingPlaceholder = loadingPlaceholderSetting(placeholder)

	return s
}

// WithoutLoadingPlaceholder restores the default loading indicator.
func (s *Schema) WithoutLoadingPlaceholder() *Schema {
	s.loadingPlaceholder = Prop[*HTMLString]{}

	return s
}

// Columns updates individual breakpoints. An int sets the count from 64rem.
// Empty maps, unknown breakpoints and non-positive counts panic.
func (s *Schema) Columns[V int | Columns](columns V) *Schema {
	s.layout.Columns = mergeColumns(&s.layout.Columns, columns)

	return s
}

// Gap sets whether the components have space between them: false removes it.
func (s *Schema) Gap(gap bool) *Schema {
	s.layout.gap = &gap

	return s
}

// Dense sets whether the space between the components is halved.
func (s *Schema) Dense(dense bool) *Schema {
	s.layout.dense = &dense

	return s
}

// WithoutSubject clears the inherited subject for the schema's children.
func (s *Schema) WithoutSubject() *Schema {
	s.subject = subjectSetting{set: true}

	return s
}

// Subject replaces the subject for the schema's children.
// Entries read from the new root unless this schema enables [Schema.FromState].
// See [NewMapSubject] for named values.
func (s *Schema) Subject(subject *Subject) *Schema {
	s.subject = subjectSetting{set: true, value: requireSubject(subject)}

	return s
}

// FromState selects the surrounding form's browser-visible fields for entries.
// Pass false to read the subject again. Neither value changes the subject.
func (s *Schema) FromState(enabled bool) *Schema {
	s.fromState = &enabled

	return s
}

// InlineLabel sets the default for entries in this schema and its children.
func (s *Schema) InlineLabel(inline bool) *Schema {
	s.inlineLabel = &inline

	return s
}

type entryScope struct {
	fromState   bool
	subjectPath string
	inlineLabel bool
	displayItem bool
}

func (s *Schema) entryScope(parent entryScope) entryScope {
	if s == nil {
		return parent
	}
	if s.subject.set {
		parent.subjectPath = ""
		parent.fromState = false
	}
	if s.fromState != nil {
		parent.fromState = *s.fromState
	}
	if s.inlineLabel != nil {
		parent.inlineLabel = *s.inlineLabel
	}

	return parent
}

// Only layout state paths nest inherited subjects. A repeater's browser-supplied
// item keys must never select branches of server-owned data.
func (s entryScope) nested(settings *componentSettings) entryScope {
	if settings.statePath != "" && !settings.subject.set && settings.relationship == nil {
		s.subjectPath = join(s.subjectPath, settings.statePath)
	}

	return s
}

func (s *Schema) wireLayout() schemaLayout {
	if s == nil {
		return schemaLayout{}
	}

	return s.layout
}

// NewColumns validates and snapshots the column counts used by [Schema.Columns].
func NewColumns[V int | Columns](columns V) Columns {
	switch columns := any(columns).(type) {
	case int:
		checkCount(columns)
		if columns == 1 {
			return nil
		}

		return Columns{"lg": columns}
	case Columns:
		checkBreakpoints(columns)
		for _, count := range columns {
			checkCount(count)
		}

		return maps.Clone(columns)
	}

	panic("filament: invalid column counts")
}

func (s *Schema) snapshot() *Schema {
	if s == nil {
		return NewSchema()
	}

	// Setters replace the layout's private map, never mutating it in place.
	copied := *s
	copied.components = slices.Clone(s.components)

	return &copied
}

func (s *Schema) children() []Component {
	if s == nil {
		return nil
	}

	return s.components
}

func mergeColumns[V int | Columns](previous *Columns, columns V) Columns {
	next := NewColumns(columns)
	if next == nil {
		next = Columns{"lg": 1}
	}
	if previous != nil {
		for breakpoint, count := range *previous {
			if _, set := next[breakpoint]; !set {
				next[breakpoint] = count
			}
		}
	}

	return next
}

func columnSpan[V int | ColumnSpans](previous wireColumnSpan, span V) wireColumnSpan {
	resolved := make(wireColumnSpan, len(previous))
	maps.Copy(resolved, previous)
	switch span := any(span).(type) {
	case int:
		checkCount(span)
		resolved["default"] = 1
		resolved["lg"] = span

		return resolved
	case ColumnSpans:
		checkBreakpoints(span)
		for breakpoint, value := range span {
			if value.Full {
				if value.Count != 0 {
					panic("filament: a full column span cannot also set a count")
				}
				resolved[breakpoint] = "full"

				continue
			}
			checkCount(value.Count)
			resolved[breakpoint] = value.Count
		}

		return resolved
	}

	panic("filament: invalid column span")
}

func checkCount(count int) {
	if count < 1 {
		panic("filament: column counts and spans must be positive integers")
	}
}

func checkBreakpoints[V any](values map[string]V) {
	if len(values) == 0 {
		panic("filament: configure at least one breakpoint")
	}
	for breakpoint := range values {
		switch breakpoint {
		case "default", "sm", "md", "lg", "xl", "2xl":
		default:
			panic(fmt.Sprintf("filament: unsupported breakpoint %q", breakpoint))
		}
	}
}

func textComponents[T string | HTMLString](items []T) []Component {
	components := make([]Component, len(items))
	for index, item := range items {
		components[index] = NewText(item)
	}

	return components
}

func fixedSchema[V fixedSlotContent](value V) *Schema {
	return schemaSetting(value).value
}

func schemaSetting[V SlotContent | *Action](value V) Prop[*Schema] {
	switch value := any(value).(type) {
	case *Action:
		return fixed(NewSchema(value))
	case string:
		return fixed(NewSchema(NewText(value)))
	case HTMLString:
		return fixed(NewSchema(NewText(value)))
	case []string:
		return fixed((&Schema{}).Components(value))
	case []HTMLString:
		return fixed((&Schema{}).Components(value))
	case []Component:
		return fixed(NewSchema(value...))
	case *Schema:
		return fixed(value.snapshot())
	case func(*Context) (string, error):
		return dynamicSchema(value)
	case func(*Context) (HTMLString, error):
		return dynamicSchema(value)
	case func(*Context) ([]string, error):
		return dynamicSchema(value)
	case func(*Context) ([]HTMLString, error):
		return dynamicSchema(value)
	case func(*Context) ([]Component, error):
		return dynamicSchema(value)
	case func(*Context) (*Schema, error):
		return dynamicSchema(value)
	}

	panic("filament: invalid schema configuration")
}

func dynamicSchema[V fixedSlotContent](resolve func(*Context) (V, error)) Prop[*Schema] {
	return Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
		value, err := resolve(ctx)
		if err != nil {
			return nil, err
		}

		return fixedSchema(value), nil
	}}
}
