package filament

import (
	"errors"
	"fmt"
	"net/http"
	"strings"

	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Tab is one panel inside a group of tabs.
type Tab struct {
	tabLabel[*Tab]
	panelID           Prop[string]
	icon              *Prop[string]
	iconPosition      *Prop[IconPosition]
	badge             *Prop[any]
	badgeColor        badgeDecoration[Color]
	badgeIcon         badgeDecoration[string]
	badgeIconPosition badgeDecoration[IconPosition]
	badgeTooltip      func(badge *string) any
	lazyLoadedBadge   Prop[bool]
}

// NewTab returns a panel with an optional label. Set Key for a dynamic or absent label.
func NewTab(label ...string) *Tab {
	tab := &Tab{}
	tab.tabLabel = newTabLabel(tab, label)

	return tab
}

// ID sets the panel's HTML ID independently of the header's ExtraAttributes.
func (t *Tab) ID[V string | func(ctx *Context) (string, error)](id V) *Tab {
	t.panelID = NewProp[string](id)

	return t
}

// WithoutID removes the panel ID without changing the header.
func (t *Tab) WithoutID() *Tab {
	return t.ID("")
}

// Icon sets the icon beside the tab label.
func (t *Tab) Icon[V textSetting](icon V) *Tab {
	t.icon = new(NewProp[string](icon))

	return t
}

// WithoutIcon removes the tab icon.
func (t *Tab) WithoutIcon() *Tab {
	t.icon = nil

	return t
}

// IconPosition places the icon before or after the tab label.
func (t *Tab) IconPosition[V IconPosition | func(ctx *Context) (IconPosition, error) | Expression[IconPosition]](position V) *Tab {
	t.iconPosition = new(NewProp[IconPosition](position))

	return t
}

// WithoutIconPosition restores the default position before the label.
func (t *Tab) WithoutIconPosition() *Tab {
	t.iconPosition = nil

	return t
}

type tabBadgeSetting interface {
	textSetting | int | int64 | float64 | Expression[int] | Expression[int64] | Expression[float64] |
		func(ctx *Context) (int, error) | func(ctx *Context) (int64, error) | func(ctx *Context) (float64, error) |
		func(ctx *Context) (*string, error)
}

// Badge shows a string or number beside the tab label. A callback can return a
// nil *string to hide the badge.
func (t *Tab) Badge[V tabBadgeSetting](badge V) *Tab {
	switch value := any(badge).(type) {
	case anyExpression:
		t.badge = &Prop[any]{expr: value.binding()}
	case func(*Context) (string, error):
		t.badge = tabBadgeCallback(value)
	case func(*Context) (int, error):
		t.badge = tabBadgeCallback(value)
	case func(*Context) (int64, error):
		t.badge = tabBadgeCallback(value)
	case func(*Context) (float64, error):
		t.badge = tabBadgeCallback(value)
	case func(*Context) (*string, error):
		using := NewProp[*string](value).using
		t.badge = &Prop[any]{using: func(ctx *Context) (any, error) {
			text, err := using(ctx)
			if text == nil {
				return nil, err
			}

			return *text, err
		}}
	default:
		t.badge = new(fixed(value))
	}

	return t
}

// WithoutBadge removes the badge without changing its presentation settings.
func (t *Tab) WithoutBadge() *Tab {
	t.badge = nil

	return t
}

type badgeCallback[T any] interface {
	func(ctx *Context, badge *string) (T, error) | func(ctx *Context, badge string) (T, error)
}

// BadgeColor sets the badge color. Its callback may also take the resolved badge.
func (t *Tab) BadgeColor[V Color | func(ctx *Context) (Color, error) | Expression[Color] | badgeCallback[Color]](color V) *Tab {
	t.badgeColor = decorateBadge[Color](color)

	return t
}

// WithoutBadgeColor restores the primary color.
func (t *Tab) WithoutBadgeColor() *Tab {
	t.badgeColor = nil

	return t
}

// BadgeIcon sets an icon inside the badge.
func (t *Tab) BadgeIcon[V textSetting | badgeCallback[string]](icon V) *Tab {
	t.badgeIcon = decorateBadge[string](icon)

	return t
}

// WithoutBadgeIcon removes the badge icon.
func (t *Tab) WithoutBadgeIcon() *Tab {
	t.badgeIcon = nil

	return t
}

// BadgeIconPosition places the icon before or after the badge value.
func (t *Tab) BadgeIconPosition[V IconPosition | func(ctx *Context) (IconPosition, error) | Expression[IconPosition] | badgeCallback[IconPosition]](position V) *Tab {
	t.badgeIconPosition = decorateBadge[IconPosition](position)

	return t
}

// WithoutBadgeIconPosition restores the default position before the badge value.
func (t *Tab) WithoutBadgeIconPosition() *Tab {
	t.badgeIconPosition = nil

	return t
}

// BadgeTooltip sets a hint for the badge. HTML contributes only its plain text.
func (t *Tab) BadgeTooltip[V TextContent | badgeCallback[string] | badgeCallback[HTMLString]](tooltip V) *Tab {
	switch any(tooltip).(type) {
	case HTMLString, func(*Context) (HTMLString, error), func(*Context, string) (HTMLString, error), func(*Context, *string) (HTMLString, error):
		content := decorateBadge[HTMLString](tooltip)
		t.badgeTooltip = func(badge *string) any {
			return MapProp(content(badge), func(value HTMLString) any { return value.Plain() })
		}
	default:
		content := decorateBadge[string](tooltip)
		t.badgeTooltip = func(badge *string) any { return MapProp(content(badge), wire.TextOrNull) }
	}

	return t
}

// WithoutBadgeTooltip removes the hint.
func (t *Tab) WithoutBadgeTooltip() *Tab {
	t.badgeTooltip = nil

	return t
}

// LazyLoadedBadge defers the badge and its decorations until the tab bar comes into view.
func (t *Tab) LazyLoadedBadge[V bool | func(ctx *Context) (bool, error)](lazy V) *Tab {
	t.lazyLoadedBadge = NewProp[bool](lazy)

	return t
}

// Validate checks the key without running label callbacks at startup.
func (t *Tab) Validate() error {
	if strings.TrimSpace(t.GetKey()) == "" {
		return errors.Join(t.ComponentBase.Validate(), errors.New("a tab needs Key() or a fixed label"))
	}

	return t.ComponentBase.Validate()
}

// Node identifies the tab without evaluating its badge.
func (*Tab) Node() Node { return Node{Type: "tab"} }

// Render returns the label, icon and eager badge or its loading indicator.
func (t *Tab) Render(ctx *Context) (Node, error) {
	props := t.labelProps()
	if key := t.GetKey(); strings.Contains(key, ".") {
		props["tabKey"] = key
	}
	panel, err := resolveAttributesWithID(ctx, nil, t.panelID)
	if err != nil {
		return Node{}, err
	}
	if len(panel) > 0 {
		props["extraPanelAttributes"] = panel
	}
	if t.icon != nil {
		props["icon"] = MapProp(*t.icon, wire.TextOrNull)
	}
	if t.iconPosition != nil {
		position, err := tabIconPosition(ctx, *t.iconPosition)
		if err != nil {
			return Node{}, err
		}
		props["iconPosition"] = position
	}

	lazy, err := t.lazyLoadedBadge.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	if lazy {
		props["lazyLoadedBadge"] = true
	} else if err := t.addBadgeProps(ctx, props); err != nil {
		return Node{}, err
	}

	return Node{Type: "tab", Props: props}, nil
}

// Methods exposes the badge read only when lazy loading is configured.
func (t *Tab) Methods() map[string]Method {
	if lazy, isFixed := t.lazyLoadedBadge.Value(); isFixed && !lazy {
		return nil
	}

	return map[string]Method{"getBadge": NewMethod(t.getBadge)}
}

func (t *Tab) getBadge(ctx *Context, _ struct{}) (map[string]any, error) {
	lazy, err := t.lazyLoadedBadge.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if !lazy {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}

	props := map[string]any{}
	if err := t.addBadgeProps(ctx, props); err != nil {
		return nil, err
	}

	return PrepareProps(ctx, props)
}

func (t *Tab) addBadgeProps(ctx *Context, props map[string]any) error {
	if t.badge == nil {
		return nil
	}

	value, err := t.badge.Resolve(ctx)
	if err != nil {
		return err
	}
	props["badge"] = ResolvedProp(value, *t.badge)

	var badge *string
	if value != nil {
		badge = new(fmt.Sprint(value))
	}
	if t.badgeColor != nil {
		color, err := ColorProp(ctx, t.badgeColor(badge), "tab badge")
		if err != nil {
			return err
		}
		props["badgeColor"] = color
	}
	if t.badgeIcon != nil {
		props["badgeIcon"] = MapProp(t.badgeIcon(badge), wire.TextOrNull)
	}
	if t.badgeIconPosition != nil {
		position, err := tabIconPosition(ctx, t.badgeIconPosition(badge))
		if err != nil {
			return err
		}
		props["badgeIconPosition"] = position
	}
	if t.badgeTooltip != nil {
		props["badgeTooltip"] = t.badgeTooltip(badge)
	}

	return nil
}

func tabIconPosition(ctx *Context, position Prop[IconPosition]) (any, error) {
	return OptionalChoiceProp(ctx, position, "", "icon position", IconPositionBefore, IconPositionAfter)
}

func tabBadgeCallback[T any](callback func(ctx *Context) (T, error)) *Prop[any] {
	using := NewProp[T](callback).using

	return &Prop[any]{using: func(ctx *Context) (any, error) { return using(ctx) }}
}

type badgeDecoration[T any] func(badge *string) Prop[T]

// Bind the badge per request, leaving the shared tab and its callbacks unchanged.
func decorateBadge[T any](setting any) badgeDecoration[T] {
	switch using := setting.(type) {
	case func(*Context, *string) (T, error):
		if using == nil {
			panic("filament: a badge setting takes a callback, not nil")
		}

		return func(badge *string) Prop[T] {
			return Prop[T]{using: func(ctx *Context) (T, error) {
				if badge == nil {
					return using(ctx, nil)
				}

				return using(ctx, new(*badge))
			}}
		}
	case func(*Context, string) (T, error):
		if using == nil {
			panic("filament: a badge setting takes a callback, not nil")
		}

		return func(badge *string) Prop[T] {
			var text string
			if badge != nil {
				text = *badge
			}

			return Prop[T]{using: func(ctx *Context) (T, error) { return using(ctx, text) }}
		}
	}

	prop := NewProp[T](setting)

	return func(*string) Prop[T] { return prop }
}
