// Package schemas provides layout and content components for any schema.
package schemas

import (
	"errors"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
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

// Section groups components under a heading. It embeds [filament.ComponentBase] for
// its key, state path, components, hook and whether it's hidden or disabled.
type Section struct {
	filament.ComponentBase[*Section]

	heading          filament.Prop[string]
	description      filament.Prop[string]
	label            filament.Prop[string]
	headingLevel     filament.Prop[HeadingLevel]
	icon             filament.Prop[string]
	iconColor        filament.Prop[filament.Color]
	iconSize         filament.Prop[filament.IconSize]
	aside            filament.Prop[bool]
	contentBefore    filament.Prop[bool]
	collapsible      filament.Prop[bool]
	collapsibleSet   bool
	collapsed        filament.Prop[bool]
	persistCollapsed filament.Prop[bool]
	compact          filament.Prop[bool]
	secondary        filament.Prop[bool]
	divided          filament.Prop[bool]
	contained        filament.Prop[bool]
}

// NewSection returns a section with this heading: a string, a callback or an
// [filament.Expression], as [Section.Heading] takes. An empty heading is left out.
func NewSection[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](heading V) *Section {
	section := &Section{
		heading:      filament.NewProp[string](heading),
		headingLevel: filament.NewProp[HeadingLevel](HeadingLevelH2),
		contained:    filament.NewProp[bool](true),
	}
	section.ComponentBase = filament.NewComponentBase(section)
	slots.BindLabel(section, &section.label)

	return section
}

// Heading sets the heading: a string, a callback that works it out from
// ctx each time the section renders, or an [filament.Expression] the browser follows as the
// user changes the form. An empty heading is left out.
func (s *Section) Heading[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](heading V) *Section {
	s.heading = filament.NewProp[string](heading)

	return s
}

// Description sets the text shown under the heading, as Heading
// takes it. An empty description is left out.
func (s *Section) Description[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](description V) *Section {
	s.description = filament.NewProp[string](description)

	return s
}

// Label sets a label above the section, between the BeforeLabel and
// AfterLabel slots, as Heading takes it. An empty label is left out.
func (s *Section) Label[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Section {
	s.label = filament.NewProp[string](label)

	return s
}

// HeadingLevel sets the semantic heading level, defaulting to HeadingLevelH2:
// a level, a callback or an expression. This does not change its appearance.
func (s *Section) HeadingLevel[V HeadingLevel | func(ctx *filament.Context) (HeadingLevel, error) | filament.Expression[HeadingLevel]](level V) *Section {
	s.headingLevel = filament.NewProp[HeadingLevel](level)

	return s
}

// Icon sets the icon beside the heading, such as a [filament.Heroicon]
// constant: a name, a callback or an expression. An empty name shows none.
func (s *Section) Icon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *Section {
	s.icon = filament.NewProp[string](icon)

	return s
}

// IconColor sets the color of the icon: a [filament.Color], a callback or an
// expression. An empty color is left out.
func (s *Section) IconColor[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *Section {
	s.iconColor = filament.NewProp[filament.Color](color)

	return s
}

// IconSize sets the size of the icon, [filament.IconSizeSmall],
// [filament.IconSizeMedium] or [filament.IconSizeLarge], the default: a size,
// a callback or an expression. An empty size is left out, and any other
// size fails the render.
func (s *Section) IconSize[V filament.IconSize | func(ctx *filament.Context) (filament.IconSize, error) | filament.Expression[filament.IconSize]](size V) *Section {
	s.iconSize = filament.NewProp[filament.IconSize](size)

	return s
}

// Aside places the header beside the content when the section is at least 64rem
// wide, and above it otherwise: a flag, a callback or an expression. Defaults to false.
func (s *Section) Aside[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](aside V) *Section {
	s.aside = filament.NewProp[bool](aside)

	return s
}

// ContentBefore places the content before the header when it is aside. Defaults to false.
func (s *Section) ContentBefore[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](contentBefore V) *Section {
	s.contentBefore = filament.NewProp[bool](contentBefore)

	return s
}

// Collapsible allows browser expansion and collapse, independently of the initial state.
func (s *Section) Collapsible[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](collapsible V) *Section {
	s.collapsible = filament.NewProp[bool](collapsible)
	s.collapsibleSet = true

	return s
}

// Collapsed sets the initial presentation without changing child form
// participation. Unless Collapsible was set, even to false, it also makes
// the section collapsible.
func (s *Section) Collapsed[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](collapsed V) *Section {
	s.collapsed = filament.NewProp[bool](collapsed)
	if !s.collapsibleSet {
		s.Collapsible(true)
	}

	return s
}

// PersistCollapsed remembers the user's choice in the browser, under the
// section's absolute key, so the section needs a Key. Defaults to false.
func (s *Section) PersistCollapsed[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](persist V) *Section {
	s.persistCollapsed = filament.NewProp[bool](persist)

	return s
}

// Compact uses less padding. Defaults to false.
func (s *Section) Compact[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](compact V) *Section {
	s.compact = filament.NewProp[bool](compact)

	return s
}

// Secondary uses a less contrasting background. Defaults to false.
func (s *Section) Secondary[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](secondary V) *Section {
	s.secondary = filament.NewProp[bool](secondary)

	return s
}

// Divided divides the content's components from each other. Defaults to false.
func (s *Section) Divided[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](divided V) *Section {
	s.divided = filament.NewProp[bool](divided)

	return s
}

// Contained draws the section as a card. Defaults to true.
func (s *Section) Contained[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](contained V) *Section {
	s.contained = filament.NewProp[bool](contained)

	return s
}

type slotContent interface {
	string | []filament.Component | *filament.Schema | func(ctx *filament.Context) (string, error) | func(ctx *filament.Context) ([]filament.Component, error) | func(ctx *filament.Context) (*filament.Schema, error)
}

func (s *Section) contentSlot[V slotContent](name string, content V) *Section {
	switch content := any(content).(type) {
	case string:
		return s.Slot(name, []filament.Component{NewText(content)})
	case func(*filament.Context) (string, error):
		return s.Slot(name, func(ctx *filament.Context) ([]filament.Component, error) {
			text, err := content(ctx)

			return []filament.Component{NewText(text)}, err
		})
	case []filament.Component:
		return s.Slot(name, content)
	case *filament.Schema:
		return s.Slot(name, content)
	case func(*filament.Context) ([]filament.Component, error):
		return s.Slot(name, content)
	case func(*filament.Context) (*filament.Schema, error):
		return s.Slot(name, content)
	}

	panic("filament: invalid slot content")
}

// AfterHeader sets text, components, a schema or a callback returning one of
// them after the heading and description, inside the header.
func (s *Section) AfterHeader[V slotContent](content V) *Section {
	return s.contentSlot("afterHeader", content)
}

// WithoutAfterHeader removes the content after the heading and description.
func (s *Section) WithoutAfterHeader() *Section {
	slots.Without(s, "afterHeader")

	return s
}

// Footer sets schema content below the section body.
func (s *Section) Footer[V slotContent](content V) *Section {
	return s.contentSlot("footer", content)
}

// WithoutFooter removes the content below the section body.
func (s *Section) WithoutFooter() *Section {
	slots.Without(s, "footer")

	return s
}

// BeforeLabel sets schema content before the label, above the section.
func (s *Section) BeforeLabel[V slotContent](content V) *Section {
	s.contentSlot("beforeLabel", content)
	slots.SmallTriggers(s, "beforeLabel")

	return s
}

// WithoutBeforeLabel removes the content before the label.
func (s *Section) WithoutBeforeLabel() *Section {
	slots.Without(s, "beforeLabel")

	return s
}

// AfterLabel sets schema content after the label, above the section.
func (s *Section) AfterLabel[V slotContent](content V) *Section {
	s.contentSlot("afterLabel", content)
	slots.SmallTriggers(s, "afterLabel")

	return s
}

// WithoutAfterLabel removes the content after the label.
func (s *Section) WithoutAfterLabel() *Section {
	slots.Without(s, "afterLabel")

	return s
}

// AboveContent sets schema content above the section.
func (s *Section) AboveContent[V slotContent](content V) *Section {
	s.contentSlot("aboveContent", content)
	slots.SmallTriggers(s, "aboveContent")

	return s
}

// WithoutAboveContent removes the content above the section.
func (s *Section) WithoutAboveContent() *Section {
	slots.Without(s, "aboveContent")

	return s
}

// BelowContent sets schema content below the section.
func (s *Section) BelowContent[V slotContent](content V) *Section {
	s.contentSlot("belowContent", content)
	slots.SmallTriggers(s, "belowContent")

	return s
}

// WithoutBelowContent removes the content below the section.
func (s *Section) WithoutBelowContent() *Section {
	slots.Without(s, "belowContent")

	return s
}

// Validate reports a section that persists whether it's collapsed without a
// Key(), and the relationship problems of [filament.ComponentBase.Validate].
func (s *Section) Validate() error {
	if persist, isFixed := s.persistCollapsed.Value(); s.GetKey() != "" || (isFixed && !persist) {
		return s.ComponentBase.Validate()
	}

	return errors.Join(errors.New("it persists its collapsed state, so it needs Key()"), s.ComponentBase.Validate())
}

// LocalItemSupport allows sections whose presentation the browser can resolve.
func (s *Section) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(s.heading, s.description, s.label, s.headingLevel, s.icon,
		s.iconColor, s.iconSize, s.aside, s.contentBefore, s.collapsible, s.collapsed,
		s.persistCollapsed, s.compact, s.secondary, s.divided, s.contained) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: s}
}

// Node returns the section's type.
func (s *Section) Node() filament.Node {
	return filament.Node{Type: "section"}
}

// Render returns the section with its heading and description for the
// request and the form's state in ctx.
func (s *Section) Render(ctx *filament.Context) (filament.Node, error) {
	props := map[string]any{
		"heading":     filament.MapProp(s.heading, wire.TextOrNull),
		"description": filament.MapProp(s.description, wire.TextOrNull),
	}

	if label, isFixed := s.label.Value(); !isFixed || label != "" {
		props["label"] = filament.MapProp(s.label, wire.TextOrNull)
	}
	if level, isFixed := s.headingLevel.Value(); !isFixed || level != HeadingLevelH2 {
		resolvedLevel, err := s.headingLevel.Resolve(ctx)
		if err != nil {
			return filament.Node{}, err
		}
		if err := resolvedLevel.validate(); err != nil {
			return filament.Node{}, err
		}
		props["headingLevel"] = filament.ResolvedProp(resolvedLevel, s.headingLevel)
	}
	if icon, isFixed := s.icon.Value(); !isFixed || icon != "" {
		props["icon"] = filament.MapProp(s.icon, wire.TextOrNull)
	}
	if color, isFixed := s.iconColor.Value(); !isFixed || color != "" {
		prop, err := filament.ColorProp(ctx, s.iconColor, "section icon")
		if err != nil {
			return filament.Node{}, err
		}
		props["iconColor"] = prop
	}
	if size, isFixed := s.iconSize.Value(); !isFixed || size != "" {
		prop, err := filament.IconSizeProp(ctx, s.iconSize, "section", filament.IconSizeSmall, filament.IconSizeMedium, filament.IconSizeLarge)
		if err != nil {
			return filament.Node{}, err
		}
		props["iconSize"] = prop
	}
	if collapsible, isFixed := s.collapsible.Value(); !isFixed || collapsible {
		props["collapsible"] = s.collapsible
	}
	for _, flag := range []struct {
		name    string
		setting filament.Prop[bool]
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

	return filament.Node{Type: "section", Props: props}, nil
}

func (h HeadingLevel) validate() error {
	switch h {
	case HeadingLevelH1, HeadingLevelH2, HeadingLevelH3, HeadingLevelH4, HeadingLevelH5, HeadingLevelH6:
		return nil
	default:
		return fmt.Errorf("filament: unsupported section heading level %q", h)
	}
}
