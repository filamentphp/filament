package filament

import "github.com/filamentphp/filament-laravel-go/internal/wire"

// Tabs shows one of its child tabs at a time.
type Tabs struct {
	tabLabel[*Tabs]
	activeTab             Prop[int]
	tabQueryStringKey     *Prop[string]
	tabQueryStringHistory bool
	persistTab            Prop[bool]
	vertical              Prop[bool]
	contained             Prop[bool]
	scrollable            Prop[bool]
	activateTabOnFocus    Prop[bool]
}

// NewTabs returns a horizontal group with an optional accessible label.
func NewTabs(label ...string) *Tabs {
	tabs := &Tabs{activeTab: fixed(1), contained: fixed(true), scrollable: fixed(true)}
	tabs.tabLabel = newTabLabel(tabs, label)

	return tabs
}

// Tabs replaces the tabs with a fixed list or a callback that builds the list.
func (t *Tabs) Tabs[V []*Tab | func(ctx *Context) ([]*Tab, error)](tabs V) *Tabs {
	components := func(tabs []*Tab) []Component {
		children := make([]Component, len(tabs))
		for index, tab := range tabs {
			children[index] = tab
		}

		return children
	}
	if fixedTabs, ok := any(tabs).([]*Tab); ok {
		return t.Schema(components(fixedTabs))
	}

	using := any(tabs).(func(*Context) ([]*Tab, error))
	if using == nil {
		panic("filament: Tabs takes a callback, not nil")
	}

	return t.Schema(func(ctx *Context) ([]Component, error) {
		resolved, err := using(ctx)

		return components(resolved), err
	})
}

// ActiveTab sets the initial tab position, counting from one.
func (t *Tabs) ActiveTab[V int | func(ctx *Context) (int, error) | Expression[int]](position V) *Tabs {
	t.activeTab = NewProp[int](position)

	return t
}

// PersistTabInQueryString stores the selected tab's key in the tab parameter.
func (t *Tabs) PersistTabInQueryString() *Tabs {
	return t.PersistTabInQueryStringKey("tab")
}

// PersistTabInQueryStringKey stores the selected tab in the named query parameter.
func (t *Tabs) PersistTabInQueryStringKey[V textSetting](key V) *Tabs {
	t.tabQueryStringKey = new(NewProp[string](key))
	t.tabQueryStringHistory = false

	return t
}

// PersistTabInQueryStringHistory adds a browser history entry on each tab change instead of replacing the current entry.
func (t *Tabs) PersistTabInQueryStringHistory(history bool) *Tabs {
	t.tabQueryStringHistory = history

	return t
}

// WithoutTabInQueryString turns off query string persistence.
func (t *Tabs) WithoutTabInQueryString() *Tabs {
	t.tabQueryStringKey = nil
	t.tabQueryStringHistory = false

	return t
}

// PersistTab remembers the selection in local storage under the group's ID.
func (t *Tabs) PersistTab[V flagSetting](persist V) *Tabs {
	t.persistTab = NewProp[bool](persist)

	return t
}

// Vertical places the tabs beside the content instead of above it.
func (t *Tabs) Vertical[V flagSetting](vertical V) *Tabs {
	t.vertical = NewProp[bool](vertical)

	return t
}

// Contained wraps the group in a card. Defaults to true.
func (t *Tabs) Contained[V flagSetting](contained V) *Tabs {
	t.contained = NewProp[bool](contained)

	return t
}

// Scrollable lets horizontal tabs scroll instead of overflowing into a menu.
func (t *Tabs) Scrollable[V flagSetting](scrollable V) *Tabs {
	t.scrollable = NewProp[bool](scrollable)

	return t
}

// ActivateTabOnFocus opens a tab on focus instead of waiting for Enter or Space.
func (t *Tabs) ActivateTabOnFocus[V flagSetting](activate V) *Tabs {
	t.activateTabOnFocus = NewProp[bool](activate)

	return t
}

// Node identifies the tab group without resolving its children.
func (*Tabs) Node() Node { return Node{Type: "tabs"} }

// Render returns the group's presentation and selection settings.
func (t *Tabs) Render(_ *Context) (Node, error) {
	props := t.labelProps()
	if active, isFixed := t.activeTab.Value(); !isFixed || active != 1 {
		props["activeTab"] = t.activeTab
	}
	if t.tabQueryStringKey != nil {
		props["tabQueryStringKey"] = MapProp(*t.tabQueryStringKey, wire.TextOrNull)
		if t.tabQueryStringHistory {
			props["tabQueryStringHistory"] = true
		}
	}
	for _, flag := range []struct {
		name     string
		setting  Prop[bool]
		fallback bool
	}{
		{"persistTab", t.persistTab, false},
		{"vertical", t.vertical, false},
		{"contained", t.contained, true},
		{"scrollable", t.scrollable, true},
		{"activateTabOnFocus", t.activateTabOnFocus, false},
	} {
		if value, isFixed := flag.setting.Value(); !isFixed || value != flag.fallback {
			props[flag.name] = flag.setting
		}
	}

	return Node{Type: "tabs", Props: props}, nil
}
