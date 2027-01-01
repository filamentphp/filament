// Package infolists provides read-only entries for page and form schemas.
package infolists

import (
	"fmt"
	"slices"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
	"github.com/filamentphp/filament-laravel-go/internal/slots"
	"github.com/filamentphp/filament-laravel-go/internal/text"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// TextEntry displays a labeled value, or a list of values, as text without
// adding a form field. Without server formatting, the browser displays the
// state itself and can follow a state expression.
type TextEntry struct {
	styledListEntry[*TextEntry]
	text.Formatting[*TextEntry]

	formatting  *text.Settings
	richContent *forms.RichContent
	prose       filament.Prop[bool]
}

var _ filament.EntryStateNormalizer = (*TextEntry)(nil)

// NewTextEntry returns a text entry whose name supplies the default label and lookup path.
func NewTextEntry(name string) *TextEntry {
	entry := &TextEntry{}
	entry.listEntry = newListEntry(entry, name)
	entry.Formatting, entry.formatting = text.New(entry, text.Options{
		Component: fmt.Sprintf("text entry %q", name),
		Kind:      "text entry",
		// The browser follows the expressions of a value it displays itself.
		FollowsExpressions: true,
		State:              (*filament.Context).EntryState,
		Tooltip:            func(tooltip func(ctx *filament.Context) (string, error)) { entry.Tooltip(tooltip) },
	})

	return entry
}

// NewTextEntryFromAttribute returns a text entry named after the case, with its
// attribute's label.
func NewTextEntryFromAttribute(attributeCase filament.HasAttribute) *TextEntry {
	return filament.FromAttribute(attributeCase, NewTextEntry)
}

// FormatStateUsing formats each value on the server as text, an enum or [filament.HTMLString].
// The callback receives the value itself, such as one item of a list, which
// [filament.Context.EntryState] also returns. Each format replaces the last.
func (e *TextEntry) FormatStateUsing[T filament.SelectOptionKey](format func(ctx *filament.Context, state any) (T, error)) *TextEntry {
	if format == nil {
		return e.WithoutFormatStateUsing()
	}
	e.formatting.FormatStateUsing(func(ctx *filament.Context, state any) (any, error) { return format(ctx, state) })

	return e
}

// WithoutFormatStateUsing removes the current format, including a date or number format.
func (e *TextEntry) WithoutFormatStateUsing() *TextEntry {
	e.formatting.FormatStateUsing(nil)

	return e
}

// PrefixAction adds an action before the value.
func (e *TextEntry) PrefixAction(action filament.Component) *TextEntry {
	return e.PrefixActions([]filament.Component{action})
}

// PrefixActions adds actions before the value in registration order.
func (e *TextEntry) PrefixActions[V []filament.Component | func(ctx *filament.Context) ([]filament.Component, error)](actions V) *TextEntry {
	e.addAffixActions("prefixActions", actions)

	return e
}

// SuffixAction adds an action after the value.
func (e *TextEntry) SuffixAction(action filament.Component) *TextEntry {
	return e.SuffixActions([]filament.Component{action})
}

// SuffixActions adds actions after the value in registration order.
func (e *TextEntry) SuffixActions[V []filament.Component | func(ctx *filament.Context) ([]filament.Component, error)](actions V) *TextEntry {
	e.addAffixActions("suffixActions", actions)

	return e
}

func (e *TextEntry) addAffixActions[V []filament.Component | func(ctx *filament.Context) ([]filament.Component, error)](name string, actions V) {
	setting := filament.NewProp[[]filament.Component](actions)
	if fixed, ok := setting.Value(); ok {
		setting = filament.NewProp[[]filament.Component](slices.Clone(fixed))
	}
	if !slots.AppendEntryActions(e, name, setting) {
		e.Slot(name, actions)
	}
	slots.SmallTriggers(e, name)
}

// RichContent renders HTML or a TipTap document with the shared editor settings.
func (e *TextEntry) RichContent(content *forms.RichContent) *TextEntry {
	e.richContent = content

	return e
}

// WithoutRichContent restores ordinary text formatting.
func (e *TextEntry) WithoutRichContent() *TextEntry { return e.RichContent(nil) }

// Prose applies typography styles to rich content.
func (e *TextEntry) Prose[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](prose V) *TextEntry {
	e.prose = filament.NewProp[bool](prose)

	return e
}

// Node returns the entry's type.
func (e *TextEntry) Node() filament.Node { return filament.Node{Type: "text-entry"} }

// LocalItemSupport allows text and expressions the browser can resolve.
func (e *TextEntry) LocalItemSupport() filament.LocalItemSupport {
	if e.HasEntryCallbacks() || !e.DisplaysStateInBrowser() || e.formatting.HasCallbacks() || filament.HasCallbacks(
		e.prose, e.style.Color, e.style.Icon, e.wrap, e.listWithLineBreaks,
	) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: e}
}

// DisplaysStateInBrowser reports whether the entry sends its state without
// formatting it on the server.
func (e *TextEntry) DisplaysStateInBrowser() bool {
	return e.richContent == nil && !e.formatting.NeedsFormatting()
}

// NormalizeEntryState splits text with the separator and accepts a list of
// scalars or times, leaving out blank items.
func (e *TextEntry) NormalizeEntryState(ctx *filament.Context, state any) (any, error) {
	if e.richContent != nil {
		markup, err := e.richContent.Renderer(state).ToHTMLWithContext(ctx)
		if err != nil {
			return nil, err
		}

		return e.normalizeScalar(string(markup))
	}
	state, err := e.formatting.Split(ctx, state)
	if err != nil {
		return nil, err
	}

	return normalizeList(state, false, func(item any) (any, error) {
		if _, isTime := item.(time.Time); isTime {
			return item, nil
		}

		return e.normalizeScalar(item)
	})
}

// Render returns the entry with its state and presentation settings.
func (e *TextEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	if err := e.addValueProps(ctx, ctx.EntryState(), props); err != nil {
		return filament.Node{}, err
	}

	return filament.Node{Type: "text-entry", Props: props}, nil
}

type textEntryItem struct {
	text.Item
	Color     any `json:"color"`
	Icon      any `json:"icon"`
	IconColor any `json:"iconColor"`
	URL       any `json:"url"`
	Tooltip   any `json:"tooltip"`
}

// addValueProps adds the text settings, leaving out those at the browser's default.
func (e *TextEntry) addValueProps(ctx *filament.Context, state any, props map[string]any) error {
	list, isList := state.([]any)
	options := e.displayOptions(ctx)
	// The browser can't format a newly selected enum from its stored key.
	if state == nil && slices.ContainsFunc(options, enums.IsOption) {
		props["state"] = nil
	}
	value, label := enums.Resolve(ctx, state, options)
	if e.richContent != nil {
		props["richContent"] = true
	}

	if isList {
		// Each item resolves its own link, tooltip, color and icon.
		props["tooltip"], props["url"] = nil, nil
	} else {
		if _, _, err := e.styleProps(ctx, props, value, "text entry"); err != nil {
			return err
		}
		if err := e.formatting.IconColorProp(ctx, props); err != nil {
			return err
		}
	}

	display, err := e.formatting.Props(ctx, props, e.listWithLineBreaks, e.richContent != nil)
	if err != nil {
		return err
	}
	if _, err := optional(ctx, props, "wrap", e.wrap, true); err != nil {
		return err
	}
	if _, err := optional(ctx, props, "prose", e.prose, false); err != nil {
		return err
	}
	if isList {
		if list, err = e.formatting.LimitList(ctx, props, list, display); err != nil {
			return err
		}
	}

	switch _, isTime := state.(time.Time); {
	case state == nil:
	case isList:
		items := make([]textEntryItem, len(list))
		for index, value := range list {
			if items[index], err = e.listItem(ctx, value, display.HTML, options); err != nil {
				return err
			}
		}
		props["items"] = items
	case label == "" && e.DisplaysStateInBrowser() && !isTime:
	default:
		// A single value takes its color, icon, link and tooltip from the
		// entry's props, which follow their expressions.
		item, err := e.formatItem(ctx, state, display.HTML, label)
		if err != nil {
			return err
		}
		props["items"] = []textEntryItem{{Item: item}}
	}
	// Server-built items replace the state, which may hold text a formatter hides.
	if _, built := props["items"]; built {
		props["state"] = nil
	}

	return nil
}

// listItem formats one item of a list, running callbacks with the item as the entry state.
func (e *TextEntry) listItem(ctx *filament.Context, value any, html bool, options []filament.SelectOption) (textEntryItem, error) {
	ctx = e.EntryValueContext(ctx, value)
	source, label := enums.Resolve(ctx, value, options)
	formatted, err := e.formatItem(ctx, value, html, label)
	item := textEntryItem{Item: formatted}
	if err != nil {
		return item, err
	}
	color, icon, err := e.style.Resolve(ctx, source, "text entry")
	if err != nil {
		return item, err
	}
	iconColor, err := e.formatting.IconColor(ctx)
	if err != nil {
		return item, err
	}
	url, tooltip, err := e.EntryLink(ctx)
	if err != nil {
		return item, err
	}
	item.Color, item.Icon, item.IconColor = wire.TextOrNull(string(color)), wire.TextOrNull(icon), wire.TextOrNull(string(iconColor))
	item.URL, item.Tooltip = wire.TextOrNull(url), wire.TextOrNull(tooltip)

	return item, nil
}

// formatItem renders rich content as HTML unless a format replaces it.
func (e *TextEntry) formatItem(ctx *filament.Context, value any, html bool, label string) (text.Item, error) {
	if markup, ok := value.(string); e.richContent != nil && ok && !e.formatting.FormatsState() {
		value, label = text.HTML{HTMLString: filament.HTMLString(markup)}, ""
	}

	return e.formatting.FormatItem(ctx, value, html, label)
}
