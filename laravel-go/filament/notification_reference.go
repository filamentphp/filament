package filament

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/url"
	"slices"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/web"
)

type databaseNotificationResolver interface {
	ResolveDatabaseNotification(ctx *Context, componentKey, sourceKey string, reference json.RawMessage) (*Notification, error)
}

type notificationOrigin struct {
	Page      string `json:"page"`
	Record    string `json:"record,omitempty"`
	Component string `json:"component"`
}

type boundNotificationOrigin struct {
	resolver databaseNotificationResolver
	ctx      *Context
}

type notificationReference struct {
	notificationOrigin
	Source    string          `json:"source"`
	Reference json.RawMessage `json:"reference"`
}

// CanStoreNotificationReference excludes transient locations and panels that never store notifications.
func CanStoreNotificationReference(ctx *Context) bool {
	memo := memoOf(ctx)
	if memo == nil || memo.panel == nil || len(memo.surfacePath) != 0 {
		return false
	}
	// A callback decides access for the recipient, not the author.
	enabled, fixed := memo.panel.databaseNotifications.Value()

	return (!fixed || enabled) && ctx.where.tree != nil && !strings.Contains(ctx.where.surfaceOwnerKey(), "*")
}

// StoreNotificationReference is internal to Filament components. Store selectors
// only; the component must authorize and rebuild the content for each read.
func StoreNotificationReference(ctx *Context, user auth.Authenticatable, sourceKey string, reference any) error {
	if !CanStoreNotificationReference(ctx) {
		return nil
	}
	memo := memoOf(ctx)
	if memo.request == nil || !slices.Contains(memo.panel.pages, memo.page) || ctx.where.key == "" || sourceKey == "" {
		return errors.New("filament: a notification reference needs a registered page, keyed component and source")
	}
	encoded, err := json.Marshal(reference)
	if err != nil {
		return err
	}

	return storeNotifications(ctx, NewNotification(), []auth.Authenticatable{user}, "reference", notificationReference{
		notificationOrigin: notificationOrigin{
			Page: memo.panel.pageRouteName(memo.page), Record: memo.request.PathValue("record"), Component: ctx.where.key,
		},
		Source: sourceKey, Reference: encoded,
	})
}

func (d *databaseNotifications) references(ctx context.Context, query *db.Query) (map[string]*Notification, error) {
	rows, err := query.WhereEq("kind", "reference").Select("id", "data").Get[notificationRow](ctx)
	if err != nil {
		return nil, err
	}
	visible := make(map[string]*Notification, len(rows))
	origins := make(map[notificationOrigin]*boundNotificationOrigin)
	for _, row := range rows {
		var reference notificationReference
		if err := json.Unmarshal([]byte(row.Data), &reference); err != nil {
			return nil, err
		}
		origin, ok := origins[reference.notificationOrigin]
		var err error
		if !ok {
			origin, err = d.bindNotificationOrigin(ctx, reference.notificationOrigin)
			// Remember missing and denied origins, never a message's authorization.
			origins[reference.notificationOrigin] = origin
		}
		var notification *Notification
		if origin != nil {
			notification, err = origin.resolver.ResolveDatabaseNotification(origin.ctx, reference.Component, reference.Source, reference.Reference)
		}
		if err != nil {
			_, denied := errors.AsType[*auth.Denial](err)
			if denied || db.IsNotFound(err) {
				continue
			}
			switch web.StatusOf(err) {
			case http.StatusBadRequest, http.StatusUnauthorized, http.StatusForbidden, http.StatusNotFound, http.StatusUnprocessableEntity:
				continue
			}

			return nil, err
		}
		if notification != nil {
			visible[row.ID] = notification
		}
	}

	return visible, nil
}

func (d *databaseNotifications) bindNotificationOrigin(ctx context.Context, reference notificationOrigin) (*boundNotificationOrigin, error) {
	panel := d.panel
	index := slices.IndexFunc(panel.pages, func(page *Page) bool { return panel.pageRouteName(page) == reference.Page })
	if index < 0 {
		return nil, nil
	}
	page := panel.pages[index]
	if strings.Contains(page.slug, "{record}") != (reference.Record != "") || strings.ContainsAny(reference.Record, `/\`) || reference.Record == "." || reference.Record == ".." {
		return nil, nil
	}

	// Keep the recipient's authenticated services and verified tenant, but
	// neither the sender's input nor the page currently opening the list.
	current := memoOf(ctx).request
	path := strings.Replace(pageURL(panel.requestPath(ctx), page), "{record}", url.PathEscape(reference.Record), 1)
	request, err := http.NewRequestWithContext(current.Context(), http.MethodGet, path, nil)
	if err != nil {
		return nil, err
	}
	request.Host, request.RequestURI = current.Host, request.URL.RequestURI()
	request.TLS = current.TLS
	request.SetPathValue("tenant", current.PathValue("tenant"))
	request.SetPathValue("record", reference.Record)
	// `web.NewRequest()` installs an empty kernel's application scope.
	origin := web.NewRequest(request).WithContext(current.Context())
	if current.HasSession() {
		origin.SetSession(current.Session())
	}
	pattern := panel.path
	if panel.HasTenancy() && panel.tenancy.domain == "" {
		pattern = panel.tenantPrefix(pattern) + "{tenant}"
	}
	origin.SetRoute(web.Route{Name: reference.Page, URI: pageURL(pattern, page), Domain: current.Route().Domain, Fields: current.Route().Fields, Methods: []string{http.MethodGet, http.MethodHead}})
	ctx = panel.withMemo(origin, page)
	if page.resource != nil {
		if err := page.resource.AuthorizeViewAny(ctx); err != nil {
			return nil, err
		}
	}
	state := NewFormState(nil)
	tree, err := page.tree(ctx, state)
	if err != nil {
		return nil, err
	}
	// Forms have their own live tree and subject. Bind it without filling
	// fields or replaying either visitor's draft.
	if owner := tree.requestOwner(reference.Component, ""); owner >= 0 {
		entry := &tree.entries[owner]
		if form := entry.form(); form != nil && entry.key != reference.Component {
			if hidden, _, _, err := tree.hiddenDisabled(ctx, owner, state); err != nil || hidden {
				return nil, err
			}
			ctx, err = form.bound(ctx, entry.key)
			if err != nil {
				return nil, err
			}
			tree, err = form.tree(ctx, entry.key, state)
			if err != nil {
				return nil, err
			}
		}
	}
	component := tree.indexOf(reference.Component)
	if component < 0 {
		return nil, nil
	}
	resolver, ok := tree.entries[component].component.(databaseNotificationResolver)
	if !ok {
		return nil, nil
	}
	if hidden, _, _, err := tree.hiddenDisabled(ctx, component, state); err != nil || hidden {
		return nil, err
	}

	return &boundNotificationOrigin{resolver: resolver, ctx: tree.contextFor(ctx, component, state)}, nil
}
