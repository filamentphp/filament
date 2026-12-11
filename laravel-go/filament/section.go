package filament

import "fmt"

// HeadingLevel is the semantic HTML heading element, independent of its appearance.
type HeadingLevel string

const (
	// HeadingLevelH1 is a page's primary heading.
	HeadingLevelH1 HeadingLevel = "h1"
	// HeadingLevelH2 is a section heading, the default.
	HeadingLevelH2 HeadingLevel = "h2"
	// HeadingLevelH3 is a third-level heading.
	HeadingLevelH3 HeadingLevel = "h3"
	// HeadingLevelH4 is a fourth-level heading.
	HeadingLevelH4 HeadingLevel = "h4"
	// HeadingLevelH5 is a fifth-level heading.
	HeadingLevelH5 HeadingLevel = "h5"
	// HeadingLevelH6 is a sixth-level heading.
	HeadingLevelH6 HeadingLevel = "h6"
)

// Section groups components under a heading. It embeds [ComponentBase] for
// its key, state path, components, hook and whether it's hidden or disabled.
type Section struct {
	ComponentBase[*Section]

	heading                Prop[string]
	description            Prop[string]
	headingLevel           Prop[HeadingLevel]
	aside                  Prop[bool]
	collapsible            Prop[bool]
	collapsed              Prop[bool]
	collapsePersistenceKey Prop[*string]
}

// NewSection returns a section with this heading.
func NewSection(heading string) *Section {
	section := &Section{heading: fixed(heading), headingLevel: fixed(HeadingLevelH2)}
	section.ComponentBase = NewComponentBase(section)

	return section
}

// Heading sets the heading: a string, a callback that works it out from
// ctx each time the section renders, or an [Expression] the browser follows as the
// user changes the form.
func (s *Section) Heading[V string | func(ctx *Context) (string, error) | Expression[string]](heading V) *Section {
	s.heading = NewProp[string](heading)

	return s
}

// Description sets the text shown under the heading, as Heading
// takes it. An empty description is left out.
func (s *Section) Description[V string | func(ctx *Context) (string, error) | Expression[string]](description V) *Section {
	s.description = NewProp[string](description)

	return s
}

// HeadingLevel sets the semantic heading level, defaulting to HeadingLevelH2:
// a level, a callback or an expression. This does not change its appearance.
func (s *Section) HeadingLevel[V HeadingLevel | func(ctx *Context) (HeadingLevel, error) | Expression[HeadingLevel]](level V) *Section {
	s.headingLevel = NewProp[HeadingLevel](level)

	return s
}

// Aside places the header beside the content when the section is at least 64rem
// wide, and above it otherwise: a flag, a callback or an expression. Defaults to false.
func (s *Section) Aside[V bool | func(ctx *Context) (bool, error) | Expression[bool]](aside V) *Section {
	s.aside = NewProp[bool](aside)

	return s
}

// Collapsible allows browser expansion and collapse, independently of the initial state.
func (s *Section) Collapsible[V bool | func(ctx *Context) (bool, error) | Expression[bool]](collapsible V) *Section {
	s.collapsible = NewProp[bool](collapsible)

	return s
}

// Collapsed sets the initial presentation without changing child form participation.
func (s *Section) Collapsed[V bool | func(ctx *Context) (bool, error) | Expression[bool]](collapsed V) *Section {
	s.collapsed = NewProp[bool](collapsed)

	return s
}

// CollapsePersistenceKey opts into browser persistence with an explicit identity.
// A nil or empty key disables storage.
func (s *Section) CollapsePersistenceKey[V string | *string | func(ctx *Context) (*string, error) | Expression[*string]](key V) *Section {
	if text, ok := any(key).(string); ok {
		s.collapsePersistenceKey = NewProp[*string](&text)
	} else {
		s.collapsePersistenceKey = NewProp[*string](key)
	}

	return s
}

// Header sets schema content below the heading and description, inside the header.
func (s *Section) Header[V []Component | *Schema | func(ctx *Context) ([]Component, error) | func(ctx *Context) (*Schema, error)](schema V) *Section {
	return s.Slot("header", schema)
}

// Footer sets schema content below the section body.
func (s *Section) Footer[V []Component | *Schema | func(ctx *Context) ([]Component, error) | func(ctx *Context) (*Schema, error)](schema V) *Section {
	return s.Slot("footer", schema)
}

// Node returns the section's type.
func (s *Section) Node() Node {
	return Node{Type: "section"}
}

// Render returns the section with its heading and description for the
// request and the form's state in ctx.
func (s *Section) Render(ctx *Context) (Node, error) {
	props := map[string]any{
		"heading":     s.heading,
		"description": MapProp(s.description, textOrNull),
	}

	if level, isFixed := s.headingLevel.Value(); !isFixed || level != HeadingLevelH2 {
		resolvedLevel, err := s.headingLevel.Resolve(ctx)
		if err != nil {
			return Node{}, err
		}
		if err := resolvedLevel.validate(); err != nil {
			return Node{}, err
		}
		props["headingLevel"] = ResolvedProp(resolvedLevel, s.headingLevel)
	}
	if aside, isFixed := s.aside.Value(); !isFixed || aside {
		props["aside"] = s.aside
	}
	if collapsible, isFixed := s.collapsible.Value(); !isFixed || collapsible {
		props["collapsible"] = s.collapsible
	}
	if collapsed, isFixed := s.collapsed.Value(); !isFixed || collapsed {
		props["collapsed"] = s.collapsed
	}
	if key, isFixed := s.collapsePersistenceKey.Value(); !isFixed || key != nil {
		props["collapsePersistenceKey"] = s.collapsePersistenceKey
	}

	return Node{Type: "section", Props: props}, nil
}

func (h HeadingLevel) validate() error {
	switch h {
	case HeadingLevelH1, HeadingLevelH2, HeadingLevelH3, HeadingLevelH4, HeadingLevelH5, HeadingLevelH6:
		return nil
	default:
		return fmt.Errorf("filament: unsupported section heading level %q", h)
	}
}
