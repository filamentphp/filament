package filament

import (
	"errors"
	"fmt"
	"maps"
	"slices"

	"go.laravel.com/validation"
)

// Columns sets counts, starts or orders by viewport or container breakpoint.
// Counts and starts must be positive. Orders may be zero or negative.
type Columns map[string]int

// ColumnSpan sets either a positive Count or Full to span every available column.
type ColumnSpan struct {
	Count int
	Full  bool
}

// ColumnSpans sets a component's span at the same breakpoints as [Columns].
// Each span applies until the next configured breakpoint, starting at one.
type ColumnSpans map[string]ColumnSpan

type schemaLayout struct {
	Columns          any       `json:"columns,omitempty"`
	Gap              string    `json:"gap,omitempty"`
	Alignment        Alignment `json:"alignment,omitempty"`
	RootHeadingLevel int       `json:"rootHeadingLevel,omitzero"`
}

type layoutSettings struct {
	columns          gridSetting
	gap, dense       *spacing
	defaultColumns   int
	alignment        Alignment
	rootHeadingLevel int
}

func (l layoutSettings) configured() bool {
	return len(l.columns) > 0 || l.gap != nil || l.dense != nil || l.alignment != "" || l.rootHeadingLevel != 0
}

func (l layoutSettings) hasCallbacks() bool {
	return l.columns.hasCallback() || l.gap.hasCallback() || l.dense.hasCallback()
}

func (l layoutSettings) apply(schema *Schema) layoutSettings {
	var layout layoutSettings
	if schema != nil {
		layout = schema.layout
	}
	if len(l.columns) > 0 {
		layout.columns = l.columns
	} else if len(layout.columns) == 0 {
		layout.defaultColumns = l.defaultColumns
	}
	layout.gap = l.gap.override(layout.gap)
	layout.dense = l.dense.override(layout.dense)

	return layout
}

func (l layoutSettings) resolve(ctx *Context) (schemaLayout, error) {
	columns, err := l.columns.resolve(ctx)
	if err != nil {
		return schemaLayout{}, err
	}
	if l.defaultColumns > 0 {
		columns = Columns{"lg": l.defaultColumns}
	}
	layout := schemaLayout{Columns: columns, Alignment: l.alignment, RootHeadingLevel: l.rootHeadingLevel}
	gap, err := l.gap.resolve(ctx, true)
	if err != nil {
		return schemaLayout{}, err
	}
	if !gap {
		layout.Gap = "none"
	} else if dense, err := l.dense.resolve(ctx, false); err != nil {
		return schemaLayout{}, err
	} else if dense {
		layout.Gap = "compact"
	}

	return layout, nil
}

// SpacingSetting accepts a fixed flag or a callback that may inherit the schema's setting.
type SpacingSetting interface{ spacingSetting }

type spacingSetting interface {
	bool | func(*Context) (bool, error) | func(*Context) (*bool, error)
}

type spacing struct {
	Prop[*bool]
	fallback *spacing
}

func newSpacing[V spacingSetting](value V) *spacing {
	switch value := any(value).(type) {
	case bool:
		return &spacing{Prop: fixed(&value)}
	case func(*Context) (bool, error):
		if value == nil {
			panic("filament: a spacing callback cannot be nil")
		}

		return &spacing{Prop: NewProp[*bool](func(ctx *Context) (*bool, error) {
			resolved, err := value(ctx)
			return &resolved, err
		})}
	default:
		return &spacing{Prop: NewProp[*bool](value)}
	}
}

func (s *spacing) override(inherited *spacing) *spacing {
	if s == nil {
		return inherited
	}
	if inherited == nil || !s.hasCallback() {
		return s
	}

	return &spacing{Prop: s.Prop, fallback: inherited}
}

func (s *spacing) hasCallback() bool { return s != nil && s.Prop.hasCallback() }

func (s *spacing) resolve(ctx *Context, fallback bool) (bool, error) {
	for ; s != nil; s = s.fallback {
		value, err := s.Resolve(ctx)
		if err != nil {
			return false, err
		}
		if value != nil {
			return *value, nil
		}
	}

	return fallback, nil
}

// Schema configures a fixed component list, its layout, subject and entry defaults.
// It adds no key, state path or persistence boundary. Assigning it
// snapshots its configuration, but does not clone the components themselves.
// The zero Schema is an empty, one-column schema.
type Schema struct {
	name               string
	inputs             map[string][]validation.Rule
	components         []Component
	layout             layoutSettings
	subject            subjectSetting
	fromState          *bool
	inlineLabel        *bool
	lazyLoaded         Prop[bool]
	loadingPlaceholder Prop[*HTMLString]
	editsDraft         bool
	usesPageKeys       bool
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
func (s *Schema) Columns[V columnSetting](columns V) *Schema {
	s.layout.columns = s.layout.columns.add("columns", columns)

	return s
}

// RootHeadingLevel sets the starting level for headings in this schema, at least one.
func (s *Schema) RootHeadingLevel(level int) *Schema {
	s.layout.rootHeadingLevel = max(1, level)

	return s
}

// Gap sets whether the components have space between them: false removes it.
func (s *Schema) Gap[V spacingSetting](gap V) *Schema {
	s.layout.gap = newSpacing(gap)
	if value, fixed := s.layout.gap.Value(); fixed && *value {
		s.layout.gap = nil
	}

	return s
}

// Dense sets whether the space between the components is halved.
func (s *Schema) Dense[V spacingSetting](dense V) *Schema {
	s.layout.dense = newSpacing(dense)
	if value, fixed := s.layout.dense.Value(); fixed && !*value {
		s.layout.dense = nil
	}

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

func (s *Schema) wireLayout(ctx *Context) (schemaLayout, error) {
	if s == nil {
		return schemaLayout{}, nil
	}

	return s.layout.resolve(ctx)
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
		if err := checkBreakpoints(columns); err != nil {
			panic(err)
		}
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

	// Layout declarations are immutable once assigned.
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

func checkCount(count int) {
	if count < 1 {
		panic("filament: column counts and spans must be positive integers")
	}
}

func checkBreakpoints[V any](values map[string]V) error {
	if len(values) == 0 {
		return errors.New("filament: configure at least one breakpoint")
	}
	for breakpoint := range values {
		if Breakpoint(breakpoint).valid() {
			continue
		}
		switch breakpoint {
		case "@3xs", "@2xs", "@xs", "@sm", "@md", "@lg", "@xl", "@2xl", "@3xl", "@4xl", "@5xl", "@6xl", "@7xl",
			"!@sm", "!@md", "!@lg", "!@xl", "!@2xl":
		default:
			return fmt.Errorf("filament: unsupported breakpoint %q", breakpoint)
		}
	}

	return nil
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

// NewSchemaProp snapshots a fixed schema or resolves one from a callback.
func NewSchemaProp[V SchemaContent](value V) Prop[*Schema] { return schemaSetting(value) }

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
