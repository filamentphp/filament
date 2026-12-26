package filament

import (
	"slices"
	"strconv"
)

type navigationText interface {
	string | func(*Context) (string, error)
}

type navigationBadgeValue interface {
	navigationText | int | func(*Context) (int, error)
}

type navigationBadge struct {
	value   Prop[string]
	color   func(*Context, string) (Color, error)
	tooltip func(*Context, string) (string, error)
}

// NavigationItem is a custom link or parent registered with [Panel.NavigationItems].
type NavigationItem struct {
	label, key, group, parentItem Prop[string]
	icon, activeIcon, url         Prop[string]
	sort                          Prop[int]
	openInNewTab, visible, hidden Prop[bool]
	active                        Prop[bool]
	badge                         navigationBadge
	childItems                    []*NavigationItem
	extraAttributes               []Prop[map[string]string]
}

// NewNavigationItem starts an item with a plain-text label.
func NewNavigationItem[V navigationText](label V) *NavigationItem {
	return (&NavigationItem{sort: fixed(-1), visible: fixed(true)}).Label(label)
}

// Label replaces the item's label.
func (i *NavigationItem) Label[V navigationText](label V) *NavigationItem {
	i.label = NewProp[string](label)
	return i
}

// Key gives children a stable way to reference this item independently of its label.
func (i *NavigationItem) Key[V navigationText](key V) *NavigationItem {
	i.key = NewProp[string](key)
	return i
}

// WithoutKey restores the label as the key.
func (i *NavigationItem) WithoutKey() *NavigationItem { return i.Key("") }

// Group puts the item in a navigation group by label.
func (i *NavigationItem) Group[V navigationText](group V) *NavigationItem {
	i.group = NewProp[string](group)
	return i
}

// WithoutGroup moves this item to the ungrouped items.
func (i *NavigationItem) WithoutGroup() *NavigationItem { return i.Group("") }

// ParentItem nests the link under a key, label or page slug in its group.
func (i *NavigationItem) ParentItem[V navigationText](parent V) *NavigationItem {
	i.parentItem = NewProp[string](parent)
	return i
}

// WithoutParentItem restores a top-level item.
func (i *NavigationItem) WithoutParentItem() *NavigationItem { return i.ParentItem("") }

// ChildItems replaces the explicit children. Links that reference the parent
// by key or label join these children in sort order.
func (i *NavigationItem) ChildItems(items ...*NavigationItem) *NavigationItem {
	i.childItems = slices.Clone(items)
	return i
}

// Icon sets the icon beside the label.
func (i *NavigationItem) Icon[V navigationText](icon V) *NavigationItem {
	i.icon = NewProp[string](icon)
	return i
}

// WithoutIcon removes the item's icon.
func (i *NavigationItem) WithoutIcon() *NavigationItem { return i.Icon("") }

// ActiveIcon sets the icon for when this item itself is active.
func (i *NavigationItem) ActiveIcon[V navigationText](icon V) *NavigationItem {
	i.activeIcon = NewProp[string](icon)
	return i
}

// WithoutActiveIcon restores the regular icon while active.
func (i *NavigationItem) WithoutActiveIcon() *NavigationItem { return i.ActiveIcon("") }

// Sort sets the item's position, lowest first.
func (i *NavigationItem) Sort[V int | func(*Context) (int, error)](sort V) *NavigationItem {
	i.sort = NewProp[int](sort)
	return i
}

// WithoutSort restores the default position of -1.
func (i *NavigationItem) WithoutSort() *NavigationItem { return i.Sort(-1) }

// URL sets the destination without changing whether it opens in a new tab.
func (i *NavigationItem) URL[V navigationText](url V) *NavigationItem {
	i.url = NewProp[string](url)
	return i
}

// WithoutURL leaves a parent that only opens its children.
func (i *NavigationItem) WithoutURL() *NavigationItem { return i.URL("") }

// OpenURLInNewTab sets whether to open the destination in a new tab.
func (i *NavigationItem) OpenURLInNewTab[V bool | func(*Context) (bool, error)](condition V) *NavigationItem {
	i.openInNewTab = NewProp[bool](condition)
	return i
}

// Visible shows the item when the condition is true, unless [NavigationItem.Hidden] hides it.
func (i *NavigationItem) Visible[V bool | func(*Context) (bool, error)](condition V) *NavigationItem {
	i.visible = NewProp[bool](condition)
	return i
}

// Hidden hides the item and its children when the condition is true.
func (i *NavigationItem) Hidden[V bool | func(*Context) (bool, error)](condition V) *NavigationItem {
	i.hidden = NewProp[bool](condition)
	return i
}

// ActiveWhen decides whether this link is current, independently of its children.
func (i *NavigationItem) ActiveWhen(check func(*Context) (bool, error)) *NavigationItem {
	i.active = NewProp[bool](check)
	return i
}

// WithoutActiveWhen leaves the item inactive.
func (i *NavigationItem) WithoutActiveWhen() *NavigationItem {
	i.active = fixed(false)
	return i
}

// Badge replaces the badge and clears its color. A blank value hides the badge.
func (i *NavigationItem) Badge[V navigationBadgeValue](badge V) *NavigationItem {
	i.badge.value, i.badge.color = badgeText(badge), nil
	return i
}

// WithoutBadge removes the badge and its color.
func (i *NavigationItem) WithoutBadge() *NavigationItem { return i.Badge("") }

// BadgeColor sets the named color, optionally using the resolved badge text.
func (i *NavigationItem) BadgeColor[V Color | func(*Context) (Color, error) | func(*Context, string) (Color, error)](color V) *NavigationItem {
	i.badge.color = badgeDetail[Color](color)
	return i
}

// WithoutBadgeColor restores the default badge color.
func (i *NavigationItem) WithoutBadgeColor() *NavigationItem {
	i.badge.color = nil
	return i
}

// BadgeTooltip sets the tooltip, optionally using the resolved badge text.
func (i *NavigationItem) BadgeTooltip[V navigationText | func(*Context, string) (string, error)](tooltip V) *NavigationItem {
	i.badge.tooltip = badgeDetail[string](tooltip)
	return i
}

// WithoutBadgeTooltip removes the badge's tooltip.
func (i *NavigationItem) WithoutBadgeTooltip() *NavigationItem {
	i.badge.tooltip = nil
	return i
}

// ExtraAttributes replaces the additional HTML attributes on the link.
func (i *NavigationItem) ExtraAttributes[V map[string]string | func(*Context) (map[string]string, error)](attributes V) *NavigationItem {
	i.extraAttributes = []Prop[map[string]string]{attributeSetting(attributes)}
	return i
}

// MergeExtraAttributes joins classes and replaces other attributes by name.
func (i *NavigationItem) MergeExtraAttributes[V map[string]string | func(*Context) (map[string]string, error)](attributes V) *NavigationItem {
	i.extraAttributes = append(slices.Clip(i.extraAttributes), attributeSetting(attributes))
	return i
}

func badgeText[V navigationBadgeValue](badge V) Prop[string] {
	switch value := any(badge).(type) {
	case int:
		return fixed(strconv.Itoa(value))
	case func(*Context) (int, error):
		count := NewProp[int](value)

		return NewProp[string](func(ctx *Context) (string, error) {
			number, err := count.Resolve(ctx)
			return strconv.Itoa(number), err
		})
	}

	return NewProp[string](badge)
}

func badgeDetail[T any](setting any) func(*Context, string) (T, error) {
	if resolve, ok := setting.(func(*Context, string) (T, error)); ok {
		if resolve == nil {
			panic("filament: expected a navigation badge callback, not nil")
		}

		return resolve
	}
	value := NewProp[T](setting)

	return func(ctx *Context, _ string) (T, error) { return value.Resolve(ctx) }
}
