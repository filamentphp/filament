package filament

import (
	"cmp"
	"fmt"
)

// ThemeMode is whether a panel appears light, dark or follows the operating system.
type ThemeMode string

const (
	// ThemeModeSystem follows the operating system's appearance, as by default.
	ThemeModeSystem ThemeMode = "system"
	// ThemeModeLight is the light appearance.
	ThemeModeLight ThemeMode = "light"
	// ThemeModeDark is the dark appearance.
	ThemeModeDark ThemeMode = "dark"
)

type darkModeSettings struct {
	enabled     *Prop[bool]
	forced      Prop[bool]
	switcher    *Prop[bool]
	defaultMode Prop[ThemeMode]
}

// themeMode is the appearance the browser applies before the first paint, and
// whether people may change it.
type themeMode struct {
	Panel    string    `json:"panel"`
	Mode     ThemeMode `json:"mode"`
	Switcher bool      `json:"switcher"`
}

type themeSwitcherProps struct {
	DefaultThemeMode ThemeMode `json:"defaultThemeMode"`
}

// DarkMode lets the panel appear dark. Without it, the panel is always light.
func (p *Panel) DarkMode[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.darkMode.enabled = new(NewProp[bool](condition))

	return p
}

// DarkModeForced always shows the panel in dark mode, hiding the theme switcher.
func (p *Panel) DarkModeForced[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.darkMode.forced = NewProp[bool](condition)

	return p
}

// ThemeSwitcher lets people choose the panel's appearance from the user menu.
// Without it, the panel uses the default theme mode.
func (p *Panel) ThemeSwitcher[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.darkMode.switcher = new(NewProp[bool](condition))

	return p
}

// DefaultThemeMode is the appearance for people who haven't chosen one,
// following the operating system by default.
func (p *Panel) DefaultThemeMode[V ThemeMode | func(*Context) (ThemeMode, error)](mode V) *Panel {
	p.darkMode.defaultMode = NewProp[ThemeMode](mode)

	return p
}

func (p *Panel) themeMode(ctx *Context) (themeMode, error) {
	resolved := themeMode{Panel: p.id}
	if p.darkMode.enabled != nil {
		enabled, err := p.darkMode.enabled.Resolve(ctx)
		if err != nil || !enabled {
			resolved.Mode = ThemeModeLight

			return resolved, err
		}
	}
	forced, err := p.darkMode.forced.Resolve(ctx)
	if err != nil || forced {
		resolved.Mode = ThemeModeDark

		return resolved, err
	}
	mode, err := p.darkMode.defaultMode.Resolve(ctx)
	if err != nil {
		return resolved, err
	}
	switch mode = cmp.Or(mode, ThemeModeSystem); mode {
	case ThemeModeSystem, ThemeModeLight, ThemeModeDark:
		resolved.Mode = mode
	default:
		return resolved, fmt.Errorf("filament: unsupported theme mode [%v]", mode)
	}
	// The switcher lives in the user menu, so a panel without one leaves only the default.
	for _, condition := range []*Prop[bool]{p.darkMode.switcher, p.userMenu.enabled} {
		if condition == nil {
			continue
		}
		if enabled, err := condition.Resolve(ctx); err != nil || !enabled {
			return resolved, err
		}
	}
	resolved.Switcher = true

	return resolved, nil
}
