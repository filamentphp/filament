package filament

import (
	"context"
	"errors"
	"net/url"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/routing"
	"go.laravel.com/urls"
)

type authMailRoute struct{ name, path, source string }

// Laravel generates all account emails from two application-wide route names.
// Only supply a name if neither the app nor an earlier panel already did.
func mailRoute(route *routing.Router, shared, name, path string) authMailRoute {
	for _, existing := range route.Routes() {
		if existing.Name == shared {
			return authMailRoute{name: name, path: path, source: existing.URI}
		}
	}

	return authMailRoute{name: shared, path: path}
}

// The mail callbacks receive a URL, not the broker's token or email hash.
// Carry the native parameters and expiry over to the requesting panel's route.
func (m authMailRoute) panelLink(ctx context.Context, link string) (string, error) {
	if m.source == "" {
		return link, nil
	}
	generated, err := url.Parse(link)
	if err != nil {
		return "", err
	}
	parts := strings.Split(generated.EscapedPath(), "/")
	params := urls.Params{}
	for index, part := range strings.Split(m.source, "/") {
		if !strings.HasPrefix(part, "{") {
			continue
		}
		if index >= len(parts) {
			return "", errors.New("filament: account link does not match its named route")
		}
		key, _, _ := strings.Cut(strings.Trim(part, "{}"), ":")
		value, err := url.PathUnescape(parts[index])
		if err != nil {
			return "", err
		}
		params[key] = value
	}
	if _, reset := params["token"]; reset {
		return urls.Route(ctx, m.name, "token", params["token"], "email", generated.Query().Get("email"))
	}
	expires, err := strconv.ParseInt(generated.Query().Get("expires"), 10, 64)
	if err != nil {
		return "", err
	}

	return urls.TemporarySignedRouteUntil(ctx, m.name, time.Unix(expires, 0), params)
}
