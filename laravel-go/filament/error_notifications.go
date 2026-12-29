package filament

import (
	"context"
	"strconv"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/config"
)

// errorNotifications holds what a panel or page shows when a request fails,
// by HTTP status code, with "" for any other status.
type errorNotifications struct {
	enabled *Prop[bool]
	entries map[string]errorNotificationEntry
}

type errorNotificationEntry struct {
	title, body      Prop[string]
	hidden, disabled bool
}

// errorNotification is one entry of the errorNotifications page prop.
type errorNotification struct {
	Title    string `json:"title,omitempty"`
	Body     string `json:"body,omitempty"`
	Hidden   bool   `json:"hidden,omitzero"`
	Disabled bool   `json:"disabled,omitzero"`
}

func (n *errorNotifications) set(key string, entry errorNotificationEntry) {
	if n.entries == nil {
		n.entries = map[string]errorNotificationEntry{}
	}
	n.entries[key] = entry
}

// ErrorNotifications replaces the browser's error page with a notification
// when a request fails, outside debug mode. It's on by default.
func (p *Panel) ErrorNotifications[V bool | func(*Context) (bool, error)](condition V) *Panel {
	enabled := NewProp[bool](condition)
	p.errorNotifications.enabled = &enabled

	return p
}

// RegisterErrorNotification sets the notification shown when a request fails
// with a status code that has none of its own. An empty body shows only the
// title.
func (p *Panel) RegisterErrorNotification[T, B string | func(*Context) (string, error)](title T, body B) *Panel {
	p.errorNotifications.set("", errorNotificationEntry{title: NewProp[string](title), body: NewProp[string](body)})

	return p
}

// RegisterErrorNotificationFor sets the notification shown when a request
// fails with this HTTP status code.
func (p *Panel) RegisterErrorNotificationFor[T, B string | func(*Context) (string, error)](statusCode int, title T, body B) *Panel {
	p.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{title: NewProp[string](title), body: NewProp[string](body)})

	return p
}

// HiddenErrorNotification shows nothing when a request fails with this HTTP
// status code.
func (p *Panel) HiddenErrorNotification(statusCode int) *Panel {
	p.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{hidden: true})

	return p
}

// DisabledErrorNotification leaves a request that fails with this HTTP status
// code to the browser's own error handling.
func (p *Panel) DisabledErrorNotification(statusCode int) *Panel {
	p.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{disabled: true})

	return p
}

// ErrorNotifications turns error notifications on or off unless a page overrides the setting.
func (r *Resource[T]) ErrorNotifications(condition bool) *Resource[T] {
	r.errorNotifications.enabled = new(fixed(condition))

	return r
}

// RegisterErrorNotification sets the fallback notification for failed requests on this resource's pages.
func (r *Resource[T]) RegisterErrorNotification(title, body string) *Resource[T] {
	r.errorNotifications.set("", errorNotificationEntry{title: fixed(title), body: fixed(body)})

	return r
}

// RegisterErrorNotificationFor sets the notification for this HTTP status unless a page overrides it.
func (r *Resource[T]) RegisterErrorNotificationFor(statusCode int, title, body string) *Resource[T] {
	r.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{title: fixed(title), body: fixed(body)})

	return r
}

// HiddenErrorNotification shows nothing for this status on the resource's pages.
func (r *Resource[T]) HiddenErrorNotification(statusCode int) *Resource[T] {
	r.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{hidden: true})

	return r
}

// DisabledErrorNotification leaves this status to the browser's own error handling.
func (r *Resource[T]) DisabledErrorNotification(statusCode int) *Resource[T] {
	r.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{disabled: true})

	return r
}

// ErrorNotifications turns the panel's error notifications on or off for this
// page.
func (p *Page) ErrorNotifications(condition bool) *Page {
	enabled := NewProp[bool](condition)
	p.errorNotifications.enabled = &enabled

	return p
}

// RegisterErrorNotification sets the notification this page shows when a
// request fails with a status code that has none of its own. An empty body
// shows only the title.
func (p *Page) RegisterErrorNotification(title, body string) *Page {
	p.errorNotifications.set("", errorNotificationEntry{title: fixed(title), body: fixed(body)})

	return p
}

// RegisterErrorNotificationFor sets the notification this page shows when a
// request fails with this HTTP status code.
func (p *Page) RegisterErrorNotificationFor(statusCode int, title, body string) *Page {
	p.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{title: fixed(title), body: fixed(body)})

	return p
}

// HiddenErrorNotification shows nothing on this page when a request fails
// with this HTTP status code.
func (p *Page) HiddenErrorNotification(statusCode int) *Page {
	p.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{hidden: true})

	return p
}

// DisabledErrorNotification leaves a request on this page that fails with
// this HTTP status code to the browser's own error handling.
func (p *Page) DisabledErrorNotification(statusCode int) *Page {
	p.errorNotifications.set(strconv.Itoa(statusCode), errorNotificationEntry{disabled: true})

	return p
}

// errorNotificationProps returns the page's entries over the panel's, with
// Filament's defaults for 419 and any other status, or nil in debug mode or
// when the page or panel turns them off.
func errorNotificationProps(ctx context.Context, panel, page *errorNotifications) (map[string]errorNotification, error) {
	if config.From(ctx).App.Debug {
		return nil, nil
	}
	resolveContext := newContext(ctx, nil)
	enabled := panel.enabled
	if page.enabled != nil {
		enabled = page.enabled
	}
	if enabled != nil {
		on, err := enabled.Resolve(resolveContext)
		if err != nil || !on {
			return nil, err
		}
	}

	notifications := map[string]errorNotification{
		"419": {Title: localization.Get(ctx, "filament-panels::error-notifications.page_expired.title"), Body: localization.Get(ctx, "filament-panels::error-notifications.page_expired.body")},
		"":    {Title: localization.Get(ctx, "filament-panels::error-notifications.title"), Body: localization.Get(ctx, "filament-panels::error-notifications.body")},
	}
	for _, entries := range []map[string]errorNotificationEntry{panel.entries, page.entries} {
		for key, entry := range entries {
			notification := errorNotification{Hidden: entry.hidden, Disabled: entry.disabled}
			if !entry.hidden && !entry.disabled {
				var err error
				if notification.Title, err = entry.title.Resolve(resolveContext); err != nil {
					return nil, err
				}
				if notification.Body, err = entry.body.Resolve(resolveContext); err != nil {
					return nil, err
				}
			}
			notifications[key] = notification
		}
	}

	return notifications, nil
}
