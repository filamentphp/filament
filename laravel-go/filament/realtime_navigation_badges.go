package filament

import (
	"context"
	"net/http"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	laravel "go.laravel.com"
	"go.laravel.com/web"
)

// RealtimeNavigationBadges refreshes the navigation of open panel pages when a
// committed change signals the list of a resource with one of these slugs,
// for viewers who may view that resource. Install realtime.Realtime and
// observe each resource's model.
func (p *Panel) RealtimeNavigationBadges(resources ...string) *Panel {
	p.realtimeNavigationBadges = slices.Clone(resources)

	return p
}

func (p *Panel) realtimeNavigationSubscriptions(ctx context.Context) ([]*realtimeSubscription, error) {
	if len(p.realtimeNavigationBadges) == 0 {
		return nil, nil
	}
	here := newContext(ctx, nil)
	registry := laravel.ServicesOf[*subjects.Registry[Context]](ctx)
	var subscriptions []*realtimeSubscription
	for _, slug := range p.realtimeNavigationBadges {
		resource := p.resources[slug]
		// A list signal reveals when its model changes, so only viewers of the list may join.
		allowed, err := resource.CanViewAny(ctx)
		if err != nil {
			return nil, err
		}
		if !allowed {
			continue
		}
		channel, err := listChannel(here, registry, resource)
		var subscription *realtimeSubscription
		if err == nil {
			subscription, err = bindSubscription(here, registry, channel, "navigation")
		}
		// A viewer without the list's tenant or scope keeps static badges instead of losing the page.
		if web.StatusOf(err) == http.StatusForbidden {
			continue
		}
		if err != nil {
			return nil, err
		}
		subscriptions = append(subscriptions, subscription)
	}

	return subscriptions, nil
}

func (p *Panel) callRealtimeNavigation(ctx context.Context, page *Page, request *methodRequest) *web.Response {
	subscriptions, err := p.realtimeNavigationSubscriptions(ctx)
	if err != nil {
		return web.Fail(err)
	}
	if len(subscriptions) == 0 {
		return localization.Abort(ctx, http.StatusNotFound)
	}

	switch request.Method {
	case "getNavigation":
		navigation, err := p.navigation(ctx, page)
		if err != nil {
			return web.Fail(err)
		}

		return web.JSON(map[string]any{"result": navigation})
	case "filament:authorizeRealtime":
		for _, subscription := range subscriptions {
			if subscription.matches(request) {
				grant, err := subscription.authorize(ctx, request)
				if err != nil {
					return web.Fail(err)
				}

				return web.JSON(map[string]any{"result": grant})
			}
		}
	}

	return localization.Abort(ctx, http.StatusNotFound)
}
