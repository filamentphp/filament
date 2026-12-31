package filament

import (
	"context"
	"errors"
	"fmt"
	"net/url"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/model"
	"go.laravel.com/urls"
)

// ResourceURL builds a link to one of a resource's registered pages.
type ResourceURL struct {
	panels            []*Panel
	slug, page, panel string
	record, tenant    any
	parents           map[string]any
	query             url.Values
	absolute          bool
}

// URL starts an absolute link to the index page.
func (r *Resource[T]) URL() *ResourceURL {
	return &ResourceURL{panels: r.panels, slug: r.slug, page: "index", absolute: true}
}

// Page selects a named page instead of index.
func (u *ResourceURL) Page(name string) *ResourceURL {
	u.page = name

	return u
}

// Panel selects a panel by ID instead of the current or only panel.
func (u *ResourceURL) Panel(id string) *ResourceURL {
	u.panel = id

	return u
}

// Tenant supplies the target panel's tenant model instead of the current tenant.
func (u *ResourceURL) Tenant(tenant any) *ResourceURL {
	u.tenant = tenant

	return u
}

// Record supplies a route key, resource record or model for the record parameter.
func (u *ResourceURL) Record(record any) *ResourceURL {
	switch value := record.(type) {
	case Record:
		u.record = value.Key
	case *Record:
		u.record = nil
		if value != nil {
			u.record = value.Key
		}
	default:
		u.record = record
	}

	return u
}

// Parent supplies a nested resource's parent by its route parameter, such as
// "course", as a route key or model. Without it, a link uses the request's
// verified parent.
func (u *ResourceURL) Parent(parameter string, record any) *ResourceURL {
	if u.parents == nil {
		u.parents = map[string]any{}
	}
	u.parents[parameter] = record

	return u
}

// Query sets the query string parameters to append to the page URL.
func (u *ResourceURL) Query(query url.Values) *ResourceURL {
	u.query = query

	return u
}

// Absolute sets whether to include the origin. Tenant domains always include it.
func (u *ResourceURL) Absolute(absolute bool) *ResourceURL {
	u.absolute = absolute

	return u
}

// Build resolves the link in a Laravel request or application context.
func (u *ResourceURL) Build(ctx context.Context) (string, error) {
	panel, err := u.targetPanel(ctx)
	if err != nil {
		return "", err
	}
	resource := panel.resources[u.slug]
	if !resource.HasPage(u.page) {
		return "", fmt.Errorf("filament: resource %q has no page %q", u.slug, u.page)
	}
	params := urls.Params{}
	if u.record != nil {
		key, err := resourceRouteKey(u.record, "")
		if err != nil {
			return "", err
		}
		params["record"] = key
	}
	links, err := parentLinks(resource)
	if err != nil {
		return "", err
	}
	for _, link := range links {
		var key string
		if value, ok := u.parents[link.parameter]; ok && value != nil {
			key, err = resourceRouteKey(value, "")
		} else {
			key, err = currentParentKey(ctx, link.registration.parent)
			if err == nil && key == "" {
				err = fmt.Errorf("filament: supply the %q parent for page %q of resource %q", link.parameter, u.page, u.slug)
			}
		}
		if err != nil {
			return "", err
		}
		params[link.parameter] = key
	}

	return panel.routeURL(ctx, resourceRouteName(panel.id, u.slug, u.page), params, u.tenant, u.query, u.absolute)
}

func (p *Panel) routeURL(ctx context.Context, name string, params urls.Params, tenant any, extra url.Values, absolute bool) (string, error) {
	var domain string
	if p.HasTenancy() {
		if current, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok && tenant == nil {
			tenant = current.record
		}
		value := reflect.Indirect(reflect.ValueOf(tenant))
		if !value.IsValid() || value.Type() != p.tenancy.model {
			return "", fmt.Errorf("filament: supply a %s tenant for panel %q", p.tenancy.model, p.id)
		}
		key, err := resourceRouteKey(tenant, p.tenancy.slugAttribute())
		if err != nil {
			return "", err
		}
		if tenantParameter.ReplaceAllString(p.tenancy.domain, "{tenant}") == "{tenant}" {
			// A whole-host tenant has no route parameter in Laravel's router.
			domain = key
			if strings.ContainsAny(domain, "@:#? ") {
				return "", errors.New("filament: invalid tenant domain")
			}
		} else {
			params["tenant"] = key
		}
	}
	link, err := urls.Route(ctx, name, params)
	if err != nil {
		return "", err
	}
	parsed, err := url.Parse(link)
	if err != nil {
		return "", err
	}
	if domain != "" {
		parsed.Host = domain
	}
	query := parsed.Query()
	for name, values := range extra {
		query[name] = values
	}
	parsed.RawQuery = query.Encode()
	if !absolute && (!p.HasTenancy() || p.tenancy.domain == "") {
		return parsed.RequestURI(), nil
	}

	return parsed.String(), nil
}

var errInvalidResourceRouteKey = errors.New("filament: invalid resource route key")

func validResourceRouteKey(key string) bool {
	return key != "" && key != "." && key != ".." && !strings.ContainsAny(key, `/\`)
}

func resourceRouteKey(record any, column string) (string, error) {
	value, err := model.RouteKey(record, column)
	if err != nil {
		return "", err
	}
	if !reflect.Indirect(reflect.ValueOf(value)).IsValid() {
		return "", errInvalidResourceRouteKey
	}
	key, err := keys.Model(value)
	if err != nil {
		return "", err
	}
	if !validResourceRouteKey(key) {
		return "", errInvalidResourceRouteKey
	}

	return key, nil
}

func (u *ResourceURL) targetPanel(ctx context.Context) (*Panel, error) {
	if u.panel != "" {
		for _, panel := range u.panels {
			if panel.id == u.panel {
				return panel, nil
			}
		}

		return nil, fmt.Errorf("filament: resource %q is not registered on panel %q", u.slug, u.panel)
	}
	if memo := memoOf(ctx); memo != nil && slices.Contains(u.panels, memo.panel) {
		return memo.panel, nil
	}
	if len(u.panels) == 1 {
		return u.panels[0], nil
	}

	return nil, errors.New("filament: register the resource and specify a panel when there is more than one")
}
