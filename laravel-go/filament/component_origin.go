package filament

import (
	"context"
	"errors"
	"net/http"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/web"
)

// ComponentOrigin is internal to Filament components. It stores selectors, not access or content.
type ComponentOrigin struct {
	Page      string            `json:"page"`
	Record    string            `json:"record,omitempty"`
	Parents   map[string]string `json:"parents,omitempty"`
	Component string            `json:"component"`
}

type boundComponentOrigin struct {
	component Component
	ctx       *Context
	disabled  bool
	title     func(bool) (string, error)
}

// CaptureComponentOrigin is internal to Filament components. It excludes mounted surfaces
// and repeater items, which a link cannot reconstruct.
func CaptureComponentOrigin(ctx *Context) *ComponentOrigin {
	memo := memoOf(ctx)
	if memo == nil || memo.panel == nil || memo.request == nil || !slices.Contains(memo.panel.pages, memo.page) ||
		len(memo.surfacePath) != 0 || ctx.where.tree == nil || ctx.where.key == "" || strings.Contains(ctx.where.surfaceOwnerKey(), "*") {
		return nil
	}

	origin := &ComponentOrigin{Page: memo.panel.pageRouteName(memo.page), Record: memo.request.PathValue("record"), Component: ctx.where.key}
	if parents := routeParents(memo.request); len(parents) > 0 {
		origin.Parents = parents
	}

	return origin
}

// Resolve is internal to Filament components. It rebinds a visible component for the
// current viewer. The source must still authorize the target.
func (o ComponentOrigin) Resolve(ctx *Context, resolve func(*Context, Component, func(bool) (string, error)) error) error {
	origin, err := o.bind(ctx, memoOf(ctx).panel)
	if err != nil || origin == nil {
		return err
	}

	return originError(resolve(origin.ctx, origin.component, origin.title))
}

func originError(err error) error {
	if err == nil || db.IsNotFound(err) {
		return nil
	}
	if _, denied := errors.AsType[*auth.Denial](err); denied {
		return nil
	}
	switch web.StatusOf(err) {
	case http.StatusBadRequest, http.StatusUnauthorized, http.StatusForbidden, http.StatusNotFound, http.StatusUnprocessableEntity:
		return nil
	}

	return err
}

// bindPage rebuilds a fresh visit to the page and record for the current viewer.
func bindPage(ctx context.Context, panel *Panel, routeName, record string, parents map[string]string, rawQuery string, redirect bool) (context.Context, *Page, error) {
	return bindPageWithRecord(ctx, panel, routeName, record, parents, rawQuery, redirect, nil)
}

func bindPageWithRecord(ctx context.Context, panel *Panel, routeName, record string, parents map[string]string, rawQuery string, redirect bool, scopedRecord any) (context.Context, *Page, error) {
	index := slices.IndexFunc(panel.pages, func(page *Page) bool { return panel.pageRouteName(page) == routeName })
	if index < 0 {
		return nil, nil, nil
	}
	page := panel.pages[index]
	if strings.Contains(page.slug, "{record}") != (record != "") || record != "" && !validResourceRouteKey(record) {
		return nil, nil, nil
	}
	// A nested page needs exactly its own parents.
	names := pageParameters(page.slug)
	if len(names) != len(parents) || slices.ContainsFunc(names, func(name string) bool { return !validResourceRouteKey(parents[name]) }) {
		return nil, nil, nil
	}

	// Keep the viewer's authenticated services and verified tenant.
	current := memoOf(ctx).request
	base := panel.requestPath(ctx)
	path := fillPagePath(pageURL(base, page), func(name string) string {
		if name == "record" {
			return record
		}

		return parents[name]
	})
	// A literal page added since the message was posted wins over a record route.
	if record != "" && slices.ContainsFunc(panel.pages, func(other *Page) bool {
		return !strings.Contains(other.slug, "{record}") && fillPagePath(pageURL(base, other), func(name string) string { return parents[name] }) == path
	}) {
		return nil, nil, nil
	}
	request, err := http.NewRequestWithContext(current.Context(), http.MethodGet, path, nil)
	if err != nil {
		return nil, nil, err
	}
	if redirect || page.bindsRecord() {
		request.Header = current.Header.Clone()
		for name := range request.Header {
			key := strings.ToLower(name)
			if strings.HasPrefix(key, "content-") || strings.HasPrefix(key, "x-inertia") || strings.HasPrefix(key, "x-filament-") {
				delete(request.Header, name)
			}
			switch key {
			case "accept", "connection", "expect", "host", "transfer-encoding", "x-csrf-token", "x-forwarded-proto", "x-http-method-override", "x-requested-with", "x-xsrf-token":
				delete(request.Header, name)
			}
		}
	}
	request.URL.RawQuery = rawQuery
	request.Host, request.RequestURI = current.Host, request.URL.RequestURI()
	request.TLS = current.TLS
	request.SetPathValue("tenant", current.PathValue("tenant"))
	request.SetPathValue("record", record)
	for name, key := range parents {
		request.SetPathValue(name, key)
	}
	// `web.NewRequest()` installs an empty kernel's application scope.
	origin := web.NewRequest(request).WithContext(current.Context())
	if current.HasSession() {
		origin.SetSession(current.Session())
	}
	pattern := panel.path
	if panel.HasTenancy() && panel.tenancy.domain == "" {
		pattern = panel.tenantPrefix(pattern) + "{tenant}"
	}
	origin.SetRoute(web.Route{Name: routeName, URI: pageURL(pattern, page), Domain: current.Route().Domain, Fields: current.Route().Fields, Methods: []string{http.MethodGet, http.MethodHead}})
	origin, err = panel.authorizePage(origin, page, scopedRecord)
	if allowed, err := resourceAllowed(err); err != nil || !allowed {
		return nil, nil, err
	}

	// The viewer's gateway grants are only for the page access check.
	if page.bindsRecord() && !redirect {
		origin.Header = http.Header{}
	}

	return panel.withMemo(origin, page), page, nil
}

func (o ComponentOrigin) bind(ctx context.Context, panel *Panel) (*boundComponentOrigin, error) {
	// Notification recipients must not inherit the sender's query or their current page's.
	return o.bindWithQuery(ctx, panel, "")
}

func (o ComponentOrigin) bindWithQuery(ctx context.Context, panel *Panel, rawQuery string) (*boundComponentOrigin, error) {
	ctx, page, err := bindPage(ctx, panel, o.Page, o.Record, o.Parents, rawQuery, false)
	if err != nil || page == nil {
		// A nested page refuses a missing or denied parent with an HTTP error, not a denial.
		if _, denied := errors.AsType[*auth.Denial](err); denied || db.IsNotFound(err) {
			return nil, nil
		}
		if status := web.StatusOf(err); status == http.StatusForbidden || status == http.StatusNotFound {
			return nil, nil
		}

		return nil, err
	}
	bound, err := o.bindComponent(ctx, page)

	return bound, originError(err)
}

func (o ComponentOrigin) bindComponent(ctx context.Context, page *Page) (*boundComponentOrigin, error) {
	state := NewFormState(nil)
	tree, err := page.tree(ctx, state)
	if err != nil {
		return nil, err
	}
	var outerSection *Section
	var outerContext *Context
	var ownerDisabled bool
	// Rebuild the form as a fresh visit would, never from either visitor's draft.
	if owner := tree.requestOwner(o.Component, ""); owner >= 0 {
		entry := &tree.entries[owner]
		if form := entry.form(); form != nil && entry.key != o.Component {
			hidden, disabled, _, err := tree.hiddenDisabled(ctx, owner, state)
			if err != nil || hidden {
				return nil, err
			}
			ownerDisabled = disabled
			outerSection, outerContext = tree.enclosingSection(ctx, owner, state)
			ctx, err = form.bound(ctx, entry.key)
			if err != nil {
				return nil, err
			}
			state, err = form.initialState(ctx, entry.key)
			if err != nil {
				return nil, err
			}
			tree, err = form.tree(ctx, entry.key, state)
			if err != nil {
				return nil, err
			}
		}
	}
	component := tree.indexOf(o.Component)
	if component < 0 {
		return nil, nil
	}
	hidden, disabled, _, err := tree.hiddenDisabled(ctx, component, state)
	if err != nil || hidden {
		return nil, err
	}

	title := func(forRecord bool) (string, error) {
		label := page.localizedTitle(ctx)
		if !forRecord {
			return label, nil
		}
		if o.Record != "" {
			return label + " #" + o.Record, nil
		}
		section, at := tree.enclosingSection(ctx, component, state)
		if section == nil {
			section, at = outerSection, outerContext
		}
		if section != nil {
			heading, err := section.heading.Resolve(at)
			if err != nil {
				return "", err
			}
			if strings.TrimSpace(heading) != "" {
				return label + " · " + heading, nil
			}
		}

		return label + " · " + localization.Get(ctx, "filament-panels::collaboration.record_discussion"), nil
	}

	return &boundComponentOrigin{component: tree.entries[component].component, ctx: tree.contextFor(ctx, component, state), disabled: ownerDisabled || disabled, title: title}, nil
}

func (t *tree) enclosingSection(ctx context.Context, index int, state *FormState) (*Section, *Context) {
	for parent := t.entries[index].parent; parent >= 0; parent = t.entries[parent].parent {
		if section, ok := t.entries[parent].component.(*Section); ok {
			return section, t.contextFor(ctx, parent, state)
		}
	}

	return nil, nil
}
