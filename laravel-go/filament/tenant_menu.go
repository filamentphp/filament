package filament

import (
	"cmp"
	"errors"
	"fmt"
	"math"
	"reflect"
	"slices"
)

// HasName overrides the model's name column with plain text.
type HasName interface{ GetFilamentName() string }

// HasAvatar overrides the model's avatar_url column. Return an empty string for initials.
type HasAvatar interface{ GetFilamentAvatarURL() string }

// HasCurrentTenantLabel adds text above the active tenant's name.
type HasCurrentTenantLabel interface{ GetCurrentTenantLabel() string }

type tenantMenuSettings struct {
	enabled, switcher, searchable *Prop[bool]
	groups                        [][]*Action
	items                         [][]*Action
}

type tenantMenuProps struct {
	Current    tenantMenuIdentity   `json:"current"`
	Tenants    []tenantMenuIdentity `json:"tenants"`
	Searchable bool                 `json:"searchable"`
	Before     []wireNode           `json:"before"`
	Groups     [][]wireNode         `json:"groups"`
}

type tenantMenuIdentity struct {
	Name      string `json:"name"`
	AvatarURL string `json:"avatarUrl,omitempty"`
	Label     string `json:"label,omitempty"`
	URL       string `json:"url,omitempty"`
}

// TenantMenu controls the entire menu, including the current tenant's name.
func (p *Panel) TenantMenu[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.tenancy.menu.enabled = new(NewProp[bool](condition))
	return p
}

// TenantSwitcher controls whether the menu lists other accessible tenants.
func (p *Panel) TenantSwitcher[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.tenancy.menu.switcher = new(NewProp[bool](condition))
	return p
}

// SearchableTenantMenu overrides automatic search when the user can switch tenants.
func (p *Panel) SearchableTenantMenu[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.tenancy.menu.searchable = new(NewProp[bool](condition))
	return p
}

// WithoutSearchableTenantMenu restores automatic search at ten other tenants.
func (p *Panel) WithoutSearchableTenantMenu() *Panel {
	p.tenancy.menu.searchable = nil
	return p
}

// TenantMenuItems appends actions to the last group or adds each slice as a new group.
func (p *Panel) TenantMenuItems[V *Action | []*Action](items ...V) *Panel {
	p.tenancy.menu.groups = appendMenuItems(p.tenancy.menu.groups, items)
	return p
}

func appendMenuItems[V *Action | []*Action](groups [][]*Action, items []V) [][]*Action {
	for _, item := range items {
		switch item := any(item).(type) {
		case *Action:
			if len(groups) == 0 {
				groups = append(groups, nil)
			}
			groups[len(groups)-1] = append(groups[len(groups)-1], item)
		case []*Action:
			groups = append(groups, slices.Clone(item))
		}
	}

	return groups
}

// TenantProfileAction places the built-in profile link in a TenantMenuItems group.
func TenantProfileAction() *Action {
	action := NewAction("profile").Icon(HeroiconCog6Tooth).Sort(-2).
		Label(func(ctx *Context) (string, error) { return memoOf(ctx).panel.tenancy.profile.localizedLabel(ctx), nil }).
		URL(func(ctx *Context) (string, error) { return memoOf(ctx).panel.TenantProfileURL(ctx, nil) })
	action.tenantPage = func(panel *Panel) *tenantScreen { return panel.tenancy.profile }

	return action
}

// TenantRegistrationAction places the built-in registration link in a TenantMenuItems group.
func TenantRegistrationAction() *Action {
	action := NewAction("register").Icon(HeroiconPlus).Sort(math.MaxInt).
		Label(func(ctx *Context) (string, error) {
			return memoOf(ctx).panel.tenancy.registration.localizedLabel(ctx), nil
		}).
		URL(func(ctx *Context) (string, error) { return memoOf(ctx).panel.TenantRegistrationURL(), nil })
	action.tenantPage = func(panel *Panel) *tenantScreen { return panel.tenancy.registration }

	return action
}

func (p *Panel) bootTenantMenu() error {
	var profile, registration *Action
	if p.HasTenantProfile() {
		profile = TenantProfileAction()
	}
	if p.HasTenantRegistration() {
		registration = TenantRegistrationAction()
	}
	items, err := p.bootMenuItems("tenant", p.tenancy.menu.groups, func(action *Action) bool {
		return action.tenantPage != nil && action.tenantPage(p) == nil
	}, profile, registration)
	p.tenancy.menu.items = items

	return err
}

// bootMenuItems leaves out the unavailable built-in items, adds the first
// and last defaults unless a group holds an item with the same key, and
// checks that every item only links, since panel menus can't call the server.
func (p *Panel) bootMenuItems(menu string, groups [][]*Action, unavailable func(*Action) bool, first, last *Action) ([][]*Action, error) {
	keys := map[string]bool{}
	items := make([][]*Action, max(1, len(groups)))
	for index, group := range groups {
		for _, action := range group {
			if action == nil {
				return nil, fmt.Errorf("filament: %s menu items must be URL actions", menu)
			}
			if unavailable(action) {
				continue
			}
			keys[action.key] = true
			items[index] = append(items[index], action)
		}
	}
	if first != nil && !keys[first.key] {
		items[0] = append([]*Action{first}, items[0]...)
	}
	if last != nil && !keys[last.key] {
		items[len(items)-1] = append(items[len(items)-1], last)
	}
	var components []Component
	for _, group := range items {
		for _, action := range group {
			if !isPanelURLAction(action) {
				return nil, fmt.Errorf("filament: %s menu items must be URL actions without a modal or other surfaces", menu)
			}
			components = append(components, action)
		}
	}
	if len(components) == 0 {
		return items, nil
	}
	resolved, err := resolveTree(NewSchema(components...), nil, resolveMode{})
	if err != nil {
		return nil, err
	}
	resolved.menuRoots = true
	problems, err := resolved.check(location{"panel", p.id}, false)
	if err != nil {
		return nil, err
	}

	return items, errors.Join(problems...)
}

func tenantMenu[T any](ctx *Context, current *Page, tenant *identifiedTenant) (*tenantMenuProps, error) {
	panel := tenant.panel
	settings := panel.tenancy.menu
	if settings.enabled != nil {
		if enabled, err := settings.enabled.Resolve(ctx); err != nil || !enabled {
			return nil, err
		}
	}
	record := Tenant[T](ctx)
	identity, err := menuIdentity(record, panel.tenancy.slugAttribute())
	if err != nil {
		return nil, err
	}
	if label, ok := any(record).(HasCurrentTenantLabel); ok {
		identity.Label = label.GetCurrentTenantLabel()
	}
	menu := &tenantMenuProps{Current: identity, Tenants: []tenantMenuIdentity{}, Before: []wireNode{}, Groups: [][]wireNode{}}
	switcher := true
	if settings.switcher != nil {
		switcher, err = settings.switcher.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	}
	if switcher {
		member := panel.auth.currentUser(ctx).(HasTenants[T])
		others, err := member.GetTenants(ctx, panel)
		if err != nil {
			return nil, err
		}
		for _, other := range others {
			key, _, err := tenantIdentity(&other)
			if err != nil {
				return nil, err
			}
			if key == nil || sameSelector(key, tenant.key) {
				continue
			}
			candidate := other
			allowed, err := member.CanAccessTenant(ctx, &candidate)
			if err != nil {
				return nil, err
			}
			if !allowed {
				continue
			}
			choice, err := menuIdentity(&other, panel.tenancy.slugAttribute())
			if err != nil {
				return nil, err
			}
			resource := current.resource
			// A nested resource's parent belongs to this tenant, so switch to its outermost ancestor's list instead.
			for resource != nil && resource.parentRegistration() != nil {
				resource = resource.parentRegistration().parent
			}
			if resource != nil && resource.HasPage("index") {
				choice.URL, err = resource.URL().Tenant(&other).Absolute(false).Build(ctx)
			} else {
				choice.URL, err = panel.TenantURL(ctx, &other)
			}
			if err != nil {
				return nil, err
			}
			menu.Tenants = append(menu.Tenants, choice)
		}
	}
	if len(menu.Tenants) > 0 {
		menu.Searchable = len(menu.Tenants) >= 10
		if settings.searchable != nil {
			menu.Searchable, err = settings.searchable.Resolve(ctx)
			if err != nil {
				return nil, err
			}
		}
	}
	if err := panel.renderTenantActions(ctx, menu); err != nil {
		return nil, err
	}

	return menu, nil
}

func menuIdentity[T any](tenant *T, column string) (tenantMenuIdentity, error) {
	var identity tenantMenuIdentity
	if named, ok := any(tenant).(HasName); ok {
		identity.Name = named.GetFilamentName()
	} else {
		identity.Name = stringAttribute(tenant, "name")
		if identity.Name == "" {
			key, err := resourceRouteKey(tenant, column)
			if err != nil {
				return identity, err
			}
			identity.Name = key
		}
	}
	if avatar, ok := any(tenant).(HasAvatar); ok {
		identity.AvatarURL = avatar.GetFilamentAvatarURL()
	} else {
		identity.AvatarURL = stringAttribute(tenant, "avatar_url")
	}

	return identity, nil
}

// stringAttribute returns the text in the record's column, or an empty
// string when it has no such text column.
func stringAttribute[T any](record *T, column string) string {
	if field, err := persistenceColumn[T](column); err == nil {
		value := reflect.Indirect(field.Value(reflect.ValueOf(record).Elem()))
		if value.Kind() == reflect.String {
			return value.String()
		}
	}

	return ""
}

func (p *Panel) renderTenantActions(ctx *Context, menu *tenantMenuProps) error {
	var before []menuItem
	groups := make([][]menuItem, len(p.tenancy.menu.items))
	for index, group := range p.tenancy.menu.items {
		for _, action := range group {
			if action.tenantPage != nil {
				allowed, err := resourceAllowed(action.tenantPage(p).authorize(ctx))
				if err != nil {
					return err
				}
				if !allowed {
					continue
				}
			}
			order, err := action.sort.Resolve(ctx)
			if err != nil {
				return err
			}
			if order < 0 && len(menu.Tenants) > 0 {
				before = append(before, menuItem{action, order})
			} else {
				groups[index] = append(groups[index], menuItem{action, order})
			}
		}
	}
	var err error
	menu.Before, menu.Groups, err = renderMenuItems(ctx, before, groups)

	return err
}

type menuItem struct {
	action *Action
	sort   int
}

// renderMenuItems renders each list of items in sort order as menu items,
// leaving out hidden items and groups without any others.
func renderMenuItems(ctx *Context, before []menuItem, groups [][]menuItem) ([]wireNode, [][]wireNode, error) {
	lists := append([][]menuItem{before}, groups...)
	var components []Component
	for _, list := range lists {
		slices.SortStableFunc(list, func(a, b menuItem) int { return cmp.Compare(a.sort, b.sort) })
		for _, item := range list {
			components = append(components, item.action)
		}
	}
	rendered := make([][]wireNode, len(lists))
	if len(components) > 0 {
		state := NewFormState(nil)
		resolved, err := resolveTree(NewSchema(components...), nil, resolveMode{live: true, ctx: ctx.Context, state: state})
		if err != nil {
			return nil, nil, err
		}
		resolved.menuRoots = true
		nodes, err := resolved.renderRoots(ctx.Context, state)
		if err != nil {
			return nil, nil, err
		}
		for index, list := range lists {
			for _, node := range nodes[:len(list)] {
				if !node.Hidden {
					rendered[index] = append(rendered[index], node)
				}
			}
			nodes = nodes[len(list):]
		}
	}
	visible := [][]wireNode{}
	for _, group := range rendered[1:] {
		if len(group) > 0 {
			visible = append(visible, group)
		}
	}

	return append([]wireNode{}, rendered[0]...), visible, nil
}
