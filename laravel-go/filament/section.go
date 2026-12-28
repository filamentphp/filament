package filament

import (
	"errors"
	"fmt"

	"go.laravel.com/str"

	"github.com/filamentphp/filament-laravel-go/internal/slots"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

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

	heading          Prop[string]
	description      Prop[string]
	label            Prop[string]
	headingLevel     Prop[HeadingLevel]
	icon             Prop[string]
	iconColor        Prop[Color]
	iconSize         Prop[IconSize]
	aside            Prop[bool]
	contentBefore    Prop[bool]
	collapsible      Prop[bool]
	collapsibleSet   bool
	collapsed        Prop[bool]
	persistCollapsed Prop[bool]
	compact          Prop[bool]
	secondary        Prop[bool]
	divided          Prop[bool]
	contained        Prop[bool]
}

// NewSection returns a section with this heading: a string, a callback or an
// [Expression], as [Section.Heading] takes. An empty heading is left out.
func NewSection[V string | func(ctx *Context) (string, error) | Expression[string]](heading V) *Section {
	section := &Section{
		heading:      NewProp[string](heading),
		headingLevel: NewProp[HeadingLevel](HeadingLevelH2),
		contained:    NewProp[bool](true),
	}
	section.ComponentBase = NewComponentBase(section)
	slots.BindLabel(section, &section.label)

	return section
}

// Heading sets the heading: a string, a callback that works it out from
// ctx each time the section renders, or an [Expression] the browser follows as the
// user changes the form. An empty heading is left out.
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

// Label sets a label above the section, between the BeforeLabel and
// AfterLabel slots, as Heading takes it. An empty label is left out.
func (s *Section) Label[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Section {
	s.label = NewProp[string](label)

	return s
}

// HeadingLevel sets the semantic heading level, defaulting to HeadingLevelH2:
// a level, a callback or an expression. This does not change its appearance.
func (s *Section) HeadingLevel[V HeadingLevel | func(ctx *Context) (HeadingLevel, error) | Expression[HeadingLevel]](level V) *Section {
	s.headingLevel = NewProp[HeadingLevel](level)

	return s
}

// Icon sets the icon beside the heading, such as [HeroiconAcademicCap]:
// a name, a callback or an expression. An empty name shows none.
func (s *Section) Icon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) *Section {
	s.icon = NewProp[string](icon)

	return s
}

// IconColor sets the color of the icon: a [Color], a callback or an
// expression. An empty color is left out.
func (s *Section) IconColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Section {
	s.iconColor = NewProp[Color](color)

	return s
}

// IconSize sets the size of the icon, [IconSizeSmall],
// [IconSizeMedium] or [IconSizeLarge], the default: a size,
// a callback or an expression. An empty size is left out, and any other
// size fails the render.
func (s *Section) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *Section {
	s.iconSize = NewProp[IconSize](size)

	return s
}

// Aside places the header beside the content when the section is at least 64rem
// wide, and above it otherwise: a flag, a callback or an expression. Defaults to false.
func (s *Section) Aside[V bool | func(ctx *Context) (bool, error) | Expression[bool]](aside V) *Section {
	s.aside = NewProp[bool](aside)

	return s
}

// ContentBefore places the content before the header when it is aside. Defaults to false.
func (s *Section) ContentBefore[V bool | func(ctx *Context) (bool, error) | Expression[bool]](contentBefore V) *Section {
	s.contentBefore = NewProp[bool](contentBefore)

	return s
}

// Collapsible allows browser expansion and collapse, independently of the initial state.
func (s *Section) Collapsible[V bool | func(ctx *Context) (bool, error) | Expression[bool]](collapsible V) *Section {
	s.collapsible = NewProp[bool](collapsible)
	s.collapsibleSet = true

	return s
}

// Collapsed sets the initial presentation without changing child form
// participation. Unless Collapsible was set, even to false, it also makes
// the section collapsible.
func (s *Section) Collapsed[V bool | func(ctx *Context) (bool, error) | Expression[bool]](collapsed V) *Section {
	s.collapsed = NewProp[bool](collapsed)
	if !s.collapsibleSet {
		s.Collapsible(true)
	}

	return s
}

// PersistCollapsed remembers the user's choice in the browser, under the
// section's absolute key, so the section needs a Key or a fixed heading to
// infer one from, as GetKey describes. Defaults to false.
func (s *Section) PersistCollapsed[V bool | func(ctx *Context) (bool, error) | Expression[bool]](persist V) *Section {
	s.persistCollapsed = NewProp[bool](persist)

	return s
}

// Compact uses less padding. Defaults to false.
func (s *Section) Compact[V bool | func(ctx *Context) (bool, error) | Expression[bool]](compact V) *Section {
	s.compact = NewProp[bool](compact)

	return s
}

// Secondary uses a less contrasting background. Defaults to false.
func (s *Section) Secondary[V bool | func(ctx *Context) (bool, error) | Expression[bool]](secondary V) *Section {
	s.secondary = NewProp[bool](secondary)

	return s
}

// Divided divides the content's components from each other. Defaults to false.
func (s *Section) Divided[V bool | func(ctx *Context) (bool, error) | Expression[bool]](divided V) *Section {
	s.divided = NewProp[bool](divided)

	return s
}

// Contained draws the section as a card. Defaults to true.
func (s *Section) Contained[V bool | func(ctx *Context) (bool, error) | Expression[bool]](contained V) *Section {
	s.contained = NewProp[bool](contained)

	return s
}

// AfterHeader sets text, components, a schema or a callback returning one of
// them after the heading and description, inside the header.
func (s *Section) AfterHeader[V SlotContent](content V) *Section {
	return s.Slot("afterHeader", content)
}

// WithoutAfterHeader removes the content after the heading and description.
func (s *Section) WithoutAfterHeader() *Section {
	slots.Without(s, "afterHeader")

	return s
}

// Footer sets schema content below the section body.
func (s *Section) Footer[V SlotContent](content V) *Section {
	return s.Slot("footer", content)
}

// WithoutFooter removes the content below the section body.
func (s *Section) WithoutFooter() *Section {
	slots.Without(s, "footer")

	return s
}

// BeforeLabel sets schema content before the label, above the section.
func (s *Section) BeforeLabel[V SlotContent](content V) *Section {
	s.Slot("beforeLabel", content)
	slots.SmallTriggers(s, "beforeLabel")

	return s
}

// WithoutBeforeLabel removes the content before the label.
func (s *Section) WithoutBeforeLabel() *Section {
	slots.Without(s, "beforeLabel")

	return s
}

// AfterLabel sets schema content after the label, above the section.
func (s *Section) AfterLabel[V SlotContent](content V) *Section {
	s.Slot("afterLabel", content)
	slots.SmallTriggers(s, "afterLabel")

	return s
}

// WithoutAfterLabel removes the content after the label.
func (s *Section) WithoutAfterLabel() *Section {
	slots.Without(s, "afterLabel")

	return s
}

// AboveContent sets schema content above the section.
func (s *Section) AboveContent[V SlotContent](content V) *Section {
	s.Slot("aboveContent", content)
	slots.SmallTriggers(s, "aboveContent")

	return s
}

// WithoutAboveContent removes the content above the section.
func (s *Section) WithoutAboveContent() *Section {
	slots.Without(s, "aboveContent")

	return s
}

// BelowContent sets schema content below the section.
func (s *Section) BelowContent[V SlotContent](content V) *Section {
	s.Slot("belowContent", content)
	slots.SmallTriggers(s, "belowContent")

	return s
}

// WithoutBelowContent removes the content below the section.
func (s *Section) WithoutBelowContent() *Section {
	slots.Without(s, "belowContent")

	return s
}

// GetKey returns the key given to [ComponentBase.Key]. Without one, a section
// that needs a key infers it from a fixed heading and its state path, such as
// "billing::section" or "billing::settings::section". Other sections return "".
func (s *Section) GetKey() string {
	return s.componentBase().key
}

// componentBase gives the page the section's settings with the key GetKey returns.
func (s *Section) componentBase() *componentSettings {
	settings := s.ComponentBase.componentBase()
	if settings.key != "" || !s.needsKey(settings) {
		return settings
	}

	key := settings.headingKey(s.heading, "section")
	if key == "" {
		return settings
	}

	inferred := *settings
	inferred.key = key

	return &inferred
}

func (c *componentSettings) headingKey(heading Prop[string], kind string) string {
	text, isFixed := heading.Value()
	if !isFixed {
		return ""
	}
	slug := str.Slug(str.ASCII(text))
	if slug == "" {
		return ""
	}
	if c.statePath != "" {
		return slug + "::" + c.statePath + "::" + kind
	}

	return slug + "::" + kind
}

// needsKey reports whether the section uses a key to address itself or its
// content, which an ordinary section doesn't.
func (s *Section) needsKey(settings *componentSettings) bool {
	persist, isFixed := s.persistCollapsed.Value()

	return !isFixed || persist || settings.needsKey()
}

// Validate reports a section that persists whether it's collapsed without a
// Key() or a fixed heading to infer one from, and the relationship problems of
// [ComponentBase.Validate].
func (s *Section) Validate() error {
	if persist, isFixed := s.persistCollapsed.Value(); s.GetKey() != "" || (isFixed && !persist) {
		return s.ComponentBase.Validate()
	}

	return errors.Join(errors.New("it persists its collapsed state, so it needs Key() or a fixed heading"), s.ComponentBase.Validate())
}

// LocalItemSupport allows sections whose presentation the browser can resolve.
func (s *Section) LocalItemSupport() LocalItemSupport {
	if HasCallbacks(s.heading, s.description, s.label, s.headingLevel, s.icon,
		s.iconColor, s.iconSize, s.aside, s.contentBefore, s.collapsible, s.collapsed,
		s.persistCollapsed, s.compact, s.secondary, s.divided, s.contained) {
		return LocalItemSupport{}
	}

	return LocalItemSupport{Component: s}
}

// Node returns the section's type.
func (s *Section) Node() Node {
	return Node{Type: "section"}
}

// Render returns the section with its heading and description for the
// request and the form's state in ctx.
func (s *Section) Render(ctx *Context) (Node, error) {
	props := map[string]any{
		"heading":     MapProp(s.heading, wire.TextOrNull),
		"description": MapProp(s.description, wire.TextOrNull),
	}

	if label, isFixed := s.label.Value(); !isFixed || label != "" {
		props["label"] = MapProp(s.label, wire.TextOrNull)
	}
	if level, isFixed := s.headingLevel.Value(); !isFixed || level != HeadingLevelH2 {
		prop, err := HeadingLevelProp(ctx, s.headingLevel, "section")
		if err != nil {
			return Node{}, err
		}
		props["headingLevel"] = prop
	}
	if icon, isFixed := s.icon.Value(); !isFixed || icon != "" {
		props["icon"] = MapProp(s.icon, wire.TextOrNull)
	}
	if color, isFixed := s.iconColor.Value(); !isFixed || color != "" {
		prop, err := ColorProp(ctx, s.iconColor, "section icon")
		if err != nil {
			return Node{}, err
		}
		props["iconColor"] = prop
	}
	if size, isFixed := s.iconSize.Value(); !isFixed || size != "" {
		prop, err := IconSizeProp(ctx, s.iconSize, "section", IconSizeSmall, IconSizeMedium, IconSizeLarge)
		if err != nil {
			return Node{}, err
		}
		props["iconSize"] = prop
	}
	if collapsible, isFixed := s.collapsible.Value(); !isFixed || collapsible {
		props["collapsible"] = s.collapsible
	}
	for _, flag := range []struct {
		name    string
		setting Prop[bool]
	}{
		{"aside", s.aside},
		{"contentBefore", s.contentBefore},
		{"collapsed", s.collapsed},
		{"persistCollapsed", s.persistCollapsed},
		{"compact", s.compact},
		{"secondary", s.secondary},
		{"divided", s.divided},
	} {
		if value, isFixed := flag.setting.Value(); !isFixed || value {
			props[flag.name] = flag.setting
		}
	}
	if contained, isFixed := s.contained.Value(); !isFixed || !contained {
		props["contained"] = s.contained
	}

	return Node{Type: "section", Props: props}, nil
}

// HeadingLevelProp resolves the heading level and checks that it is an HTML heading.
func HeadingLevelProp(ctx *Context, setting Prop[HeadingLevel], component string) (any, error) {
	level, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	switch level {
	case HeadingLevelH1, HeadingLevelH2, HeadingLevelH3, HeadingLevelH4, HeadingLevelH5, HeadingLevelH6:
		return ResolvedProp(level, setting), nil
	default:
		return nil, fmt.Errorf("filament: unsupported %s heading level %q", component, level)
	}
}
