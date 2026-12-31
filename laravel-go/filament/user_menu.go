package filament

import (
	"cmp"
	"context"
	"fmt"
	"math"

	"go.laravel.com/auth"
)

// UserMenuPosition places a panel's user menu.
type UserMenuPosition string

const (
	// UserMenuPositionTopbar shows the menu in the topbar, as by default.
	UserMenuPositionTopbar UserMenuPosition = "topbar"
	// UserMenuPositionSidebar shows the menu at the foot of the sidebar on pages that show one.
	UserMenuPositionSidebar UserMenuPosition = "sidebar"
)

type userMenuSettings struct {
	enabled  *Prop[bool]
	position Prop[UserMenuPosition]
	groups   [][]*Action
	items    [][]*Action
}

type userMenuProps struct {
	Name          string              `json:"name"`
	AvatarURL     string              `json:"avatarUrl,omitempty"`
	Position      UserMenuPosition    `json:"position,omitempty"`
	Before        []wireNode          `json:"before"`
	ThemeSwitcher *themeSwitcherProps `json:"themeSwitcher,omitempty"`
	Groups        [][]wireNode        `json:"groups"`
}

// UserMenu controls the signed-in user's menu, including their name and avatar.
func (p *Panel) UserMenu[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.userMenu.enabled = new(NewProp[bool](condition))
	return p
}

// UserMenuPosition moves the user menu, such as to the foot of the sidebar.
func (p *Panel) UserMenuPosition[V UserMenuPosition | func(*Context) (UserMenuPosition, error)](position V) *Panel {
	p.userMenu.position = NewProp[UserMenuPosition](position)
	return p
}

// UserMenuItems appends actions to the last group or adds each slice as a new group.
func (p *Panel) UserMenuItems[V *Action | []*Action](items ...V) *Panel {
	p.userMenu.groups = appendMenuItems(p.userMenu.groups, items)
	return p
}

// ProfileAction places the built-in profile link in a UserMenuItems group.
func ProfileAction() *Action {
	action := NewAction("profile").Icon(HeroiconUserCircle).Sort(-1).
		Label(func(ctx *Context) (string, error) { return memoOf(ctx).panel.editProfilePage.localizedTitle(ctx), nil }).
		URL(func(ctx *Context) (string, error) { return memoOf(ctx).panel.ProfileURL(), nil })
	action.userMenuDefault = "profile"

	return action
}

// LogoutAction places the built-in sign-out action in a UserMenuItems group.
// Keep its URL and POST method to sign out through the panel.
func LogoutAction() *Action {
	action := NewAction("logout").Icon(HeroiconArrowLeftEndOnRectangle).Sort(math.MaxInt).
		Label(translated("filament-panels::layout.actions.logout.label")).
		URL(func(ctx *Context) (string, error) { return memoOf(ctx).panel.authURL("logout"), nil }).
		PostToURL(true)
	action.userMenuDefault = "logout"

	return action
}

func (p *Panel) bootUserMenu() error {
	var profile, logout *Action
	if p.profile {
		profile = ProfileAction()
	}
	if p.login {
		logout = LogoutAction()
	}
	items, err := p.bootMenuItems("user", p.userMenu.groups, func(action *Action) bool {
		return action.userMenuDefault == "profile" && !p.profile || action.userMenuDefault == "logout" && !p.login
	}, profile, logout)
	p.userMenu.items = items

	return err
}

func (p *Panel) userMenuProps(ctx *Context, current *Page, mode themeMode) (*userMenuProps, error) {
	if p.auth == nil {
		return nil, nil
	}
	menu := p.auth.userMenuIdentity(ctx)
	if menu == nil {
		return nil, nil
	}
	if p.userMenu.enabled != nil {
		if enabled, err := p.userMenu.enabled.Resolve(ctx); err != nil || !enabled {
			return nil, err
		}
	}
	if current != nil && !current.simple {
		position, err := p.userMenu.position.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		switch position {
		case UserMenuPositionSidebar:
			menu.Position = position
		case "", UserMenuPositionTopbar:
		default:
			return nil, fmt.Errorf("filament: unsupported user menu position [%v]", position)
		}
	}

	var before []menuItem
	groups := make([][]menuItem, len(p.userMenu.items))
	for index, group := range p.userMenu.items {
		for _, action := range group {
			// The profile link only leads somewhere from an ordinary page other than the profile.
			if action.key == "profile" {
				if current == nil || current == p.editProfilePage {
					continue
				}
				if action.userMenuDefault == "profile" {
					allowed, err := p.editProfilePage.CanAccess(ctx)
					if err != nil {
						return nil, err
					}
					if !allowed {
						continue
					}
				}
				before = append(before, menuItem{action, math.MinInt})

				continue
			}
			order, err := action.sort.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			if order < 0 {
				before = append(before, menuItem{action, order})
			} else {
				groups[index] = append(groups[index], menuItem{action, order})
			}
		}
	}
	if mode.Switcher {
		menu.ThemeSwitcher = &themeSwitcherProps{DefaultThemeMode: mode.Mode}
	}
	var err error
	menu.Before, menu.Groups, err = renderMenuItems(ctx, before, groups)
	if err != nil {
		return nil, err
	}

	return menu, nil
}

func (a *PanelLogin[U]) userMenuIdentity(ctx context.Context) *userMenuProps {
	user := auth.User[U](ctx)
	if user == nil {
		return nil
	}
	menu := &userMenuProps{}
	if named, ok := any(user).(HasName); ok {
		menu.Name = named.GetFilamentName()
	} else {
		menu.Name = cmp.Or(stringAttribute(user, "name"), stringAttribute(user, "email"), (*user).AuthIdentifier())
	}
	if avatar, ok := any(user).(HasAvatar); ok {
		menu.AvatarURL = avatar.GetFilamentAvatarURL()
	} else {
		menu.AvatarURL = stringAttribute(user, "avatar_url")
	}

	return menu
}
