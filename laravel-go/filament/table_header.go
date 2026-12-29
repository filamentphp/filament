package filament

import (
	"fmt"
	"net/http"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/web"
)

// HeaderActionsPosition places the actions relative to the table heading.
type HeaderActionsPosition string

const (
	// HeaderActionsPositionAdaptive puts the actions beside the heading and wraps them below it on narrow tables, as by default.
	HeaderActionsPositionAdaptive HeaderActionsPosition = "adaptive"
	// HeaderActionsPositionBottom puts the actions below the heading at every width.
	HeaderActionsPositionBottom HeaderActionsPosition = "bottom"
)

// Header replaces everything above the records. An empty schema hides the area.
func (t *Table) Header[V SlotContent](content V) *Table {
	return t.Slot("header", content)
}

// WithoutHeader restores the default heading, actions and controls.
func (t *Table) WithoutHeader() *Table {
	t.withoutSlot("header")

	return t
}

// Footer replaces the pagination area below the records.
func (t *Table) Footer[V SlotContent](content V) *Table {
	return t.Slot("footer", content)
}

// WithoutFooter restores the default pagination area.
func (t *Table) WithoutFooter() *Table {
	t.withoutSlot("footer")

	return t
}

// Heading sets the text or HTML above the table.
func (t *Table) Heading[V TextContent](heading V) *Table {
	t.heading = TextContentProp(heading)

	return t
}

// WithoutHeading removes the table heading.
func (t *Table) WithoutHeading() *Table {
	t.heading = nil

	return t
}

// Description sets supporting text or HTML below the heading.
func (t *Table) Description[V TextContent](description V) *Table {
	t.description = TextContentProp(description)

	return t
}

// WithoutDescription removes the table description.
func (t *Table) WithoutDescription() *Table {
	t.description = nil

	return t
}

// HeadingLevel sets the semantic heading level, defaulting to HeadingLevelH2.
func (t *Table) HeadingLevel[V HeadingLevel | func(*Context) (HeadingLevel, error) | Expression[HeadingLevel]](level V) *Table {
	t.headingLevel = NewProp[HeadingLevel](level)

	return t
}

// HeaderActionsPosition moves the actions below the heading at every width or only on narrow tables.
func (t *Table) HeaderActionsPosition[V HeaderActionsPosition | func(*Context) (HeaderActionsPosition, error)](position V) *Table {
	t.headerActionsPosition = NewProp[HeaderActionsPosition](position)

	return t
}

// WithoutHeaderActionsPosition restores adaptive positioning.
func (t *Table) WithoutHeaderActionsPosition() *Table {
	return t.HeaderActionsPosition(HeaderActionsPositionAdaptive)
}

// HeaderActions replaces the actions and groups beside the heading.
func (t *Table) HeaderActions(actions ...ActionGroupItem) *Table {
	t.withoutSlot("headerActions")

	return t.PushHeaderActions(actions...)
}

// PushHeaderActions appends actions and groups beside the heading.
func (t *Table) PushHeaderActions(actions ...ActionGroupItem) *Table {
	return t.pushActions("headerActions", actions)
}

// ToolbarActions replaces the actions and groups alongside the table controls.
func (t *Table) ToolbarActions(actions ...ActionGroupItem) *Table {
	t.withoutSlot("toolbarActions")

	return t.PushToolbarActions(actions...)
}

// PushToolbarActions appends actions and groups alongside the table controls.
func (t *Table) PushToolbarActions(actions ...ActionGroupItem) *Table {
	return t.pushActions("toolbarActions", actions)
}

func (t *Table) pushActions(name string, actions []ActionGroupItem) *Table {
	if len(actions) == 0 {
		return t
	}
	var components []Component
	for _, slot := range t.slots {
		if slot.name == name {
			components = slices.Clip(slot.schema.value.children())
		}
	}
	for _, action := range actions {
		if nilResourceDefinition(action) {
			panic("filament: a table action cannot be nil")
		}
		components = append(components, action)
	}

	return t.Slot(name, components)
}

func (t *Table) headerProps(ctx *Context, props map[string]any) error {
	for name, setting := range map[string]any{"heading": t.heading, "description": t.description} {
		switch text := setting.(type) {
		case Prop[string]:
			value, err := text.Resolve(ctx)
			if err != nil {
				return err
			}
			props[name] = OptionalProp(value, text, "")
		case Prop[HTMLString]:
			props[name] = text
		}
	}
	if level, fixed := t.headingLevel.Value(); !fixed || level != HeadingLevelH2 {
		prop, err := HeadingLevelProp(ctx, t.headingLevel, "table")
		if err != nil {
			return err
		}
		props["headingLevel"] = prop
	}
	position, err := t.headerActionsPosition.Resolve(ctx)
	if err != nil {
		return err
	}
	switch position {
	case HeaderActionsPositionAdaptive:
	case HeaderActionsPositionBottom:
		props["headerActionsPosition"] = position
	default:
		return fmt.Errorf("filament: unsupported header actions position [%s]", position)
	}

	return nil
}

func resolveTableFilters(ctx *Context) (map[string]any, error) {
	table, index := owningTable(ctx)
	if table == nil {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	input := memoOf(ctx).method.Table
	_, row := input["key"]
	_, bulk := input["selection"]
	if row || bulk {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	here := ctx.where.tree.contextFor(ctx, index, ctx.State)
	arguments, err := decodeMethodArguments[tableArguments](here, input)
	if err != nil {
		return nil, err
	}
	selected, err := table.selectedRecords(here, arguments, resolveActionFilters)
	if err != nil {
		return nil, err
	}

	return selected.selection.options.Filters, nil
}
