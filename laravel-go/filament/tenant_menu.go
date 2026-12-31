package filament

import (
	"cmp"
	"errors"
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
	groups := p.tenancy.menu.groups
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
	p.tenancy.menu.groups = groups

	return p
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
	menu := &p.tenancy.menu
	keys := map[string]bool{}
	menu.items = make([][]*Action, max(1, len(menu.groups)))
	for index, group := range menu.groups {
		for _, action := range group {
			if action == nil {
				return errors.New("filament: tenant menu items must be URL actions")
			}
			if action.tenantPage != nil && action.tenantPage(p) == nil {
				continue
			}
			keys[action.key] = true
			menu.items[index] = append(menu.items[index], action)
		}
	}
	if p.HasTenantProfile() && !keys["profile"] {
		menu.items[0] = append([]*Action{TenantProfileAction()}, menu.items[0]...)
	}
	if p.HasTenantRegistration() && !keys["register"] {
		last := len(menu.items) - 1
		menu.items[last] = append(menu.items[last], TenantRegistrationAction())
	}
	var components []Component
	for _, group := range menu.items {
		for _, action := range group {
			if !isPanelURLAction(action) {
				return errors.New("filament: tenant menu items must be URL actions without a modal or other surfaces")
			}
			components = append(components, action)
		}
	}
	if len(components) == 0 {
		return nil
	}
	resolved, err := resolveTree(NewSchema(components...), nil, resolveMode{})
	if err != nil {
		return err
	}
	resolved.menuRoots = true
	problems, err := resolved.check(location{"panel", p.id}, false)
	if err != nil {
		return err
	}

	return errors.Join(problems...)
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
	attribute := func(name string) string {
		if field, err := persistenceColumn[T](name); err == nil {
			value := reflect.Indirect(field.Value(reflect.ValueOf(tenant).Elem()))
			if value.Kind() == reflect.String {
				return value.String()
			}
		}

		return ""
	}
	var identity tenantMenuIdentity
	if named, ok := any(tenant).(HasName); ok {
		identity.Name = named.GetFilamentName()
	} else {
		identity.Name = attribute("name")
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
		identity.AvatarURL = attribute("avatar_url")
	}

	return identity, nil
}

func (p *Panel) renderTenantActions(ctx *Context, menu *tenantMenuProps) error {
	type item struct {
		action      *Action
		sort, group int
	}
	var items []item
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
			position := index
			if order < 0 && len(menu.Tenants) > 0 {
				position = -1
			}
			items = append(items, item{action, order, position})
		}
	}
	if len(items) == 0 {
		return nil
	}
	slices.SortStableFunc(items, func(a, b item) int { return cmp.Or(cmp.Compare(a.group, b.group), cmp.Compare(a.sort, b.sort)) })
	components := make([]Component, len(items))
	for index, item := range items {
		components[index] = item.action
	}
	state := NewFormState(nil)
	resolved, err := resolveTree(NewSchema(components...), nil, resolveMode{live: true, ctx: ctx.Context, state: state})
	if err != nil {
		return err
	}
	resolved.menuRoots = true
	nodes, err := resolved.renderRoots(ctx.Context, state)
	if err != nil {
		return err
	}
	previous := -1
	for index, node := range nodes {
		if node.Hidden {
			continue
		}
		group := items[index].group
		if group < 0 {
			menu.Before = append(menu.Before, node)
			continue
		}
		if group != previous {
			menu.Groups = append(menu.Groups, nil)
			previous = group
		}
		last := len(menu.Groups) - 1
		menu.Groups[last] = append(menu.Groups[last], node)
	}

	return nil
}
