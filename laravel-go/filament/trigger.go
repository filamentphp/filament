package filament

import (
	"maps"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Trigger is how an action or an action group is drawn: a [Button], [Link],
// [IconButton], [Badge] or [DropdownItem], which schemas.NewButton() and the
// other schemas constructors make. Settings that only change the drawing
// belong to it. The label, color and icon stay on the action, since they
// also present its modal.
type Trigger interface {
	// Shared sets what every kind of trigger has, such as a tooltip, for a
	// callback that doesn't know which kind it gets.
	Shared() SharedTriggerSettings
	kind() string
	settings() *triggerSettings
}

// SharedTriggerSettings sets what every kind of [Trigger] has on a trigger of
// any kind.
type SharedTriggerSettings struct{ trigger Trigger }

// Tooltip supplements the accessible label with a hint.
func (b SharedTriggerSettings) Tooltip[V textSetting](tooltip V) Trigger {
	b.trigger.settings().tooltip(tooltip)

	return b.trigger
}

// IconSize sets the icon size: small, medium or large.
func (b SharedTriggerSettings) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) Trigger {
	b.trigger.settings().iconSize(size)

	return b.trigger
}

// triggerSettings are a trigger's props, flat beside the action's own.
type triggerSettings struct{ options actionOptions }

func (s *triggerSettings) settings() *triggerSettings { return s }

func (s *triggerSettings) tooltip[V textSetting](tooltip V) {
	s.options.set("tooltip", MapProp(NewProp[string](tooltip), wire.TextOrNull))
}

func (s *triggerSettings) iconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) {
	s.options.set("iconSize", actionChoice[IconSize]{NewProp[IconSize](size), []IconSize{IconSizeSmall, IconSizeMedium, IconSizeLarge}})
}

func (s *triggerSettings) size[V Size | func(ctx *Context) (Size, error) | Expression[Size]](size V) {
	s.options.set("size", actionChoice[Size]{NewProp[Size](size), []Size{SizeExtraSmall, SizeSmall, SizeMedium, SizeLarge, SizeExtraLarge}})
}

func (s *triggerSettings) iconPosition[V IconPosition | func(ctx *Context) (IconPosition, error) | Expression[IconPosition]](position V) {
	s.options.set("iconPosition", actionChoice[IconPosition]{NewProp[IconPosition](position), []IconPosition{IconPositionBefore, IconPositionAfter}})
}

func (s *triggerSettings) hiddenLabel[V flagSetting](hidden V) {
	s.options.set("hiddenLabel", NewProp[bool](hidden))
}

func (s *triggerSettings) badge[V textSetting](badge V) {
	s.options.set("badge", MapProp(NewProp[string](badge), wire.TextOrNull))
}

func (s *triggerSettings) badgeColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) {
	s.options.set("badgeColor", NewProp[Color](color))
}

// triggerName names a kind of trigger in an error.
func triggerName(trigger Trigger) string {
	switch trigger.(type) {
	case *IconButton:
		return "icon button"
	case *DropdownItem:
		return "dropdown item"
	}

	return trigger.kind()
}

// triggerProps returns the trigger's kind and settings as action props.
func triggerProps(trigger Trigger) map[string]any {
	props := map[string]any{"trigger": trigger.kind()}
	maps.Copy(props, trigger.settings().options)

	return props
}

// cloneTrigger copies a trigger that several actions and requests can share,
// so its callbacks change only the copy.
func cloneTrigger(trigger Trigger) Trigger {
	switch trigger := trigger.(type) {
	case *Button:
		clone := *trigger
		clone.options = maps.Clone(trigger.options)

		return &clone
	case *Link:
		clone := *trigger
		clone.options = maps.Clone(trigger.options)

		return &clone
	case *IconButton:
		clone := *trigger
		clone.options = maps.Clone(trigger.options)

		return &clone
	case *Badge:
		clone := *trigger
		clone.options = maps.Clone(trigger.options)

		return &clone
	case *DropdownItem:
		clone := *trigger
		clone.options = maps.Clone(trigger.options)

		return &clone
	}

	return trigger
}

// Button is a trigger drawn as a button, the default for an action.
type Button struct{ triggerSettings }

func (b *Button) kind() string { return "button" }

// Shared sets what every kind of trigger has.
func (b *Button) Shared() SharedTriggerSettings { return SharedTriggerSettings{b} }

// Tooltip supplements the accessible label with a hint.
func (b *Button) Tooltip[V textSetting](tooltip V) *Button { b.tooltip(tooltip); return b }

// IconSize sets the icon size: small, medium or large.
func (b *Button) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *Button {
	b.iconSize(size)
	return b
}

// Size sets the button size.
func (b *Button) Size[V Size | func(ctx *Context) (Size, error) | Expression[Size]](size V) *Button {
	b.size(size)
	return b
}

// IconPosition places the icon before or after the label.
func (b *Button) IconPosition[V IconPosition | func(ctx *Context) (IconPosition, error) | Expression[IconPosition]](position V) *Button {
	b.iconPosition(position)
	return b
}

// HiddenLabel hides the visible label, which stays the accessible name.
func (b *Button) HiddenLabel[V flagSetting](hidden V) *Button { b.hiddenLabel(hidden); return b }

// Badge displays short status text alongside the label.
func (b *Button) Badge[V textSetting](badge V) *Button { b.badge(badge); return b }

// BadgeColor sets the badge color.
func (b *Button) BadgeColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Button {
	b.badgeColor(color)
	return b
}

// Outlined uses a border instead of a solid background.
func (b *Button) Outlined[V flagSetting](outlined V) *Button {
	b.options.set("outlined", NewProp[bool](outlined))
	return b
}

// LabeledFrom shows the label from this breakpoint upwards, and only the
// icon below it: sm, md, lg, xl or 2xl.
func (b *Button) LabeledFrom[V textSetting](breakpoint V) *Button {
	b.options.set("labeledFrom", actionChoice[string]{NewProp[string](breakpoint), []string{"sm", "md", "lg", "xl", "2xl"}})
	return b
}

// Link is a trigger drawn as a text link, even when it runs a server action.
type Link struct{ triggerSettings }

func (l *Link) kind() string { return "link" }

// Shared sets what every kind of trigger has.
func (l *Link) Shared() SharedTriggerSettings { return SharedTriggerSettings{l} }

// Tooltip supplements the accessible label with a hint.
func (l *Link) Tooltip[V textSetting](tooltip V) *Link { l.tooltip(tooltip); return l }

// IconSize sets the icon size: small, medium or large.
func (l *Link) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *Link {
	l.iconSize(size)
	return l
}

// Size sets the link size.
func (l *Link) Size[V Size | func(ctx *Context) (Size, error) | Expression[Size]](size V) *Link {
	l.size(size)
	return l
}

// IconPosition places the icon before or after the label.
func (l *Link) IconPosition[V IconPosition | func(ctx *Context) (IconPosition, error) | Expression[IconPosition]](position V) *Link {
	l.iconPosition(position)
	return l
}

// HiddenLabel hides the visible label, which stays the accessible name.
func (l *Link) HiddenLabel[V flagSetting](hidden V) *Link { l.hiddenLabel(hidden); return l }

// Badge displays short status text alongside the label.
func (l *Link) Badge[V textSetting](badge V) *Link { l.badge(badge); return l }

// BadgeColor sets the badge color.
func (l *Link) BadgeColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Link {
	l.badgeColor(color)
	return l
}

// IconButton is a trigger that shows only its icon, with the label as its
// accessible name. It is the default for an action group, and an action
// needs an icon for it.
type IconButton struct{ triggerSettings }

func (b *IconButton) kind() string { return "iconButton" }

// Shared sets what every kind of trigger has.
func (b *IconButton) Shared() SharedTriggerSettings { return SharedTriggerSettings{b} }

// Tooltip supplements the accessible label with a hint.
func (b *IconButton) Tooltip[V textSetting](tooltip V) *IconButton { b.tooltip(tooltip); return b }

// IconSize sets the icon size: small, medium or large.
func (b *IconButton) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *IconButton {
	b.iconSize(size)
	return b
}

// Size sets the button size.
func (b *IconButton) Size[V Size | func(ctx *Context) (Size, error) | Expression[Size]](size V) *IconButton {
	b.size(size)
	return b
}

// Badge displays short status text on the icon.
func (b *IconButton) Badge[V textSetting](badge V) *IconButton { b.badge(badge); return b }

// BadgeColor sets the badge color.
func (b *IconButton) BadgeColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *IconButton {
	b.badgeColor(color)
	return b
}

// Badge is a trigger drawn as a badge.
type Badge struct{ triggerSettings }

func (b *Badge) kind() string { return "badge" }

// Shared sets what every kind of trigger has.
func (b *Badge) Shared() SharedTriggerSettings { return SharedTriggerSettings{b} }

// Tooltip supplements the accessible label with a hint.
func (b *Badge) Tooltip[V textSetting](tooltip V) *Badge { b.tooltip(tooltip); return b }

// IconSize sets the icon size: small, medium or large.
func (b *Badge) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *Badge {
	b.iconSize(size)
	return b
}

// Size sets the badge size.
func (b *Badge) Size[V Size | func(ctx *Context) (Size, error) | Expression[Size]](size V) *Badge {
	b.size(size)
	return b
}

// IconPosition places the icon before or after the label.
func (b *Badge) IconPosition[V IconPosition | func(ctx *Context) (IconPosition, error) | Expression[IconPosition]](position V) *Badge {
	b.iconPosition(position)
	return b
}

// DropdownItem is a trigger drawn as an item in a dropdown menu. An action
// group draws each of its actions with one.
type DropdownItem struct{ triggerSettings }

func (i *DropdownItem) kind() string { return "dropdownItem" }

// Shared sets what every kind of trigger has.
func (i *DropdownItem) Shared() SharedTriggerSettings { return SharedTriggerSettings{i} }

// Tooltip supplements the accessible label with a hint.
func (i *DropdownItem) Tooltip[V textSetting](tooltip V) *DropdownItem { i.tooltip(tooltip); return i }

// IconSize sets the icon size: small, medium or large.
func (i *DropdownItem) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *DropdownItem {
	i.iconSize(size)
	return i
}

// Badge displays short status text alongside the label.
func (i *DropdownItem) Badge[V textSetting](badge V) *DropdownItem { i.badge(badge); return i }

// BadgeColor sets the badge color.
func (i *DropdownItem) BadgeColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *DropdownItem {
	i.badgeColor(color)
	return i
}
